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
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 * @property Set<SQLVersionedLine> $lines
 */
final class SQLVersionedOrder extends ManagedObject
{
}

/**
 * @property string $name
 * @property SQLVersionedOrder|null $order
 */
final class SQLVersionedLine extends ManagedObject
{
}

/**
 * Every object is serialized with its version, next to its identifier and its entity.
 *
 * Whoever reads an object and writes it back later can only tell that somebody else changed it meanwhile by the version it read.
 */
final class SQLVersionSerializationTest extends SQLMigrationTestCase
{
    private static function makeModel(): ManagedObjectModel
    {
        $entity = function (string $name, string $className, string $relationshipName, string $destination, string $inverse, bool $isToMany): EntityDescription {
            $attribute = new AttributeDescription();
            $attribute->name = "name";
            $attribute->type = AttributeType::string;
            $relationship = new RelationshipDescription();
            $relationship->name = $relationshipName;
            $relationship->lazyDestinationEntityName = $destination;
            $relationship->lazyInverseRelationshipName = $inverse;
            $relationship->isToMany = $isToMany;
            $relationship->isOptional = true;
            $entity = new EntityDescription();
            $entity->name = $name;
            $entity->managedObjectClassName = $className;
            $entity->properties = new ArrayClass([$attribute, $relationship]);
            return $entity;
        };
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            $entity("SQLVersionedOrder", SQLVersionedOrder::class, "lines", "SQLVersionedLine", "order", true),
            $entity("SQLVersionedLine", SQLVersionedLine::class, "order", "SQLVersionedOrder", "lines", false),
        ]);
        return $model;
    }

    /** Leaves in the store an order whose version is 5, with a line whose version is 3. */
    private function seed(): ManagedObjectContext
    {
        $seed = $this->bootstrap(self::makeModel());
        $order = new SQLVersionedOrder($seed);
        $order->name = "order";
        $line = new SQLVersionedLine($seed);
        $line->name = "line";
        $line->order = $order;
        $seed->save();
        $this->pdo->exec("UPDATE `" . self::DATABASE_NAME . "`.SQLVersionedOrder SET version = 5");
        $this->pdo->exec("UPDATE `" . self::DATABASE_NAME . "`.SQLVersionedLine SET version = 3");
        return $this->freshContext(self::makeModel());
    }

    /**
     * @param ManagedObjectContext $context
     * @param Dictionary<mixed>|null $serialization
     * @return array<string, mixed>
     * @throws Exception
     */
    private function serializedOrder(ManagedObjectContext $context, ?Dictionary $serialization): array
    {
        $request = SQLVersionedOrder::fetchRequest();
        if ($serialization) {
            $request->serialization = $serialization;
        }
        /** @noinspection PhpPipeOperatorCanBeUsedInspection */
        return json_decode(json_encode($context->fetch($request)->first), true);
    }

    /**
     * @param int $previousFetches How many contexts of the same stack have made the same fetch, which the next one is then answered from the row cache.
     * @throws Exception
     */
    #[DataProvider("previousFetches")]
    public function testEveryLevelCarriesItsStoredVersion(int $previousFetches): void
    {
        $first = $this->seed();
        $serialization = Dictionary::dictionaryWithArray(["name" => AttributeType::string, "lines" => ["name" => AttributeType::string]]);
        for ($i = 0; $i < $previousFetches; $i++) {
            $previous = new ManagedObjectContext();
            $previous->persistentStoreCoordinator = $first->persistentStoreCoordinator;
            $this->serializedOrder($previous, $serialization);
        }

        $order = $this->serializedOrder($first, $serialization);

        $this->assertSame(["objectID", "entityName", "version"], array_slice(array_keys($order), 0, 3));
        $this->assertSame(5, $order["version"]);
        $this->assertSame(3, $order["lines"][0]["version"]);
    }

    /** @return iterable<string, array{int}> */
    public static function previousFetches(): iterable
    {
        yield "read from the database" => [0];
        yield "answered from the row cache" => [1];
    }

    /** @throws Exception */
    public function testAnObjectWithoutASerializationCarriesItsVersion(): void
    {
        $this->assertSame(5, $this->serializedOrder($this->seed(), null)["version"]);
    }

    /** @throws Exception */
    public function testASavedObjectCarriesTheVersionItWasSavedWith(): void
    {
        $context = $this->seed();
        $order = $this->named($context, SQLVersionedOrder::class, "order");
        $order->name = "renamed";
        $context->save();

        /** @noinspection PhpPipeOperatorCanBeUsedInspection */
        $this->assertSame(6, json_decode(json_encode($order), true)["version"]);
        $this->assertSame(["6"], $this->columnValues("SQLVersionedOrder", "version"));
    }
}
