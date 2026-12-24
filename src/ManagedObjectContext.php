<?php

/**
 * Created by PhpStorm.
 * User: dante
 * Date: 14/06/20
 * Time: 16:14
 */

namespace Sabatier\CoreData;

use Closure;
use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\KeyValueChange;
use Sabatier\Foundation\KeyValueObservedChange;
use Sabatier\Foundation\KeyValueObservingOptions;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Notification;
use Sabatier\Foundation\NotificationCenter;
use Sabatier\Foundation\Number;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\ObjectProtocol;
use Sabatier\Foundation\OperationQueue;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\UndoManager;
use Sabatier\Foundation\URL;
use WeakReference;
use function Sabatier\Foundation\fatal_error;
use function Sabatier\Foundation\human_readable_value;
use function Sabatier\Foundation\typeof;

/**
 * An object space that you use to manipulate and track changes to managed objects.
 *
 * A context consists of a group of related model objects that represent an internally consistent view of one or more persistent stores. Changes to managed objects remain in memory in the associated context until Core Data saves that context to one or more persistent stores. A single managed object instance exists in one and only one context, but multiple copies of an object can exist in different contexts. Therefore, an object is unique to a particular context.
 */
final class ManagedObjectContext extends ObjectClass
{
    private const string observationContext = "observationContext";
    public const string didChangeObjectsNotification = ManagedObjectContextObjectsDidChange;
    public const string willSaveObjectsNotification = ManagedObjectContextWillSave;
    public const string didSaveObjectsNotification = ManagedObjectContextDidSave;
    public const string didSaveObjectIDsNotification = ManagedObjectContextDidSaveObjectIDs;
    private ?ObjectProtocol $storeRemovalObserver = null;
    /** @var PersistentStoreCoordinator|null The persistent store coordinator of the context. The coordinator provides the managed object model and handles persistence. Note that multiple contexts can share a coordinator. May not be null. */
    public ?PersistentStoreCoordinator $persistentStoreCoordinator = null {
        set {
            $this->persistentStoreCoordinator = $value;
            if ($this->storeRemovalObserver) {
                NotificationCenter::default()->removeObserver($this->storeRemovalObserver);
                $this->storeRemovalObserver = null;
            }
            if ($value) {
                // The notification center is a singleton: a block that retained the context would keep it, its model and its objects alive until the process ends. Hence, a static block reaching the context through a weak reference, like a [weak self].
                $context = WeakReference::create($this);
                $this->storeRemovalObserver = NotificationCenter::default()->addObserverForName(PersistentStoreCoordinatorWillRemoveStore, $value, static function (Notification $notification) use ($context): void {
                    $self = $context->get();
                    if ($self === null) {
                        return;
                    }
                    /** @var Dictionary<mixed> $userInfo */
                    $userInfo = $notification->userInfo;
                    /** @var ArrayClass<PersistentStore> $stores */
                    $stores = $userInfo[RemovedPersistentStoresKey];
                    foreach ($stores as $store) {
                        $self->unregisterObjects($self->registeredObjects->filter(fn(ManagedObject $object): bool => $store->identifier === $object->objectID->persistentStore?->identifier));
                    }
                });
            }
        }
    }
    /** @var ManagedObjectContext|null The parent of the context. */
    public ?ManagedObjectContext $parent = null;
    /** @var string|null The developer-provided name of the context. */
    public ?string $name = null;
    /** @var Dictionary<mixed> The user information for the context. */
    private(set) Dictionary $userInfo {
        get => $this->userInfo ??= new Dictionary();
    }
    /** @var Set<IncrementalStoreNode> */
    private Set $unprocessedChanges {
        get => $this->unprocessedChanges ??= new Set();
    }
    /** @var Set<IncrementalStoreNode> */
    private Set $unprocessedDeletes {
        get => $this->unprocessedDeletes ??= new Set();
    }
    /** @var Set<IncrementalStoreNode> */
    private Set $unprocessedInserts {
        get => $this->unprocessedInserts ??= new Set();
    }
    /** @var Dictionary<ManagedObject|WeakReference<ManagedObject>> */
    private Dictionary $byHashAssociationTable {
        get => $this->byHashAssociationTable ??= new Dictionary();
    }
    /** @var ArrayClass<ManagedObject> The registered objects, without the comparison of every object against every other that building the $registeredObjects set costs. The table is keyed by hash, so its values are already distinct. */
    private ArrayClass $liveObjects {
        get => $this->byHashAssociationTable->values->compactMap(fn(ManagedObject|WeakReference $object): ?ManagedObject => $object instanceof WeakReference ? $object->get() : $object);
    }
    /** @var Set<ManagedObject> $registeredObjects The set of objects registered with the context. */
    public Set $registeredObjects {
        get => new Set($this->liveObjects);
    }
    /** @var bool A Boolean value that indicates whether the context keeps strong references to all registered managed objects. If set to true, the receiver keeps strong references to all registered managed objects. If set to false, then the receiver keeps strong references to registered objects only when they are inserted, updated, deleted, or locked. The default is true. */
    public bool $retainsRegisteredObjects = true;
    /** @var bool A Boolean value that determines whether the context turns inaccessible faults into deleted objects. Use this property to control how the context behaves when it encounters an inaccessible fault, an object with no underlying data in the persistent store. For example, you might fetch an object that has a to-many relationship, but then a background context deletes the related objects from the store before you traverse that relationship. */
    public bool $shouldDeleteInaccessibleFaults = true;
    /** @var Set<ManagedObject> The set of objects that have been inserted into the context but not yet saved in a persistent store. */
    private(set) Set $insertedObjects {
        get => $this->insertedObjects ??= new Set();
    }
    /** @var Set<ManagedObject> The set of objects registered with the context that have uncommitted changes. */
    private(set) Set $updatedObjects {
        get => $this->updatedObjects ??= new Set();
    }
    /** @var Set<ManagedObject> The set of objects that will be removed from their persistent store during the next save operation. */
    private(set) Set $deletedObjects {
        get => $this->deletedObjects ??= new Set();
    }
    /** @var Set<ManagedObject> */
    private(set) Set $lockedObjects {
        get => $this->lockedObjects ??= new Set();
    }
    /** @var Set<ManagedObject> $refreshedObjects */
    private Set $refreshedObjects {
        get => $this->refreshedObjects ??= new Set();
    }
    private bool $processingChanges = false;
    private bool $savingInProgress = false;
    /** @var bool A Boolean value that indicates whether the context automatically merges changes saved to its persistent store coordinator or parent context. */
    public bool $automaticallyMergesChangesFromParent = true;
    /** @var MergePolicy The merge policy of the context. */
    public MergePolicy $mergePolicy {
        get => $this->mergePolicy ??= MergePolicy::error();
    }
    /** @var QueryGenerationToken|null Returns the token associated with the query generation currently in use by this context. */
    private(set) ?QueryGenerationToken $queryGenerationToken = null;
    /** @var string|null The author for the context that is used as an identifier in persistent history transactions. Set a managed object context's transactionAuthor before saving it to differentiate among multiple call sites that modify the same context. Doing this records an author in further transactions. */
    public ?string $transactionAuthor = null;
    /** @var bool A Boolean value that indicates whether the context has uncommitted changes. */
    private(set) bool $hasChanges = false;
    /** @var bool A Boolean value that indicates whether the context propagates deletes at the end of the event in which a change was made.
     * true if the receiver propagates deletes at the end of the event in which a change was made, false if it propagates deletes only during a save operation. The default is true. */
    public bool $propagatesDeletesAtEndOfEvent = true;
    /** @var UndoManager|null The object that provides undo support for the context. Enable undo support for a context by setting this property to an instance of UndoManager. This can be an undo manager that’s exclusive to the context or an existing undo manager if you want to integrate the context’s undo operations with those of the rest of your app. If your context uses an undo manager, you can realize a performance benefit by temporarily setting this property to null when performing expensive operations on that context, such as importing a large number of objects. */
    public ?UndoManager $undoManager = null;
    /** @var float The maximum length of time that may have elapsed since the store previously fetched data before fulfilling a fault issues a new fetch. The staleness interval controls whether fulfilling a fault uses data previously fetched by the application, or issues a new fetch (see also {@see refresh()}). The staleness interval does not affect objects currently in use (that is, it is not used to automatically update property values from a persistent store after a certain period of time). The expiration value is applied on a per-object basis. It is the relative time until cached data (snapshots) should be considered stale. For example, a value of 300.0 informs the context to use cached information for no more than 5 minutes after an object was originally fetched. Note that the staleness interval is a hint and may not be supported by all persistent store types. It is not used by XML and binary stores because these stores maintain all current values in memory. The default is a negative value, which represents infinite staleness allowed. 0.0 represents "no staleness acceptable".
     */
    public float $stalenessInterval = -1.0;
    private OperationQueue $queue {
        get => $this->queue ??= new OperationQueue();
    }
    private SnapshotProvider $snapshotProvider {
        get => $this->snapshotProvider ??= new PersistentStoreSnapshotProvider($this);
    }
    private ConflictDetectionService $conflictDetectionService {
        get => $this->conflictDetectionService ??= new ConflictDetectionService($this->snapshotProvider, new SnapshotVersioningStrategy(), new DeleteRuleConflictDetector($this->snapshotProvider), $this->mergePolicy);
    }

