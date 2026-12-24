<?php

namespace Sabatier\CoreData;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;

/** @internal */
final class SQLEntity extends StoreMapping
{
    public const string primaryKeyName = ManagedObjectObjectIDKey;
    public const string entityKeyName = ManagedObjectEntityNameKey;
    public const string optimisticLockingKeyName = ManagedObjectVersionKey;
    private(set) string $tableName {
        get {
            if (isset($this->tableName)) {
                return $this->tableName;
            }
            /** @var SQLEntity $entity */
            $entity = $this->isRootEntity ? $this : $this->rootEntity;
            return $this->tableName = $entity->entityDescription->name;
        }
    }
    private(set) SQLPrimaryKey $primaryKey {
        get {
            if (isset($this->primaryKey)) {
                return $this->primaryKey;
            }
            $attribute = new AttributeDescription();
            $attribute->entity = $this->entityDescription;
            $attribute->name = match ($this->entityDescription->name) {
                "PersistentHistoryTransaction" => "transactionID",
                "PersistentHistoryChange" => "changeID",
                default => self::primaryKeyName,
            };
            $attribute->type = AttributeType::integer64;
            $attribute->isOptional = false;
            return $this->primaryKey = new SQLPrimaryKey($this, $attribute);
        }
    }
    private(set) SQLEntityKey $entityKey {
        get {
            if (isset($this->entityKey)) {
                return $this->entityKey;
            }
            $attribute = new AttributeDescription();
            $attribute->entity = $this->entityDescription;
            $attribute->name = self::entityKeyName;
            $attribute->type = AttributeType::string;
            $attribute->isOptional = false;
            return $this->entityKey = new SQLEntityKey($this, $attribute);
        }
    }
    public SQLOptLockKey $optLockKey {
        get {
            if (isset($this->optLockKey)) {
                return $this->optLockKey;
            }
            $attribute = new AttributeDescription();
            $attribute->entity = $this->entityDescription;
            $attribute->name = self::optimisticLockingKeyName;
            $attribute->type = AttributeType::integer64;
            $attribute->isOptional = false;
            return $this->optLockKey = new SQLOptLockKey($this, $attribute);
        }
    }
    /** @var ArrayClass<SQLEntity> */
    private(set) ArrayClass $subentities {
        get => $this->subentities ??= $this->entityDescription->subentities->map(fn(EntityDescription $subentity): SQLEntity => $this->model->entitiesByName[$subentity->name]);
    }
    private bool $isSuperentityResolved = false;
    private(set) ?SQLEntity $superentity {
        get {
            if ($this->isSuperentityResolved) {
                return $this->superentity;
            }
            $this->isSuperentityResolved = true;
            return $this->superentity = $this->model->entitiesByName->first(fn(SQLEntity $entity): bool => $entity->entityDescription->isEqual($this->entityDescription->superentity));
        }
    }
    private bool $isRootEntityResolved = false;
    private(set) ?SQLEntity $rootEntity {
        get {
            if ($this->isRootEntityResolved) {
                return $this->rootEntity;
            }
            $this->isRootEntityResolved = true;
            $superentity = $this->superentity;
            $rootEntity = $superentity;
            while ($superentity) {
                $superentity = $superentity->superentity;
                if ($superentity) {
                    $rootEntity = $superentity;
                }
            }
            return $this->rootEntity = $rootEntity;
        }
    }
    private(set) bool $isRootEntity {
        get => $this->isRootEntity ??= $this->superentity === null;
    }
    private(set) bool $isAbstract {
        get => $this->isAbstract ??= $this->entityDescription->isAbstract;
    }
    public bool $isPersistentHistoryEntity {
        get => $this->entityDescription->isPersistentHistoryEntity;
    }
    /** @var Dictionary<SQLProperty> */
    private(set) Dictionary $propertiesByName {
        get {
            if (isset($this->propertiesByName)) {
                return $this->propertiesByName;
            }
            $transform = function (PropertyDescription $propertyDescription): ?SQLProperty {
                if ($propertyDescription instanceof AttributeDescription) {
                    return new SQLAttribute($this, $propertyDescription);
                }
                if ($propertyDescription instanceof RelationshipDescription) {
                    if ($propertyDescription->isToMany) {
                        if ($propertyDescription->inverseRelationship->isToMany) {
                            return new SQLManyToMany($this, $propertyDescription);
                        }
                        return new SQLToMany($this, $propertyDescription);
                    }
                    return new SQLToOne($this, $propertyDescription);
                }
                return null;
            };
            /** @var Dictionary<SQLProperty> $propertiesByName */
            $propertiesByName = $this->entityDescription->propertiesByName->compactMapValues($transform);
            foreach ($this->model->managedObjectModel->flatten($this->entityDescription->subentities) as $subentity) {
                /** @psalm-suppress InvalidArgument */
                $propertiesByName->merge($subentity->propertiesByName->compactMapValues($transform));
            }
            $this->propertiesByName = $propertiesByName;
            return $this->propertiesByName;
        }
    }
    /** @var ArrayClass<SQLProperty> */
    private(set) ArrayClass $properties {
        get => $this->properties ??= $this->propertiesByName->values;
    }
    /** @var ArrayClass<SQLProperty> */
    private(set) ArrayClass $persistentProperties {
        get => $this->persistentProperties ??= $this->properties->filter(fn(SQLProperty $property): bool => !$property->isTransient && ((!$property instanceof SQLAttribute || !$property->isDerivedAttribute || !$property->isRuntimeOnly)));
    }
    /** @var ArrayClass<SQLAttribute> */
    private(set) ArrayClass $attributes {
        get => $this->attributes ??= $this->properties->filter(fn(SQLProperty $property): bool => $property instanceof SQLAttribute);
    }
    /** @var ArrayClass<SQLAttribute> */
    private(set) ArrayClass $derivedAttributes {
        get => $this->derivedAttributes ??= $this->attributes->filter(fn(SQLAttribute $attribute): bool => $attribute->isDerivedAttribute);
    }
    /** @var ArrayClass<ArrayClass<SQLAttribute>> */
    private(set) ArrayClass $multiColumnUniquenessConstraints {
        get => $this->multiColumnUniquenessConstraints ??= $this->entityDescription->uniquenessConstraints->map(fn(ArrayClass $uniquenessConstraints): ArrayClass => $uniquenessConstraints->compactMap(fn(AttributeDescription|string $description): ?SQLAttribute => $this->attributes->first(fn(SQLAttribute $attribute): bool => $attribute->name === ($description instanceof AttributeDescription ? $description->name : $description))));
    }
    /** @var Dictionary<SQLIndex> */
    private(set) Dictionary $indexes {
        get {
            if (isset($this->indexes)) {
                return $this->indexes;
            }
            /** @var Dictionary<SQLIndex> $indexes */
            $indexes = new Dictionary();
            if (!$this->entityDescription->isPersistentHistoryEntity) {
                $indexes[self::entityKeyName] = new SQLIndex(new FetchIndexDescription(self::entityKeyName, new ArrayClass([new FetchIndexElementDescription($this->entityKey->propertyDescription)])), $this);
            }
            /** @psalm-suppress PossiblyInvalidArgument */
            $indexes->merge($this->model->managedObjectModel->flatten(new ArrayClass([$this->entityDescription]))->flatMap(fn(EntityDescription $entity): ArrayClass => $entity->indexes)->reduce(new Dictionary(), function (Dictionary $result, FetchIndexDescription $indexDescription): Dictionary {
                if ($indexDescription->isSpatial) {
                    /** @psalm-suppress InvalidArgument */
                    $result[$indexDescription->name] = new SQLRTreeIndex($indexDescription, $this);
                } elseif ($indexDescription->isBinary) {
                    /** @psalm-suppress InvalidArgument */
                    $result[$indexDescription->name] = new SQLBinaryIndex($indexDescription, $this);
                } else {
                    /** @psalm-suppress InvalidArgument */
                    $result[$indexDescription->name] = new SQLIndex($indexDescription, $this);
                }
                return $result;
            }));
            return $this->indexes = $indexes;
        }
    }
    /** @var Dictionary<SQLRTreeIndex> */
    private(set) Dictionary $rTreeIndexes {
        get => $this->rTreeIndexes ??= $this->indexes->filter(fn(SQLIndex $index): bool => $index instanceof SQLRTreeIndex);
    }
    /** @var ArrayClass<SQLForeignKey> */
    private(set) ArrayClass $foreignKeyColumns {
        get => $this->foreignKeyColumns ??= $this->properties->filter(fn(SQLProperty $property): bool => $property instanceof SQLRelationship)->compactMap(fn(SQLRelationship $relationship): ?SQLForeignKey => $relationship instanceof SQLToOne ? $relationship->foreignKey : null);
    }
    /** @var ArrayClass<SQLForeignKey> */
    private(set) ArrayClass $virtualForeignKeyColumns {
        get => $this->virtualForeignKeyColumns ??= $this->foreignKeyColumns->filter(fn(SQLForeignKey $foreignKey): bool => $foreignKey->toOneRelationship->isVirtual);
    }
    /** @var ArrayClass<SQLForeignEntityKey> */
    private(set) ArrayClass $foreignEntityKeyColumns {
        get => $this->foreignEntityKeyColumns ??= new ArrayClass();
    }
    /** @var ArrayClass<SQLForeignOrderKey> */
    private(set) ArrayClass $foreignOrderKeyColumns {
        get => $this->foreignOrderKeyColumns ??= new ArrayClass();
    }
    /** @var ArrayClass<SQLAttribute> */
    private(set) ArrayClass $entitySpecificAttributes {
        get => $this->entitySpecificAttributes ??= $this->entityDescription->entitySpecificAttributes->map(fn(AttributeDescription $attributeDescription): SQLAttribute => $this->propertiesByName[$attributeDescription->name]);
    }
    /** @var ArrayClass<SQLRelationship> */
    private(set) ArrayClass $entitySpecificRelationships {
        get => $this->entitySpecificRelationships ??= $this->entityDescription->entitySpecificRelationships->map(fn(RelationshipDescription $relationshipDescription): SQLRelationship => $this->propertiesByName[$relationshipDescription->name]);
    }
    /** @var ArrayClass<SQLToMany> */
    private(set) ArrayClass $toManyRelationships {
        get => $this->toManyRelationships ??= $this->properties->filter(fn(SQLProperty $property): bool => $property instanceof SQLToMany);
    }
    /** @var ArrayClass<SQLManyToMany> */
    private(set) ArrayClass $manyToManyRelationships {
        get => $this->manyToManyRelationships ??= $this->properties->filter(fn(SQLProperty $property): bool => $property instanceof SQLManyToMany);
    }
    /** @var ArrayClass<SQLColumn> */
    private(set) ArrayClass $columnsToFetch {
        get {
            if (isset($this->columnsToFetch)) {
                return $this->columnsToFetch;
            }
            $columns = $this->properties->filter(fn(SQLProperty $property): bool => !($property->isTransient || $property instanceof SQLRelationship || $property instanceof SQLForeignKey) && (!$property instanceof SQLAttribute || (($property->isDerivedAttribute ? !$property->isRuntimeOnly : !$property->isCompositeAttribute))))->appendingContentsOf($this->byMappingByCompositeNameAssociationTable->values->flatMap(fn(Dictionary $dictionary
            ): ArrayClass => $dictionary->values));
            $this->columnsToFetch = $columns;
            return $this->columnsToFetch;
        }
    }
    /** @var ArrayClass<SQLColumn> */
    private(set) ArrayClass $columnsToCreate {
        get {
            if (isset($this->columnsToCreate)) {
                return $this->columnsToCreate;
            }
            // A composite has no column of its own: its elements' columns take its place in the table.
            return $this->columnsToCreate = $this->properties->flatMap(fn(SQLProperty $property): ArrayClass => match (true) {
                $property->isTransient, $property instanceof SQLRelationship => new ArrayClass(),
                $property instanceof SQLAttribute && $property->isCompositeAttribute => $this->byMappingByCompositeNameAssociationTable[$property->name]?->values ?? new ArrayClass(),
                $property instanceof SQLAttribute && $property->isDerivedAttribute && $property->isRuntimeOnly => new ArrayClass(),
                default => new ArrayClass([$property]),
            });
        }
    }
    /** @var Dictionary<Dictionary<SQLAttribute>> */
    private(set) Dictionary $byMappingByCompositeNameAssociationTable {
        get => $this->byMappingByCompositeNameAssociationTable ??= $this->attributes->reduce(new Dictionary(), function (Dictionary $result, SQLAttribute $attribute): Dictionary {
            $compositeAttribute = $attribute->attributeDescription;
            if ($compositeAttribute instanceof CompositeAttributeDescription) {
                $result[$attribute->name] = $compositeAttribute->elements->reduce(new Dictionary(), function (Dictionary $result, AttributeDescription $attributeDescription): Dictionary {
                    $result[$attributeDescription->name] = new SQLAttribute($this, $attributeDescription);
                    return $result;
                });
            }
            return $result;
        });
    }
    /** @var Dictionary<SQLAttribute> */
    private(set) Dictionary $compositeAttributeNameToSQLProperty {
        get => $this->compositeAttributeNameToSQLProperty ??= $this->attributes->reduce(new Dictionary(), function (Dictionary $result, SQLAttribute $attribute): Dictionary {
            $compositeAttribute = $attribute->attributeDescription;
            if ($compositeAttribute instanceof CompositeAttributeDescription) {
                foreach ($compositeAttribute->elements as $element) {
                    $result[$element->name] = $attribute;
                }
            }
            return $result;
        });
    }
    //TODO: not implemented
    public int $entityID = 0;
    private(set) int $subentityMaxID {
        get => $this->subentityMaxID ??= $this->subentities->map(fn(SQLEntity $entity): int => $entity->entityID)->max();
    }
    #[Override]
    public string $description {
        get => sprintf("<%s %s>, name %s table %s", $this->class, $this->hash, $this->entityDescription->name, $this->tableName);
    }

