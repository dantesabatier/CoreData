<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PDOException;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 * @property Set<SQLParcel> $parcels
 */
final class SQLRoute extends ManagedObject
{
}

/**
 * @property string $name
 * @property SQLRoute|null $route
 * @property Set<SQLParcelLabel> $labels
 */
final class SQLParcel extends ManagedObject
{
}

/**
 * @property string $name
 * @property Set<SQLParcel> $parcels
 */
final class SQLParcelLabel extends ManagedObject
{
}

/**
 * A save is written whole or not at all, whichever of its statements the database refuses.
 *
 * A save sends its statements together, and PDO raises only the failure of the first one: the others surface when their results are read. Nobody read them, so a refused statement stopped the ones behind it, the ones before it were committed and the save reported success. Surfaced in Raya, where correcting a payment updated its order but not the payment.
 */
final class SQLSaveFailureTest extends SQLMigrationTestCase
{
    private static function nameAttribute(): AttributeDescription
    {
        $name = new AttributeDescription();
        $name->name = "name";
        $name->type = AttributeType::string;
        return $name;
    }

    private static function relationship(string $name, string $destination, string $inverse, bool $isToMany): RelationshipDescription
    {
        $relationship = new RelationshipDescription();
        $relationship->name = $name;
        $relationship->lazyDestinationEntityName = $destination;
        $relationship->lazyInverseRelationshipName = $inverse;
        $relationship->isToMany = $isToMany;
        if (!$isToMany) {
            $relationship->maxCount = 1;
            $relationship->isOptional = true;
        }
        return $relationship;
    }

    /**
     * @param string $name
     * @param class-string<ManagedObject> $className
     * @param ArrayClass<AttributeDescription|RelationshipDescription> $properties
     */
    private static function entity(string $name, string $className, ArrayClass $properties): EntityDescription
    {
        $entity = new EntityDescription();
        $entity->name = $name;
        $entity->managedObjectClassName = $className;
        $entity->properties = $properties;
        return $entity;
    }

    /** SQLRoute 1 <-> * SQLParcel * <-> * SQLParcelLabel. */
    private static function makeModel(): ManagedObjectModel
    {
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            self::entity("SQLRoute", SQLRoute::class, new ArrayClass([self::nameAttribute(), self::relationship("parcels", "SQLParcel", "route", true)])),
            self::entity("SQLParcel", SQLParcel::class, new ArrayClass([self::nameAttribute(), self::relationship("route", "SQLRoute", "parcels", false), self::relationship("labels", "SQLParcelLabel", "parcels", true)])),
            self::entity("SQLParcelLabel", SQLParcelLabel::class, new ArrayClass([self::nameAttribute(), self::relationship("parcels", "SQLParcel", "labels", true)])),
        ]);
        return $model;
    }

    /** @throws Exception */
    private function seed(): void
    {
        $seed = $this->bootstrap(self::makeModel());
        foreach ([SQLRoute::class => ["north", "south"], SQLParcel::class => ["parcel"], SQLParcelLabel::class => ["fragile", "urgent"]] as $className => $names) {
            foreach ($names as $name) {
                $object = new $className($seed);
                $object->name = $name;
            }
        }
        $seed->save();
    }

    private function delete(string $table, string $name): void
    {
        $this->pdo->exec("DELETE FROM `" . self::DATABASE_NAME . "`.`$table` WHERE name = '$name'");
    }

    /**
     * Another process deletes the route the parcel is given, so the database refuses the parcel after having accepted the route that goes before it.
     *
     * @throws Exception
     */
    public function testARefusedStatementUndoesTheOnesBeforeIt(): void
    {
        $this->seed();
        $context = $this->freshContext(self::makeModel());
        $north = $this->named($context, SQLRoute::class, "north");
        $south = $this->named($context, SQLRoute::class, "south");
        $parcel = $this->named($context, SQLParcel::class, "parcel");
        $this->delete("SQLRoute", "south");

        $north->name = "north by night";
        $parcel->route = $south;
        try {
            $context->save();
            $this->fail("the save hid the failure of its second statement");
        } catch (PDOException $exception) {
            $this->assertStringContainsString("foreign key constraint fails", $exception->getMessage());
        }

        $this->assertNotNull($this->named($this->freshContext(self::makeModel()), SQLRoute::class, "north"), "the route goes back to what it was");

        $parcel->route = $north;
        $context->save();
        $this->assertSame("north by night", $this->named($this->freshContext(self::makeModel()), SQLParcel::class, "parcel")->route?->name, "and the context can save once the cause is corrected");
    }

    /**
     * The links of a many-to-many are written after the save, one statement each: the ones before the refused link stay, but the failure is raised.
     *
     * @throws Exception
     */
    public function testARefusedLinkIsRaised(): void
    {
        $this->seed();
        $context = $this->freshContext(self::makeModel());
        $parcel = $this->named($context, SQLParcel::class, "parcel");
        $labels = new Set([$this->named($context, SQLParcelLabel::class, "fragile"), $this->named($context, SQLParcelLabel::class, "urgent")]);
        $this->delete("SQLParcelLabel", "urgent");

        $parcel->addLabels($labels);
        try {
            $context->save();
            $this->fail("the save hid the failure of its second link");
        } catch (PDOException $exception) {
            $this->assertStringContainsString("foreign key constraint fails", $exception->getMessage());
        }
    }
}