    /**
     * Initializes a context with a given concurrency type.
     * @param ManagedObjectContextConcurrencyType $concurrencyType The concurrency pattern with which context will be used.
     */
    public function __construct(public readonly ManagedObjectContextConcurrencyType $concurrencyType = ManagedObjectContextConcurrencyType::mainQueueConcurrencyType)
    {
    }

    public function __destruct()
    {
        // The notification center entry retains the coordinator it observes; outliving the context, it would never let the coordinator and its model go.
        if ($this->storeRemovalObserver) {
            NotificationCenter::default()->removeObserver($this->storeRemovalObserver);
        }
    }

    /**
     * @param RelationshipDescription $relationship
     * @param ManagedObjectID $objectID
     * @return FaultingSet|ManagedObjectID|Nil
     * @throws Exception
     * @internal
     */
    public function newValueForRelationship(RelationshipDescription $relationship, ManagedObjectID $objectID): FaultingSet|ManagedObjectID|Nil
    {
        $persistentStore = $this->persistentStoreCoordinator?->persistentStoreForObjectID($objectID) ?? fatal_error(sprintf("no persistent store found for object ID %s", $objectID->entityName));
        $newValue = $relationship->isOrdered ? $persistentStore->newOrderedRelationshipInformationForRelationship($relationship, $objectID, $this) : $persistentStore->newValueForRelationship($relationship, $objectID, $this);
        if ($relationship->isToMany) {
            $newValue instanceof ArrayClass ?: fatal_error(sprintf("invalid argument: expecting \"%s\", (%s)%s given", ArrayClass::class, typeof($newValue), human_readable_value($newValue)));
            $members = new Set($newValue);
            $inverseRelationship = $relationship->inverseRelationship;
            if (!$inverseRelationship->isToMany) {
                $destinationEntity = $relationship->destinationEntity;
                // The store answers with what is saved. A member inserted or reassigned in this context is only in memory, in the to-one it holds, and setValueForKey() leaves an unread inverse as a fault instead of adding it there.
                // Read from $liveObjects rather than $registeredObjects, because a serialization fires this on each to-many it reads.
                $this->liveObjects->filter(fn(ManagedObject $object): bool => $object->entity->isKindOf($destinationEntity) && ($this->insertedObjects->containsElement($object) || $object->changedValuesForCurrentEvent()->offsetExists($inverseRelationship->name)))->forEach(function (ManagedObject $object) use ($members, $destinationEntity, $inverseRelationship, $objectID): void {
                    $owner = $object->primitiveValueForKey($inverseRelationship->name);
                    $ownerID = $owner instanceof ManagedObject ? $owner->objectID : $owner;
                    if (!$ownerID instanceof ManagedObjectID || !$ownerID->isEqual($objectID)) {
                        // Whatever its entity: the store does answer with the subentities it holds, and one that has left would be deleted along with its former owner.
                        $members->remove($object->objectID);
                    } elseif ($destinationEntity->isAbstract || $object->entity->isEqual($destinationEntity)) {
                        $members->insert($object->objectID);
                    }
                });
            }
            $value = new FaultingSet($this->object($objectID), $relationship);
            $value->setSet($members);
        } else {
            $value = $newValue;
            $value instanceof ManagedObjectID || $value instanceof Nil ?: $value
                    |> typeof(...)
                    |> (fn(string $x): string => sprintf("invalid argument: %s->%s expecting \"%s|%s\", \"%s\" given", $objectID->entityName, $relationship->name, ManagedObjectID::class, Nil::class, $x))
                    |> fatal_error(...);
        }
        return $value;
    }

    /**
     * @param FetchedPropertyDescription $fetchedProperty
     * @param ManagedObjectID $objectID
     * @return ArrayClass<ManagedObject>
     * @throws Exception
     * @internal
     */
    public function newValueForFetchedProperty(FetchedPropertyDescription $fetchedProperty, ManagedObjectID $objectID): ArrayClass
    {
        $persistentStore = $this->persistentStoreCoordinator?->persistentStoreForObjectID($objectID) ?? fatal_error(sprintf("no persistent store found for object ID %s", $objectID->entityName));
        $newValue = $persistentStore->newValueForFetchedProperty($fetchedProperty, $objectID, $this);
        $value = new FaultingArray($this->object($objectID), $fetchedProperty);
        $value->setArray($newValue->map(fn(ManagedObjectID $objectID): ManagedObject => $this->object($objectID)));
        return $value;
    }

    private function executePersistentStoreRequest(PersistentStoreRequest $request): UnknownRequestTypeResult
    {
        $stores = $request->affectedStores ?? $this->persistentStoreCoordinator?->persistentStores ?? fatal_error("Affected stores cannot be null");
        $this->processingChanges = true;
        $result = new UnknownRequestTypeResult($stores->map(fn(PersistentStore $store): ArrayClass => $store->execute($request, $this)));
        $this->processingChanges = false;
        return $result;
    }

    /**
     * @throws Exception
     */
    private function executeAsynchronousFetchRequest(AsynchronousFetchRequest $asynchronousFetchRequest): AsynchronousFetchResult
    {
        $this->performBlock(function () use ($asynchronousFetchRequest): void {
            ($asynchronousFetchRequest->completionBlock)(new AsynchronousFetchResult($asynchronousFetchRequest, $this, $this->fetch($asynchronousFetchRequest->fetchRequest)));
        });
        return new AsynchronousFetchResult($asynchronousFetchRequest, $this, new ArrayClass());
    }

    /**
     * @throws Exception
     */
    private function executeFetchRequest(FetchRequest $request): UnknownRequestTypeResult
    {
        return $request->fetchBatchSize ? match ($request->resultType) {
            FetchRequestResultType::managedObjectResultType, FetchRequestResultType::managedObjectIDResultType => new UnknownRequestTypeResult(new BatchFaultingArray($request, $this)),
            FetchRequestResultType::dictionaryResultType, FetchRequestResultType::countResultType => $this->executePersistentStoreRequest($request),
        } : $this->executePersistentStoreRequest($request);
    }

