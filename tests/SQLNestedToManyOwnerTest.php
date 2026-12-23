<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\FetchRequestResultType;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 * @property Set<NOSize> $sizes
 */
final class NODesign extends ManagedObject
{
}

/**
 * @property string $name
 * @property NODesign|null $design
 * @property Set<NOComponent> $components
 */
final class NOSize extends ManagedObject
{
}

/**
 * @property string $code
 * @property NOSize|null $size
 * @property NOMaterial|null $material
 */
final class NOComponent extends ManagedObject
{
}

/**
 * @property string $name
 * @property Set<NOComponent> $components
 */
final class NOMaterial extends ManagedObject
{
}

/**
 * A serialization that walks design -> sizes -> components -> material crosses two collections before its last relationship, and each collection must be entered through the row of its own level.
 *
 * The owner was always looked up with the id one alias above the column, which for the outer collection is the component's id and not the size's. The material was therefore lost from its component, and a component sharing its id with a size already read appeared in that size as well: saving the graph back took it away from the size that owned it.
 */
final class SQLNestedToManyOwnerTest extends SQLMigrationTestCase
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
        $relationship->isOptional = !$isToMany;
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

    /** Design -1--*- Size -1--*- Component -*--1- Material. */
    private static function model(): ManagedObjectModel
    {
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            self::entity("NODesign", NODesign::class, new ArrayClass([self::attribute("name"), self::relationship("sizes", "NOSize", "design", true)])),
            self::entity("NOSize", NOSize::class, new ArrayClass([self::attribute("name"), self::relationship("design", "NODesign", "sizes", false), self::relationship("components", "NOComponent", "size", true)])),
            self::entity("NOComponent", NOComponent::class, new ArrayClass([self::attribute("code"), self::relationship("size", "NOSize", "components", false), self::relationship("material", "NOMaterial", "components", false)])),
            self::entity("NOMaterial", NOMaterial::class, new ArrayClass([self::attribute("name"), self::relationship("components", "NOComponent", "material", true)])),
        ]);
        return $model;
    }

    private static function shape(): Dictionary
    {
        return Dictionary::dictionaryWithArray([
            "name" => AttributeType::string,
            "sizes" => Dictionary::dictionaryWithArray([
                "name" => AttributeType::string,
                "components" => Dictionary::dictionaryWithArray([
                    "code" => AttributeType::string,
                    "material" => Dictionary::dictionaryWithArray([
                        "name" => AttributeType::string,
                    ]),
                ]),
            ]),
        ]);
    }

    /**
     * Three sizes numbered 1 to 3 whose components are numbered from the last size backwards, so the components of L share their ids with S and M, which are read before it.
     *
     * @throws Exception
     */
    private function seed(): void
    {
        $context = $this->bootstrap(self::model());
        $twill = new NOMaterial($context);
        $twill->name = "twill";
        $thread = new NOMaterial($context);
        $thread->name = "thread";
        $design = new NODesign($context);
        $design->name = "patch";
        $context->save();
        foreach (["S", "M", "L"] as $name) {
            $size = new NOSize($context);
            $size->name = $name;
            $size->design = $design;
            $context->save();
        }
        $sizes = $context->fetch(NOSize::fetchRequest());
        foreach (["L", "M", "S"] as $name) {
            foreach ([$twill, $thread] as $material) {
                $component = new NOComponent($context);
                $component->code = "$name-$material->name";
                $component->size = $sizes->first(fn(NOSize $size): bool => $size->name === $name);
                $component->material = $material;
                $context->save();
            }
        }
    }

    /** The codes and materials each size owns, as stored. */
    private static function expected(): array
    {
        return [
            "S" => ["S-thread" => "thread", "S-twill" => "twill"],
            "M" => ["M-thread" => "thread", "M-twill" => "twill"],
            "L" => ["L-thread" => "thread", "L-twill" => "twill"],
        ];
    }

    /** @throws Exception */
    private function fetchDesign(ManagedObjectContext $context): NODesign
    {
        $request = NODesign::fetchRequest();
        $request->serialization = self::shape();
        $design = $context->fetch($request)->first;
        $this->assertInstanceOf(NODesign::class, $design);
        return $design;
    }

    /** @return array<string, array<string, string|null>> */
    private static function summary(iterable $sizes): array
    {
        $summary = [];
        foreach ($sizes as $size) {
            $codes = [];
            foreach ($size["components"] as $component) {
                $codes[$component["code"]] = $component["material"]["name"] ?? null;
            }
            ksort($codes);
            $summary[$size["name"]] = $codes;
        }
        return $summary;
    }

    /** @throws Exception */
    public function testTheFixtureSharesIdentifiersAcrossLevels(): void
    {
        $this->seed();

        $shared = (int)$this->pdo->query("SELECT COUNT(*) FROM `" . self::DATABASE_NAME . "`.NOComponent c JOIN `" . self::DATABASE_NAME . "`.NOSize s ON s.objectID = c.objectID WHERE c.sizeID > s.objectID")->fetchColumn();
        $this->assertGreaterThan(0, $shared, "precondition: a component shares its id with a size read before its owner");
    }

    /** @throws Exception */
    public function testEachComponentIsReadIntoTheSizeThatOwnsIt(): void
    {
        $this->seed();

        $design = $this->fetchDesign($this->freshContext(self::model()));
        /** @noinspection PhpPipeOperatorCanBeUsedInspection */
        $body = json_decode(json_encode($design->jsonSerialize()), true);

        $this->assertEquals(self::expected(), self::summary($body["sizes"]));
    }

    /** @throws Exception */
    public function testADictionaryResultCarriesTheSameGraph(): void
    {
        $this->seed();

        $request = NODesign::fetchRequest();
        $request->serialization = self::shape();
        $request->resultType = FetchRequestResultType::dictionaryResultType;
        $snapshot = $this->freshContext(self::model())->fetch($request)->first;
        $this->assertInstanceOf(Dictionary::class, $snapshot);

        $this->assertEquals(self::expected(), self::summary($snapshot["sizes"]));
    }

    /**
     * The same step with a single collection: material -> components -> size -> design, where the size is entered from the component and not from the size's own row.
     *
     * @throws Exception
     */
    public function testAToOneChainBelowACollectionStartsFromItsElement(): void
    {
        $this->seed();

        $request = NOMaterial::fetchRequest();
        $request->serialization = Dictionary::dictionaryWithArray([
            "name" => AttributeType::string,
            "components" => Dictionary::dictionaryWithArray([
                "code" => AttributeType::string,
                "size" => Dictionary::dictionaryWithArray([
                    "name" => AttributeType::string,
                    "design" => Dictionary::dictionaryWithArray(["name" => AttributeType::string]),
                ]),
            ]),
        ]);
        $request->resultType = FetchRequestResultType::dictionaryResultType;
        $snapshots = $this->freshContext(self::model())->fetch($request);

        $this->assertSame(2, $snapshots->count);
        foreach ($snapshots as $snapshot) {
            $this->assertSame(3, $snapshot["components"]->count);
            foreach ($snapshot["components"] as $component) {
                $this->assertSame("{$component["size"]["name"]}-{$snapshot["name"]}", $component["code"]);
                $this->assertSame("patch", $component["size"]["design"]["name"] ?? null);
            }
        }
    }

    /**
     * A component read into a second size had that size as its owner in memory, and a save of the graph could write it there.
     *
     * @throws Exception
     */
    public function testSavingTheFetchedGraphLeavesEveryComponentInItsSize(): void
    {
        $this->seed();

        $context = $this->freshContext(self::model());
        $design = $this->fetchDesign($context);
        $design->name = "renamed";
        foreach ($design->sizes as $size) {
            foreach ($size->components as $component) {
                $this->assertSame($size->name, $component->size?->name, "the owner in memory is the stored one");
                $component->code = "$component->code!";
            }
        }
        $context->save();

        $rows = $this->pdo->query("SELECT s.name, c.code FROM `" . self::DATABASE_NAME . "`.NOComponent c JOIN `" . self::DATABASE_NAME . "`.NOSize s ON s.objectID = c.sizeID ORDER BY c.objectID")->fetchAll();
        $this->assertCount(6, $rows, "no component is lost");
        foreach ($rows as $row) {
            $this->assertStringStartsWith("{$row["name"]}-", $row["code"]);
        }
    }
}
