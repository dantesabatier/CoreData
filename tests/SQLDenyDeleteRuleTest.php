<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\DeleteRule;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Set;
use Throwable;

/**
 * @property string $name
 * @property Set<SQLDenySale> $sales
 */
final class SQLDenyRate extends ManagedObject
{
}

/**
 * @property string $name
 * @property SQLDenyRate|null $rate
 * @property SQLDenyQuote|null $quote
 */
final class SQLDenySale extends ManagedObject
{
}

/**
 * @property string $name
 * @property SQLDenySale|null $sale
 */
final class SQLDenyQuote extends ManagedObject
{
}

/**
 * A deny rule protects the owner of its relationship, not the objects it points at.
 *
 * It was read from the inverse, so the sale was refused instead of the rate. Surfaced in Raya, where an order with payments could not be deleted because ExchangeRate.orders and ExchangeRate.monies are deny.
 */
final class SQLDenyDeleteRuleTest extends SQLMigrationTestCase
{
    /** SQLDenyRate 1 <-> * SQLDenySale with deny on the to-many, and SQLDenyQuote 1 <-> 1 SQLDenySale. */
    private static function makeModel(): ManagedObjectModel
    {
        $relationship = function (string $name, string $destination, string $inverse, bool $isToMany = false, DeleteRule $deleteRule = DeleteRule::nullifyDeleteRule): RelationshipDescription {
            $relationship = new RelationshipDescription();
            $relationship->name = $name;
            $relationship->lazyDestinationEntityName = $destination;
            $relationship->lazyInverseRelationshipName = $inverse;
            $relationship->isToMany = $isToMany;
            $relationship->isOptional = true;
            $relationship->deleteRule = $deleteRule;
            return $relationship;
        };
        $entity = function (string $entityName, string $className, RelationshipDescription ...$relationships): EntityDescription {
            $name = new AttributeDescription();
            $name->name = "name";
            $name->type = AttributeType::string;
            $entity = new EntityDescription();
            $entity->name = $entityName;
            $entity->managedObjectClassName = $className;
            $entity->properties = new ArrayClass([$name, ...$relationships]);
            return $entity;
        };
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            $entity("SQLDenyRate", SQLDenyRate::class, $relationship("sales", "SQLDenySale", "rate", true, DeleteRule::denyDeleteRule)),
            $entity("SQLDenySale", SQLDenySale::class, $relationship("rate", "SQLDenyRate", "sales"), $relationship("quote", "SQLDenyQuote", "sale")),
            $entity("SQLDenyQuote", SQLDenyQuote::class, $relationship("sale", "SQLDenySale", "quote")),
        ]);
        return $model;
    }

    /** @throws Exception */
    private function seed(): void
    {
        $context = $this->bootstrap(self::makeModel());
        $rate = new SQLDenyRate($context);
        $rate->name = "used";
        $sale = new SQLDenySale($context);
        $sale->name = "sale";
        $sale->rate = $rate;
        $quote = new SQLDenyQuote($context);
        $quote->name = "quote";
        $quote->sale = $sale;
        $unused = new SQLDenyRate($context);
        $unused->name = "unused";
        $context->save();
    }

    /** @throws Exception */
    #[DataProvider("paths")]
    public function testAnObjectThatPointsAtTheProtectedOneIsDeleted(bool $isReachedThroughARelationship): void
    {
        $this->seed();
        $context = $this->freshContext(self::makeModel());
        $sale = $isReachedThroughARelationship ? $this->named($context, SQLDenyQuote::class, "quote")->sale : $this->named($context, SQLDenySale::class, "sale");
        $this->assertSame("sale", $sale?->name, "precondition: the sale has been read");

        $context->delete($sale);
        $context->save();

        $this->assertSame([], $this->columnValues("SQLDenySale", "name"));
        $this->assertSame(["used", "unused"], $this->columnValues("SQLDenyRate", "name"));
    }

    /** @return iterable<string, array{bool}> */
    public static function paths(): iterable
    {
        yield "fetched" => [false];
        yield "reached through a relationship" => [true];
    }

    /** @throws Exception */
    public function testTheProtectedObjectIsDeletedOnlyWhenNothingPointsAtIt(): void
    {
        $this->seed();
        $context = $this->freshContext(self::makeModel());
        $context->delete($this->named($context, SQLDenyRate::class, "unused"));
        $context->save();
        $this->assertSame(["used"], $this->columnValues("SQLDenyRate", "name"));

        $context = $this->freshContext(self::makeModel());
        $context->delete($this->named($context, SQLDenyRate::class, "used"));
        $error = null;
        try {
            $context->save();
        } catch (Throwable $e) {
            $error = $e;
        }
        $this->assertNotNull($error, "a rate in use cannot be deleted");
        $this->assertSame(["used"], $this->columnValues("SQLDenyRate", "name"));
        $this->assertSame(["sale"], $this->columnValues("SQLDenySale", "name"));
    }
}
