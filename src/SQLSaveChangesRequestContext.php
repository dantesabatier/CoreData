<?php

namespace Sabatier\CoreData;

use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\CompareOptions;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Number;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Set;
use function Sabatier\Foundation\is_equal;
use function Sabatier\Foundation\string_is_equal;

/** @internal */
final class SQLSaveChangesRequestContext extends SQLStoreRequestContext
{
    public SaveChangesRequest $request {
        get {
            /** @var SaveChangesRequest $request */
            $request = $this->persistentStoreRequest;
            return $request;
        }
    }
    #[Override]
    public bool $isWritingRequest {
        get => true;
    }

    public function __construct(SaveChangesRequest $request, ManagedObjectContext $context, SQLCore $sqlCore)
    {
        parent::__construct($request, $context, $sqlCore);
    }

    #[Override]
    protected function executeRequestCore(): bool
    {
        $statement = $this->generator->statement;
        $completionStatement = $this->generator->completionStatement;
        if (!$statement && !$completionStatement) {
            return false;
        }
        if ($statement) {
            $this->connection->executeAll($statement);
            $this->resolveUpsertConflicts();
        }
        if ($completionStatement) {
            $this->connection->executeAll($completionStatement);
        }
        $this->transactionID = new Number($this->connection->insertTransactionForRequestContext($this));
        return true;
    }

    /**
     * The table is shared by the whole hierarchy, so an object is also bound by the indexes of its superentities.
     * @return ArrayClass<FetchIndexDescription>
     */
    private function uniqueIndexes(EntityDescription $entity): ArrayClass
    {
        $indexes = $entity->indexes->filter(fn(FetchIndexDescription $index): bool => $index->isUnique);
        return $entity->superentity ? $indexes->appendingContentsOf($this->uniqueIndexes($entity->superentity)) : $indexes;
    }

    public function canCollide(ManagedObject $object): bool
    {
        return $this->uniqueIndexes($object->entity)->contains(fn(FetchIndexDescription $index): bool => $index->elements->allSatisfy(fn(FetchIndexElementDescription $element): bool => $object->valueForKey($element->propertyName) !== null));
    }

    /**
     * @throws Exception
     */
    private function resolveUpsertConflicts(): void
    {
        if (!($insertedObjects = $this->request->insertedObjects)) {
            return;
        }
        /** @var Dictionary<Set<ManagedObject>> $byEntity */
        $byEntity = $insertedObjects->reduce(new Dictionary(),
            /**
             * @param Dictionary<Set<ManagedObject>> $dictionary
             * @param ManagedObject $object
             * @return Dictionary<Set<ManagedObject>>
             */
            function (Dictionary $dictionary, ManagedObject $object): Dictionary {
                if (!$this->canCollide($object)) {
                    return $dictionary;
                }
                $dictionary[$object->entityName] ??= new Set();
                $dictionary[$object->entityName]?->insert($object);
                return $dictionary;
            });
        $context = $this->context;
        $sqlCore = $this->sqlCore;
        foreach ($byEntity as $entityName => $insertedObjects) {
            $entity = EntityDescription::entity($entityName, $context);
            foreach ($this->uniqueIndexes($entity) as $index) {
                if (!($propertyName = $index->elements->first?->propertyName)) {
                    continue;
                }
                $insertedValues = $insertedObjects->map(fn(ManagedObject $object): mixed => $object->$propertyName);
                $fetchRequest = new FetchRequest();
                $fetchRequest->entity = $index->entity;
                $fetchRequest->predicate = Predicate::format("%K IN %@", new ArrayClass([$propertyName, $insertedValues]));
                $fetchRequestContext = new SQLFetchRequestContext($fetchRequest, $context, $sqlCore);
                $fetchRequestContext->executeRequestUsingConnection($this->connection);
                /** @var ArrayClass<ManagedObject> $existingObjects */
                $existingObjects = $fetchRequestContext->result;
                foreach ($insertedObjects as $insertedObject) {
                    // A row stored under its own reference did not collide, whatever values it shares with others.
                    if ($existingObjects->contains(fn(ManagedObject $object): bool => is_equal($object->objectID->referenceObject, $insertedObject->objectID->referenceObject))) {
                        continue;
                    }
                    if ($existingObject = $existingObjects->first(fn(ManagedObject $object): bool => $index->elements->allSatisfy(fn(FetchIndexElementDescription $element): bool => $this->isSameKey($object->valueForKey($element->propertyName), $insertedObject->valueForKey($element->propertyName))))) {
                        $insertedObject->objectID->referenceObject = $existingObject->objectID->referenceObject;
                    }
                }
            }
        }
    }

    /** The collation of the store tells apart neither case nor diacritics, so neither does its unique index. */
    private function isSameKey(mixed $value, mixed $other): bool
    {
        if (is_string($value) && is_string($other)) {
            return string_is_equal($value, $other, CompareOptions::caseInsensitive | CompareOptions::diacriticInsensitive);
        }
        return $value !== null && is_equal($value, $other);
    }
}
