<?php

/** @noinspection PhpUndefinedFieldInspection */

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchIndexDescription;
use Sabatier\CoreData\FetchIndexElementDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\MergePolicy;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 */
class Being extends ManagedObject
{
}

/**
 * @property string $habitat
 */
class Animal extends Being
{
}

/**
 * @property string $coat
 */
class Mammal extends Animal
{
}

/**
 * @property string $breed
 * @property Kennel|null $kennel
 * @property Set<Trick> $tricks
 */
class Dog extends Mammal
{
}

/**
 * @property string $litter
 */
final class Puppy extends Dog
{
}

/**
 * @property string $name
 * @property Set<Dog> $dogs
 */
final class Kennel extends ManagedObject
{
}

/**
 * @property string $name
 * @property Set<Dog> $dogs
 */
final class Trick extends ManagedObject
{
}

/**
 * A hierarchy is stored in the table of its root entity, however many levels it has.
 *
 * The table used to stop at the third level: an entity description carries the properties of its direct subentities, and the table added those of its own direct subentities on top. An attribute of the fourth level was saved without an error and read back empty, and its relationships failed with "Unknown column". Its indexes stopped at the second level, and those of a uniqueness constraint at the root, so the database accepted a repeated value the context had not seen.
 */
final class SQLDeepHierarchyTest extends SQLMigrationTestCase
{
    private static function attribute(string $name): AttributeDescription
    {
        $attribute = new AttributeDescription();
        $attribute->name = $name;
        $attribute->type = AttributeType::string;
        return $attribute;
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
        }
        return $relationship;
    }

    /**
     * @param string $name
     * @param class-string<ManagedObject> $class
     * @param ArrayClass<AttributeDescription|RelationshipDescription> $properties
     * @param EntityDescription|null $superentity
     */
    private static function entity(string $name, string $class, ArrayClass $properties, ?EntityDescription $superentity = null): EntityDescription
    {
        $entity = new EntityDescription();
        $entity->name = $name;
        $entity->managedObjectClassName = $class;
        $entity->properties = $properties;
        if ($superentity) {
            $entity->superentity = $superentity;
            $superentity->subentities = new ArrayClass([$entity]);
        }
        return $entity;
    }

    /** Being > Animal > Mammal, and Dog > Puppy below them when $isDeep. $versionHashModifier tells Core Data that the hierarchy changed, because the hash of a root entity does not take its subentities into account. */
    private static function model(bool $isDeep = true, ?string $versionHashModifier = null): ManagedObjectModel
    {
        $being = self::entity("Being", Being::class, new ArrayClass([self::attribute("name")]));
        $being->versionHashModifier = $versionHashModifier;
        $animal = self::entity("Animal", Animal::class, new ArrayClass([self::attribute("habitat")]), $being);
        $mammal = self::entity("Mammal", Mammal::class, new ArrayClass([self::attribute("coat")]), $animal);
        $entities = new ArrayClass([$being]);
        if ($isDeep) {
            $dog = self::entity("Dog", Dog::class, new ArrayClass([self::attribute("breed"), self::relationship("kennel", "Kennel", "dogs", false), self::relationship("tricks", "Trick", "dogs", true)]), $mammal);
            self::entity("Puppy", Puppy::class, new ArrayClass([self::attribute("litter")]), $dog);
            $entities->append(self::entity("Kennel", Kennel::class, new ArrayClass([self::attribute("name"), self::relationship("dogs", "Dog", "kennel", true)])));
            $entities->append(self::entity("Trick", Trick::class, new ArrayClass([self::attribute("name"), self::relationship("dogs", "Dog", "tricks", true)])));
        }
        $model = new ManagedObjectModel();
        $model->entities = $entities;
        return $model;
    }

    /** @throws Exception */
    private function assertAPuppyIsStored(?string $versionHashModifier = null): void
    {
        $context = $this->freshContext(self::model(versionHashModifier: $versionHashModifier));
        $kennel = new Kennel($context);
        $kennel->name = "north";
        $trick = new Trick($context);
        $trick->name = "sit";
        $puppy = new Puppy($context);
        $puppy->name = "rex";
        $puppy->habitat = "house";
        $puppy->coat = "short";
        $puppy->breed = "beagle";
        $puppy->litter = "spring";
        $puppy->kennel = $kennel;
        $puppy->tricks = new Set([$trick]);
        $context->save();

        $context = $this->freshContext(self::model(versionHashModifier: $versionHashModifier));
        $puppy = $this->named($context, Puppy::class, "rex");
        $this->assertSame(["house", "short", "beagle", "spring"], [$puppy->habitat, $puppy->coat, $puppy->breed, $puppy->litter]);
        $this->assertSame("north", $puppy->kennel?->name);
        $this->assertSame(1, $puppy->tricks->count);
        $this->assertSame("sit", $puppy->tricks->first?->name);
        $this->assertInstanceOf(Puppy::class, $this->named($context, Being::class, "rex"));
    }

    /** @throws Exception */
    public function testTheTableHoldsTheColumnsOfEveryLevel(): void
    {
        $this->bootstrap(self::model());
        $this->assertEqualsCanonicalizing(["objectID", "entityName", "version", "name", "habitat", "coat", "breed", "litter", "kennelID"], $this->columnNames("Being"));
        $this->assertAPuppyIsStored();
    }

    /** @throws Exception */
    public function testAMigrationAddsTheColumnsOfANewFourthLevel(): void
    {
        $context = $this->bootstrap(self::model(false));
        $mammal = new Mammal($context);
        $mammal->name = "moby";
        $mammal->coat = "none";
        $context->save();

        $this->migrateTo(self::model(versionHashModifier: "deep"));
        $this->assertSame(["none"], $this->columnValues("Being", "coat"));
        $this->assertAPuppyIsStored("deep");
    }

    /**
     * A database created before the fix: its model already had the levels, and its table never got their columns.
     *
     * @throws Exception
     */
    public function testAMigrationAddsTheColumnsAnExistingTableLacks(): void
    {
        $context = $this->bootstrap(self::model());
        $mammal = new Mammal($context);
        $mammal->name = "moby";
        $mammal->coat = "none";
        $context->save();
        foreach ($this->foreignKeyNames("Being") as $name) {
            $this->pdo->exec("ALTER TABLE `" . self::DATABASE_NAME . "`.`Being` DROP FOREIGN KEY `$name`");
        }
        $this->pdo->exec("ALTER TABLE `" . self::DATABASE_NAME . "`.`Being` DROP COLUMN IF EXISTS `breed`, DROP COLUMN IF EXISTS `litter`, DROP COLUMN IF EXISTS `kennelID`");

        $this->migrateTo(self::model(versionHashModifier: "deep"));
        $this->assertSame(["none"], $this->columnValues("Being", "coat"));
        $this->assertAPuppyIsStored("deep");
    }

    /** The hierarchy of model() with a unique attribute in each entity, declared as an index or as a uniqueness constraint. */
    private static function uniqueModel(bool $usesConstraints, ?string $versionHashModifier = null): ManagedObjectModel
    {
        $superentity = null;
        $entities = new ArrayClass();
        foreach (["Being" => "name", "Animal" => "habitat", "Mammal" => "coat", "Dog" => "breed", "Puppy" => "litter"] as $name => $attributeName) {
            $attribute = self::attribute($attributeName);
            $entity = self::entity($name, __NAMESPACE__ . "\\$name", new ArrayClass([$attribute]), $superentity);
            if ($usesConstraints) {
                $entity->uniquenessConstraints = new ArrayClass([new ArrayClass([$attributeName])]);
            } else {
                $element = new FetchIndexElementDescription($attribute);
                $element->isUnique = true;
                $entity->indexes = new ArrayClass([new FetchIndexDescription($attributeName, new ArrayClass([$element]))]);
            }
            $entities->append($entity);
            $superentity = $entity;
        }
        /** @var EntityDescription $root */
        $root = $entities->first;
        $root->versionHashModifier = $versionHashModifier;
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$root]);
        return $model;
    }

    /** @return list<string> The unique indexes of the table, without its primary key. */
    private function uniqueIndexNames(): array
    {
        return $this->pdo->query("SELECT DISTINCT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = '" . self::DATABASE_NAME . "' AND TABLE_NAME = 'Being' AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string, array{bool}> */
    public static function declarations(): array
    {
        return ["indexes" => [false], "uniqueness constraints" => [true]];
    }

    /** @throws Exception */
    #[DataProvider("declarations")]
    public function testTheTableHoldsTheUniqueIndexesOfEveryLevel(bool $usesConstraints): void
    {
        $this->bootstrap(self::uniqueModel($usesConstraints));
        $this->assertEqualsCanonicalizing(["name", "habitat", "coat", "breed", "litter"], $this->uniqueIndexNames());
        foreach (["rex", "toby"] as $name) {
            $context = $this->freshContext(self::uniqueModel($usesConstraints));
            $context->mergePolicy = MergePolicy::overwrite();
            $puppy = new Puppy($context);
            $puppy->name = $name;
            $puppy->litter = "spring";
            $context->save();
        }
        $this->assertSame(["toby"], $this->columnValues("Being", "name"));
    }

    /**
     * A database created before the fix: its model already declared the indexes, and its table never got them.
     *
     * @throws Exception
     */
    #[DataProvider("declarations")]
    public function testAMigrationAddsTheUniqueIndexesAnExistingTableLacks(bool $usesConstraints): void
    {
        $context = $this->bootstrap(self::uniqueModel($usesConstraints));
        $puppy = new Puppy($context);
        $puppy->name = "rex";
        $puppy->litter = "spring";
        $context->save();
        foreach (["coat", "breed", "litter"] as $name) {
            $this->pdo->exec("ALTER TABLE `" . self::DATABASE_NAME . "`.`Being` DROP INDEX IF EXISTS `$name`");
        }

        $this->migrateTo(self::uniqueModel($usesConstraints, "indexed"));
        $this->assertEqualsCanonicalizing(["name", "habitat", "coat", "breed", "litter"], $this->uniqueIndexNames());
        $this->assertSame(["spring"], $this->columnValues("Being", "litter"));
    }
}
