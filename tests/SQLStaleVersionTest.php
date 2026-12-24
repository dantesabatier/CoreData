<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\MergePolicy;
use Sabatier\CoreData\MergePolicyType;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 * @property string $note
 * @property Set<SQLStaleLine> $lines
 */
final class SQLStaleOrder extends ManagedObject
{
}

/**
 * @property string $name
 * @property string $note
 * @property SQLStaleOrder|null $order
 */
final class SQLStaleLine extends ManagedObject
{
}

/**
 * The version of a row only goes up, whatever version comes with the values being saved.
 *
 * Whoever read the row in between would otherwise see the same version again over different values, and take them for the ones it already had.
 */
final class SQLStaleVersionTest extends SQLMigrationTestCase
{
    private static function makeModel(): ManagedObjectModel
    {
        $entity = function (string $name, string $className, string $relationshipName, string $destination, string $inverse, bool $isToMany): EntityDescription {
            $properties = new ArrayClass(["name", "note"])->map(function (string $attributeName): AttributeDescription {
                $attribute = new AttributeDescription();
                $attribute->name = $attributeName;
                $attribute->type = AttributeType::string;
                return $attribute;
            });
            $relationship = new RelationshipDescription();
            $relationship->name = $relationshipName;
            $relationship->lazyDestinationEntityName = $destination;
            $relationship->lazyInverseRelationshipName = $inverse;
            $relationship->isToMany = $isToMany;
            $relationship->isOptional = true;
            $properties->append($relationship);
            $entity = new EntityDescription();
            $entity->name = $name;
            $entity->managedObjectClassName = $className;
            $entity->properties = $properties;
            return $entity;
        };
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            $entity("SQLStaleOrder", SQLStaleOrder::class, "lines", "SQLStaleLine", "order", true),
            $entity("SQLStaleLine", SQLStaleLine::class, "order", "SQLStaleOrder", "lines", false),
        ]);
        return $model;
    }

    /**
     * Leaves in the store an order and its line, both at version 5.
     *
     * @param MergePolicyType $policy The merge policy of the context returned.
     * @param bool $isCached Whether another context of the same stack has already read both, so that the next one is answered from the row cache.
     * @throws Exception
     */
    private function seed(MergePolicyType $policy, bool $isCached): ManagedObjectContext
    {
        $seed = $this->bootstrap(self::makeModel());
        $order = new SQLStaleOrder($seed);
        $order->name = "order";
        $order->note = "theirs";
        $line = new SQLStaleLine($seed);
        $line->name = "line";
        $line->note = "theirs";
        $line->order = $order;
        $seed->save();
        $this->pdo->exec("UPDATE `" . self::DATABASE_NAME . "`.SQLStaleOrder SET version = 5");
        $this->pdo->exec("UPDATE `" . self::DATABASE_NAME . "`.SQLStaleLine SET version = 5");
        $context = $this->freshContext(self::makeModel());
        $context->mergePolicy = new MergePolicy($policy);
        if ($isCached) {
            $previous = new ManagedObjectContext();
            $previous->persistentStoreCoordinator = $context->persistentStoreCoordinator;
            $this->named($previous, SQLStaleOrder::class, "order");
            $this->named($previous, SQLStaleLine::class, "line");
        }
        return $context;
    }

    /** @return iterable<string, array{MergePolicyType, bool}> */
    public static function policies(): iterable
    {
        foreach ([MergePolicyType::mergeByPropertyObjectTrumpMergePolicyType, MergePolicyType::mergeByPropertyStoreTrumpMergePolicyType, MergePolicyType::overwriteMergePolicyType, MergePolicyType::rollbackMergePolicyType] as $policy) {
            yield "$policy->name, read from the database" => [$policy, false];
            yield "$policy->name, answered from the row cache" => [$policy, true];
        }
    }

    /** @throws Exception */
    #[DataProvider("policies")]
    public function testAStaleVersionDoesNotLowerTheOneOfTheRow(MergePolicyType $policy, bool $isCached): void
    {
        $context = $this->seed($policy, $isCached);
        $order = $this->named($context, SQLStaleOrder::class, "order");
        $order->updateFromSnapshot(new Dictionary(["version" => 3, "note" => "mine"]));

        $context->save();

        $this->assertSame(["6"], $this->columnValues("SQLStaleOrder", "version"));
        $this->assertSame(6, $order->version);

        $order->name = "renamed";
        $context->save();

        $this->assertSame(["7"], $this->columnValues("SQLStaleOrder", "version"), "the next save of the same context follows the row just written");
        $this->assertSame(["renamed"], $this->columnValues("SQLStaleOrder", "name"));
    }

    /** @throws Exception */
    #[DataProvider("policies")]
    public function testAStaleVersionInARelatedObjectDoesNotLowerTheOneOfItsRow(MergePolicyType $policy, bool $isCached): void
    {
        $context = $this->seed($policy, $isCached);
        $identifier = (int)$this->columnValues("SQLStaleLine", "objectID")[0];
        $order = $this->named($context, SQLStaleOrder::class, "order");
        $order->updateFromSnapshot(Dictionary::dictionaryWithArray(["version" => 3, "note" => "mine", "lines" => [["objectID" => $identifier, "entityName" => "SQLStaleLine", "version" => 3, "note" => "mine"]]]));

        $context->save();

        $this->assertSame(["6"], $this->columnValues("SQLStaleOrder", "version"));
        $this->assertSame(["6"], $this->columnValues("SQLStaleLine", "version"));
    }

    /** @throws Exception */
    #[DataProvider("reads")]
    public function testTheValuesBeingSavedStillPrevailWhenThePolicySaysSo(bool $isCached): void
    {
        $context = $this->seed(MergePolicyType::mergeByPropertyObjectTrumpMergePolicyType, $isCached);
        $this->named($context, SQLStaleOrder::class, "order")->updateFromSnapshot(new Dictionary(["version" => 3, "note" => "mine"]));

        $context->save();

        $this->assertSame(["mine"], $this->columnValues("SQLStaleOrder", "note"));
        $this->assertSame(["order"], $this->columnValues("SQLStaleOrder", "name"));
    }

    /** @return iterable<string, array{bool}> */
    public static function reads(): iterable
    {
        yield "read from the database" => [false];
        yield "answered from the row cache" => [true];
    }
}