    public function __construct(public readonly SQLModel $model, public readonly EntityDescription $entityDescription)
    {
    }

    public function generateInverseRelationshipsAndMore(): void
    {
        $propertiesByName = $this->propertiesByName;
        $propertiesByName[$this->primaryKey->columnName] = $this->primaryKey;
        if (!$this->entityDescription->isPersistentHistoryEntity) {
            $propertiesByName[$this->optLockKey->columnName] = $this->optLockKey;
            $propertiesByName[$this->entityKey->columnName] = $this->entityKey;
        }
        foreach ($this->foreignKeyColumns as $foreignKeyColumn) {
            $propertiesByName[$foreignKeyColumn->columnName] = $foreignKeyColumn;
            $this->properties->append($foreignKeyColumn);
        }
    }

    public function doPostModelGenerationCleanup(): void
    {
        // A derived attribute computes from the plain and composite attributes, so those columns are declared before it; the keys open the table and the foreign keys close it.
        $rank = fn(SQLProperty $property): int => match (true) {
            $property instanceof SQLPrimaryKey => -3,
            $property instanceof SQLEntityKey => -2,
            $property instanceof SQLOptLockKey => -1,
            default => match ($property->propertyType) {
                PropertyDescriptionType::attribute => 0,
                PropertyDescriptionType::compositeAttribute => 1,
                PropertyDescriptionType::derivedAttribute => 2,
                default => $property->propertyType->value,
            },
        };
        $by = fn(SQLProperty $e0, SQLProperty $e1): int => $rank($e0) <=> $rank($e1);
        $this->propertiesByName->sort($by);
        $this->properties->sort($by);
    }

    public function columnAfter(SQLColumn $column): SQLColumn
    {
        $columns = $this->columnsToCreate;
        $index = $columns->indexBefore($columns->indexOf($column) ?? $columns->endIndex);
        return $index >= $columns->startIndex ? $columns[$index] : $this->entityKey;
    }

    public function isKindOfSQLEntity(SQLEntity $entity): bool
    {
        return $this->entityDescription->isKindOf($entity->entityDescription);
    }

    #[Override]
    public function isEqual(mixed $other): bool
    {
        if ($other instanceof SQLEntity) {
            return $this->isKindOfSQLEntity($other);
        }
        return false;
    }
}
