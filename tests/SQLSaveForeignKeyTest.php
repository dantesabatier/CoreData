<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchIndexDescription;
use Sabatier\CoreData\FetchIndexElementDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\MergePolicy;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Set;

final class KeyA extends ManagedObject
{
}

final class KeyB extends ManagedObject
{
}

final class KeyC extends ManagedObject
{
}

final class KeyNode extends ManagedObject
{
}

final class KeyParty extends ManagedObject
{
}

final class KeyFirm extends ManagedObject
{
}

final class KeyPerson extends ManagedObject
{
}

final class KeyDeal extends ManagedObject
{
}

final class KeyOwner extends ManagedObject
{
}

final class KeyPet extends ManagedObject
{
}

final class Key0 extends ManagedObject
{
}

final class Key1 extends ManagedObject
{
}

final class Key2 extends ManagedObject
{
}

final class Key3 extends ManagedObject
{
}

final class Key4 extends ManagedObject
{
}

final class Key5 extends ManagedObject
{
}

final class Key6 extends ManagedObject
{
}

/**
 * A save writes its objects however they point at each other, with the foreign keys enforced.
 *
 * The keys used to be switched off for any save that inserted, because no order of the entities satisfies a cycle. That also hid the references that were really broken: a row could point at another that does not exist. A key is now written with its row only when the row it points at is already there, and completed after the inserts otherwise, so nothing depends on finding an order.
 */
final class SQLSaveForeignKeyTest extends SQLMigrationTestCase
{
    /** @var Dictionary<ArrayClass<AttributeDescription|RelationshipDescription>> The properties declared for each entity of the next model. */
    private Dictionary $properties {
        get => $this->properties ??= new Dictionary();
    }

    private function attribute(string $entity, string $name, AttributeType $type = AttributeType::string): AttributeDescription
    {
        $attribute = new AttributeDescription();
        $attribute->name = $name;
        $attribute->type = $type;
        $this->properties[$entity] ??= new ArrayClass();
        $this->properties[$entity]->append($attribute);
        return $attribute;
    }

    private function relationship(string $entity, string $name, string $destination, string $inverse, bool $isToMany, DeleteRule $deleteRule = DeleteRule::nullifyDeleteRule): void
    {
        $relationship = new RelationshipDescription();
        $relationship->name = $name;
        $relationship->lazyDestinationEntityName = $destination;
        $relationship->lazyInverseRelationshipName = $inverse;
        $relationship->isToMany = $isToMany;
        $relationship->isOptional = true;
        $relationship->deleteRule = $deleteRule;
        if (!$isToMany) {
            $relationship->maxCount = 1;
        }
        $this->properties[$entity] ??= new ArrayClass();
        $this->properties[$entity]->append($relationship);
    }

    /** $entity.$name *-1 $destination, whose inverse is $inverse and carries the delete rule. */
    private function toOne(string $entity, string $name, string $destination, string $inverse, DeleteRule $deleteRule = DeleteRule::nullifyDeleteRule): void
    {
        $this->relationship($entity, $name, $destination, $inverse, false);
        $this->relationship($destination, $inverse, $entity, $name, true, $deleteRule);
    }

    /**
     * @param Dictionary<string> $superentities The superentity of each subentity.
     * @param Dictionary<list<string>> $unique The attributes of the unique index of each entity.
     */
    private function model(Dictionary $superentities = new Dictionary(), Dictionary $unique = new Dictionary()): ManagedObjectModel
    {
        /** @var Dictionary<EntityDescription> $entities */
        $entities = new Dictionary();
        foreach ($this->properties as $name => $properties) {
            $entity = new EntityDescription();
            $entity->name = $name;
            $entity->managedObjectClassName = __NAMESPACE__ . "\\$name";
            $entity->properties = $properties;
            if (isset($unique[$name])) {
                $index = new FetchIndexDescription("unique_$name", new ArrayClass($unique[$name])->map(function (string $attribute) use ($properties): FetchIndexElementDescription {
                    $element = new FetchIndexElementDescription($properties->first(fn(AttributeDescription|RelationshipDescription $property): bool => $property->name === $attribute));
                    $element->isUnique = true;
                    return $element;
                }));
                $entity->indexes = new ArrayClass([$index]);
            }
            $entities[$name] = $entity;
        }
        foreach ($superentities as $name => $superentity) {
            $entities[$name]->superentity = $entities[$superentity];
        }
        $entities->forEach(function (EntityDescription $entity, string $name) use ($entities, $superentities): void {
            $entity->subentities = $entities->filter(fn(EntityDescription $subentity, string $key): bool => $superentities[$key] === $name)->values;
        });
        $this->properties = new Dictionary();
        $model = new ManagedObjectModel();
        $model->entities = $entities->values;
        return $model;
    }

    /**
     * @param ManagedObjectContext $context
     * @param string $entity
     * @param array<string, mixed> $values
     */
    private function insert(ManagedObjectContext $context, string $entity, array $values): ManagedObject
    {
        $object = EntityDescription::insertNewObject($entity, $context);
        foreach ($values as $key => $value) {
            $object->setValueForKey($value, $key);
        }
        return $object;
    }

