<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\CompositeAttributeDescription;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/**
 * @property string $name
 * @property string|null $note
 * @property Dictionary<float> $position
 */
final class SQLBuoy extends ManagedObject
{
}

/**
 * Objects of one entity saved together are written with a single UPDATE, whose columns are the ones that changed in any of them. Each object writes only its own changes.
 *
 * Every object used to write every column. One fetched without an attribute holds nothing for it, so changing that attribute in another object erased it, or had the row refused when the column takes no null. Surfaced in Raya, where an order could not be saved because its designs, fetched by name, had their surface emptied.
 */
final class SQLPartialUpdateTest extends SQLMigrationTestCase
{
    private static function attribute(string $name, AttributeType $type, bool $isOptional = false, mixed $defaultValue = null): AttributeDescription
    {
        $attribute = new AttributeDescription();
        $attribute->name = $name;
        $attribute->type = $type;
        $attribute->isOptional = $isOptional;
        $attribute->defaultValue = $defaultValue;
        return $attribute;
    }

    private static function makeModel(): ManagedObjectModel
    {
        $position = new CompositeAttributeDescription();
        $position->name = "position";
        $position->type = AttributeType::compositeAttributeType;
        $position->elements = new ArrayClass([self::attribute("x", AttributeType::double, defaultValue: 0.0), self::attribute("y", AttributeType::double, defaultValue: 0.0)]);
        $buoy = new EntityDescription();
        $buoy->name = "SQLBuoy";
        $buoy->managedObjectClassName = SQLBuoy::class;
        $buoy->properties = new ArrayClass([self::attribute("name", AttributeType::string), self::attribute("note", AttributeType::string, true), $position]);
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$buoy]);
        return $model;
    }

    /**
     * @throws Exception
     */
    public function testAnObjectWritesOnlyItsOwnChanges(): void
    {
        $context = $this->bootstrap(self::makeModel());
        foreach (["north", "south"] as $name) {
            $buoy = new SQLBuoy($context);
            $buoy->name = $name;
            $buoy->note = "note of $name";
            $buoy->position = new Dictionary(["x" => 1.5, "y" => 2.5]);
        }
        $context->save();

        $context = $this->freshContext(self::makeModel());
        $request = SQLBuoy::fetchRequest();
        $request->serialization = new Dictionary(["name" => AttributeType::string]);
        $buoys = $context->fetch($request);
        /** @var SQLBuoy $north */
        $north = $buoys->first(fn(SQLBuoy $buoy): bool => $buoy->name === "north");
        /** @var SQLBuoy $south */
        $south = $buoys->first(fn(SQLBuoy $buoy): bool => $buoy->name === "south");
        $north->note = "changed";
        $north->position = new Dictionary(["x" => 7.0, "y" => 8.0]);
        $south->name = "deep south";
        $context->save();

        $this->assertEqualsCanonicalizing(["north", "deep south"], $this->columnValues("SQLBuoy", "name"));
        $this->assertEqualsCanonicalizing(["changed", "note of south"], $this->columnValues("SQLBuoy", "note"));
        $this->assertEqualsCanonicalizing([7.0, 1.5], array_map(floatval(...), $this->columnValues("SQLBuoy", "x")));
        $this->assertEqualsCanonicalizing([8.0, 2.5], array_map(floatval(...), $this->columnValues("SQLBuoy", "y")));
    }
}
