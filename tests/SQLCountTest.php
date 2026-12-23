<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\SortDescriptor;

/** @property string $name */
final class CountRoom extends ManagedObject
{
}

/**
 * @property string $name
 * @property CountRoom|null $room
 * @property Set<CountVolume> $volumes
 * @property Set<CountTopic> $topics
 * @method void addTopics(Set<CountTopic> $objects)
 */
final class CountShelf extends ManagedObject
{
}

/**
 * @property string $title
 * @property CountShelf $shelf
 * @property Set<CountChapter> $chapters
 */
final class CountVolume extends ManagedObject
{
}

/**
 * @property string $heading
 * @property CountVolume $volume
 */
final class CountChapter extends ManagedObject
{
}

/** @property string $name */
final class CountTopic extends ManagedObject
{
}

/**
 * A count answers how many objects the same request fetches.
 *
 * A fetch gathers its rows by root object, so the rows a to-many join repeats never reach the caller; a count is a single number computed by the database and has nothing to gather. It asked for distinct keys only when the serialization walked a to-many, so one walked by the predicate or by a sort descriptor counted every object once per related row.
 */
final class SQLCountTest extends SQLMigrationTestCase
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

    private static function model(): ManagedObjectModel
    {
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            self::entity("CountRoom", CountRoom::class, new ArrayClass([self::string("name"), self::relationship("shelves", "CountShelf", "room", true)])),
            self::entity("CountShelf", CountShelf::class, new ArrayClass([self::string("name"), self::relationship("room", "CountRoom", "shelves", false), self::relationship("volumes", "CountVolume", "shelf", true), self::relationship("topics", "CountTopic", "shelves", true)])),
            self::entity("CountVolume", CountVolume::class, new ArrayClass([self::string("title"), self::relationship("shelf", "CountShelf", "volumes", false), self::relationship("chapters", "CountChapter", "volume", true)])),
            self::entity("CountChapter", CountChapter::class, new ArrayClass([self::string("heading"), self::relationship("volume", "CountVolume", "chapters", false)])),
            self::entity("CountTopic", CountTopic::class, new ArrayClass([self::string("name"), self::relationship("shelves", "CountShelf", "topics", true)])),
        ]);
        return $model;
    }

    /**
     * Four shelves: A and B hold several volumes, each with two chapters; C holds one and has no room; D is empty. A and B share both topics.
     *
     * @throws Exception
     */
    private function seed(): void
    {
        $context = $this->bootstrap(self::model());
        $rooms = new Dictionary();
        foreach (["North", "South"] as $name) {
            $room = new CountRoom($context);
            $room->name = $name;
            $rooms[$name] = $room;
        }
        $topics = new Set();
        foreach (["History", "Art"] as $name) {
            $topic = new CountTopic($context);
            $topic->name = $name;
            $topics->insert($topic);
        }
        foreach (["A" => ["North", ["Match 1", "Match 2", "Other"]], "B" => ["South", ["Match 3", "Match 4"]], "C" => [null, ["Match 5"]], "D" => ["North", []]] as $name => [$roomName, $titles]) {
            $shelf = new CountShelf($context);
            $shelf->name = $name;
            if ($roomName) {
                $shelf->setValueForKey($rooms[$roomName], "room");
            }
            if (count($titles) > 1) {
                $shelf->addTopics($topics);
            }
            foreach ($titles as $title) {
                $volume = new CountVolume($context);
                $volume->title = $title;
                $volume->setValueForKey($shelf, "shelf");
                foreach (["Opening", "Closing"] as $heading) {
                    $chapter = new CountChapter($context);
                    $chapter->heading = $heading;
                    $chapter->setValueForKey($volume, "volume");
                }
            }
        }
        $context->save();
    }

    /**
     * @param list<mixed> $arguments
     */
    private function request(?string $format, array $arguments = [], ?string $sortKey = null): FetchRequest
    {
        $request = CountShelf::fetchRequest();
        $request->serialization = new Dictionary(["name" => true]);
        if ($format !== null) {
            $request->predicate = Predicate::format($format, new ArrayClass($arguments));
        }
        if ($sortKey !== null) {
            $request->sortDescriptors = new ArrayClass([new SortDescriptor($sortKey, true)]);
        }
        return $request;
    }

    /**
     * @param list<mixed> $arguments
     * @param list<string> $expected The shelves the request matches, once each.
     * @throws Exception
     */
    #[DataProvider("requests")]
    public function testCountMatchesTheObjectsTheSameRequestFetches(?string $format, array $arguments, ?string $sortKey, array $expected): void
    {
        $this->seed();

        $names = $this->freshContext(self::model())->fetch($this->request($format, $arguments, $sortKey))->map(fn(CountShelf $shelf): string => $shelf->name);

        $this->assertEqualsCanonicalizing($expected, $names->array, "the fetch returns each shelf once");
        $this->assertSame(count($expected), $this->freshContext(self::model())->count($this->request($format, $arguments, $sortKey)));
    }

    /** @return array<string, array{?string, list<mixed>, ?string, list<string>}> */
    public static function requests(): array
    {
        return [
            // Requests that never repeated a row, which a count must keep answering as it did.
            "no predicate" => [null, [], null, ["A", "B", "C", "D"]],
            "an attribute" => ["name != %@", ["A"], null, ["B", "C", "D"]],
            "a to-one" => ["room.name == %@", ["North"], null, ["A", "D"]],
            "a to-one that may be missing" => ["room == nil OR room.name == %@", ["South"], null, ["B", "C"]],
            "ANY alone" => ["ANY volumes.title BEGINSWITH %@", ["Match"], null, ["A", "B", "C"]],
            // Requests whose join repeats the shelf once per related row.
            "a to-many" => ["volumes.title BEGINSWITH %@", ["Match"], null, ["A", "B", "C"]],
            "a collection operator" => ["volumes.@count > 1", [], null, ["A", "B"]],
            "a nested to-many" => ["volumes.chapters.heading IN %@", [new ArrayClass(["Opening", "Closing"])], null, ["A", "B", "C"]],
            "a many-to-many" => ["topics.name IN %@", [new ArrayClass(["History", "Art"])], null, ["A", "B"]],
            "ANY next to a to-one" => ["ANY volumes.title BEGINSWITH %@ AND room.name IN %@", ["Match", new ArrayClass(["North", "South"])], null, ["A", "B"]],
            // The shape that reported 6275 designs where there were 5397.
            "a negated ANY next to a to-one" => ["NOT (ANY volumes.chapters.heading == %@) AND (room == nil OR NOT room.name IN %@)", ["Missing", new ArrayClass(["South"])], null, ["A", "C", "D"]],
            "a sort over a to-many" => [null, [], "volumes.title", ["A", "B", "C", "D"]],
        ];
    }

    /**
     * A batched fetch sizes its array with a count, so an inflated one announced objects that do not exist.
     *
     * @throws Exception
     */
    public function testABatchedFetchHasAsManyElementsAsObjects(): void
    {
        $this->seed();
        $request = $this->request("volumes.title BEGINSWITH %@", ["Match"], "name");
        $request->fetchBatchSize = 2;

        $shelves = $this->freshContext(self::model())->fetch($request);

        $this->assertSame(3, $shelves->count);
    }

    /**
     * Counting leaves the request as it was: the caller may go on to fetch with it.
     *
     * @throws Exception
     */
    public function testCountingDoesNotAlterTheRequest(): void
    {
        $this->seed();
        $request = $this->request("volumes.title BEGINSWITH %@", ["Match"], "name");
        $context = $this->freshContext(self::model());

        $context->count($request);

        $this->assertFalse($request->returnsDistinctResults);
        $this->assertSame(["A", "B", "C"], $context->fetch($request)->map(fn(CountShelf $shelf): string => $shelf->name)->array);
    }
}
