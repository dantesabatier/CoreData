<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use Override;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DerivedAttributeDescription;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Predicates\Expression;

/**
 * @property float $amount
 * @property-read float $doubled
 */
final class Valuation extends ManagedObject
{
    /** Normalizes what it was given, so the row written differs from the values applied. */
    #[Override]
    public function willSave(): void
    {
        $this->amount = round($this->amount);
    }
}

/**
 * Tests that a fetch issued after a save answers with the row the store wrote.
 *
 * This is the sequence of an update request: fetch the object, apply the values received, save, and
 * fetch it again to answer. The object is already registered and loaded by then, so the second fetch
 * folds its row into it rather than building it anew.
 */
final class SQLStoredValuesAfterSaveTest extends SQLMigrationTestCase
{
    private static function model(): ManagedObjectModel
    {
        $amount = new AttributeDescription();
        $amount->name = "amount";
        $amount->type = AttributeType::float;
        $amount->isOptional = false;
        $amount->defaultValue = 0;

        $doubled = new DerivedAttributeDescription();
        $doubled->name = "doubled";
        $doubled->type = AttributeType::float;
        $doubled->isOptional = false;
        $doubled->defaultValue = 0;
        $doubled->derivationExpression = Expression::expressionForFunction("multiply:by:", new ArrayClass([Expression::expressionForKeyPath("amount"), Expression::expressionForConstantValue(2)]));

        $entity = new EntityDescription();
        $entity->name = "Valuation";
        $entity->managedObjectClassName = Valuation::class;
        $entity->properties = new ArrayClass([$amount, $doubled]);

        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$entity]);
        return $model;
    }

    /** @throws Exception */
    private function seed(): ManagedObjectContext
    {
        $context = $this->bootstrap(self::model());
        $valuation = new Valuation($context);
        $valuation->amount = 10.0;
        $context->save();
        $context->reset();
        return $context;
    }

    private function fetch(ManagedObjectContext $context): Valuation
    {
        $fetched = null;
        $context->performBlockAndWait(function () use ($context, &$fetched): void {
            $request = new FetchRequest("Valuation");
            $request->serialization = Dictionary::dictionaryWithArray(["amount" => AttributeType::float, "doubled" => AttributeType::float]);
            $fetched = $context->fetch($request)->first;
        });
        return $fetched;
    }

    /**
     * @param array<string, float> $values
     * @throws Exception
     */
    private function update(ManagedObjectContext $context, array $values): Valuation
    {
        $this->fetch($context)->updateFromSnapshot(Dictionary::dictionaryWithArray($values));
        $context->save();
        return $this->fetch($context);
    }

    /** @throws Exception */
    public function testADerivedAttributeIsTheOneTheStoreRecomputed(): void
    {
        $this->assertEqualsWithDelta(60.0, $this->update($this->seed(), ["amount" => 30.0])->doubled, 0.0001);
    }

    /** @throws Exception */
    public function testADerivedAttributeReceivedInTheUpdateIsNotTakenForTheStoredOne(): void
    {
        $this->assertEqualsWithDelta(60.0, $this->update($this->seed(), ["amount" => 30.0, "doubled" => 20.0])->doubled, 0.0001);
    }

    /** @throws Exception */
    public function testAnotherContextReadsTheStoredRowAndNotTheValuesReceived(): void
    {
        $context = $this->seed();
        $this->update($context, ["amount" => 30.2, "doubled" => 20.0]);

        // The coordinator is shared, and with it the row cache the update left filled.
        $other = new ManagedObjectContext();
        $other->persistentStoreCoordinator = $context->persistentStoreCoordinator;
        $valuation = $this->fetch($other);
        $this->assertEqualsWithDelta(30.0, $valuation->amount, 0.0001, "the row cache must hold what willSave wrote");
        $this->assertEqualsWithDelta(60.0, $valuation->doubled, 0.0001, "the row cache must hold the derived value the store computed");
        $other->persistentStoreCoordinator = null;
    }

    /** @throws Exception */
    public function testAnUnsavedChangeSurvivesTheFetch(): void
    {
        $context = $this->seed();
        $valuation = $this->fetch($context);
        $valuation->amount = 30.0;
        $this->fetch($context);

        $this->assertEqualsWithDelta(30.0, $valuation->amount, 0.0001);
        $context->save();
        $this->assertEqualsWithDelta(60.0, $this->fetch($context)->doubled, 0.0001);
    }
}