    /** The name of the row that the key of the row called $name points at. */
    private function target(string $table, string $name, string $key, ?string $destination = null): ?string
    {
        $destination ??= $table;
        $database = self::DATABASE_NAME;
        $statement = $this->pdo->prepare("SELECT d.name FROM `$database`.`$table` s LEFT JOIN `$database`.`$destination` d ON d.objectID = s.`{$key}ID` WHERE s.name = ?");
        $statement->execute([$name]);
        $target = $statement->fetchColumn();
        return $target === false ? null : $target;
    }

    private function countRows(string $table): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM `" . self::DATABASE_NAME . "`.`$table`")->fetchColumn();
    }

    /** Fails when any foreign key of the database points at a row that is not there. */
    private function assertNoBrokenReferences(string $message = ""): void
    {
        $database = self::DATABASE_NAME;
        $keys = $this->pdo->query("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS r FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '$database' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll();
        $this->assertNotEmpty($keys, "the schema declares no foreign keys");
        foreach ($keys as ["t" => $table, "c" => $column, "r" => $destination]) {
            $broken = (int)$this->pdo->query("SELECT COUNT(*) FROM `$database`.`$table` s LEFT JOIN `$database`.`$destination` d ON d.objectID = s.`$column` WHERE s.`$column` IS NOT NULL AND d.objectID IS NULL")->fetchColumn();
            $this->assertSame(0, $broken, "$table.$column points at rows that do not exist. $message");
        }
    }

    /** @throws Exception */
    public function testACycleOfThreeEntitiesIsStoredWhole(): void
    {
        foreach (["KeyA" => "KeyB", "KeyB" => "KeyC", "KeyC" => "KeyA"] as $entity => $destination) {
            $this->attribute($entity, "name");
            $this->toOne($entity, "next", $destination, "previous");
        }
        $context = $this->bootstrap($this->model());
        $a = $this->insert($context, "KeyA", ["name" => "a"]);
        $b = $this->insert($context, "KeyB", ["name" => "b"]);
        $c = $this->insert($context, "KeyC", ["name" => "c", "next" => $a]);
        $a->setValueForKey($b, "next");
        $b->setValueForKey($c, "next");
        $context->save();

        $this->assertSame(["b", "c", "a"], [$this->target("KeyA", "a", "next", "KeyB"), $this->target("KeyB", "b", "next", "KeyC"), $this->target("KeyC", "c", "next", "KeyA")]);
    }

    /**
     * The rows of an entity go in one statement, and the database checks them one by one.
     *
     * @throws Exception
     */
    public function testRowsOfTheSameEntityPointAtEachOther(): void
    {
        $this->attribute("KeyNode", "name");
        $this->toOne("KeyNode", "parent", "KeyNode", "children");
        $context = $this->bootstrap($this->model());
        $first = $this->insert($context, "KeyNode", ["name" => "first"]);
        $second = $this->insert($context, "KeyNode", ["name" => "second"]);
        $third = $this->insert($context, "KeyNode", ["name" => "third", "parent" => $second]);
        $own = $this->insert($context, "KeyNode", ["name" => "own"]);
        $first->setValueForKey($third, "parent");
        $second->setValueForKey($first, "parent");
        $own->setValueForKey($own, "parent");
        $context->save();

        $this->assertSame(["third", "first", "second", "own"], array_map(fn(string $name): ?string => $this->target("KeyNode", $name, "parent"), ["first", "second", "third", "own"]));
    }

    /**
     * The key declares the superentity and the row belongs to a subentity, whose own key points back.
     *
     * @throws Exception
     */
    public function testACycleThroughASubentityIsStoredWhole(): void
    {
        $this->attribute("KeyParty", "name");
        $this->attribute("KeyFirm", "code");
        $this->attribute("KeyDeal", "name");
        $this->toOne("KeyDeal", "party", "KeyParty", "deals");
        $this->toOne("KeyFirm", "bestDeal", "KeyDeal", "bestOf");
        $context = $this->bootstrap($this->model(new Dictionary(["KeyFirm" => "KeyParty"])));
        $firm = $this->insert($context, "KeyFirm", ["name" => "firm"]);
        $deal = $this->insert($context, "KeyDeal", ["name" => "deal", "party" => $firm]);
        $firm->setValueForKey($deal, "bestDeal");
        $context->save();

        $this->assertSame("firm", $this->target("KeyDeal", "deal", "party", "KeyParty"));
        $this->assertSame("deal", $this->target("KeyParty", "firm", "bestDeal", "KeyDeal"));
    }

    /**
     * @return array<string, array{list<string>, array<string, mixed>, array<string, mixed>}>
     */
    public static function collisions(): array
    {
        return [
            "the same value" => [["code"], ["code" => "F1"], ["code" => "F1"]],
            "a value the collation does not tell apart" => [["code"], ["code" => "Peña"], ["code" => "PENA"]],
            "every value of the index" => [["code", "size"], ["code" => "F1", "size" => 2], ["code" => "F1", "size" => 2]],
        ];
    }

    /**
     * The row that was there keeps its reference and the new one never exists, so the rows inserted with it have to point at the survivor.
     *
     * @param list<string> $unique
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $colliding
     * @throws Exception
     */
    #[DataProvider("collisions")]
    public function testARowPointsAtTheSurvivorOfACollision(array $unique, array $stored, array $colliding): void
    {
        $model = function () use ($unique): ManagedObjectModel {
            $this->attribute("KeyOwner", "name");
            $this->attribute("KeyOwner", "code");
            $this->attribute("KeyOwner", "size", AttributeType::integer32);
            $this->attribute("KeyPet", "name");
            $this->toOne("KeyPet", "owner", "KeyOwner", "pets");
            return $this->model(unique: new Dictionary(["KeyOwner" => $unique]));
        };
        $seed = $this->bootstrap($model());
        $this->insert($seed, "KeyOwner", ["name" => "stored", ...$stored]);
        $seed->save();

        $context = $this->freshContext($model());
        $context->mergePolicy = MergePolicy::overwrite();
        $owner = $this->insert($context, "KeyOwner", ["name" => "colliding", ...$colliding]);
        $this->insert($context, "KeyPet", ["name" => "pet", "owner" => $owner]);
        $context->save();

        $this->assertSame(1, $this->countRows("KeyOwner"));
        $this->assertSame("colliding", $this->target("KeyPet", "pet", "owner", "KeyOwner"));
        $this->assertNoBrokenReferences();
    }

    /**
     * Sharing one value of an index that spans two is not a collision, and the row keeps its own reference.
     *
     * @throws Exception
     */
    public function testARowThatSharesPartOfAnIndexIsNotTakenForAnother(): void
    {
        $model = function (): ManagedObjectModel {
            $this->attribute("KeyOwner", "name");
            $this->attribute("KeyOwner", "code");
            $this->attribute("KeyOwner", "size", AttributeType::integer32);
            $this->attribute("KeyPet", "name");
            $this->toOne("KeyPet", "owner", "KeyOwner", "pets");
            return $this->model(unique: new Dictionary(["KeyOwner" => ["code", "size"]]));
        };
        $seed = $this->bootstrap($model());
        $this->insert($seed, "KeyOwner", ["name" => "stored", "code" => "F1", "size" => 1]);
        $seed->save();

        $context = $this->freshContext($model());
        $context->mergePolicy = MergePolicy::overwrite();
        $owner = $this->insert($context, "KeyOwner", ["name" => "new", "code" => "F1", "size" => 2]);
        $this->insert($context, "KeyPet", ["name" => "pet", "owner" => $owner]);
        $context->save();

        $this->assertSame(2, $this->countRows("KeyOwner"));
        $this->assertSame("new", $this->target("KeyPet", "pet", "owner", "KeyOwner"));
    }

    /**
     * The index belongs to the superentity, so a row of one subentity collides with a row of another.
     *
     * @throws Exception
     */
    public function testARowPointsAtTheSurvivorOfACollisionInTheHierarchy(): void
    {
        $model = function (): ManagedObjectModel {
            $this->attribute("KeyParty", "name");
            $this->attribute("KeyParty", "code");
            $this->attribute("KeyFirm", "area");
            $this->attribute("KeyPerson", "title");
            $this->attribute("KeyDeal", "name");
            $this->toOne("KeyDeal", "party", "KeyParty", "deals");
            return $this->model(new Dictionary(["KeyFirm" => "KeyParty", "KeyPerson" => "KeyParty"]), new Dictionary(["KeyParty" => ["code"]]));
        };
        $seed = $this->bootstrap($model());
        $this->insert($seed, "KeyPerson", ["name" => "person", "code" => "F1"]);
        $seed->save();

        $context = $this->freshContext($model());
        $context->mergePolicy = MergePolicy::overwrite();
        $firm = $this->insert($context, "KeyFirm", ["name" => "firm", "code" => "F1"]);
        $this->insert($context, "KeyDeal", ["name" => "deal", "party" => $firm]);
        $context->save();

        $this->assertSame(1, $this->countRows("KeyParty"));
        $this->assertSame("firm", $this->target("KeyDeal", "deal", "party", "KeyParty"));
    }

    /**
     * A reference to a row another process deleted is refused, also when the save inserts.
     *
     * @throws Exception
     */
    public function testAnInsertThatPointsAtADeletedRowIsRefused(): void
    {
        $model = function (): ManagedObjectModel {
            $this->attribute("KeyOwner", "name");
            $this->attribute("KeyPet", "name");
            $this->toOne("KeyPet", "owner", "KeyOwner", "pets");
            return $this->model();
        };
        $seed = $this->bootstrap($model());
        $this->insert($seed, "KeyOwner", ["name" => "gone"]);
        $seed->save();
        $context = $this->freshContext($model());
        $owner = $context->fetch($this->request($context, "KeyOwner"))->first;
        $this->pdo->exec("DELETE FROM `" . self::DATABASE_NAME . "`.KeyOwner");
        $this->insert($context, "KeyPet", ["name" => "pet", "owner" => $owner]);

        try {
            $context->save();
            $this->fail("the save stored a reference to a row that does not exist");
        } catch (Exception $exception) {
            $this->assertStringContainsString("foreign key constraint fails", $exception->getMessage());
        }
        $this->assertSame(0, $this->countRows("KeyPet"));
    }

    /**
     * No order deletes a cycle whose rule is to do nothing, because the database refuses each row while another points at it.
     *
     * @throws Exception
     */
    public function testRowsThatPointAtEachOtherAreDeletedTogether(): void
    {
        $model = function (): ManagedObjectModel {
            $this->attribute("KeyA", "name");
            $this->attribute("KeyB", "name");
            $this->toOne("KeyA", "next", "KeyB", "previous", DeleteRule::noActionDeleteRule);
            $this->toOne("KeyB", "next", "KeyA", "previous", DeleteRule::noActionDeleteRule);
            return $this->model();
        };
        $seed = $this->bootstrap($model());
        $a = $this->insert($seed, "KeyA", ["name" => "a"]);
        $b = $this->insert($seed, "KeyB", ["name" => "b", "next" => $a]);
        $a->setValueForKey($b, "next");
        $seed->save();

        $context = $this->freshContext($model());
        $a = $context->fetch($this->request($context, "KeyA"))->first;
        $b = $context->fetch($this->request($context, "KeyB"))->first;
        $context->delete($a);
        $context->delete($b);
        $this->insert($context, "KeyA", ["name" => "new"]);
        $context->save();

        $this->assertSame([1, 0], [$this->countRows("KeyA"), $this->countRows("KeyB")]);
    }

    private function pets(): ManagedObjectModel
    {
        $this->attribute("KeyOwner", "name");
        $this->attribute("KeyPet", "name");
        $this->toOne("KeyPet", "owner", "KeyOwner", "pets");
        return $this->model();
    }

    /**
     * Reading an object through the fault of another in the middle of a save put back the version the save had just raised, so the next save took its own write for somebody else's.
     *
     * @throws Exception
     */
    public function testARowReadDuringTheSaveDoesNotLowerTheVersionBeingWritten(): void
    {
        $context = $this->bootstrap($this->pets());
        $pet = $this->insert($context, "KeyPet", ["name" => "pet"]);
        $context->save();
        $pet->setValueForKey("renamed", "name");
        $context->processPendingChanges();
        $pet->version = 2;

        $context->fetch($this->request($context, "KeyPet"));

        $this->assertSame(2, $pet->version);
        $context->save();
        $pet->setValueForKey("again", "name");
        $context->save();
        $this->assertSame("again", $this->pdo->query("SELECT name FROM `" . self::DATABASE_NAME . "`.KeyPet")->fetchColumn());
    }

    /**
     * An object saved by its context and never fetched was taken for one the store was still filling in, so clearing its to-one was not seen as a change.
     *
     * @throws Exception
     */
    public function testAToOneIsClearedInTheContextThatInsertedIt(): void
    {
        $context = $this->bootstrap($this->pets());
        $pet = $this->insert($context, "KeyPet", ["name" => "pet", "owner" => $this->insert($context, "KeyOwner", ["name" => "owner"])]);
        $context->save();
        $pet->setValueForKey("renamed", "name");
        $context->save();

        $pet->setValueForKey(null, "owner");
        $context->save();

        $this->assertNull($this->target("KeyPet", "renamed", "owner", "KeyOwner"));
    }

    /**
     * The same confusion left the inverse of a reassigned object untouched, and adding to the old owner afterwards took the object back.
     *
     * @throws Exception
     */
    public function testAReassignedObjectLeavesItsOldOwnerInTheContextThatInsertedIt(): void
    {
        $context = $this->bootstrap($this->pets());
        $old = $this->insert($context, "KeyOwner", ["name" => "old"]);
        $new = $this->insert($context, "KeyOwner", ["name" => "new"]);
        $pet = $this->insert($context, "KeyPet", ["name" => "pet"]);
        $old->setValueForKey(new Set([$pet]), "pets");
        $context->save();
        $pet->setValueForKey($new, "owner");
        $context->save();

        $pets = new Set($old->valueForKey("pets"));
        $this->assertTrue($pets->isEmpty);
        $pets->insert($this->insert($context, "KeyPet", ["name" => "other"]));
        $old->setValueForKey($pets, "pets");
        $context->save();

        $this->assertSame(["new", "old"], [$this->target("KeyPet", "pet", "owner", "KeyOwner"), $this->target("KeyPet", "other", "owner", "KeyOwner")]);
    }

    /**
     * Unregistering the deleted objects shortened the set being walked, so every other one stayed registered and answered for the next object that was given its reference.
     *
     * @throws Exception
     */
    public function testEveryDeletedObjectLeavesTheContext(): void
    {
        $context = $this->bootstrap($this->pets());
        $pets = new ArrayClass(["a", "b", "c", "d"])->map(fn(string $name): ManagedObject => $this->insert($context, "KeyPet", ["name" => $name]));
        $context->save();
        $pets->forEach($context->delete(...));
        $context->save();

        $this->assertTrue($pets->allSatisfy(fn(ManagedObject $pet): bool => $context->registeredObject($pet->objectID) === null));
    }

    /**
     * Clearing a to-one schedules an update of its object, and that took the object out of the deletions.
     *
     * @throws Exception
     */
    public function testAnObjectWhoseToOneWasClearedIsStillDeleted(): void
    {
        $seed = $this->bootstrap($this->pets());
        $this->insert($seed, "KeyPet", ["name" => "pet", "owner" => $this->insert($seed, "KeyOwner", ["name" => "owner"])]);
        $seed->save();
        $context = $this->freshContext($this->pets());
        $pet = $context->fetch($this->request($context, "KeyPet"))->first;

        $pet->setValueForKey(null, "owner");
        $context->delete($pet);
        $context->save();

        $this->assertSame([0, 1], [$this->countRows("KeyPet"), $this->countRows("KeyOwner")]);
    }

    /**
     * The database clears the keys that point at a deleted row, and an object in memory would write its old one back.
     *
     * @throws Exception
     */
    public function testAnObjectThatOutlivesItsOwnerCanBeSavedAgain(): void
    {
        $context = $this->bootstrap($this->pets());
        $owner = $this->insert($context, "KeyOwner", ["name" => "owner"]);
        $pet = $this->insert($context, "KeyPet", ["name" => "pet"]);
        $context->save();
        $pet->setValueForKey("renamed", "name");
        $context->save();
        $pet->setValueForKey($owner, "owner");
        $context->delete($owner);
        $context->save();

        $pet->setValueForKey("orphan", "name");
        $context->save();

        $this->assertNull($pet->valueForKey("owner"));
        $this->assertNull($this->target("KeyPet", "orphan", "owner", "KeyOwner"));
        $this->assertSame(1, $this->countRows("KeyPet"));
    }

    /**
     * Reading an attribute of an object that has not been read fires its fault, which emptied the to-one that had just been assigned. The validation before a save reads them all.
     *
     * @throws Exception
     */
    public function testReadingAnObjectKeepsWhatWasAssignedToIt(): void
    {
        $model = function (): ManagedObjectModel {
            $this->attribute("KeyPet", "nickname");
            return $this->pets();
        };
        $context = $this->bootstrap($model());
        $pet = $this->insert($context, "KeyPet", ["name" => "pet", "nickname" => "nick", "owner" => $this->insert($context, "KeyOwner", ["name" => "old"])]);
        $context->save();
        $this->assertTrue($pet->isFault);

        $pet->setValueForKey($this->insert($context, "KeyOwner", ["name" => "new"]), "owner");
        $context->processPendingChanges();
        $this->assertSame("nick", $pet->valueForKey("nickname"));
        $context->save();

        $this->assertSame("new", $this->target("KeyPet", "pet", "owner", "KeyOwner"));
    }

    /**
     * @return array<string, array{array<string, string>, list<array{string, string|null, 2?: string|null}>, array<string, string>}> The owner of each pet that is stored, the assignments or deletions, and the owner of each pet afterwards.
     */
    private static function pairings(): array
    {
        return [
            "assigned from the owner" => [[], [["o1", "pet", "p1"]], ["p1" => "o1"]],
            "assigned from the pet" => [[], [["p1", "owner", "o1"]], ["p1" => "o1"]],
            "moved from the owner" => [["p1" => "o1"], [["o2", "pet", "p1"]], ["p1" => "o2"]],
            "moved from the pet" => [["p1" => "o1"], [["p1", "owner", "o2"]], ["p1" => "o2"]],
            "taken from the owner" => [["p1" => "o1", "p2" => "o2"], [["o1", "pet", "p2"]], ["p2" => "o1"]],
            "taken from the pet" => [["p1" => "o1", "p2" => "o2"], [["p1", "owner", "o2"]], ["p1" => "o2"]],
            "swapped" => [["p1" => "o1", "p2" => "o2"], [["o1", "pet", "p2"], ["o2", "pet", "p1"]], ["p1" => "o2", "p2" => "o1"]],
            "moved and brought back" => [["p1" => "o1"], [["o2", "pet", "p1"], ["o1", "pet", "p1"]], ["p1" => "o1"]],
            "cleared from the owner" => [["p1" => "o1"], [["o1", "pet", null]], []],
            "cleared from the pet" => [["p1" => "o1"], [["p1", "owner", null]], []],
            "cleared after being taken" => [["p1" => "o1"], [["o2", "pet", "p1"], ["o1", "pet", null]], ["p1" => "o2"]],
            "moved before its owner is deleted" => [["p1" => "o1"], [["p1", "owner", "o2"], ["o1", null]], ["p1" => "o2"]],
            "given before its owner is deleted" => [["p1" => "o1"], [["o2", "pet", "p1"], ["o1", null]], ["p1" => "o2"]],
            "the owner is deleted" => [["p1" => "o1"], [["o1", null]], []],
            "the pet is deleted" => [["p1" => "o1"], [["p1", null]], []],
        ];
    }

    /** @return iterable<string, array{array<string, string>, list<array{string, string|null, 2?: string|null}>, array<string, string>, DeleteRule, string}> */
    public static function oneToOnes(): iterable
    {
        foreach (self::pairings() as $name => $pairing) {
            // The rule used to decide whether a cleared to-one was written at all.
            foreach ([DeleteRule::nullifyDeleteRule, DeleteRule::cascadeDeleteRule, ...str_starts_with($name, "cleared") ? [DeleteRule::noActionDeleteRule] : []] as $deleteRule) {
                foreach (["unsaved", "saved", "fetched"] as $state) {
                    yield "$name, $deleteRule->name, $state" => [...$pairing, $deleteRule, $state];
                }
            }
        }
    }

    /**
     * Each side of a one-to-one has a key of its own, and only the one that was assigned used to be stored: the other kept its old value, two rows claimed the same object, and deleting the former owner took along the pet that had left it.
     *
     * @param array<string, string> $stored
     * @param list<array{string, string|null, 2?: string|null}> $changes
     * @param array<string, string> $expected
     * @param DeleteRule $deleteRule
     * @param string $state
     * @throws Exception
     */
    #[DataProvider("oneToOnes")]
    public function testBothSidesOfAOneToOneAreStored(array $stored, array $changes, array $expected, DeleteRule $deleteRule, string $state): void
    {
        $model = function () use ($deleteRule): ManagedObjectModel {
            $this->attribute("KeyOwner", "name");
            $this->attribute("KeyPet", "name");
            $this->relationship("KeyOwner", "pet", "KeyPet", "owner", false, $deleteRule);
            $this->relationship("KeyPet", "owner", "KeyOwner", "pet", false);
            return $this->model();
        };
        $entities = ["o1" => "KeyOwner", "o2" => "KeyOwner", "p1" => "KeyPet", "p2" => "KeyPet"];
        $context = $this->bootstrap($model());
        $objects = [];
        foreach ($entities as $name => $entity) {
            $objects[$name] = $this->insert($context, $entity, ["name" => $name]);
        }
        foreach ($stored as $pet => $owner) {
            $objects[$owner]->setValueForKey($objects[$pet], "pet");
        }
        if ($state !== "unsaved") {
            $context->save();
        }
        if ($state === "fetched") {
            $context = $this->freshContext($model());
            foreach ($entities as $name => $entity) {
                $request = $this->request($context, $entity);
                $request->predicate = Predicate::format("name == %@", new ArrayClass([$name]));
                $objects[$name] = $context->fetch($request)->first;
            }
        }
        foreach ($changes as $change) {
            if ($change[1] === null) {
                $pet = $deleteRule === DeleteRule::cascadeDeleteRule && $entities[$change[0]] === "KeyOwner" ? $objects[$change[0]]->valueForKey("pet")?->valueForKey("name") : null;
                $context->delete($objects[$change[0]]);
                unset($entities[$change[0]], $entities[$pet ?? ""]);
                continue;
            }
            $objects[$change[0]]->setValueForKey(isset($change[2]) ? $objects[$change[2]] : null, $change[1]);
        }
        $context->save();

        $owners = array_flip($expected);
        foreach ($entities as $name => $entity) {
            [$key, $destination, $partners] = $entity === "KeyPet" ? ["owner", "KeyOwner", $expected] : ["pet", "KeyPet", $owners];
            $this->assertSame($partners[$name] ?? null, $this->target($entity, $name, $key, $destination), "$name.$key in the store");
            $this->assertSame($partners[$name] ?? null, $objects[$name]->valueForKey($key)?->valueForKey("name"), "$name.$key in memory");
        }
        $this->assertSame(count($entities), $this->countRows("KeyOwner") + $this->countRows("KeyPet"));
    }

    /**
     * The object had never been saved, so it was forgotten, but the pending changes of its owner still mentioned it and brought it back.
     *
     * @throws Exception
     */
    public function testAnUnsavedObjectThatWasDeletedIsNotStoredThroughItsOwner(): void
    {
        $seed = $this->bootstrap($this->pets());
        $this->insert($seed, "KeyOwner", ["name" => "owner"]);
        $seed->save();
        $context = $this->freshContext($this->pets());
        $owner = $context->fetch($this->request($context, "KeyOwner"))->first;
        $pet = $this->insert($context, "KeyPet", ["name" => "pet", "owner" => $owner]);
        $this->insert($context, "KeyPet", ["name" => "other", "owner" => $owner]);

        $context->delete($pet);
        $context->save();

        $this->assertSame(["other"], $this->columnValues("KeyPet", "name"));
        $this->assertSame("owner", $this->target("KeyPet", "other", "owner", "KeyOwner"));
    }

    /**
     * No row will ever exist for the owner, and the pet was stored with a key to it.
     *
     * @throws Exception
     */
    public function testAnObjectLetsGoOfAnUnsavedOwnerThatWasDeleted(): void
    {
        $context = $this->bootstrap($this->pets());
        $owner = $this->insert($context, "KeyOwner", ["name" => "owner"]);
        $pet = $this->insert($context, "KeyPet", ["name" => "pet", "owner" => $owner]);

        $context->delete($owner);
        $context->save();

        $this->assertNull($pet->valueForKey("owner"));
        $this->assertSame([0, 1], [$this->countRows("KeyOwner"), $this->countRows("KeyPet")]);
        $this->assertNull($this->target("KeyPet", "pet", "owner", "KeyOwner"));
    }

    private function deals(): ManagedObjectModel
    {
        $this->attribute("KeyOwner", "name");
        $this->attribute("KeyParty", "name");
        $this->attribute("KeyFirm", "area");
        $this->toOne("KeyParty", "owner", "KeyOwner", "parties", DeleteRule::cascadeDeleteRule);
        return $this->model(new Dictionary(["KeyFirm" => "KeyParty"]));
    }

    /**
     * The store lists the subentities of a concrete destination, and the one that had been moved stayed among the members of its former owner.
     *
     * @throws Exception
     */
    public function testAMovedSubentityIsNotDeletedWithItsFormerOwner(): void
    {
        $seed = $this->bootstrap($this->deals());
        $this->insert($seed, "KeyFirm", ["name" => "firm", "owner" => $this->insert($seed, "KeyOwner", ["name" => "old"])]);
        $seed->save();
        $context = $this->freshContext($this->deals());
        $old = $context->fetch($this->request($context, "KeyOwner"))->first;
        $firm = $context->fetch($this->request($context, "KeyFirm"))->first;

        $firm->setValueForKey($this->insert($context, "KeyOwner", ["name" => "new"]), "owner");
        $context->delete($old);
        $context->save();

        $this->assertSame("new", $this->target("KeyParty", "firm", "owner", "KeyOwner"));
    }

    /**
     * The database deletes the row of the subentity along with its owner, and the context went on to read it.
     *
     * @throws Exception
     */
    public function testASubentityIsDeletedWithTheOwnerItWasJustGiven(): void
    {
        $seed = $this->bootstrap($this->deals());
        $this->insert($seed, "KeyOwner", ["name" => "owner"]);
        $this->insert($seed, "KeyFirm", ["name" => "firm"]);
        $seed->save();
        $context = $this->freshContext($this->deals());
        $owner = $context->fetch($this->request($context, "KeyOwner"))->first;
        $firm = $context->fetch($this->request($context, "KeyFirm"))->first;

        $firm->setValueForKey($owner, "owner");
        $context->delete($owner);
        $this->assertTrue($firm->isDeleted);
        $context->save();

        $this->assertSame([0, 0], [$this->countRows("KeyOwner"), $this->countRows("KeyParty")]);
    }

    /**
     * Until the save, reading a to-one that had been cleared asked the store and got the old object back.
     *
     * @throws Exception
     */
    public function testAClearedToOneReadsAsEmptyBeforeTheSave(): void
    {
        $seed = $this->bootstrap($this->pets());
        $this->insert($seed, "KeyPet", ["name" => "pet", "owner" => $this->insert($seed, "KeyOwner", ["name" => "owner"])]);
        $seed->save();
        $context = $this->freshContext($this->pets());
        $pet = $context->fetch($this->request($context, "KeyPet"))->first;

        $pet->setValueForKey(null, "owner");
        $this->assertNull($pet->valueForKey("owner"));
        $context->save();

        $this->assertNull($this->target("KeyPet", "pet", "owner", "KeyOwner"));
    }

    /**
     * An object reached through another, and never fetched itself, can be changed like any other.
     *
     * @throws Exception
     */
    public function testAToOneOfAnObjectReachedThroughAnotherIsCleared(): void
    {
        $model = function (): ManagedObjectModel {
            foreach (["KeyA", "KeyB", "KeyC"] as $entity) {
                $this->attribute($entity, "name");
            }
            $this->toOne("KeyA", "next", "KeyB", "previous");
            $this->toOne("KeyB", "next", "KeyC", "previous");
            return $this->model();
        };
        $seed = $this->bootstrap($model());
        $this->insert($seed, "KeyA", ["name" => "a", "next" => $this->insert($seed, "KeyB", ["name" => "b", "next" => $this->insert($seed, "KeyC", ["name" => "c"])])]);
        $seed->save();
        $context = $this->freshContext($model());
        $a = $context->fetch($this->request($context, "KeyA"))->first;

        $a->valueForKey("next")->setValueForKey(null, "next");
        $context->save();

        $this->assertNull($this->target("KeyB", "b", "next", "KeyC"));
    }

    private function request(ManagedObjectContext $context, string $entity): FetchRequest
    {
        $request = new FetchRequest();
        $request->entity = EntityDescription::entity($entity, $context);
        return $request;
    }

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return array_combine(array_map(fn(int $seed): string => "seed $seed", range(1, 12)), array_map(fn(int $seed): array => [$seed], range(1, 12)));
    }

    /**
     * A model nobody designed, saved in ways nobody planned: new objects among stored ones, keys assigned and cleared, objects deleted, in the same context or in another. Every key of every row must be the one its object was given.
     *
     * @throws Exception
     */
    #[DataProvider("seeds")]
    public function testAnyGraphIsStoredAsItIs(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        /** @var ArrayClass<string> $names The entities in the order they are declared, which is not the order they depend on. */
        $names = new ArrayClass(range(0, $random->getInt(1, 6)))->map(fn(int $index): string => "Key$index");
        /** @var Dictionary<string> $superentities */
        $superentities = new Dictionary();
        foreach ($names as $index => $name) {
            if ($index > 0 && $random->getInt(0, 3) === 0) {
                $superentities[$name] = $names[$random->getInt(0, $index - 1)];
            }
        }
        /** @var Dictionary<array{string, string, bool, bool, bool}> $keys */
        $keys = new Dictionary();
        foreach (range(1, $random->getInt(2, 10)) as $index) {
            $keys["key$index"] = [$names[$random->getInt(0, $names->count - 1)], $names[$random->getInt(0, $names->count - 1)], $isOneToOne = $random->getInt(0, 3) === 0, $isOneToOne && $random->getInt(0, 3) === 0, $random->getInt(0, 3) === 0];
        }
        $root = function (string $name) use (&$root, $superentities): string {
            return isset($superentities[$name]) ? $root($superentities[$name]) : $name;
        };
        $isKind = function (string $name, string $kind) use (&$isKind, $superentities): bool {
            return $name === $kind || isset($superentities[$name]) && $isKind($superentities[$name], $kind);
        };
        $model = function () use ($names, $superentities, $keys): ManagedObjectModel {
            foreach ($names as $name) {
                $this->attribute($name, isset($superentities[$name]) ? "extra$name" : "name");
            }
            foreach ($keys as $key => [$entity, $destination, $isOneToOne, $cascades, $inverseCascades]) {
                $this->relationship($entity, $key, $destination, "inverse$key", false, $cascades ? DeleteRule::cascadeDeleteRule : DeleteRule::nullifyDeleteRule);
                $this->relationship($destination, "inverse$key", $entity, $key, !$isOneToOne, $inverseCascades ? DeleteRule::cascadeDeleteRule : DeleteRule::nullifyDeleteRule);
            }
            return $this->model($superentities);
        };
        $context = $this->bootstrap($model());
        /** @var Dictionary<ManagedObject> $objects */
        $objects = new Dictionary();
        /** @var Dictionary<string> $entities */
        $entities = new Dictionary();
        /** @var Dictionary<Dictionary<string>> $expected The name each key of each object points at, without the keys that point at nothing. */
        $expected = new Dictionary();
        $count = 0;
        foreach (range(1, 5) as $round) {
            if ($round > 1 && $random->getInt(0, 1)) {
                $context = $this->freshContext($model());
                foreach ($objects->keys as $name) {
                    $request = $this->request($context, $entities[$name]);
                    $request->predicate = Predicate::format("name == %@", new ArrayClass([$name]));
                    $objects[$name] = $context->fetch($request)->first;
                }
            }
            foreach (range(1, $random->getInt(1, 12)) as $ignored) {
                $name = "object" . ++$count;
                $entities[$name] = $names[$random->getInt(0, $names->count - 1)];
                $objects[$name] = $this->insert($context, $entities[$name], ["name" => $name]);
                $expected[$name] = new Dictionary();
            }
            foreach ($objects as $name => $object) {
                foreach ($keys as $key => [$entity, $destination, $isOneToOne, , $inverseCascades]) {
                    if (!$isKind($entities[$name], $entity) || $random->getInt(0, 2) === 0) {
                        continue;
                    }
                    $candidates = $objects->keys->filter(fn(string $candidate): bool => $isKind($entities[$candidate], $destination));
                    $chosen = !$candidates->isEmpty && $random->getInt(0, 5) ? $candidates[$random->getInt(0, $candidates->count - 1)] : null;
                    // Whoever leaves an owner that cascades for nobody is an orphan, and is deleted.
                    if ($chosen === null && $inverseCascades && !$isOneToOne) {
                        continue;
                    }
                    if ($chosen !== null && $isOneToOne) {
                        $expected->filter(fn(Dictionary $values): bool => $values[$key] === $chosen)->forEach(fn(Dictionary $values) => $values->removeValueForKey($key));
                    }
                    if ($chosen !== null && $isOneToOne && $random->getInt(0, 1)) {
                        $objects[$chosen]->setValueForKey($object, "inverse$key");
                    } else {
                        $object->setValueForKey($chosen === null ? null : $objects[$chosen], $key);
                    }
                    $expected[$name][$key] = $chosen;
                }
            }
            foreach ($objects->keys as $name) {
                if (!isset($objects[$name]) || $random->getInt(0, 9)) {
                    continue;
                }
                $context->delete($objects[$name]);
                $doomed = new ArrayClass([$name]);
                while (($deleted = $doomed->popFirst()) !== null) {
                    if (!isset($objects[$deleted])) {
                        continue;
                    }
                    foreach ($keys as $key => [, , , $cascades, $inverseCascades]) {
                        if ($cascades && isset($expected[$deleted][$key])) {
                            $doomed->append($expected[$deleted][$key]);
                        }
                        if ($inverseCascades) {
                            $doomed->appendContentsOf($expected->filter(fn(Dictionary $values): bool => $values[$key] === $deleted)->keys);
                        }
                    }
                    unset($objects[$deleted], $expected[$deleted]);
                    $expected->forEach(fn(Dictionary $values) => $values->removeAll(fn(string $target): bool => $target === $deleted));
                }
            }
            // What a validation does: the context has gathered its changes, and the objects are read.
            $context->processPendingChanges();
            foreach ($objects as $name => $object) {
                $this->assertSame($name, $object->valueForKey("name"));
            }
            $context->save();
            $this->assertNoBrokenReferences("round $round");
            $roots = $names->filter(fn(string $name): bool => !$superentities->offsetExists($name));
            $this->assertSame($objects->count, $roots->map($this->countRows(...))->sum(), "round $round, rows");
            foreach ($objects->keys as $name) {
                foreach ($keys as $key => [$entity, $destination, $isOneToOne]) {
                    if ($isKind($entities[$name], $entity)) {
                        $this->assertSame($expected[$name][$key], $this->target($root($entities[$name]), $name, $key, $root($destination)), "round $round, $name ($entities[$name]).$key");
                    }
                    if ($isOneToOne && $isKind($entities[$name], $destination)) {
                        $holder = $expected->firstIndex(fn(Dictionary $values): bool => $values[$key] === $name);
                        $this->assertSame($holder, $this->target($root($entities[$name]), $name, "inverse$key", $root($entity)), "round $round, $name ($entities[$name]).inverse$key");
                    }
                }
            }
        }
    }
}