    /**
     * @throws Exception
     */
    private function executeSaveChangesRequest(SaveChangesRequest $request): UnknownRequestTypeResult
    {
        $this->processingChanges = true;
        $result = $this->executePersistentStoreRequest($request);
        $this->processingChanges = false;
        $deletedObjects = clone $this->deletedObjects;
        foreach ($deletedObjects as $deletedObject) {
            $this->refault($deletedObject);
            $this->unregister($deletedObject);
        }
        if (!$deletedObjects->isEmpty) {
            $this->releaseReferences($deletedObjects);
        }
        return $result;
    }

    /**
     * The store cleared the to-ones that pointed at the deleted rows. An object still in memory keeps the old value, and its next update would write it back.
     * @param Set<ManagedObject> $deletedObjects
     */
    private function releaseReferences(Set $deletedObjects): void
    {
        $hashValues = $deletedObjects->reduce(new Dictionary(),
            /**
             * @param Dictionary<bool> $hashValues
             * @param ManagedObject $object
             * @return Dictionary<bool>
             */
            function (Dictionary $hashValues, ManagedObject $object): Dictionary {
                $hashValues[$object->objectID->hashValue] = true;
                return $hashValues;
            });
        foreach ($this->liveObjects as $object) {
            foreach ($object->modeledRelationships as $relationship) {
                if (!$relationship->isToMany && ($destinationID = $this->toOneDestinationID($object, $relationship)) && $hashValues->offsetExists($destinationID->hashValue)) {
                    $object->setPrimitiveValueForKey(null, $relationship->name);
                }
            }
        }
    }

    private function executeBatchInsertRequest(BatchInsertRequest $request): BatchInsertResult
    {
        return new BatchInsertResult($this->executePersistentStoreRequest($request)->subresults, $request->resultType);
    }

    private function executeBatchUpdateRequest(BatchUpdateRequest $request): BatchUpdateResult
    {
        return new BatchUpdateResult($this->executePersistentStoreRequest($request)->subresults, $request->resultType);
    }

    private function executeBatchDeleteRequest(BatchDeleteRequest $request): BatchDeleteResult
    {
        return new BatchDeleteResult($this->executePersistentStoreRequest($request)->subresults, $request->resultType);
    }

    private function executePersistentHistoryChangeRequest(PersistentHistoryChangeRequest $request): PersistentHistoryResult
    {
        return new PersistentHistoryResult($this->executePersistentStoreRequest($request)->subresults, $request->resultType);
    }

    /**
     * Passes a request to the persistent store without affecting the contents of the managed object context and returns a persistent store result.
     * @param PersistentStoreRequest $request A persistent store request.
     * @return PersistentStoreResult The result.
     * @throws Exception
     */
    public function execute(PersistentStoreRequest $request): PersistentStoreResult
    {
        if ($request instanceof AsynchronousFetchRequest) {
            return $this->executeAsynchronousFetchRequest($request);
        }
        if ($request instanceof FetchRequest) {
            return $this->executeFetchRequest($request);
        }
        if ($request instanceof SaveChangesRequest) {
            return $this->executeSaveChangesRequest($request);
        }
        if ($request instanceof BatchInsertRequest) {
            return $this->executeBatchInsertRequest($request);
        }
        if ($request instanceof BatchUpdateRequest) {
            return $this->executeBatchUpdateRequest($request);
        }
        if ($request instanceof BatchDeleteRequest) {
            return $this->executeBatchDeleteRequest($request);
        }
        if ($request instanceof PersistentHistoryChangeRequest) {
            return $this->executePersistentHistoryChangeRequest($request);
        }
        return $this->executePersistentStoreRequest($request);
    }

    /**
     * Returns an array of objects that meet the criteria specified by a given fetch request.
     *
     * Returned objects are registered with the receiver.
     * The following points are important to consider:
     * If the fetch request has no predicate, then all instances of the specified entity are retrieved, modulo the other criteria below.
     * An object that meets the criteria specified by request (it is an instance of the entity specified by the request, and it matches the request's predicate if there is one) and that has been inserted into a context but which is not yet saved to a persistent store is retrieved if the fetch request is executed on that context.
     * If an object in a context has been modified, a predicate is evaluated against its modified state, not against the current state in the persistent store. Therefore, if an object in a context has been modified such that it meets the fetch request's criteria, the request retrieves it even if changes have not been saved to the store and the values in the store are such that it does not meet the criteria.
     * Conversely, if an object in a context has been modified such that it does not match the fetch request, the fetch request will not retrieve it even if the version in the store does match.
     * If an object has been deleted from the context, the fetch request does not retrieve it even if that deletion has not been saved to a store.
     * Objects that have been realized (populated, faults fired, “read from” and so on) as well as pending updated, inserted, or deleted, are never changed by a fetch operation without developer intervention.
     * If you fetch some objects, work with them, and then execute a new fetch that includes a superset of those objects, you do not get new instances or update data for the existing objects—you get the existing objects with their current in-memory state.
     * @template T
     * @param FetchRequest<T> $request A fetch request that specifies the search criteria for the fetch.
     * @return ArrayClass<T> An array of objects that meet the criteria specified by request fetched from the receiver and from the persistent stores associated with the receiver's persistent store coordinator.
     * If no objects match the criteria specified by request, returns an empty array.
     * @throws Exception If there is a problem executing the fetch, upon return contains an error that describes the problem.
     */
    public function fetch(FetchRequest $request): ArrayClass
    {
        /** @var UnknownRequestTypeResult $result */
        $result = $this->execute($request);
        $subresults = $result->subresults;
        if ($subresults instanceof BatchFaultingArray) {
            return $subresults;
        }
        return new ArrayClass($subresults->joined());
    }

    /**
     * Returns the number of objects a given fetch request would have returned if it had been passed to {@see execute()}.
     * @param FetchRequest<Number> $request A fetch request that specifies the search criteria for the fetch.
     * @return int The number of objects a given fetch request would have returned if it had been passed to {@see fetch()}.
     * @throws Exception If there is a problem executing the fetch, upon return contains an error that describes the problem.
     */
    public function count(FetchRequest $request): int
    {
        $resultType = $request->resultType;
        $request->resultType = FetchRequestResultType::countResultType;
        $result = $this->fetch($request);
        $request->resultType = $resultType;
        return (int)$result->sum();
    }

    /**
     * @param ManagedObjectID $objectID
     * @return bool
     * @internal
     */
    public function isFaultOrUnregistered(ManagedObjectID $objectID): bool
    {
        $object = $this->registeredObject($objectID);
        return $object === null || !$object->isStable;
    }

    /**
     * Returns the object for a specified ID if the object is registered with the context.
     * @param ManagedObjectID $objectID An object ID.
     * @return ManagedObject|null The object for the specified ID if it is registered with the receiver, otherwise null.
     */
    public function registeredObject(ManagedObjectID $objectID): ?ManagedObject
    {
        $registeredObject = $this->byHashAssociationTable->valueForKey((string)$objectID);
        if ($registeredObject instanceof WeakReference) {
            return $registeredObject->get();
        }
        return $registeredObject;
    }

    /**
     * Returns an object for a specified ID even if the object needs to be fetched.
     *
     * If the object is not registered in the context, it may be fetched or returned as a fault. This method always returns an object.
     * The data in the persistent store represented by objectID is assumed to exist if it does not, the returned object throws an exception when you access any property (that is, when the fault is fired). The benefit of this behavior is that it allows you to create and use faults, then create the underlying data later or in a separate context.
     * @param ManagedObjectID $objectID An object ID.
     * @return ManagedObject The object for the specified ID.
     */
    public function object(ManagedObjectID $objectID): ManagedObject
    {
        if (!($object = $this->registeredObject($objectID))) {
            $object = EntityDescription::insertNewObject($objectID->entityName, $this);
            $this->unregister($object);
            $object->objectID = $objectID;
            $this->register($object);
        }
        return $object;
    }

