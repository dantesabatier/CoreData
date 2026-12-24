<?php

namespace Sabatier\CoreData;

use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Nil;

/** @internal */
final readonly class FaultHandler
{
    public function __construct(public PersistentStore $persistentStore)
    {
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function fulfillFault(ManagedObject $object, ?ManagedObjectContext $context = null): void
    {
        if (!$object->isFault) {
            return;
        }
        $context ??= $object->managedObjectContext;
        /** @var IncrementalStoreNode|AtomicStoreCacheNode $node */
        $node = $this->persistentStore->newValuesForObjectWithID($object->objectID, $context);
        /** @var Dictionary<mixed> $snapshot */
        $snapshot = $node instanceof AtomicStoreCacheNode ? $node->propertyCache : $node->values;
        // A to-one assigned since the last save outlives the row: replaced by it, or emptied below, the save would no longer write it.
        $pendingValues = $object->changedValues()->filter(fn(mixed $value, string $key): bool => $object->entity->relationshipsByName[$key]?->isToMany === false && $object->changedValuesForCurrentEvent()->offsetExists($key));
        $object->isFault = false;
        $object->isSuppressingChangeNotifications = true;
        $object->isSuppressingKVO = true;
        $object->updateFromRefreshSnapshot($snapshot);
        $properties = $object->persistentProperties;
        foreach ($properties as $property) {
            if ($property instanceof FetchedPropertyDescription || $property instanceof RelationshipDescription) {
                $value = $object->primitiveValueForKey($property->name);
                if ($value instanceof FaultingSet || $value instanceof FaultingArray) {
                    $value->turnIntoFault();
                } elseif ($value instanceof ManagedObject || $value instanceof ManagedObjectID || $value instanceof Nil) {
                    $object->setPrimitiveValueForKey(null, $property->name);
                }
            }
        }
        $pendingValues->forEach(fn(mixed $value, string $key) => $object->setPrimitiveValueForKey($value, $key));
        $object->isSuppressingKVO = false;
        $object->awakeFromSnapshotEvents(SnapshotEventType::refresh);
        $object->isSuppressingChangeNotifications = false;
    }

    public function turnObjectIntoFault(ManagedObject $object, ?ManagedObjectContext $context = null): void
    {
        if ($object->isFault) {
            return;
        }
        $context ??= $object->managedObjectContext;
        $object->isSuppressingChangeNotifications = true;
        $object->isSuppressingKVO = true;
        $object->willTurnIntoFault();
        $context->persistentStoreCoordinator?->persistentStoreForObject($object)?->rowCache?->deleteSnapshot($object->objectID);
        $committedValues = $object->committedValues(null);
        $properties = $object->persistentProperties;
        foreach ($properties as $property) {
            $key = $property->name;
            $committedValue = $committedValues[$key];
            if ($property instanceof AttributeDescription) {
                $object->setPrimitiveValueForKey($committedValue, $key);
            } elseif ($property instanceof FetchedPropertyDescription || $property instanceof RelationshipDescription) {
                $value = $object->primitiveValueForKey($key);
                if ($value instanceof FaultingSet || $value instanceof FaultingArray) {
                    $value->turnIntoFault();
                } else {
                    $object->setPrimitiveValueForKey($committedValue instanceof Nil ? null : $committedValue, $property->name);
                }
            }
        }
        $object->isFault = true;
        $object->faultingState = ManagedObjectFaultingStateUnstable;
        $object->loadedAttributeNames->removeAll();
        $object->isSuppressingKVO = false;
        $object->didTurnIntoFault();
        $object->isSuppressingChangeNotifications = false;
    }
}
