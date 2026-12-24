<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Closure;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentHistoryChange;
use Sabatier\CoreData\PersistentHistoryChangeRequest;
use Sabatier\CoreData\PersistentHistoryChangeType;
use Sabatier\CoreData\PersistentHistoryResult;
use Sabatier\CoreData\PersistentHistoryResultType;
use Sabatier\CoreData\PersistentHistoryTransaction;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use const Sabatier\CoreData\PersistentHistoryTrackingKey;

/**
 * @property string|null $label
 * @property Set<CascadeTombstoneLine> $lines
 */
final class CascadeTombstoneOwner extends ManagedObject
{
}

/**
 * @property string|null $label
 * @property int $quantity
 * @property CascadeTombstoneOwner|null $owner
 */
final class CascadeTombstoneLine extends ManagedObject
{
}

/** The history records what a deleted row held, and a row reached by a cascade may never have been read. */
final class CascadeTombstoneTest extends SQLMigrationTestCase
{
    private static function attribute(string $name, AttributeType $type): AttributeDescription
    {
        $attribute = new AttributeDescription();
        $attribute->name = $name;
        $attribute->type = $type;
        $attribute->isOptional = true;
        $attribute->preservesValueInHistoryOnDeletion = true;
        return $attribute;
    }

    private static function model(): ManagedObjectModel
    {
        $owner = new EntityDescription();
        $owner->name = "Owner";
        $owner->managedObjectClassName = CascadeTombstoneOwner::class;
        $line = new EntityDescription();
        $line->name = "Line";
        $line->managedObjectClassName = CascadeTombstoneLine::class;
        $lines = new RelationshipDescription();
        $lines->name = "lines";
        $lines->lazyDestinationEntityName = "Line";
        $lines->lazyInverseRelationshipName = "owner";
        $lines->isToMany = true;
        $lines->isOptional = false;
        $lines->deleteRule = DeleteRule::cascadeDeleteRule;
        $toOwner = new RelationshipDescription();
        $toOwner->name = "owner";
        $toOwner->lazyDestinationEntityName = "Owner";
        $toOwner->lazyInverseRelationshipName = "lines";
        $toOwner->isOptional = true;
        $toOwner->deleteRule = DeleteRule::nullifyDeleteRule;
        $owner->properties = new ArrayClass([self::attribute("label", AttributeType::string), $lines]);
        $line->properties = new ArrayClass([self::attribute("label", AttributeType::string), self::attribute("quantity", AttributeType::integer32), $toOwner]);
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$owner, $line]);
        return $model;
    }

    /** @return iterable<string, array{Closure(CascadeTombstoneOwner): mixed|null, Dictionary<mixed>|null}> */
    public static function shapes(): iterable
    {
        $label = new Dictionary(["label" => true]);
        $linesInPart = new Dictionary(["label" => true, "lines" => new Dictionary(["label" => true])]);
        yield "the whole owner" => [null, null];
        yield "the owner without its lines" => [null, $label];
        yield "the lines in part" => [null, $linesInPart];
        // The next context takes the members from the row cache, which remembers which they are but not what they hold.
        $walk = fn(CascadeTombstoneOwner $owner): int => $owner->lines->count;
        yield "the whole owner, after another context walked its lines" => [$walk, null];
        yield "the owner without its lines, after another context walked them" => [$walk, $label];
        yield "the lines in part, after another context walked them" => [$walk, $linesInPart];
    }

    /** @param Dictionary<mixed>|null $serialization */
    private function storedOwner(ManagedObjectContext $context, ?Dictionary $serialization): CascadeTombstoneOwner
    {
        $request = CascadeTombstoneOwner::fetchRequest();
        if ($serialization) {
            $request->serialization = $serialization;
        }
        /** @var CascadeTombstoneOwner */
        return $context->fetch($request)->first;
    }

    /**
     * @param Closure(CascadeTombstoneOwner): mixed|null $previousRead
     * @param Dictionary<mixed>|null $serialization
     * @throws Exception
     */
    #[DataProvider("shapes")]
    public function testTheRowsACascadeReachesLeaveTheirValuesInTheHistory(?Closure $previousRead, ?Dictionary $serialization): void
    {
        $options = new Dictionary([PersistentHistoryTrackingKey => true]);
        $context = $this->openContext(self::model(), $options);
        $owner = new CascadeTombstoneOwner($context);
        $owner->label = "owner";
        new Dictionary(["first" => 1, "second" => 2])->forEach(function (int $quantity, string $label) use ($context, $owner): void {
            $line = new CascadeTombstoneLine($context);
            $line->label = $label;
            $line->quantity = $quantity;
            $line->owner = $owner;
        });
        $context->save();

        // A store of its own, so that its row cache holds only what is read from here on.
        $reader = $this->openContext(self::model(), $options);
        if ($previousRead) {
            $previousRead($this->storedOwner($reader, null));
        }
        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = $reader->persistentStoreCoordinator;
        $context->delete($this->storedOwner($context, $serialization));
        $context->save();

        $historyRequest = PersistentHistoryChangeRequest::fetchHistoryAfterTransaction(null);
        $historyRequest->resultType = PersistentHistoryResultType::transactionsAndChanges;
        $result = $context->execute($historyRequest);
        $context->persistentStoreCoordinator = null;
        $this->assertInstanceOf(PersistentHistoryResult::class, $result);
        /** @var ArrayClass<PersistentHistoryTransaction> $transactions */
        $transactions = $result->result;
        $deletions = $transactions->flatMap(fn(PersistentHistoryTransaction $transaction): ArrayClass => new ArrayClass($transaction->changes))->filter(fn(PersistentHistoryChange $change): bool => $change->changeType === PersistentHistoryChangeType::delete && $change->changedObjectID->entity->name === "Line");
        $quantities = $deletions->map(fn(PersistentHistoryChange $change): string => $change->tombstone["label"] . "=" . $change->tombstone["quantity"])->array;
        sort($quantities);
        $this->assertSame(["first=1", "second=2"], $quantities);
    }
}