    /**
     * Returns the object for the specified ID or null if the object does not exist.
     *
     * If there is a managed object with the given ID already registered in the context, that object is returned directly; otherwise the corresponding object is faulted into the context.
     * This method might perform I/O if the data is uncached.
     * Unlike {@see object()}, this method never returns a fault.
     * @param ManagedObjectID $objectID The object ID for the requested object.
     * @return ManagedObject|null The object specified by objectID. If the object cannot be fetched, or does not exist, or cannot be faulted, it returns null.
     * @throws Exception If there is a problem in retrieving the object specified by objectID, upon return contains an error that describes the problem.
     */
    public function existingObject(ManagedObjectID $objectID): ?ManagedObject
    {
        $object = $this->registeredObject($objectID);
        if (!$object instanceof ManagedObject) {
            /** @var FetchRequest<ManagedObject> $fetchRequest */
            $fetchRequest = new FetchRequest();
            $fetchRequest->entity = $objectID->entity;
            $fetchRequest->predicate = new ComparisonPredicate(Expression::expressionForKeyPath(ManagedObjectObjectIDKey), Expression::expressionForConstantValue($objectID->referenceObject));
            $object = $this->fetch($fetchRequest)->first;
        }
        return $object;
    }

    /**
     * Refreshes all currently registered objects that are associated with this context.
     * @throws Exception
     */
    public function refreshAllObjects(): void
    {
        $this->registeredObjects->forEach(fn(ManagedObject $object) => $this->refresh($object, true));
    }

    private function register(ManagedObject $object): void
    {
        if ($this->registeredObject($object->objectID) === null) {
            $key = (string)$object->objectID;
            $this->byHashAssociationTable[$key] = $this->retainsRegisteredObjects ? $object : WeakReference::create($object);
            $properties = $object::$contextShouldIgnoreUnmodeledPropertyChanges ? $object->persistentProperties : $object->allProperties;
            /** @var PropertyDescription $property */
            foreach ($properties as $property) {
                if (!$property instanceof FetchedPropertyDescription) {
                    $object->addObserver($this, $property->name, KeyValueObservingOptions::new | KeyValueObservingOptions::prior, self::observationContext);
                }
            }
        }
    }

    private function unregister(ManagedObject $object): void
    {
        if ($this->registeredObject($object->objectID) !== null) {
            $this->byHashAssociationTable->removeValueForKey((string)$object->objectID);
            $properties = $object::$contextShouldIgnoreUnmodeledPropertyChanges ? $object->persistentProperties : $object->allProperties;
            foreach ($properties as $property) {
                if (!$property instanceof FetchedPropertyDescription) {
                    $object->removeObserver($this, $property->name);
                }
            }
        }
        $this->insertedObjects->remove($object);
        $this->updatedObjects->remove($object);
        $this->deletedObjects->remove($object);
    }

    /**
     * Creates a log of the inaccessible fault.
     * @param ManagedObject $fault
     * @param ManagedObjectID $oid
     * @param PropertyDescription $property
     * @return bool
     * @throws Exception
     */
    public function shouldHandleInaccessibleFault(ManagedObject $fault, ManagedObjectID $oid, PropertyDescription $property): bool
    {
        if ($this->shouldDeleteInaccessibleFaults) {
            $this->delete($fault);
            return true;
        }
        fatal_error(sprintf("Inaccessible fault <%s %s:objectID=%s property=%s>", $fault::class, $fault->hash, $oid->description, $property->description));
    }

    /**
     * Registers an object to be inserted in the context's persistent store the next time changes are saved.
     * @param ManagedObject $object A managed object.
     */
    public function insert(ManagedObject $object): void
    {
        $object->awakeFromInsert();
        if (!$this->processingChanges) {
            $this->hasChanges = true;
            $this->insertedObjects->insert($object);
        }
        $this->register($object);
    }

    /**
     * Specifies an object that should be removed from its persistent store when changes are committed.
     * @param ManagedObject $object A managed object.
     * @throws Exception
     */
    public function delete(ManagedObject $object): void
    {
        if ($this->deletedObjects->containsElement($object)) {
            return;
        }
        // Without a row and no longer pending insertion, the object has already been forgotten; returning here is what ends a cascade that cycles back to it.
        if (!$this->insertedObjects->containsElement($object) && !$object->isInserted) {
            return;
        }
        $this->transitionToDeletedState($object);
        $this->processCascadeDeletions($object);
        // Forgotten only now, because the cascade is found through the relationships that forgetting it empties.
        if (!$object->isInserted) {
            $this->forget($object);
        }
    }

    /**
     * Only an object the store holds a row for is scheduled for deletion. One that has never been
     * saved is forgotten instead: asking the store to delete a row it never had fails the save.
     */
    private function transitionToDeletedState(ManagedObject $object): void
    {
        $this->hasChanges = true;
        $this->insertedObjects->remove($object);
        $this->updatedObjects->remove($object);
        if ($object->isInserted) {
            $this->deletedObjects->insert($object);
        }
    }

    /**
     * Its pending changes go too, and those of others that mention it: processing them would register a stand-in under its ID, which every walk over the registered objects then meets, or bring the object back to be saved.
     * @throws Exception
     */
    private function forget(ManagedObject $object): void
    {
        $this->unlink($object);
        $node = new IncrementalStoreNode($object->objectID, new Dictionary());
        foreach ([$this->unprocessedInserts, $this->unprocessedDeletes, $this->unprocessedChanges] as $changes) {
            $changes->remove($node);
            foreach ($changes as $change) {
                $change->values->forEach(function (mixed $value, string $key) use ($change, $object): void {
                    if ($value instanceof Set && $value->containsElement($object)) {
                        // A set of its own: the reported one can be the relationship itself.
                        $change->values[$key] = new Set($value->filter(fn(ManagedObject $managedObject): bool => $managedObject !== $object));
                    }
                });
            }
        }
        $this->unregister($object);
    }

    /**
     * No row will ever exist for an object that is forgotten, so whoever points at it lets it go now. For a deleted row the store does the same.
     * @throws Exception
     */
    private function unlink(ManagedObject $object): void
    {
        foreach ($object->modeledRelationships as $relationship) {
            $inverseRelationship = $relationship->inverseRelationship;
            $value = $object->valueForKey($relationship->name);
            foreach ($value instanceof Set ? clone $value : new Set($value ? [$value] : []) as $member) {
                if ($inverseRelationship->isToMany) {
                    $member->mutableSetValueForKey($inverseRelationship->name)->remove($object);
                } elseif ($this->toOneDestinationID($member, $inverseRelationship)?->isEqual($object->objectID)) {
                    $member->setPrimitiveValueForKey(Nil::nil(), $inverseRelationship->name);
                    $this->transitionToUnlinkedState($member);
                }
            }
        }
    }

    /**
     * @throws Exception
     */
    private function processCascadeDeletions(ManagedObject $object): void
    {
        foreach ($object->modeledRelationships as $modeledRelationship) {
            if ($modeledRelationship->deleteRule !== DeleteRule::cascadeDeleteRule) {
                continue;
            }
            if (!($value = $object->valueForKey($modeledRelationship->name))) {
                continue;
            }
            $set = $value instanceof Set ? $value : new Set([$value]);
            $this->applyDeleteToValue($set);
            $this->applyDeleteToPendingSubentities($object, $modeledRelationship);
        }
    }

    /**
     * A to-many whose destination is concrete leaves out the subentities assigned to its owner in this context. The store deletes their rows all the same, because its key speaks of the table, so the context has to know.
     * @throws Exception
     */
    private function applyDeleteToPendingSubentities(ManagedObject $object, RelationshipDescription $relationship): void
    {
        $destinationEntity = $relationship->destinationEntity;
        $inverseRelationship = $relationship->inverseRelationship;
        if (!$relationship->isToMany || $inverseRelationship->isToMany || $destinationEntity->isAbstract || $destinationEntity->subentities->isEmpty) {
            return;
        }
        $this->liveObjects->filter(fn(ManagedObject $member): bool => $member->entity->isKindOf($destinationEntity) && $this->toOneDestinationID($member, $inverseRelationship)?->isEqual($object->objectID) === true)->forEach($this->delete(...));
    }

