<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 * @property Set<PendingTopic> $topics
 * @property Set<PendingVolume> $volumes
 */
final class PendingShelf extends ManagedObject
{
}

/**
 * @property string $name
 * @property Set<PendingShelf> $shelves
 */
final class PendingTopic extends ManagedObject
{
}

/**
 * @property string $name
 * @property PendingShelf|null $shelf
 */
final class PendingVolume extends ManagedObject
{
}

/**
 * Every change made to a relationship before a save reaches the store, not only the first one.
 *
 * A context gathers the changes it observes until it processes them, one entry per object. An insertion reports the members that entered, so a second one on the same relationship brings different members: keeping a single report of the two loses the rest. A plate linked to its productions one by one was saved with only the first.
 */
final class SQLPendingRelationshipChangesTest extends SQLMigrationTestCase
{
    private static function string(string $name): AttributeDescription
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
            $relationship->isOptional = true;
        }
        return $relationship;
    }

    /**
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

    private static function model(DeleteRule $deleteRule = DeleteRule::nullifyDeleteRule): ManagedObjectModel
    {
        $volumes = self::relationship("volumes", "PendingVolume", "shelf", true);
        $volumes->deleteRule = $deleteRule;
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            self::entity("PendingShelf", PendingShelf::class, new ArrayClass([self::string("name"), self::relationship("topics", "PendingTopic", "shelves", true), $volumes])),
            self::entity("PendingTopic", PendingTopic::class, new ArrayClass([self::string("name"), self::relationship("shelves", "PendingShelf", "topics", true)])),
            self::entity("PendingVolume", PendingVolume::class, new ArrayClass([self::string("name"), self::relationship("shelf", "PendingShelf", "volumes", false)])),
        ]);
        return $model;
    }

    /**
     * @template T of ManagedObject
     * @param class-string<T> $className
     * @return T
     * @throws Exception
     */
    private function named(ManagedObjectContext $context, string $className, string $name): ManagedObject
    {
        $request = $className::fetchRequest();
        $request->predicate = Predicate::format("name == %@", new ArrayClass([$name]));
        return $context->fetch($request)->first;
    }

    /**
     * @param class-string<ManagedObject> $className
     * @param list<string> $names
     * @throws Exception
     */
    private function insertNamed(ManagedObjectContext $context, string $className, array $names): void
    {
        foreach ($names as $name) {
            $object = new $className($context);
            $object->name = $name;
        }
    }

    /**
     * Applies each step to the shelf: "+A" adds the member A by itself, "-A" removes it, "+AB" adds both in one call.
     *
     * @param class-string<ManagedObject> $memberClass
     * @param list<string> $steps
     * @throws Exception
     */
    private function apply(PendingShelf $shelf, string $relationship, string $memberClass, array $steps): void
    {
        $suffix = ucfirst($relationship);
        foreach ($steps as $step) {
            $verb = $step[0] === "+" ? "add" : "remove";
            $members = new Set();
            foreach (str_split(substr($step, 1)) as $name) {
                $members->insert($this->named($shelf->managedObjectContext, $memberClass, $name));
            }
            $members->count > 1 ? $shelf->{"$verb$suffix"}($members) : $shelf->{"$verb{$suffix}Object"}($members->first);
        }
    }

    /**
     * @param list<string> $stored The members the shelf holds in the store beforehand.
     * @param list<string> $steps
     * @param list<string> $expected
     * @throws Exception
     */
    private function assertStepsLeave(string $relationship, string $memberClass, array $stored, array $steps, array $expected): void
    {
        $context = $this->bootstrap(self::model());
        $this->insertNamed($context, $memberClass, ["A", "B", "C"]);
        $this->insertNamed($context, PendingShelf::class, ["Shelf"]);
        $context->save();
        if ($stored) {
            $context = $this->freshContext(self::model());
            $this->apply($this->named($context, PendingShelf::class, "Shelf"), $relationship, $memberClass, ["+" . implode("", $stored)]);
            $context->save();
        }

        $context = $this->freshContext(self::model());
        $shelf = $this->named($context, PendingShelf::class, "Shelf");
        $this->apply($shelf, $relationship, $memberClass, $steps);
        $names = fn(ManagedObject $member): string => $member->name;
        $this->assertEqualsCanonicalizing($expected, $shelf->$relationship->map($names)->array, "in memory, before the save");
        $context->save();

        $this->assertEqualsCanonicalizing($expected, $shelf->$relationship->map($names)->array, "in memory, after the save");
        $this->assertEqualsCanonicalizing($expected, $this->named($this->freshContext(self::model()), PendingShelf::class, "Shelf")->$relationship->map($names)->array, "in the store");
    }

    /** @return array<string, array{list<string>, list<string>, list<string>}> */
    public static function steps(): array
    {
        return [
            "added in one call" => [[], ["+ABC"], ["A", "B", "C"]],
            "added one by one" => [[], ["+A", "+B", "+C"], ["A", "B", "C"]],
            "added one by one to stored ones" => [["A"], ["+B", "+C"], ["A", "B", "C"]],
            "added in several calls" => [[], ["+AB", "+C"], ["A", "B", "C"]],
            "removed in one call" => [["A", "B", "C"], ["-AB"], ["C"]],
            "removed one by one" => [["A", "B", "C"], ["-A", "-B"], ["C"]],
            "one removed and another added" => [["A"], ["-A", "+B"], ["B"]],
            "one added and another removed" => [["A"], ["+B", "-A"], ["B"]],
            // The later change to a member wins over the earlier one.
            "added and removed" => [[], ["+A", "-A"], []],
            "added one by one and one removed" => [[], ["+A", "+B", "-B"], ["A"]],
            "removed and added back" => [["A"], ["-A", "+A"], ["A"]],
            "removed one by one and the last added back" => [["A", "B"], ["-A", "-B", "+B"], ["B"]],
            "removed one by one and the first added back" => [["A", "B"], ["-A", "-B", "+A"], ["A"]],
            "added, removed and added again" => [[], ["+A", "-A", "+A"], ["A"]],
            "removed, added back and removed again" => [["A"], ["-A", "+A", "-A"], []],
        ];
    }

    /**
     * @param list<string> $stored
     * @param list<string> $steps
     * @param list<string> $expected
     * @throws Exception
     */
    #[DataProvider("steps")]
    public function testManyToManyKeepsEveryStep(array $stored, array $steps, array $expected): void
    {
        $this->assertStepsLeave("topics", PendingTopic::class, $stored, $steps, $expected);
    }

    /**
     * A one-to-many is stored in its members, and one removed from this side is not written: that is a gap of its own, so the steps that end without a stored member are left out here.
     *
     * @return array<string, array{list<string>, list<string>, list<string>}>
     */
    public static function stepsKeepingTheStoredMembers(): array
    {
        return array_filter(self::steps(), fn(array $case): bool => array_diff($case[0], $case[2]) === []);
    }

    /**
     * @param list<string> $stored
     * @param list<string> $steps
     * @param list<string> $expected
     * @throws Exception
     */
    #[DataProvider("stepsKeepingTheStoredMembers")]
    public function testOneToManyKeepsEveryStep(array $stored, array $steps, array $expected): void
    {
        $this->assertStepsLeave("volumes", PendingVolume::class, $stored, $steps, $expected);
    }

    /**
     * The shape that lost its links: everything is new, and each object is linked as it is created.
     *
     * @throws Exception
     */
    public function testNewObjectsLinkedOneByOneAreAllStored(): void
    {
        $context = $this->bootstrap(self::model());
        $shelves = new ArrayClass();
        foreach (["First", "Second"] as $name) {
            $shelf = new PendingShelf($context);
            $shelf->name = $name;
            $shelves->append($shelf);
        }
        foreach (["A", "B", "C"] as $name) {
            $topic = new PendingTopic($context);
            $topic->name = $name;
            $shelves->forEach(fn(PendingShelf $shelf) => $shelf->addTopicsObject($topic));
        }
        $context->save();

        $context = $this->freshContext(self::model());
        foreach (["First", "Second"] as $name) {
            $this->assertEqualsCanonicalizing(["A", "B", "C"], $this->named($context, PendingShelf::class, $name)->topics->map(fn(PendingTopic $topic): string => $topic->name)->array);
        }
        $this->assertSame(2, $this->named($context, PendingTopic::class, "C")->shelves->count);
    }

    /**
     * @param list<string|null> $names The shelves assigned in turn, `null` for none.
     * @throws Exception
     */
    #[DataProvider("assignments")]
    public function testTheLastAssignmentOfAToOneIsTheOneStored(?string $stored, array $names): void
    {
        $context = $this->bootstrap(self::model());
        $this->insertNamed($context, PendingShelf::class, ["X", "Y", "Z"]);
        $this->insertNamed($context, PendingVolume::class, ["Volume"]);
        $context->save();
        if ($stored) {
            $context = $this->freshContext(self::model());
            $this->named($context, PendingVolume::class, "Volume")->shelf = $this->named($context, PendingShelf::class, $stored);
            $context->save();
        }

        $context = $this->freshContext(self::model());
        $volume = $this->named($context, PendingVolume::class, "Volume");
        foreach ($names as $name) {
            $volume->shelf = $name ? $this->named($context, PendingShelf::class, $name) : null;
        }
        $context->save();

        $this->assertSame(array_last($names), $this->named($this->freshContext(self::model()), PendingVolume::class, "Volume")->shelf?->name);
    }

    /** @return array<string, array{?string, list<string|null>}> */
    public static function assignments(): array
    {
        return [
            "assigned" => [null, ["X"]],
            "assigned twice" => [null, ["X", "Y"]],
            "replaced twice" => ["X", ["Y", "Z"]],
            "cleared" => ["X", [null]],
            "cleared and assigned" => ["X", [null, "Y"]],
            "assigned, cleared and assigned" => [null, ["X", null, "Y"]],
            "assigned and cleared" => [null, ["X", null]],
        ];
    }

    /**
     * The shelf that gains the volume had a change of its own first, so its entry is processed before the volume's.
     *
     * @throws Exception
     */
    public function testTheLastAssignmentHoldsWhateverTheOrderOfTheEntries(): void
    {
        $context = $this->bootstrap(self::model());
        $this->insertNamed($context, PendingShelf::class, ["X", "Y"]);
        $this->insertNamed($context, PendingVolume::class, ["A", "B"]);
        $context->save();

        $context = $this->freshContext(self::model());
        $volume = $this->named($context, PendingVolume::class, "A");
        $this->named($context, PendingVolume::class, "B")->shelf = $this->named($context, PendingShelf::class, "Y");
        $volume->shelf = $this->named($context, PendingShelf::class, "X");
        $volume->shelf = $this->named($context, PendingShelf::class, "Y");
        $context->save();

        $this->assertSame("Y", $this->named($this->freshContext(self::model()), PendingVolume::class, "A")->shelf?->name);
    }

    /**
     * Moving members out of an owner that cascades is not deleting them: they already belong to another one.
     *
     * @param array<string, string> $expected The shelf of each volume still in the store.
     * @throws Exception
     */
    #[DataProvider("moves")]
    public function testACascadeDeletesOnlyTheMembersLeftWithoutAnOwner(string $how, array $expected): void
    {
        $model = fn(): ManagedObjectModel => self::model(DeleteRule::cascadeDeleteRule);
        $context = $this->bootstrap($model());
        $this->insertNamed($context, PendingShelf::class, ["From", "To"]);
        $this->insertNamed($context, PendingVolume::class, ["A", "B", "C"]);
        $context->save();
        $context = $this->freshContext($model());
        $this->apply($this->named($context, PendingShelf::class, "From"), "volumes", PendingVolume::class, ["+ABC"]);
        $context->save();

        $context = $this->freshContext($model());
        $from = $this->named($context, PendingShelf::class, "From");
        $to = $this->named($context, PendingShelf::class, "To");
        // Read on both sides: an unread inverse is left as a fault and announces no removal.
        $this->assertSame(3, $from->volumes->count);
        $this->assertSame(0, $to->volumes->count);
        foreach (["A", "B"] as $name) {
            $volume = $this->named($context, PendingVolume::class, $name);
            if ($how === "assigned") {
                $volume->shelf = $to;
            }
            if ($how === "removed" || $how === "removed and added") {
                $from->removeVolumesObject($volume);
            }
            if ($how === "added" || $how === "removed and added") {
                $to->addVolumesObject($volume);
            }
        }
        $context->save();

        $rows = $this->pdo->query("SELECT v.name, s.name FROM `" . self::DATABASE_NAME . "`.PendingVolume v LEFT JOIN `" . self::DATABASE_NAME . "`.PendingShelf s ON s.objectID = v.shelfID ORDER BY v.name")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame($expected, $rows);
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function moves(): array
    {
        return [
            "moved by assigning the to-one" => ["assigned", ["A" => "To", "B" => "To", "C" => "From"]],
            "moved by adding to the new owner" => ["added", ["A" => "To", "B" => "To", "C" => "From"]],
            "removed from one and added to the other" => ["removed and added", ["A" => "To", "B" => "To", "C" => "From"]],
            "removed" => ["removed", ["C" => "From"]],
        ];
    }
}
