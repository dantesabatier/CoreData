<?php

declare(strict_types=1);

namespace Sabatier\CoreData\Tests;

use Exception;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;

/**
 * @property string $name
 * @property SQLReceiptRate|null $rate
 */
final class SQLReceipt extends ManagedObject
{
}

/**
 * @property string $name
 * @property Set<SQLReceipt>|SQLReceipt|null $receipts
 */
final class SQLReceiptRate extends ManagedObject
{
}

/**
 * A new object that takes the place of the one a to-one already held is saved with its owner.
 *
 * Only the new object of a to-one that was empty was inserted. Replacing a value kept the new object among the updates, where one without a row is discarded, so the owner was written with its former foreign key and without an error. Surfaced in Raya, where correcting the exchange rate of a payment recalculated its amount but kept the former rate.
 */
final class SQLToOneReplacementTest extends SQLMigrationTestCase
{
    /** SQLReceipt * <-> 1 SQLReceiptRate, or 1 <-> 1 when the inverse is a to-one. */
    private static function makeModel(bool $isInverseToMany): ManagedObjectModel
    {
        $receiptName = new AttributeDescription();
        $receiptName->name = "name";
        $receiptName->type = AttributeType::string;

        $receiptRate = new RelationshipDescription();
        $receiptRate->name = "rate";
        $receiptRate->lazyDestinationEntityName = "SQLReceiptRate";
        $receiptRate->lazyInverseRelationshipName = "receipts";
        $receiptRate->maxCount = 1;
        $receiptRate->isOptional = true;

        $receipt = new EntityDescription();
        $receipt->name = "SQLReceipt";
        $receipt->managedObjectClassName = SQLReceipt::class;
        $receipt->properties = new ArrayClass([$receiptName, $receiptRate]);

        $rateName = new AttributeDescription();
        $rateName->name = "name";
        $rateName->type = AttributeType::string;

        $rateReceipts = new RelationshipDescription();
        $rateReceipts->name = "receipts";
        $rateReceipts->lazyDestinationEntityName = "SQLReceipt";
        $rateReceipts->lazyInverseRelationshipName = "rate";
        $rateReceipts->isToMany = $isInverseToMany;
        $rateReceipts->isOptional = true;

        $rate = new EntityDescription();
        $rate->name = "SQLReceiptRate";
        $rate->managedObjectClassName = SQLReceiptRate::class;
        $rate->properties = new ArrayClass([$rateName, $rateReceipts]);

        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$receipt, $rate]);
        return $model;
    }

    /** Leaves in the store a receipt that holds the rate $held, if any, next to another rate that nobody holds. */
    private function seed(bool $isInverseToMany, ?string $held): void
    {
        $seed = $this->bootstrap(self::makeModel($isInverseToMany));
        foreach (["held", "other"] as $name) {
            $rate = new SQLReceiptRate($seed);
            $rate->name = $name;
        }
        $receipt = new SQLReceipt($seed);
        $receipt->name = "receipt";
        $seed->save();
        if ($held) {
            $context = $this->freshContext(self::makeModel($isInverseToMany));
            $this->named($context, SQLReceipt::class, "receipt")->rate = $this->named($context, SQLReceiptRate::class, $held);
            $context->save();
        }
    }

    /** @return array<string, string|null> The name of the rate each receipt points to in the store. */
    private function storedRates(): array
    {
        return $this->pdo->query("SELECT c.name, r.name FROM `" . self::DATABASE_NAME . "`.SQLReceipt c LEFT JOIN `" . self::DATABASE_NAME . "`.SQLReceiptRate r ON r.objectID = c.rateID ORDER BY c.name")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return list<string> */
    private function rateNames(): array
    {
        return $this->pdo->query("SELECT name FROM `" . self::DATABASE_NAME . "`.SQLReceiptRate ORDER BY objectID")->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @param bool $isInverseToMany Whether a rate can have several receipts.
     * @param string|null $held The rate the receipt holds in the store beforehand.
     * @param string $assigned The rate it is given, by reference when it is already stored.
     * @param bool $changesAttribute Whether the snapshot changes the receipt itself as well.
     * @param bool $readsInverse Whether the receipts of the former rate have been read.
     * @throws Exception
     */
    #[DataProvider("replacements")]
    public function testASnapshotStoresTheRateItBrings(bool $isInverseToMany, ?string $held, string $assigned, bool $changesAttribute, bool $readsInverse): void
    {
        $this->seed($isInverseToMany, $held);

        $context = $this->freshContext(self::makeModel($isInverseToMany));
        $receipt = $this->named($context, SQLReceipt::class, "receipt");
        if ($readsInverse) {
            $this->assertSame(1, $this->named($context, SQLReceiptRate::class, "held")->receipts->count, "precondition: the receipts of the former rate have been read");
        }
        $snapshot = Dictionary::dictionaryWithArray(["rate" => $assigned === "new" ? ["name" => "new"] : ["objectID" => $this->named($context, SQLReceiptRate::class, $assigned)->objectID->referenceObject]]);
        if ($changesAttribute) {
            $snapshot["name"] = "corrected";
        }
        $receipt->updateFromSnapshot($snapshot);
        $this->assertSame($assigned, $receipt->rate?->name, "in memory, before the save");
        $context->save();

        $this->assertSame($assigned, $receipt->rate?->name, "in memory, after the save");
        $this->assertSame([$changesAttribute ? "corrected" : "receipt" => $assigned], $this->storedRates());
        $this->assertSame($assigned === "new" ? ["held", "other", "new"] : ["held", "other"], $this->rateNames(), "a rate is inserted only when it is new, and once");
    }

    /** @return array<string, array{bool, ?string, string, bool, bool}> */
    public static function replacements(): array
    {
        return [
            "to-many inverse: new rate where there was none" => [true, null, "new", true, false],
            "to-many inverse: new rate where there was none, nothing else changed" => [true, null, "new", false, false],
            "to-many inverse: new rate replacing another" => [true, "held", "new", true, false],
            "to-many inverse: new rate replacing another, nothing else changed" => [true, "held", "new", false, false],
            "to-many inverse: new rate replacing another whose receipts were read" => [true, "held", "new", true, true],
            "to-many inverse: stored rate where there was none" => [true, null, "other", true, false],
            "to-many inverse: stored rate replacing another" => [true, "held", "other", true, false],
            "to-many inverse: stored rate replacing another whose receipts were read" => [true, "held", "other", true, true],
            "to-one inverse: new rate where there was none" => [false, null, "new", true, false],
            "to-one inverse: new rate replacing another" => [false, "held", "new", true, false],
            "to-one inverse: stored rate replacing another" => [false, "held", "other", true, false],
        ];
    }

    /** @throws Exception */
    public function testANewRateReplacedBeforeTheSaveIsNotLeftPointedTo(): void
    {
        $this->seed(true, "held");

        $context = $this->freshContext(self::makeModel(true));
        $receipt = $this->named($context, SQLReceipt::class, "receipt");
        $receipt->updateFromSnapshot(Dictionary::dictionaryWithArray(["rate" => ["name" => "new"]]));
        $receipt->rate = $this->named($context, SQLReceiptRate::class, "other");
        $context->save();

        $this->assertSame(["receipt" => "other"], $this->storedRates());
    }
}