    /**
     * @param Set<ManagedObject> $set
     * @throws Exception
     */
    private function applyDeleteToValue(Set $set): void
    {
        foreach (clone $set as $item) {
            $this->delete($item);
        }
    }

    /**
     * Specifies the store in which a newly inserted object will be saved.
     *
     * You can get a store from the persistent store coordinator, using, for example, {@see PersistentStoreCoordinator::persistentStore()}.
     * It is only necessary to use this method if the receiver's persistent store coordinator manages multiple writable stores that have $object's entity in their configuration. Maintaining configurations in the managed object model can eliminate the need to invoke this method directly in many situations. If the receiver's persistent store coordinator manages only a single writable store, or if only one store has $object's entity in its model, $object will automatically be assigned to that store.
     * @param ManagedObject $object A managed object.
     * @param PersistentStore $store A persistent store.
     */
    public function assign(ManagedObject $object, PersistentStore $store): void
    {
        $store->obtainPermanentIDs(new ArrayClass([$object]));
    }

    /**
     * Converts to permanent IDs the object IDs of the objects in a given array.
     *
     * This method converts the object ID of each managed object in objects to a permanent ID.
     * Although the object will have a permanent ID, it will still respond positively to isInserted until it is saved.
     * Any object that already has a permanent ID is ignored.
     * Any object not already assigned to a store is assigned based on the same rules Core Data uses for assignment during a save operation (first writable store supporting the entity, and appropriate for the instance and its related items).
     * @param ArrayClass<ManagedObject> $objects An array of managed objects.
     * @return bool true if permanent IDs are obtained for all the objects in objects, otherwise false.
     */
    public function obtainPermanentIDs(ArrayClass $objects): bool
    {
        $results = $objects->map($this->obtainPermanentID(...));
        NotificationCenter::default()->postNotificationName(self::didSaveObjectIDsNotification, $this);
        return !$results->containsElement(false);
    }

    /** @noinspection PhpReturnValueOfMethodIsNeverUsedInspection */
    private function obtainPermanentID(ManagedObject $object): bool
    {
        if ($object->objectID->isTemporaryID && (($persistentStore = $this->persistentStoreCoordinator?->persistentStoreForObject($object)))) {
            // Left behind, the temporary key outlives unregister(), and the object stays among the registered objects after it is gone.
            $this->byHashAssociationTable->removeValueForKey((string)$object->objectID);
            $object->objectID = $persistentStore->objectID($object->entity, $persistentStore->newReferenceObject($object));
            $this->register($object);
            return true;
        }
        return false;
    }

    /**
     * Marks an object for conflict detection.
     *
     * If on the next invocation of {@see save()} object has been modified in its persistent store, the save fails. This allows optimistic locking for unchanged objects. Conflict detection is always performed on changed or deleted objects.
     * @param ManagedObject $object A managed object.
     * @throws Exception
     */
    public function detectConflicts(ManagedObject $object): void
    {
        $this->conflictDetectionService->detectConflicts($object);
    }

    /**
     * @throws Exception
     */
    private function doPreSaveConstraintChecksForObject(ManagedObject $object): void
    {
        $this->conflictDetectionService->detectConstraintConflicts($object);
    }

    /**
     * Updates the persistent properties of a managed object to use the latest values from the persistent store.
     * @param ManagedObject $object A managed object.
     * @param bool $mergeChanges A Boolean value.
     * If $mergeChanges is false, then $object is turned into a fault and any pending changes are lost.
     * The object remains a fault until it is accessed again, at which time its property values will be reloaded from the store or last cached state.
     * If $mergeChanges is true, then $object is turned into a fault, and object's property values are reloaded from the values from the store or the last cached state; then any changes that were made (in the local context) are re-applied over those (now newly updated) values.
     * (If $mergeChanges is true, the merge of the values into $object will always succeed in this case there is therefore no such thing as a “merge conflict” or a merge that is not possible.)
     */
    public function refresh(ManagedObject $object, bool $mergeChanges = false): void
    {
        $this->refreshedObjects->insert($object);
        $this->refault($object, $mergeChanges);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    private function refault(ManagedObject $object, bool $mergeChanges = false): void
    {
        $changes = $mergeChanges ? $object->changedValues() : null;
        $faultHandler = $object->faultHandler;
        $faultHandler->turnObjectIntoFault($object, $this);
        if ($mergeChanges) {
            $changes?->forEach(fn(mixed $value, string $key) => $object->setPrimitiveValueForKey($value, $key));
        }
    }

    private function resetAllChanges(): void
    {
        $this->unprocessedChanges->removeAll();
        $this->unprocessedInserts->removeAll();
        $this->unprocessedDeletes->removeAll();
    }

    /**
     * @param Set<ManagedObject> $insertions
     * @param RelationshipDescription $relationship
     * @param ManagedObject $object
     * @throws Exception
     */
    private function processPendingInsertions(Set $insertions, RelationshipDescription $relationship, ManagedObject $object): void
    {
        $inverseRelationship = $relationship->inverseRelationship;
        if ($relationship->isToMany) {
            if ($inverseRelationship->isToMany) {
                // Linking two already-persisted objects dirties neither of them, so without this the save finds nothing pending and returns before the tracker's notification is posted.
                if (!$object->isDeleted) {
                    $this->updatedObjects->insert($object);
                }
                foreach ($insertions as $insertion) {
                    $set = $insertion->mutableSetValueForKey($inverseRelationship->name);
                    $set->insert($object);
                }
                $store = $object->objectID->persistentStore;
                if ($store instanceof SQLCore) {
                    /** @var SQLEntity $entity */
                    $entity = $store->model->entitiesByName[$object->entity->name];
                    if ($manyToMany = $entity->manyToManyRelationships->first(fn(SQLManyToMany $manyToMany): bool => $manyToMany->relationshipDescription->isEqual($relationship))) {
                        $updateTracker = new SQLCorrelationTableUpdateTracker($manyToMany);
                        $updateTracker->track($object->objectID, $insertions);
                    }
                }
            } else {
                $insertions->setValueForKey($object, $inverseRelationship->name);
            }
        } else {
            $object->setValueForKey($insertions->first, $relationship->name);
            if (!$object->isDeleted) {
                $this->updatedObjects->insert($object);
            }
        }
        // Insertions recorded by KVO before a later delete() must not resurrect deleted objects at save time.
        $this->insertedObjects->formUnion($insertions->filter(fn(ManagedObject $managedObject): bool => !$managedObject->isDeleted));
    }

    /**
     * Answers the object $object's to-one names, or null when it names none.
     *
     * Read primitively: the value is only interesting when the object already holds it, and firing
     * a fault here would hydrate half the graph while the context is processing its changes.
     * @param ManagedObject $object The object holding the to-one.
     * @param RelationshipDescription $relationship The to-one relationship to read.
     * @return ManagedObjectID|null The ID of the object the to-one resolves to.
     */
    private function toOneDestinationID(ManagedObject $object, RelationshipDescription $relationship): ?ManagedObjectID
    {
        $value = $object->primitiveValueForKey($relationship->name);
        if ($value instanceof ManagedObject) {
            $value = $value->objectID;
        }
        return $value instanceof ManagedObjectID ? $value : null;
    }

    /**
     * Records that unlinking left $object with something to write.
     *
     * An object the store already holds becomes an update. One that has never been saved stays an
     * insert: there is no row to update, so demoting it would drop it from the save request and
     * the object would never be written at all.
     * @param ManagedObject $object The object whose relationship was nullified.
     * @throws Exception
     */
    private function transitionToUnlinkedState(ManagedObject $object): void
    {
        if ($this->deletedObjects->containsElement($object)) {
            return;
        }
        if ($object->isInserted) {
            $this->insertedObjects->remove($object);
            $this->updatedObjects->insert($object);
        } else {
            $this->insertedObjects->insert($object);
        }
    }

    /**
     * @param Set<ManagedObject> $deletions
     * @param RelationshipDescription $relationship
     * @param ManagedObject $object
     * @throws Exception
     */
    private function processPendingDeletions(Set $deletions, RelationshipDescription $relationship, ManagedObject $object): void
    {
        // The delete rule speaks of deleting the object, and a to-one that was cleared has to be written whatever it says.
        if (!$relationship->isToMany) {
            $object->setPrimitiveValueForKey(Nil::nil(), $relationship->name);
            $this->transitionToUnlinkedState($object);
            return;
        }
        $inverseRelationship = $relationship->inverseRelationship;
        $deleteRule = $relationship->deleteRule;
        if ($deleteRule === DeleteRule::nullifyDeleteRule) {
            if ($inverseRelationship->isToMany) {
                $this->transitionToUnlinkedState($object);
                foreach ($deletions as $deletion) {
                    $set = $deletion->mutableSetValueForKey($inverseRelationship->name);
                    $set->remove($object);
                    $deletion->setPrimitiveValueForKey($set, $inverseRelationship->name);
                    $this->transitionToUnlinkedState($deletion);
                }
                $store = $object->objectID->persistentStore;
                if ($store instanceof SQLCore) {
                    /** @var SQLEntity $entity */
                    $entity = $store->model->entitiesByName[$object->entity->name];
                    if ($manyToMany = $entity->manyToManyRelationships->first(fn(SQLManyToMany $manyToMany): bool => $manyToMany->relationshipDescription->isEqual($relationship))) {
                        $updateTracker = new SQLCorrelationTableUpdateTracker($manyToMany);
                        $updateTracker->track($object->objectID, deletes: $deletions);
                    }
                }
            } else {
                $set = $object->mutableSetValueForKey($relationship->name);
                $set->subtract($deletions);
                $object->setPrimitiveValueForKey($set, $relationship->name);
                $this->transitionToUnlinkedState($object);
                foreach ($deletions as $deletion) {
                    // Only clear a to-one that still points back here. Assigning a to-one maintains the inverse, so the removal being processed may be the old owner losing a member that has already been given a new one; blanking it then would undo the assignment that caused this removal in the first place.
                    if ($this->toOneDestinationID($deletion, $inverseRelationship)?->isEqual($object->objectID)) {
                        $deletion->setPrimitiveValueForKey(Nil::nil(), $inverseRelationship->name);
                    }
                    $this->transitionToUnlinkedState($deletion);
                }
            }
        } elseif ($deleteRule === DeleteRule::cascadeDeleteRule) {
            foreach (clone $deletions as $deletion) {
                // A member that already belongs to another owner was moved, not orphaned.
                if (!$inverseRelationship->isToMany && ($owner = $this->toOneDestinationID($deletion, $inverseRelationship)) && !$owner->isEqual($object->objectID)) {
                    continue;
                }
                $this->delete($deletion);
            }
        }
    }

    /**
     * @param Set<ManagedObject> $updates
     * @param RelationshipDescription $relationship
     * @param ManagedObject $object
     * @noinspection PhpUnusedParameterInspection
     */
    private function processPendingUpdates(Set $updates, RelationshipDescription $relationship, ManagedObject $object): void
    {
        $updates = $updates->filter(fn(ManagedObject $managedObject): bool => !$managedObject->isDeleted);
        $this->updatedObjects->formUnion($updates);
        // A to-many announces the members it gains as insertions, but a to-one that replaces its value reports only the replacement, so a new object is recognized here. The store is asked only about an object with changes, because for one that has not been read the answer costs a query.
        if (!$relationship->isToMany) {
            $this->insertedObjects->formUnion($updates->filter(fn(ManagedObject $managedObject): bool => !$managedObject->changedValuesForCurrentEvent()->isEmpty && !$managedObject->isInserted));
        }
    }

    /**
     * Forces the context to process changes to the object graph.
     * @throws Exception
     */
    public function processPendingChanges(): void
    {
        if ($this->processingChanges) {
            return;
        }
        $this->processingChanges = true;
        foreach ($this->unprocessedInserts as $unprocessedInsert) {
            $object = $this->object($unprocessedInsert->objectID);
            foreach ($object->persistentProperties as $property) {
                if (($value = $unprocessedInsert->valueForProperty($property)) && $property instanceof RelationshipDescription) {
                    $this->processPendingInsertions($value, $property, $object);
                }
            }
        }
        // Deleting an orphan can withdraw some of the changes that are still waiting.
        while ($unprocessedDelete = $this->unprocessedDeletes->popFirst()) {
            $object = $this->object($unprocessedDelete->objectID);
            foreach ($object->persistentProperties as $property) {
                if (($value = $unprocessedDelete->valueForProperty($property)) && $property instanceof RelationshipDescription) {
                    $this->processPendingDeletions($value, $property, $object);
                }
            }
        }
        foreach ($this->unprocessedChanges as $unprocessedChange) {
            $object = $this->object($unprocessedChange->objectID);
            foreach ($object->persistentProperties as $property) {
                if ($property instanceof RelationshipDescription) {
                    if (($value = $unprocessedChange->valueForProperty($property))) {
                        $this->processPendingUpdates($value, $property, $object);
                    }
                } elseif (!$object->isDeleted) {
                    $this->updatedObjects->insert($object);
                }
            }
        }
        $this->resetAllChanges();
        NotificationCenter::default()->postNotificationName(self::didChangeObjectsNotification, $this, new Dictionary([InsertedObjectsKey => $this->insertedObjects, UpdatedObjectsKey => $this->updatedObjects, DeletedObjectsKey => $this->deletedObjects]));
        $this->processingChanges = false;
    }

    /**
     * A mutation of a to-many reports only the members that entered or left, so the reports of one relationship add up until they are processed. Insertions are processed before deletions whatever their order was, so a member stays only on the side it was last reported on.
     * @param IncrementalStoreNode $node
     * @param PropertyDescription $property
     * @param Set<IncrementalStoreNode> $changes
     * @param Set<IncrementalStoreNode> $oppositeChanges
     */
    private function gatherChange(IncrementalStoreNode $node, PropertyDescription $property, Set $changes, Set $oppositeChanges): void
    {
        $key = $property->name;
        $value = $node->values[$key];
        $isToMany = $property instanceof RelationshipDescription && $property->isToMany;
        if ($opposite = $oppositeChanges->member($node)?->values) {
            $isToMany ? $opposite[$key]?->subtract($value) : $opposite->removeValueForKey($key);
            if ($opposite[$key]?->isEmpty) {
                $opposite->removeValueForKey($key);
            }
        }
        if (!($member = $changes->member($node))) {
            $member = new IncrementalStoreNode($node->objectID, new Dictionary());
            $changes->insert($member);
        }
        if (!$isToMany) {
            $member->values[$key] = $value;
            return;
        }
        // Gathered into a set of its own: the reported one belongs to whoever made the change.
        $member->values[$key] ??= new Set();
        $member->values[$key]->formUnion($value);
    }

    /**
     * A to-one holds a single value, so the last one replaces whatever was still pending: processed later, an earlier insertion would restore its value and an earlier deletion would clear this one.
     * @param IncrementalStoreNode $node
     * @param RelationshipDescription $relationship
     */
    private function supersedeToOneChanges(IncrementalStoreNode $node, RelationshipDescription $relationship): void
    {
        $this->unprocessedDeletes->member($node)?->values->removeValueForKey($relationship->name);
        $inserted = $this->unprocessedInserts->member($node);
        if ($inserted?->valueForProperty($relationship)) {
            $inserted->updateWithValues($node->values);
        }
    }

    #[Override]
    public function observeValue(string $keyPath, mixed $object, KeyValueObservedChange $change, mixed $context = null): void
    {
        if ($context !== self::observationContext) {
            parent::observeValue($keyPath, $object, $change, $context);
            return;
        }
        if ($this->processingChanges || !$object instanceof ManagedObject || $object->isSuppressingKVO || $object->isSuppressingChangeNotifications) {
            return;
        }
        if (!($property = $object->entity->propertiesByName[$keyPath])) {
            return;
        }
        $value = $change->newValue;
        if ($property instanceof RelationshipDescription) {
            $value ??= new Set();
            $value instanceof Set || $value instanceof ManagedObject || $value instanceof ManagedObjectID ?: $value
                    |> typeof(...)
                    |> (fn(string $x): string => sprintf("invalid argument: %s->%s expecting \"%s|%s|%s\", \"%s\" given", $object->entity->name, $keyPath, Set::class, ManagedObject::class, ManagedObjectID::class, $x))
                    |> fatal_error(...);
            if (!$value instanceof Set) {
                if ($value instanceof ManagedObjectID) {
                    $value = $this->object($value);
                }
                $value = new Set([$value]);
            }
            if ($change->kind !== KeyValueChange::removal && $value->isEmpty) {
                return;
            }
            foreach ($value as $managedObject) {
                $managedObject instanceof ManagedObject ?: $managedObject
                        |> typeof(...)
                        |> (fn(string $x): string => sprintf("invalid argument: expecting \"%s\", \"%s\" given", ManagedObject::class, $x))
                        |> fatal_error(...);
                $this->obtainPermanentID($managedObject);
            }
        } else {
            $value ??= Nil::nil();
        }
        $this->obtainPermanentID($object);
        $this->hasChanges = true;
        $node = new IncrementalStoreNode($object->objectID, new Dictionary([$property->name => $value]));
        switch ($change->kind) {
            case KeyValueChange::insertion:
                $this->gatherChange($node, $property, $this->unprocessedInserts, $this->unprocessedDeletes);
                break;
            case KeyValueChange::removal:
                $this->gatherChange($node, $property, $this->unprocessedDeletes, $this->unprocessedInserts);
                break;
            case KeyValueChange::setting:
            case KeyValueChange::replacement:
                if ($property instanceof RelationshipDescription && !$property->isToMany) {
                    $this->supersedeToOneChanges($node, $property);
                }
                if ($member = $this->unprocessedChanges->member($node)) {
                    $node->updateWithValues($member->values);
                }
                $this->unprocessedChanges->update($node);
                break;
        }
    }

    /**
     * Handles changes from other processes or from a serialized state.
     *
     * This method more efficiently merges changes into multiple contexts as well as nested contexts. The dictionary keys should be one or more from an {@see ManagedObjectContextObjectsDidChange}: {@see InsertedObjectsKey}, {@see UpdatedObjectsKey}, {@see DeletedObjectsKey}. The values should be a {@see ArrayClass} of either {@see ManagedObjectID} or {@see URL} objects conforming to valid results from {@see ManagedObjectID::uriRepresentation()}.
     * @param Dictionary<ArrayClass<ManagedObjectID|ManagedObject|URL>> $changeNotificationData
     * @param ArrayClass<ManagedObjectContext> $contexts
     */
    public static function mergeChangesFromRemoteContextSave(Dictionary $changeNotificationData, ArrayClass $contexts): void
    {
        if ($insertedObjects = $changeNotificationData[InsertedObjectsKey]) {
            foreach ($insertedObjects as $insertedObject) {
                foreach ($contexts as $context) {
                    if ($insertedObject instanceof ManagedObject && $insertedObject->managedObjectContext !== $context) {
                        $context->insert($insertedObject);
                    }
                }
            }
        }
    }

    /**
     * Merges the changes specified in a given notification.
     *
     * This method refreshes any objects that have been updated in the other context, faults in any newly inserted objects, and invokes {@see delete()} on those which have been deleted.
     * You can pass a {@see ManagedObjectContextDidSave} posted by a managed object context on another thread, however, you must not use the managed objects in the user info dictionary directly.
     * @param Notification $notification A notification posted by another context.
     */
    public function mergeChangesFromContextDidSaveNotification(Notification $notification): void
    {
    }

    /**
     * Sets the query generation this context should use.
     * @param QueryGenerationToken $generation
     */
    public function setQueryGenerationFrom(QueryGenerationToken $generation): void
    {
        $this->queryGenerationToken = $generation;
    }

    /**
     * Attempts to commit unsaved changes to registered objects to the context's parent store.
     *
     * If there were multiple errors (for example, several edited objects had validation failures), the description of Error returned indicates that there were multiple errors, and its userInfo dictionary contains the key DetailedErrors. The value associated with the DetailedErrors key is an array that contains the individual Error objects.
     * If a context's parent store is a persistent store coordinator, then changes are committed to the external store. If a context's parent store is another managed object context, then {@see save()} only updates managed objects in that parent store. To commit changes to the external store, you must save changes in the chain of contexts up to and including the context whose parent is the persistent store coordinator.
     * Always verify that the context has uncommitted changes (using the {@see hasChanges} property) before invoking the save: method. Otherwise, Core Data may perform unnecessary work.
     * @return bool true if the save succeeds, otherwise false.
     * @throws Exception
     */
    public function save(): bool
    {
        if ($this->savingInProgress) {
            return true;
        }
        $this->savingInProgress = true;
        try {
            $this->stabilizeDomainState();
            if (!$this->hasPendingChanges()) {
                return true;
            }
            $changesRequest = $this->createSaveChangesRequest();
            NotificationCenter::default()->postNotificationName(self::willSaveObjectsNotification, $this);
            $this->executeSaveChangesRequest($changesRequest);
            $this->commitChangeTracking($changesRequest);
            $this->notifyObjectsDidSave($changesRequest);
            $this->resetState();
        } finally {
            $this->savingInProgress = false;
        }
        NotificationCenter::default()->postNotificationName(self::didSaveObjectsNotification, $this, new Dictionary([InsertedObjectsKey => $changesRequest->insertedObjects, UpdatedObjectsKey => $changesRequest->updatedObjects, DeletedObjectsKey => $changesRequest->deletedObjects]));
        return true;
    }

    /**
     * @throws Exception
     */
    private function stabilizeDomainState(): void
    {
        $this->prepareObjectsForSave();
        $this->notifyObjectsWillSave();
        $this->updateObjectVersions();
        $this->prepareObjectsForSave();
        $this->validateObjectsForSave();
    }

    /**
     * @throws Exception
     */
    private function prepareObjectsForSave(): void
    {
        $this->processPendingChanges();
        $this->obtainPermanentIDsForInsertedObjects();
        $this->normalizeInsertedObjects();
        $this->normalizeUpdatedObjects();
    }

    /**
     * @throws Exception
     */
    private function validateObjectsForSave(): void
    {
        $this->validateInsertedObjects();
        $this->validateUpdatedObjects();
        $this->validateDeletedObjects();
    }

    private function notifyObjectsWillSave(): void
    {
        $insertedObjects = clone $this->insertedObjects;
        foreach ($insertedObjects as $insertedObject) {
            $insertedObject->willSave();
        }
        $updatedObjects = clone $this->updatedObjects;
        foreach ($updatedObjects as $updatedObject) {
            $updatedObject->willSave();
        }
        $deletedObjects = clone $this->deletedObjects;
        foreach ($deletedObjects as $deletedObject) {
            $deletedObject->prepareForDeletion();
        }
    }

    private function commitChangeTracking(SaveChangesRequest $request): void
    {
        if ($insertedObjects = $request->insertedObjects) {
            foreach ($insertedObjects as $object) {
                $object->didCommitChangesToStore();
            }
        }
        if ($updatedObjects = $request->updatedObjects) {
            foreach ($updatedObjects as $object) {
                $object->didCommitChangesToStore();
            }
        }
    }

    private function notifyObjectsDidSave(SaveChangesRequest $request): void
    {
        if ($insertedObjects = $request->insertedObjects) {
            foreach ($insertedObjects as $object) {
                $object->didSave();
            }
        }
        if ($updatedObjects = $request->updatedObjects) {
            foreach ($updatedObjects as $object) {
                $object->didSave();
            }
        }
        if ($deletedObjects = $request->deletedObjects) {
            foreach ($deletedObjects as $object) {
                $object->didSave();
            }
        }
    }

    private function hasPendingChanges(): bool
    {
        return !$this->insertedObjects->isEmpty || !$this->updatedObjects->isEmpty || !$this->deletedObjects->isEmpty;
    }

    private function createSaveChangesRequest(): SaveChangesRequest
    {
        return new SaveChangesRequest(...new ArrayClass([$this->insertedObjects, $this->updatedObjects, $this->deletedObjects])->map(fn(Set $set): ?Set => $set->isEmpty ? null : clone $set)->array);
    }

    private function obtainPermanentIDsForInsertedObjects(): void
    {
        $this->obtainPermanentIDs(new ArrayClass($this->insertedObjects));
    }

    private function normalizeInsertedObjects(): void
    {
        $insertedObjects = clone $this->insertedObjects;
        foreach ($insertedObjects as $insertedObject) {
            if ($insertedObject->isInserted) {
                $this->insertedObjects->remove($insertedObject);
                if ($insertedObject->isUpdated && !$insertedObject->isDeleted) {
                    $this->updatedObjects->insert($insertedObject);
                }
            }
        }
    }

    /**
     * @throws Exception
     */
    private function validateInsertedObjects(): void
    {
        $insertedObjects = clone $this->insertedObjects;
        foreach ($insertedObjects as $insertedObject) {
            $insertedObject->validateForInsert();
            $this->doPreSaveConstraintChecksForObject($insertedObject);
        }
    }

    private function normalizeUpdatedObjects(): void
    {
        $updatedObjects = clone $this->updatedObjects;
        foreach ($updatedObjects as $updatedObject) {
            if (!$updatedObject->isUpdated) {
                $this->updatedObjects->remove($updatedObject);
            }
        }
    }

    /**
     * @throws Exception
     */
    private function validateUpdatedObjects(): void
    {
        $updatedObjects = clone $this->updatedObjects;
        foreach ($updatedObjects as $updatedObject) {
            $updatedObject->validateForUpdate();
            $this->detectConflicts($updatedObject);
            $this->doPreSaveConstraintChecksForObject($updatedObject);
        }
    }

    /**
     * @throws Exception
     */
    private function validateDeletedObjects(): void
    {
        $deletedObjects = clone $this->deletedObjects;
        foreach ($deletedObjects as $deletedObject) {
            $deletedObject->validateForDelete();
            $this->detectConflicts($deletedObject);
        }
    }

    private function updateObjectVersions(): void
    {
        $insertedObjects = clone $this->insertedObjects;
        foreach ($insertedObjects as $insertedObject) {
            $insertedObject->version = 1;
        }
        $updatedObjects = clone $this->updatedObjects;
        foreach ($updatedObjects as $updatedObject) {
            // The values applied to the object may bring the version of an older reading; the row follows the one read from the store.
            $updatedObject->version = max($updatedObject->version, (int)($updatedObject->originalSnapshot[ManagedObjectVersionKey] ?? 0)) + 1;
        }
    }

    private function resetState(): void
    {
        $this->insertedObjects->removeAll();
        $this->updatedObjects->removeAll();
        $this->deletedObjects->removeAll();
        $this->hasChanges = false;
    }

    /**
     * Sends an undo message to the context’s undo manager, asking it to reverse the latest uncommitted changes applied to objects in the object graph.
     */
    public function undo(): void
    {
        $this->undoManager?->undo();
    }

    /**
     * Sends a redo message to the context’s undo manager, asking it to reverse the latest undo operation applied to objects in the object graph.
     */
    public function redo(): void
    {
        $this->undoManager?->redo();
    }

    /**
     * Returns the context to its base state.
     *
     * All the receiver's managed objects are “forgotten.” If you use this method, you should ensure that you also discard references to any managed objects fetched using the receiver, since they will be invalid afterward.
     */
    public function reset(): void
    {
        $registeredObjects = $this->registeredObjects;
        if ($registeredObjects->isEmpty) {
            $this->resetState();
            return;
        }
        $this->unregisterObjects($registeredObjects);
        $this->resetState();
    }

    /**
     * @param Set<ManagedObject> $registeredObjects
     */
    private function unregisterObjects(Set $registeredObjects): void
    {
        if ($registeredObjects->isEmpty) {
            return;
        }
        /** @var Dictionary<ArrayClass<ManagedObjectID>> $byStoreIdentifierObjectIDs */
        $byStoreIdentifierObjectIDs = $registeredObjects->reduce(new Dictionary(),
            /**
             * @param Dictionary<ArrayClass<ManagedObjectID>> $byStoreIdentifierObjectIDs
             * @param ManagedObject $object
             * @return Dictionary<ArrayClass<ManagedObjectID>>
             */
            function (Dictionary $byStoreIdentifierObjectIDs, ManagedObject $object): Dictionary {
                if ($store = $object->objectID->persistentStore) {
                    $storeIdentifier = $store->identifier;
                    $byStoreIdentifierObjectIDs[$storeIdentifier] ??= new ArrayClass();
                    $byStoreIdentifierObjectIDs[$storeIdentifier]->append($object->objectID);
                }
                $this->unregister($object);
                return $byStoreIdentifierObjectIDs;
            });
        $byStoreIdentifierObjectIDs->forEach(fn(ArrayClass $objectIDs, string $identifier) => $this->persistentStoreCoordinator?->persistentStoreForIdentifier($identifier)?->managedObjectContextDidUnregisterObjectsWithIDs($objectIDs, $this->queryGenerationToken));
    }

    /**
     * Removes everything from the undo stack, discards all insertions and deletions, and restores updated objects to their last committed values.
     *
     * This method does not refetch data from the persistent store or stores.
     */
    public function rollback(): void
    {
        foreach ($this->updatedObjects as $updatedObject) {
            $updatedObject->rollbackChangesToStore();
        }
        $this->resetState();
    }

    /**
     * Asynchronously performs a given block on the context's queue.
     * @param Closure(): void $block The block to perform.
     */
    public function performBlock(Closure $block): void
    {
        $this->executeOnQueue($this->queue, $block);
    }

    /**
     * Synchronously performs a given block on the context's queue.
     * @param Closure(): void $block The block to perform.
     */
    public function performBlockAndWait(Closure $block): void
    {
        $this->executeOnQueue(OperationQueue::main(), $block);
    }

    private function executeOnQueue(OperationQueue $queue, Closure $block): void
    {
        $wrappedBlock = function () use ($queue, $block): void {
            $queue->setAssociatedValueForKey($this, ManagedObjectContextKey);
            try {
                $block();
            } finally {
                $queue->setAssociatedValueForKey(null, ManagedObjectContextKey);
            }
        };
        /** @noinspection PhpUnhandledExceptionInspection */
        $queue->addOperationWithBlock($wrappedBlock);
    }
}
