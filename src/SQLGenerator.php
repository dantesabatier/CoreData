<?php

/** @noinspection PhpInternalEntityUsedInspection */

/**
 * Created by PhpStorm.
 * User: dante
 * Date: 21/06/20
 * Time: 22:13
 */

namespace Sabatier\CoreData;

use Closure;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\KeyValueOperator;
use Sabatier\Foundation\Nil;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\ComparisonPredicateModifier;
use Sabatier\Foundation\Predicates\ComparisonPredicateOptions;
use Sabatier\Foundation\Predicates\CompoundPredicate;
use Sabatier\Foundation\Predicates\CompoundPredicateLogicalType;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\Predicates\ExpressionOperator;
use Sabatier\Foundation\Predicates\ExpressionOperatorType;
use Sabatier\Foundation\Predicates\ExpressionType;
use Sabatier\Foundation\Predicates\FalsePredicate;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Predicates\PredicateOperatorSymbol;
use Sabatier\Foundation\Predicates\PredicateOperatorType;
use Sabatier\Foundation\Predicates\PredicateVisitorFlags;
use Sabatier\Foundation\Predicates\SubqueryExpression;
use Sabatier\Foundation\Predicates\TruePredicate;
use Sabatier\Foundation\Sequence;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\SortDescriptor;
use Sabatier\Foundation\Value;
use function Sabatier\Foundation\components_from_key_path;
use function Sabatier\Foundation\fatal_error;
use function Sabatier\Foundation\human_readable_value;
use function Sabatier\Foundation\is_equal;
use function Sabatier\Foundation\kvc_components;
use function Sabatier\Foundation\typeof;

/** @internal */
final class SQLGenerator
{
    private(set) string $string;
    private string $selectList = "";
    private string $joinClause = "";
    private string $whereClause = "";
    private string $groupByClause = "";
    private string $havingClause = "";
    private string $orderByClause = "";
    private ?string $tableAlias = null;
    /** @var Dictionary<bool> */
    private Dictionary $joinedAliasesMap {
        get => $this->joinedAliasesMap ??= new Dictionary();
    }
    /** @var Dictionary<bool> */
    private Dictionary $selectedColumnsMap {
        get => $this->selectedColumnsMap ??= new Dictionary();
    }
    /** @var Dictionary<bool> */
    private Dictionary $processedColumnAliasesMap {
        get => $this->processedColumnAliasesMap ??= new Dictionary();
    }
    private SQLAliasGenerator $aliasGenerator {
        get => $this->aliasGenerator ??= new SQLAliasGenerator();
        set => $this->aliasGenerator = $value;
    }
    private FetchRequest $request {
        get {
            if (isset($this->request)) {
                return $this->request;
            }
            if ($this->requestContext instanceof SQLBatchUpdateRequestContext) {
                return $this->request = $this->requestContext->fetchContext->request;
            }
            if ($this->requestContext instanceof SQLBatchDeleteRequestContext) {
                return $this->request = $this->requestContext->fetchContext->request;
            }
            if ($this->requestContext instanceof SQLFetchRequestContext) {
                return $this->request = $this->requestContext->request;
            }
            fatal_error("Invalid SQL request context");
        }
    }
    private SQLEntity $entity {
        get {
            if (isset($this->entity)) {
                return $this->entity;
            }
            if ($this->requestContext instanceof SQLBatchInsertRequestContext) {
                return $this->entity = $this->requestContext->sqlEntityForInsertRequest;
            }
            if ($this->requestContext instanceof SQLBatchUpdateRequestContext) {
                return $this->entity = $this->requestContext->fetchContext->sqlEntityForFetchRequest;
            }
            if ($this->requestContext instanceof SQLBatchDeleteRequestContext) {
                return $this->entity = $this->requestContext->fetchContext->sqlEntityForFetchRequest;
            }
            if ($this->requestContext instanceof SQLFetchRequestContext) {
                return $this->entity = $this->requestContext->sqlEntityForFetchRequest;
            }
            fatal_error("Invalid SQL request context");
        }
    }
    private string $tableReference {
        get => $this->tableReference ??= $this->tableAlias ?? $this->entity->tableName;
    }
    /** @var ArrayClass<mixed> */
    private(set) ArrayClass $arguments {
        get => $this->arguments ??= new ArrayClass();
    }
    private bool $isStatementResolved = false;
    private(set) ?SQLStatement $statement {
        get {
            if ($this->isStatementResolved) {
                return $this->statement;
            }
            $this->isStatementResolved = true;
            if ($this->requestContext instanceof SQLBatchInsertRequestContext || $this->requestContext instanceof SQLBatchUpdateRequestContext || $this->requestContext instanceof SQLBatchDeleteRequestContext || $this->requestContext instanceof SQLFetchRequestContext) {
                return $this->statement = $this->newSQLStatementForPersistentStoreRequest();
            }
            if ($this->requestContext instanceof SQLSaveChangesRequestContext) {
                return $this->statement = $this->newSQLStatementForSaveChangesRequestContext();
            }
            return $this->statement = null;
        }
    }
    /** @var SQLStatement|null The part of a save that runs once its rows are inserted and their references are settled: the foreign keys the inserts left empty, the updates and the deletes. It is generated along with the statement. */
    private(set) ?SQLStatement $completionStatement = null;
    /** @var Dictionary<ManagedObject> The inserted objects no foreign key can point at yet. */
    private Dictionary $unreferenceableObjects {
        get => $this->unreferenceableObjects ??= new Dictionary();
    }
    /** @var ArrayClass<SQLStatement> */
    private ArrayClass $foreignKeyStatements {
        get => $this->foreignKeyStatements ??= new ArrayClass();
    }
    private bool $useDistinct = false;
    private bool $autoDistinct = true;
    private bool $raisesForNotApplicableKeys = true;
    private ?string $keyValueOperator = null;
    private bool $isSubquery = false;
    /** @var bool When true the generator emits a primary-key-only page selector: it groups by the primary key (so a row-multiplying join cannot inflate the LIMIT) and wraps to-many sort expressions in MIN/MAX so that grouping stays valid under strict GROUP BY. */
    private bool $isPaginationKeySubquery = false;
    /** @var SQLStatement|null A pre-generated statement used as the FROM source (a derived table) instead of the entity table. */
    private ?SQLStatement $fromSubquery = null;

    public function __construct(public readonly SQLStoreRequestContext $requestContext)
    {
    }

    private function newSQLStatementForPersistentStoreRequest(): SQLStatement
    {
        $this->startSQL($this->requestContext->persistentStoreRequest);
        return new SQLStatement($this->string, $this->arguments);
    }

    private function newSQLStatementForSaveChangesRequestContext(): ?SQLStatement
    {
        /** @var SQLSaveChangesRequestContext $requestContext */
        $requestContext = $this->requestContext;
        /** @var ArrayClass<SQLStatement> $statements */
        $statements = new ArrayClass();
        /** @var ArrayClass<SQLStatement> $completionStatements */
        $completionStatements = new ArrayClass();
        $model = $requestContext->sqlCore->model;
        if ($insertedObjects = $requestContext->request->insertedObjects) {
            foreach ($insertedObjects as $insertedObject) {
                $this->unreferenceableObjects[$insertedObject->objectID->hashValue] = $insertedObject;
            }
            $dictionary = $this->groupedObjects($insertedObjects);
            foreach ($dictionary as $key => $value) {
                if (!$value->isEmpty && ($entity = $model->entity($key))) {
                    $statements->append($this->newSQLStatementForSaveInsertChanges($entity, $value));
                }
            }
            $completionStatements->appendContentsOf($this->foreignKeyStatements);
        }
        if ($updatedObjects = $requestContext->request->updatedObjects) {
            $dictionary = $this->groupedObjects($updatedObjects);
            foreach ($dictionary as $key => $value) {
                if (!$value->isEmpty && ($entity = $model->entity($key))) {
                    $completionStatements->append($this->newSQLStatementForSaveUpdateChanges($entity, $value));
                }
            }
        }
        if ($deletedObjects = $requestContext->request->deletedObjects) {
            $dictionary = $this->groupedObjects($deletedObjects);
            foreach ($dictionary as $key => $value) {
                if (!$value->isEmpty && ($entity = $model->entity($key)) && ($statement = $this->newSQLStatementForSaveReleaseChanges($entity, $value))) {
                    $completionStatements->append($statement);
                }
            }
            foreach ($dictionary as $key => $value) {
                if (!$value->isEmpty && ($entity = $model->entity($key))) {
                    $completionStatements->append($this->newSQLStatementForSaveDeleteChanges($entity, $entity->entityDescription->isPersistentHistoryEntity ? $value->map(fn(PersistentHistoryTransaction $transaction): int => $transaction->transactionNumber) : $value->map(fn(ManagedObject $object): int|string => $object->objectID->referenceObject)));
                }
            }
        }
        $this->completionStatement = $completionStatements->isEmpty ? null : SQLStatement::merging($completionStatements);
        return $statements->isEmpty ? null : SQLStatement::merging($statements);
    }

    private function newSQLStatementForSaveInsertChanges(SQLEntity $entity, ArrayClass $insertedObjects): SQLStatement
    {
        $this->prepareInsertStatement($entity, $insertedObjects);
        return new SQLStatement($this->string, $this->arguments);
    }

    private function newSQLStatementForSaveUpdateChanges(SQLEntity $entity, ArrayClass $updatedObjects): SQLStatement
    {
        $this->prepareUpdateStatement($entity, $updatedObjects);
        return new SQLStatement($this->string, $this->arguments);
    }

    /**
     * The database deletes one row at a time, and refuses the one that another still points at unless the rule says what to do with it. Rows deleted together are released first, so that no order among them matters.
     * @param SQLEntity $entity
     * @param ArrayClass<ManagedObject> $deletedObjects
     * @return SQLStatement|null
     */
    private function newSQLStatementForSaveReleaseChanges(SQLEntity $entity, ArrayClass $deletedObjects): ?SQLStatement
    {
        if ($entity->isPersistentHistoryEntity) {
            return null;
        }
        $foreignKeys = $entity->foreignKeyColumns->filter(fn(SQLForeignKey $foreignKey): bool => match ($foreignKey->relationshipDescription->inverseRelationship->deleteRule) {
            DeleteRule::noActionDeleteRule, DeleteRule::denyDeleteRule => true,
            default => false
        });
        if ($foreignKeys->isEmpty) {
            return null;
        }
        return new SQLStatement("UPDATE `$entity->tableName` SET {$foreignKeys->map(fn(SQLForeignKey $foreignKey): string => "`$foreignKey->columnName` = NULL")->join(", ")} WHERE `{$entity->primaryKey->columnName}` IN (" . ArrayClass::repeating("?", $deletedObjects->count)->join(",") . ")", $deletedObjects->map(fn(ManagedObject $object): int|string => $object->objectID->referenceObject));
    }

    private function newSQLStatementForSaveDeleteChanges(SQLEntity $entity, ArrayClass $deletedObjects): SQLStatement
    {
        $this->prepareDeleteStatement($entity, $deletedObjects);
        return new SQLStatement($this->string, $this->arguments);
    }

    private function resetSQL(): void
    {
        $this->selectList = "";
        $this->joinClause = "";
        $this->whereClause = "";
        $this->groupByClause = "";
        $this->havingClause = "";
        $this->orderByClause = "";
        $this->string = $this->selectList;
        $this->arguments->removeAll();
        $this->joinedAliasesMap->removeAll();
        $this->selectedColumnsMap->removeAll();
        $this->processedColumnAliasesMap->removeAll();
    }

    private function startSQL(PersistentStoreRequest $request): void
    {
        $this->resetSQL();
        if ($request instanceof FetchRequest) {
            /** @var EntityDescription $entity */
            $entity = $request->entity;
            /** @var ArrayClass<PropertyDescription|string> $groupByProperties */
            $groupByProperties = $request->propertiesToGroupBy ?? new ArrayClass();
            if (!$groupByProperties->isEmpty && $request->resultType !== FetchRequestResultType::dictionaryResultType) {
                fatal_error(sprintf("Invalid fetch request: GROUP BY requires %s, %s given", human_readable_value(FetchRequestResultType::dictionaryResultType), human_readable_value($request->resultType)));
            }
            $this->useDistinct = $request->returnsDistinctResults;
            if (!$this->useDistinct && $this->autoDistinct) {
                // A fetch gathers the rows a to-many join repeats by root object, but a count is computed by the database: unless it counts distinct keys, an object counts once per related row.
                $this->useDistinct = $request->needsDistinct || ($request->resultType === FetchRequestResultType::countResultType && $this->queryHasRowMultiplyingJoin($request));
            }
            $usesPaginationSubquery = !$this->isSubquery && $this->requiresPaginationSubquery($request);
            $this->prepareSelectStatementWithFetchRequest($request);
            $this->prepareJoinStatementsForPredicateAndRelationships();
            $selectArgumentCount = $this->arguments->count;
            if ($usesPaginationSubquery) {
                $this->appendPaginationKeyConstraintToSQL($request);
                // The key subquery picks the page; the predicate is applied again here because the outer query is the one that hydrates the graph, and it has to prune the related rows exactly as an unpaginated fetch does.
                if ($predicate = $request->predicate) {
                    $this->whereClause .= " AND (";
                    $this->preparePredicate($predicate, $this->whereClause);
                    $this->whereClause .= ")";
                }
            } else {
                $predicate = $this->applyDiscriminatorPredicate($entity, $request->predicate, $request->includesSubentities);
                if ($predicate) {
                    $this->appendWhereClauseToSQL();
                    $this->preparePredicate($predicate, $this->whereClause);
                }
            }
            $this->appendFromClauseToSQL($selectArgumentCount);
            $this->appendSQL($this->selectList);
            $this->appendSQL($this->joinClause);
            $this->appendSQL($this->whereClause);
            if (!$groupByProperties->isEmpty) {
                $this->buildGroupByClause($groupByProperties);
                $this->appendSQL($this->groupByClause);
                if ($havingPredicate = $request->havingPredicate) {
                    $this->appendHavingClauseToSQL();
                    $this->preparePredicate($havingPredicate, $this->havingClause);
                }
                $this->appendSQL($this->havingClause);
            } elseif ($this->isPaginationKeySubquery && $this->queryHasRowMultiplyingJoin($request)) {
                $this->appendGroupByClauseToSQL();
                $this->groupByClause .= "$this->tableReference.{$this->entity->primaryKey->columnName}";
                $this->appendSQL($this->groupByClause);
            }
            if ($request->resultType !== FetchRequestResultType::countResultType) {
                $this->buildOrderByClause($request->sortDescriptors?->filter(fn(SortDescriptor $descriptor): bool => match ($descriptor->key) {
                    ManagedObjectEntityNameKey, ManagedObjectObjectIDKey => true,
                    default => !$entity->propertiesByName[$descriptor->key]?->isTransient
                }) ?? new ArrayClass());
                $this->appendSQL($this->orderByClause);
            }
            if (!$usesPaginationSubquery) {
                if ($request->fetchLimit) {
                    $this->appendLimitClauseToSQL($request->fetchLimit);
                }
                if ($request->fetchOffset) {
                    $this->appendOffsetClauseToSQL($request->fetchOffset);
                }
            }
        } elseif ($request instanceof BatchInsertRequest) {
            $this->prepareStatementForBatchInsertRequest();
        } elseif ($request instanceof BatchUpdateRequest) {
            $this->prepareStatementForBatchUpdateRequest();
            $this->prepareJoinStatementsForPredicateAndRelationships();
            $this->appendSQL($this->joinClause);
            $this->appendSetStatementForBatchUpdateRequest($request);
            if ($predicate = $this->applyDiscriminatorPredicate($request->entity, $request->predicate, $request->includesSubentities)) {
                $this->appendWhereClauseToSQL();
                $this->preparePredicate($predicate, $this->whereClause);
                $this->appendSQL($this->whereClause);
            }
        } elseif ($request instanceof BatchDeleteRequest) {
            $this->prepareStatementForBatchDeleteRequest($request);
            $this->prepareJoinStatementsForPredicateAndRelationships();
            $this->appendSQL($this->joinClause);
            $fetchRequest = $request->fetchRequest;
            if ($predicate = $this->applyDiscriminatorPredicate($fetchRequest->entity ?? $this->entity->entityDescription, $fetchRequest->predicate, $fetchRequest->includesSubentities)) {
                $this->appendWhereClauseToSQL();
                $this->preparePredicate($predicate, $this->whereClause);
                $this->appendSQL($this->whereClause);
            }
        }
        $this->endSQL();
    }

    /**
     * A query that selects from a subquery adds no discriminator: the subquery already narrowed its rows to the entity, and the derived table it produces carries only the columns it selected.
     */
    private function applyDiscriminatorPredicate(EntityDescription $entity, ?Predicate $predicate, bool $includesSubentities): ?Predicate
    {
        if ($this->fromSubquery || !($names = $this->discriminatedEntityNames($entity, $includesSubentities))) {
            return $predicate;
        }
        $entityKey = Expression::expressionForKeyPath($this->entity->entityKey->columnName);
        $mandatory = match ($names->count) {
            0 => FalsePredicate::default(),
            1 => new ComparisonPredicate($entityKey, Expression::expressionForConstantValue($names->first)),
            default => new ComparisonPredicate($entityKey, Expression::expressionForConstantValue($names), PredicateOperatorType::in),
        };
        return $predicate ? CompoundPredicate::andPredicateWithSubpredicates(new ArrayClass([$predicate, $mandatory])) : $mandatory;
    }

    /** @return ArrayClass<string>|null */
    private function discriminatedEntityNames(EntityDescription $entity, bool $includesSubentities): ?ArrayClass
    {
        $model = $entity->managedObjectModel;
        /** @var EntityDescription $rootEntity */
        $rootEntity = $entity->isRootEntity ? $entity : $entity->rootEntity;
        $isConcrete = fn(EntityDescription $description): bool => !$description->isAbstract;
        $entities = new ArrayClass([$entity]);
        /** @var ArrayClass<string> $names */
        $names = ($includesSubentities ? $model->flatten($entities) : $entities)->filter($isConcrete)->map(fn(EntityDescription $description): string => $description->name);
        return $names->count === $model->flatten(new ArrayClass([$rootEntity]))->filter($isConcrete)->count ? null : $names;
    }

    private function endSQL(): void
    {
        $delimiter = ";";
        if (str_ends_with($this->string, $delimiter)) {
            $this->string = rtrim($this->string, ";");
        }
    }

    private function appendSQL(string $sql): void
    {
        $this->string .= $sql;
    }

    /**
     * The clause is written after the join and where clauses have bound their arguments, but it precedes them in the statement, so the subquery's arguments are inserted where its placeholders fall.
     */
    private function appendFromClauseToSQL(int $argumentIndex): void
    {
        $this->selectList .= " FROM ";
        if ($fromSubquery = $this->fromSubquery) {
            $this->selectList .= "($fromSubquery->string)";
            $this->arguments->insertContentsOf($fromSubquery->arguments, $argumentIndex);
        } else {
            $this->selectList .= "`{$this->entity->tableName}`";
        }
        if ($tableAlias = $this->tableAlias) {
            $this->selectList .= " AS $tableAlias";
        }
    }

    private function appendJoinClauseToSQL(): void
    {
        $this->joinClause .= " LEFT JOIN ";
    }

    private function appendWhereClauseToSQL(): void
    {
        $this->whereClause .= " WHERE ";
    }

    private function appendGroupByClauseToSQL(): void
    {
        $this->groupByClause .= " GROUP BY ";
    }

    private function appendHavingClauseToSQL(): void
    {
        $this->havingClause .= " HAVING ";
    }

    private function appendOrderByClauseToSQL(): void
    {
        $this->orderByClause .= " ORDER BY ";
    }

    private function appendLimitClauseToSQL(int $limit): void
    {
        $this->appendSQL(" LIMIT $limit");
    }

    private function appendOffsetClauseToSQL(int $offset): void
    {
        $this->appendSQL(" OFFSET $offset");
    }

    private function prepareSelectStatementWithFetchRequest(FetchRequest $request): void
    {
        $this->selectList = "SELECT ";
        if ($request->resultType === FetchRequestResultType::countResultType) {
            $this->keyValueOperator ??= KeyValueOperator::countKeyValueOperator;
            $this->selectList .= strtoupper($this->keyValueOperator);
            $this->selectList .= "(";
        }
        if ($this->useDistinct) {
            $this->selectList .= "DISTINCT ";
        }
        $this->appendSelectListToSQLForRequest($request);
        if ($request->resultType === FetchRequestResultType::countResultType) {
            $this->selectList .= ")";
        }
    }

    private function appendSelectListToSQLForRequest(FetchRequest $request): void
    {
        $entity = $this->entity;
        /** @var Set<string> $columnNames */
        $columnNames = new Set();
        $hasGroupBy = !($request->propertiesToGroupBy ?? new ArrayClass())->isEmpty;
        if ($this->keyValueOperator === KeyValueOperator::countKeyValueOperator) {
            $columnNames->insert("$this->tableReference.{$entity->primaryKey->columnName}");
        }
        $appendBaseColumns = !$hasGroupBy && !$this->isSubquery && !$request->returnsObjectsAsFaults && ($request->resultType !== FetchRequestResultType::countResultType || $this->keyValueOperator !== KeyValueOperator::countKeyValueOperator);
        if ($appendBaseColumns) {
            if ($request->resultType !== FetchRequestResultType::countResultType) {
                /** @var ArrayClass<SQLColumn> $entityColumns */
                $entityColumns = new ArrayClass([$entity->primaryKey]);
                if (!$entity->entityDescription->isPersistentHistoryEntity) {
                    $entityColumns->appendContentsOf([$entity->entityKey, $entity->optLockKey]);
                }
                $columnNames->formUnion($entityColumns->map(fn(SQLColumn $column): string => "$this->tableReference.$column->columnName"));
            }
            if ($request->includesPropertyValues) {
                $columnNames->formUnion($entity->byMappingByCompositeNameAssociationTable->values->flatMap(fn(Dictionary $dictionary): ArrayClass => $dictionary->values->map(fn(SQLAttribute $attribute): string => "$this->tableReference.$attribute->name")));
            }
        }
        $appendBaseColumns = $this->keyValueOperator !== KeyValueOperator::countKeyValueOperator && $request->includesPropertyValues;
        if ($appendBaseColumns) {
            if (!$hasGroupBy) {
                $columnNames->formUnion($request->serialization->keys->compactMap(function (string $key) use ($entity): ?string {
                    $property = $entity->propertiesByName[$key];
                    if ($property instanceof SQLAttribute && !$property->isTransient && !$property->isCompositeAttribute) {
                        if ($property->isDerivedAttribute && $property->isRuntimeOnly && ($expression = $property->derivationExpression)) {
                            return "{$this->buildDerivationExpression($expression)} AS $property->name";
                        }
                        return "$this->tableReference.$property->name";
                    }
                    return null;
                }));
            }
            if ($propertiesToFetch = $request->propertiesToFetch) {
                if ($expressionDescriptions = $propertiesToFetch->filter(fn(PropertyDescription|string $property): bool => $property instanceof ExpressionDescription)) {
                    $columnNames->formUnion($expressionDescriptions->map(fn(ExpressionDescription $expressionDescription): string => "{$this->buildExpression($expressionDescription->expression ?? fatal_error("ExpressionDescription \"$expressionDescription->name\" has no expression"))} AS $expressionDescription->name"));
                }
                /** @var ArrayClass<string> $keypathStrings */
                $keypathStrings = $propertiesToFetch->filter(fn(PropertyDescription|string $property): bool => is_string($property) && str_contains($property, "."));
                $columnNames->formUnion($keypathStrings->map(fn(string $keypath): string => $this->buildKeyPathExpression(Expression::expressionForKeyPath($keypath)) . " AS " . str_replace(".", "_", $keypath)));
                if ($hasGroupBy) {
                    $columnNames->formUnion($propertiesToFetch->compactMap(function (PropertyDescription|string $property) use ($entity): ?string {
                        if ($property instanceof ExpressionDescription || (is_string($property) && str_contains($property, "."))) {
                            return null;
                        }
                        $keypath = $property instanceof PropertyDescription ? $property->name : $property;
                        $sqlProperty = $entity->propertiesByName[$keypath];
                        if ($sqlProperty instanceof SQLAttribute && !$sqlProperty->isTransient && !$sqlProperty->isCompositeAttribute) {
                            return "$this->tableReference.$sqlProperty->columnName";
                        }
                        return null;
                    }));
                }
            }
        }
        if ($columnNames->isEmpty) {
            $columnNames->insert("$this->tableReference.{$entity->primaryKey->columnName}");
        }
        $columnNames->forEach(fn(string $columnName) => $this->selectedColumnsMap[$columnName] = true);
        $this->selectList .= $columnNames->join(", ");
    }

    private function prepareJoinStatementsForPredicateAndRelationships(): void
    {
        $raisesForNotApplicableKeys = $this->raisesForNotApplicableKeys;
        $this->raisesForNotApplicableKeys = false;
        $expressions = $this->keyPathExpressionsForFetchRequestSerialization();
        if (($predicate = $this->request->predicate) && $this->predicateTraversesRelationships($predicate)) {
            $expressions->formUnion($this->keyPathExpressionsForFetchRequestPredicate());
        }
        foreach ($this->request->sortDescriptors ?? [] as $descriptor) {
            if ($this->keyPathTraversesRelationship($descriptor->key)) {
                $expressions->insert(Expression::expressionForKeyPath($descriptor->key));
            }
        }
        $expressions->formUnion($this->keyPathExpressionsForFetchRequestDerivations());
        foreach ($expressions as $expression) {
            $this->appendJoinsForRelationships($this->relationshipsFromKeyPathExpression($expression));
        }
        /** @var Set<string> $relationshipKeypaths */
        $relationshipKeypaths = new Set();
        foreach ($this->request->propertiesToFetch ?? [] as $property) {
            if (is_string($property) && str_contains($property, ".")) {
                $relationshipKeypaths->insert($property);
            }
        }
        foreach ($this->request->propertiesToGroupBy ?? [] as $property) {
            $keypath = $property instanceof PropertyDescription ? $property->name : $property;
            if (str_contains($keypath, ".")) {
                $relationshipKeypaths->insert($keypath);
            }
        }
        foreach ($relationshipKeypaths as $keypath) {
            $parts = explode(".", $keypath);
            $alias = $this->tableReference;
            for ($i = 0; $i < count($parts) - 1; $i++) {
                $alias .= "_$parts[$i]";
                $this->processedColumnAliasesMap[$alias] = true;
            }
            $this->appendJoinsForRelationships($this->relationshipsFromKeyPathExpression(Expression::expressionForKeyPath($keypath)));
        }
        $this->raisesForNotApplicableKeys = $raisesForNotApplicableKeys;
    }

    private function predicateTraversesRelationships(Predicate $predicate): bool
    {
        if ($predicate instanceof ComparisonPredicate) {
            if ($predicate->comparisonPredicateModifier !== ComparisonPredicateModifier::direct) {
                return false;
            }
            $analyser = new SQLPredicateAnalyser();
            $predicate->leftExpression->accept($analyser, PredicateVisitorFlags::all);
            foreach ($analyser->keyPathExpressions as $keyPathExpression) {
                if ($keyPathExpression->operand instanceof SubqueryExpression) {
                    return false;
                }
                $keyPath = $keyPathExpression->description;
                if ($this->keyPathTraversesRelationship($keyPath)) {
                    return true;
                }
            }
        } elseif ($predicate instanceof CompoundPredicate) {
            foreach ($predicate->subpredicates as $subpredicate) {
                if ($this->predicateTraversesRelationships($subpredicate)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function keyPathTraversesRelationship(string $keyPath): bool
    {
        return array_any(explode(".", $keyPath), fn($component) => $this->entity->entityDescription->relationshipsByName->offsetExists($component));
    }

    private function keyPathTraversesToMany(string $keyPath): bool
    {
        $entity = $this->entity->entityDescription;
        foreach (explode(".", $keyPath) as $component) {
            $relationship = $entity->relationshipsByName[$component];
            if (!$relationship instanceof RelationshipDescription) {
                return false;
            }
            if ($relationship->isToMany) {
                return true;
            }
            $entity = $relationship->destinationEntity;
        }
        return false;
    }

    private function requiresPaginationSubquery(FetchRequest $request): bool
    {
        if (!$request->fetchLimit && !$request->fetchOffset) {
            return false;
        }
        if ($request->resultType === FetchRequestResultType::countResultType) {
            return false;
        }
        if (!($request->propertiesToGroupBy ?? new ArrayClass())->isEmpty) {
            return false;
        }
        return $request->needsDistinct || $this->queryHasRowMultiplyingJoin($request);
    }

    private function queryHasRowMultiplyingJoin(FetchRequest $request): bool
    {
        if (($predicate = $request->predicate) && $this->predicateTraversesRelationships($predicate) && $this->keyPathExpressionsForFetchRequestPredicate()->contains(fn(Expression $expression): bool => $this->keyPathTraversesToMany($expression->description))) {
            return true;
        }
        return $request->sortDescriptors?->contains(fn(SortDescriptor $descriptor): bool => $this->keyPathTraversesToMany($descriptor->key)) ?? false;
    }

    private function addJoinForRelationship(SQLRelationship $relationship, string $parentTableAlias, string $joinedTableAlias): void
    {
        if ($relationship instanceof SQLToOne) {
            $this->addJoinForToOneRelationship($relationship, $parentTableAlias, $joinedTableAlias);
        } elseif ($relationship instanceof SQLToMany) {
            $this->addJoinForToManyRelationship($relationship, $parentTableAlias, $joinedTableAlias);
        } elseif ($relationship instanceof SQLManyToMany) {
            $this->addJoinForManyToManyRelationship($relationship, $parentTableAlias, $joinedTableAlias);
        }
    }

    private function addJoinForToOneRelationship(SQLToOne $toOne, string $sourcePath = "", string $destinationPath = ""): void
    {
        $sourceEntity = $toOne->entity;
        $inverseRelationship = $toOne->inverseRelationship;
        $destinationEntity = $toOne->destinationEntity;
        $columnName = $inverseRelationship instanceof SQLToOne ? $inverseRelationship->foreignKey->columnName : $destinationEntity->primaryKey->columnName;
        if ($sourcePath === "") {
            $sourcePath = $sourceEntity->tableName;
        }
        if ($destinationPath === "") {
            $destinationPath = "{$sourceEntity->tableName}_$toOne->name";
        }
        if ($this->joinedAliasesMap[$destinationPath]) {
            return;
        }
        $this->joinedAliasesMap[$destinationPath] = true;
        $this->appendJoinClauseToSQL();
        $this->joinClause .= "`$destinationEntity->tableName` AS $destinationPath ON $destinationPath.$columnName = ";
        $this->joinClause .= $inverseRelationship instanceof SQLToOne ? "$sourcePath.{$sourceEntity->primaryKey->columnName}" : "$sourcePath.{$toOne->foreignKey->columnName}";
        if (!$sourceEntity->entityDescription->isPersistentHistoryEntity) {
            $this->appendJoinDestinationEntity($destinationEntity, $destinationPath);
        }
    }

    private function addJoinForToManyRelationship(SQLToMany $toMany, string $sourcePath = "", string $destinationPath = ""): void
    {
        $sourceEntity = $toMany->entity;
        $inverseToOne = $toMany->inverseToOne;
        if ($sourcePath === "") {
            $sourcePath = $sourceEntity->tableName;
        }
        if ($destinationPath === "") {
            $destinationPath = "{$sourceEntity->tableName}_$toMany->name";
        }
        if ($this->joinedAliasesMap[$destinationPath]) {
            return;
        }
        $this->joinedAliasesMap[$destinationPath] = true;
        $destinationEntity = $toMany->destinationEntity;
        $this->appendJoinClauseToSQL();
        $this->joinClause .= "`$destinationEntity->tableName` AS $destinationPath ON $destinationPath.{$inverseToOne->foreignKey->columnName} = $sourcePath.{$sourceEntity->primaryKey->columnName}";
        if (!$sourceEntity->entityDescription->isPersistentHistoryEntity) {
            $this->appendJoinDestinationEntity($destinationEntity, $destinationPath);
        }
    }

    private function addJoinForManyToManyRelationship(SQLManyToMany $manyToMany, string $sourcePath = "", string $destinationPath = ""): void
    {
        $correlationTableName = $manyToMany->correlationTableName;
        $inverseManyToMany = $manyToMany->inverseManyToMany;
        $sourceEntity = $inverseManyToMany->destinationEntity;
        if ($sourcePath === "") {
            $sourcePath = $sourceEntity->tableName;
        }
        $correlationTableAlias = "{$sourcePath}_$correlationTableName";
        if (!$this->joinedAliasesMap[$correlationTableAlias]) {
            $this->joinedAliasesMap[$correlationTableAlias] = true;
            $this->appendJoinClauseToSQL();
            $this->joinClause .= "`$correlationTableName` AS $correlationTableAlias ON $correlationTableAlias.$manyToMany->inverseColumnName = $sourcePath.{$sourceEntity->primaryKey->columnName}";
        }
        $destinationEntity = $manyToMany->destinationEntity;
        if ($destinationPath !== "" && !$this->joinedAliasesMap[$destinationPath]) {
            $this->joinedAliasesMap[$destinationPath] = true;
            $this->appendJoinClauseToSQL();
            $this->joinClause .= "`$destinationEntity->tableName` AS $destinationPath ON $correlationTableAlias.$manyToMany->columnName = $destinationPath.{$destinationEntity->primaryKey->columnName}";
            $this->appendJoinDestinationEntity($destinationEntity, $destinationPath);
        }
    }

    private function appendJoinDestinationEntity(SQLEntity $destinationEntity, string $destinationPath): void
    {
        if ($destinationPath === "" || !($names = $this->discriminatedEntityNames($destinationEntity->entityDescription, true)) || $names->isEmpty) {
            return;
        }
        $this->joinClause .= " AND $destinationPath.{$destinationEntity->entityKey->columnName} IN ({$names->map(fn(string $name): string => "'$name'")->join(", ")})";
    }

    /**
     * @return ArrayClass<string>
     */
    private function generateColumnNames(SQLEntity $currentEntity, string $joinedTableAlias, ?Dictionary $nestedSerialization): ArrayClass
    {
        $columnNames = $currentEntity->columnsToFetch->map(fn(SQLColumn $column): string => "$joinedTableAlias.$column->columnName AS {$joinedTableAlias}_$column->columnName");
        if ($nestedSerialization instanceof Dictionary) {
            $serialization = clone $nestedSerialization;
            $serializationKeys = $serialization->keys->filter(function (string $key) use ($currentEntity): bool {
                /** @var SQLProperty $property */
                $property = $currentEntity->propertiesByName[$key] ?? fatal_error("{$currentEntity->entityDescription->name} does not contains a property named \"$key\"");
                return !$property->isTransient;
            });
            if (!$serializationKeys->containsElement($currentEntity->primaryKey->columnName)) {
                $serializationKeys->insertAt($currentEntity->primaryKey->columnName, 0);
            }
            if (!$currentEntity->entityDescription->isPersistentHistoryEntity) {
                if (!$serializationKeys->containsElement($currentEntity->entityKey->columnName)) {
                    $serializationKeys->insertAt($currentEntity->entityKey->columnName, 1);
                }
                if (!$serializationKeys->containsElement($currentEntity->optLockKey->columnName)) {
                    $serializationKeys->insertAt($currentEntity->optLockKey->columnName, 2);
                }
            }
            /** @var ArrayClass<string> $columnNames */
            $columnNames = $serializationKeys->compactMap(function (string $key) use ($currentEntity, $joinedTableAlias): ?string {
                /** @var SQLProperty|null $property */
                $property = $currentEntity->propertiesByName[$key];
                if ($property instanceof SQLEntityKey || $property instanceof SQLPrimaryKey || $property instanceof SQLOptLockKey) {
                    return "$joinedTableAlias.$property->columnName AS {$joinedTableAlias}_$property->columnName";
                }
                if ($property instanceof SQLAttribute) {
                    if ($property->isRuntimeOnly && ($expression = $property->derivationExpression)) {
                        $backupEntity = $this->entity;
                        $backupTableReference = $this->tableReference;
                        $this->entity = $currentEntity;
                        $this->tableReference = $joinedTableAlias;
                        $result = $this->buildDerivationExpression($expression, $joinedTableAlias);
                        $this->entity = $backupEntity;
                        $this->tableReference = $backupTableReference;
                        return "$result AS {$joinedTableAlias}_$property->columnName";
                    }
                    if ($property->isCompositeAttribute) {
                        return null;
                    }
                    return "$joinedTableAlias.$property->columnName AS {$joinedTableAlias}_$property->columnName";
                }
                return null;
            });
            // A composite has no column of its own: it is read through its elements' columns, aliased as columnsToFetch aliases them, so the row reader can nest them back under the composite.
            $columnNames->appendContentsOf($serializationKeys->flatMap(fn(string $key): ArrayClass => $currentEntity->byMappingByCompositeNameAssociationTable[$key]?->values?->map(fn(SQLAttribute $attribute): string => "$joinedTableAlias.$attribute->columnName AS {$joinedTableAlias}_$attribute->columnName") ?? new ArrayClass()));
        }
        return $columnNames;
    }

    /**
     * @param ArrayClass<string> $columnNames
     */
    private function appendUniqueColumnsToSelectList(ArrayClass $columnNames): void
    {
        if ($columnNames->isEmpty) {
            return;
        }
        $columnsToCheck = clone $columnNames;
        foreach ($columnsToCheck as $columnName) {
            if ($this->selectedColumnsMap[$columnName]) {
                $columnNames->remove($columnName);
                if (str_contains($columnName, "?")) {
                    $this->arguments->popFirst();
                }
            } else {
                $this->selectedColumnsMap[$columnName] = true;
            }
        }
        if (!$columnNames->isEmpty) {
            $this->selectList .= ", ";
            $this->selectList .= $columnNames->join(", ");
        }
    }

    /**
     * @param ArrayClass<SQLRelationship> $relationships
     */
    private function appendJoinsForRelationships(ArrayClass $relationships): void
    {
        $parentTableAlias = $this->tableReference;
        $aliasPathAccumulator = $this->tableReference;
        $currentSerialization = $this->request->serialization;
        foreach ($relationships as $relationship) {
            $name = $relationship->name;
            $joinedTableAlias = "{$aliasPathAccumulator}_$name";
            $this->addJoinForRelationship($relationship, $parentTableAlias, $joinedTableAlias);
            $currentEntity = $relationship->destinationEntity;
            if (!$this->isSubquery && $this->request->resultType !== FetchRequestResultType::countResultType) {
                /** @var Dictionary<mixed>|null $nestedSerialization */
                $nestedSerialization = $currentSerialization[$name];
                if (!$this->processedColumnAliasesMap[$joinedTableAlias]) {
                    $this->processedColumnAliasesMap[$joinedTableAlias] = true;
                    $this->appendUniqueColumnsToSelectList($this->generateColumnNames($currentEntity, $joinedTableAlias, $nestedSerialization));
                }
                if ($nestedSerialization instanceof Dictionary) {
                    $currentSerialization = clone $nestedSerialization;
                }
            }
            $parentTableAlias = $joinedTableAlias;
            $aliasPathAccumulator .= "_$name";
        }
    }

    /**
     * @param Dictionary<mixed>|null $serialization
     * @param string|null $parent
     * @param EntityDescription|null $entity
     * @return Set<Expression>
     */
    private function keyPathExpressionsForFetchRequestSerialization(?Dictionary $serialization = null, ?string $parent = null, ?EntityDescription $entity = null): Set
    {
        /** @var Set<Expression> $expressions */
        $expressions = new Set();
        if ($parent !== null) {
            $parent = "$parent.";
        }
        $request = $this->request;
        $entity ??= $request->entity;
        assert($entity instanceof EntityDescription);
        $serialization ??= $request->serialization;
        foreach ($serialization as $key => $value) {
            $property = $entity->propertiesByName[$key];
            if ($property instanceof RelationshipDescription) {
                /** @psalm-suppress PossiblyNullOperand */
                $current = $parent . $key;
                $expressions->insert(Expression::expressionForKeyPath($current));
                $expressions->formUnion($this->keyPathExpressionsForFetchRequestSerialization($value, $current, $property->destinationEntity));
            }
        }
        return $expressions;
    }

    /**
     * @param Dictionary<mixed>|null $serialization
     * @param string|null $parent
     * @param EntityDescription|null $entity
     * @return Set<Expression>
     */
    private function keyPathExpressionsForFetchRequestDerivations(?Dictionary $serialization = null, ?string $parent = null, ?EntityDescription $entity = null): Set
    {
        /** @var Set<Expression> $expressions */
        $expressions = new Set();
        if (!$this->request->includesPropertyValues || $this->request->resultType === FetchRequestResultType::countResultType) {
            return $expressions;
        }
        $entity ??= $this->request->entity;
        assert($entity instanceof EntityDescription);
        $serialization ??= $this->request->serialization;
        $prefix = $parent === null ? "" : "$parent.";
        foreach ($serialization as $key => $value) {
            $property = $entity->propertiesByName[$key];
            if ($property instanceof RelationshipDescription) {
                $expressions->formUnion($this->keyPathExpressionsForFetchRequestDerivations($value, $prefix . $key, $property->destinationEntity));
                continue;
            }
            if (!$property instanceof DerivedAttributeDescription || $property->isTransient) {
                continue;
            }
            $derivationExpression = $property->derivationExpression;
            if (!$derivationExpression instanceof Expression) {
                continue;
            }
            $compatibility = new DerivationSchemaCompatibility($derivationExpression);
            // A traversal reads a column through the join that defines its alias, so it needs one emitted here. An aggregate becomes a correlated subquery carrying its own FROM, and joining its relationship as well as multiplies the rows the outer query carries while the subquery is re-evaluated over each one.
            if (!$compatibility->usesKeyValueCoding || $compatibility->usesKeyValueOperator) {
                continue;
            }
            foreach ($compatibility->analyser->keyPathExpressions as $keyPathExpression) {
                $description = $keyPathExpression->description;
                if (!str_contains($description, ".")) {
                    continue;
                }
                $expressions->insert(Expression::expressionForKeyPath($prefix . $description));
            }
        }
        return $expressions;
    }

    /**
     * @param Predicate|null $predicate
     * @return Set<Expression>
     */
    private function keyPathExpressionsForFetchRequestPredicate(?Predicate $predicate = null): Set
    {
        /** @var Set<Expression> $expressions */
        $expressions = new Set();
        $predicate ??= $this->request->predicate;
        if ($predicate instanceof ComparisonPredicate) {
            $analyser = new SQLPredicateAnalyser();
            $predicate->leftExpression->accept($analyser, PredicateVisitorFlags::all);
            if (!$analyser->keyPathExpressions->isEmpty) {
                $expressions->formUnion($analyser->keyPathExpressions);
            }
            $analyser = new SQLPredicateAnalyser();
            $predicate->rightExpression->accept($analyser, PredicateVisitorFlags::all);
            if (!$analyser->keyPathExpressions->isEmpty) {
                $expressions->formUnion($analyser->keyPathExpressions);
            }
        } elseif ($predicate instanceof CompoundPredicate) {
            foreach ($predicate->subpredicates as $subpredicate) {
                $expressions->formUnion($this->keyPathExpressionsForFetchRequestPredicate($subpredicate));
            }
        }
        return $expressions;
    }

    /**
     * @param Expression $expression
     * @param Closure(SQLProperty): bool|null $predicate
     * @return ArrayClass<SQLProperty>
     */
    private function propertiesFromKeyPathExpression(Expression $expression, ?Closure $predicate = null): ArrayClass
    {
        $predicate ??= fn(SQLProperty $property): bool => true;
        /** @var ArrayClass<SQLProperty> $properties */
        $properties = new ArrayClass();
        if ($expression->expressionType !== ExpressionType::keyPath) {
            return $properties;
        }
        if (new DerivationSchemaCompatibility($expression)->usesKeyValueOperator) {
            return $properties;
        }
        $entity = $this->entity;
        $keys = new Set(explode(".", $expression->description));
        foreach ($keys as $key) {
            $property = $entity->propertiesByName[$key];
            if ($property) {
                if ($property instanceof SQLAttribute && $property->isCompositeAttribute) {
                    if ($predicate($property)) {
                        $properties->append($entity->byMappingByCompositeNameAssociationTable->valueForKeyPath($expression->keyPath));
                    }
                    break;
                }
                if ($property instanceof SQLRelationship) {
                    $entity = $property->destinationEntity;
                }
                if ($predicate($property)) {
                    $properties->append($property);
                }
                continue;
            }
            if ($this->raisesForNotApplicableKeys) {
                fatal_error("{$entity->entityDescription->name} does not contains a property named \"$key\"");
            }
            break;
        }
        return $properties;
    }

    /**
     * @param Expression $expression
     * @return ArrayClass<SQLRelationship>
     */
    private function relationshipsFromKeyPathExpression(Expression $expression): ArrayClass
    {
        /** @var ArrayClass<SQLRelationship> */
        return $this->propertiesFromKeyPathExpression($expression, fn(SQLProperty $property): bool => $property instanceof SQLRelationship);
    }

    private function isNullExpression(Expression $expression): bool
    {
        return match ($expression->expressionType) {
            ExpressionType::constantValue => Nil::nil()->isEqual($expression->constantValue),
            ExpressionType::keyPath => Nil::nil()->isEqual(new Value((string)$expression)) ? fatal_error("Invalid argument: invalid expression $expression") : false,
            default => false
        };
    }

    private function isKeyPathExpression(Expression $expression): bool
    {
        return $expression->expressionType === ExpressionType::keyPath;
    }

    private function buildKeyPathExpression(Expression $expression, ?bool &$isDeterministic = true): string
    {
        $compatibility = new DerivationSchemaCompatibility($expression);
        if ($compatibility->usesKeyValueOperator) {
            // Correlated with the table as this query names it: inside a page's key subquery the root is renamed, and its bare name resolves against nothing.
            return $this->buildDerivedKeyPathExpression($expression, $this->tableReference, $isDeterministic);
        }
        $tableName = $this->tableReference;
        $keyPath = $tableName;
        $destination = $tableName;
        $description = $expression->description;
        $properties = $this->propertiesFromKeyPathExpression($expression);
        if ($properties->isEmpty && $this->isSubquery) {
            return new Set($compatibility->analyser->keyPathExpressions)->filter(fn(Expression $keyPathExpression): bool => str_contains($keyPathExpression->description, "."))->map(function (Expression $expression) use ($tableName): string {
                $keyPathComponents = components_from_key_path($expression->description);
                $propertyName = $keyPathComponents->remainderPath ?? $keyPathComponents->key;
                return "$tableName.$propertyName";
            })->join(", ");
        }
        $max = $properties->indexBefore($properties->endIndex);
        foreach ($properties as $idx => $property) {
            if ($property instanceof SQLPrimaryKey || $property instanceof SQLEntityKey || $property instanceof SQLAttribute || $property instanceof SQLForeignKey) {
                if ($property instanceof SQLAttribute && ($expression = $property->derivationExpression) && $property->isRuntimeOnly) {
                    return $this->buildDerivationExpression($expression, $destination, $isDeterministic);
                }
                $keyPath .= ".";
                $keyPath .= $property->columnName;
            }
            if ($property instanceof SQLRelationship) {
                $keyPath .= "_";
                $keyPath .= $property->name;
                $destination .= "_";
                $destination .= $property->name;
                if ($property instanceof SQLToOne && ($idx === $max)) {
                    $keyPath .= ".";
                    $keyPath .= $property->destinationEntity->primaryKey->columnName;
                }
            }
        }
        if ($this->raisesForNotApplicableKeys && $keyPath === $tableName) {
            fatal_error("Failed to generate an alias for entity \"$tableName\", invalid key path \"$description\"");
        }
        return $keyPath;
    }

    private function buildClauseWithSimplePredicate(ComparisonPredicate $predicate, string &$clause): void
    {
        $this->validateTransformableComparison($predicate);
        if ($predicate->predicateOperatorType == PredicateOperatorType::lessThan) {
            $this->prepareClauseWithSimplePredicate($predicate, $clause, PredicateOperatorSymbol::lessThan);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::lessThanOrEqualTo) {
            $this->prepareClauseWithSimplePredicate($predicate, $clause, PredicateOperatorSymbol::lessThanOrEqualTo);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::greaterThan) {
            $this->prepareClauseWithSimplePredicate($predicate, $clause, PredicateOperatorSymbol::greaterThan);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::greaterThanOrEqualTo) {
            $this->prepareClauseWithSimplePredicate($predicate, $clause, PredicateOperatorSymbol::greaterThanOrEqualTo);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::equalTo) {
            $this->prepareEqual($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::notEqualTo) {
            $this->prepareNotEqual($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::like) {
            $this->prepareLike($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::matches) {
            $this->prepareMatches($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::beginsWith) {
            $this->prepareBeginsWith($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::endsWith) {
            $this->prepareEndsWith($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::contains) {
            $this->prepareContains($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::in) {
            $this->prepareIn($predicate, $clause);
        } elseif ($predicate->predicateOperatorType == PredicateOperatorType::between) {
            $this->prepareBetween($predicate, $clause);
        }
    }

    private function validateTransformableComparison(ComparisonPredicate $predicate): void
    {
        if (($predicate->predicateOperatorType === PredicateOperatorType::equalTo || $predicate->predicateOperatorType === PredicateOperatorType::notEqualTo) && ($this->isNullExpression($predicate->leftExpression) || $this->isNullExpression($predicate->rightExpression))) {
            return;
        }
        $isTransformable = fn(SQLProperty $property): bool => $property instanceof SQLAttribute && $property->attributeDescription->type === AttributeType::transformable;
        foreach ([$predicate->leftExpression, $predicate->rightExpression] as $expression) {
            if ($attribute = $this->propertiesFromKeyPathExpression($expression, $isTransformable)->first) {
                fatal_error("Unsupported predicate for SQL generation: \"{$attribute->entity->entityDescription->name}.$attribute->name\" is transformable and can only be compared against nil; filter it in memory");
            }
        }
    }

    private function buildConstantValueExpression(Expression $expression, ArrayClass $arguments, string $prefix = "", string $suffix = "", bool $escapesWildcards = false): mixed
    {
        $constantValue = $expression->constantValue;
        if (is_string($constantValue)) {
            if ($escapesWildcards) {
                $constantValue = addcslashes($constantValue, "%_");
            }
        } elseif (is_bool($constantValue)) {
            $constantValue = (int)$constantValue;
        } elseif ($constantValue instanceof ManagedObject) {
            $constantValue = $constantValue->objectID;
        }
        $argument = $constantValue;
        if (is_string($argument) || $prefix || $suffix) {
            $argument = "$prefix$argument$suffix";
            if ($prefix || $suffix || str_contains($argument, "\%") || str_contains($argument, "\_")) {
                $constantValue = "?";
            }
        }
        $arguments->append($argument);
        return $constantValue;
    }

    private function buildComparisonExpression(Expression $expression, ArrayClass $arguments, string $prefix = "", string $suffix = "", bool $escapesWildcards = false): mixed
    {
        if ($expression->expressionType === ExpressionType::constantValue) {
            return $this->buildConstantValueExpression($expression, $arguments, $prefix, $suffix, $escapesWildcards);
        }
        return $this->buildExpression($expression);
    }

    private function prepareClauseWithSimplePredicate(ComparisonPredicate $predicate, string &$clause, string $operator, string $prefix = "", string $suffix = "", bool $escapesWildcards = false): void
    {
        /** @var ArrayClass<mixed> $arguments */
        $arguments = new ArrayClass();
        $left = $this->buildComparisonExpression($predicate->leftExpression, $arguments, $prefix, $suffix, $escapesWildcards);
        $right = $this->buildComparisonExpression($predicate->rightExpression, $arguments, $prefix, $suffix, $escapesWildcards);
        $numberOfArguments = $arguments->count;
        if ($numberOfArguments === 1) {
            $key = $arguments->first;
            if (is_string($key)) {
                $key = str_replace([$suffix, $prefix], "", $key);
            }
            if (is_equal($key, $right)) {
                $clause .= "$left $operator ?";
            } elseif (is_equal($key, $left)) {
                $clause .= "? $operator $right";
            } else {
                $clause .= "$left $operator $right";
            }
        } elseif ($numberOfArguments === 2) {
            $clause .= "? $operator ?";
        } else {
            $clause .= "$left $operator $right";
        }
        $this->arguments->appendContentsOf($arguments);
    }

    private function prepareIn(ComparisonPredicate $predicate, string &$clause): void
    {
        $leftExpression = $predicate->leftExpression;
        $rightExpression = $predicate->rightExpression;
        if ($rightExpression->expressionType === ExpressionType::subquery) {
            $clause .= "{$this->buildExpression($leftExpression)} IN ({$this->buildExpression($rightExpression)})";
            return;
        }
        $subqueryValues = $rightExpression->constantValue ?? $rightExpression->collection;
        $subqueryValues instanceof Sequence && !$subqueryValues->isEmpty ?: fatal_error(sprintf("invalid argument: the right expression of an IN operator must be an non-empty \"%s\", (%s)%s given", Sequence::class, typeof($subqueryValues), human_readable_value($subqueryValues)));
        $clause .= "{$this->buildExpression($leftExpression)} IN (" . ArrayClass::repeating("?", $subqueryValues->count)->join(", ") . ")";
        $this->arguments->appendContentsOf($subqueryValues->map(fn(mixed $element): mixed => $element instanceof Expression ? $element->constantValue : $element));
    }

    private function prepareBetween(ComparisonPredicate $predicate, string &$clause): void
    {
        $leftExpression = $predicate->leftExpression;
        $rightExpression = $predicate->rightExpression;
        $right = $rightExpression->constantValue ?? $rightExpression->collection;
        $right instanceof ArrayClass && $right->count === 2 ?: fatal_error(sprintf("invalid argument: the right expression of a BETWEEN operator must be a \"%s\" with exactly two elements, (%s)%s given", ArrayClass::class, typeof($right), human_readable_value($right)));
        $clause .= "({$this->buildExpression($leftExpression)} BETWEEN ? AND ?)";
        $this->arguments->appendContentsOf($right->map(fn(mixed $element): mixed => $element instanceof Expression ? $element->constantValue : $element));
    }

    private function prepareEqual(ComparisonPredicate $predicate, string &$clause): void
    {
        $operator = "=";
        if ($this->isNullExpression($predicate->leftExpression) || $this->isNullExpression($predicate->rightExpression)) {
            $operator = "IS";
            $predicate = $this->nullOnTheRight($predicate);
        }
        $this->prepareClauseWithSimplePredicate($predicate, $clause, $operator);
    }

    private function prepareNotEqual(ComparisonPredicate $predicate, string &$clause): void
    {
        $operator = "<>";
        if ($this->isNullExpression($predicate->rightExpression) || $this->isNullExpression($predicate->leftExpression)) {
            $operator = "IS NOT";
            $predicate = $this->nullOnTheRight($predicate);
        }
        $this->prepareClauseWithSimplePredicate($predicate, $clause, $operator);
    }

    private function nullOnTheRight(ComparisonPredicate $predicate): ComparisonPredicate
    {
        if (!$this->isNullExpression($predicate->leftExpression) || $this->isNullExpression($predicate->rightExpression)) {
            return $predicate;
        }
        return new ComparisonPredicate($predicate->rightExpression, $predicate->leftExpression, $predicate->predicateOperatorType, $predicate->comparisonPredicateModifier, $predicate->options);
    }

    private function prepareLike(ComparisonPredicate $predicate, string &$clause): void
    {
        $operator = "LIKE";
        if (!($predicate->options & ComparisonPredicateOptions::caseInsensitive)) {
            $operator .= " BINARY";
        }
        $this->prepareClauseWithSimplePredicate($predicate, $clause, $operator, escapesWildcards: true);
    }

    private function prepareMatches(ComparisonPredicate $predicate, string &$clause): void
    {
        $operator = "REGEXP";
        if (!($predicate->options & ComparisonPredicateOptions::caseInsensitive)) {
            $operator .= " BINARY";
        }
        $this->prepareClauseWithSimplePredicate($predicate, $clause, $operator);
    }

    private function prepareBeginsWith(ComparisonPredicate $predicate, string &$clause): void
    {
        if ($predicate->options & ComparisonPredicateOptions::caseInsensitive) {
            $this->prepareClauseWithSimplePredicate($predicate, $clause, "LIKE", "", "%", escapesWildcards: true);
            return;
        }
        // Case-sensitive prefix search. A bare "LIKE BINARY 'prefix%'" cannot use an index built on a case-insensitive collation (byte order differs from the index order), forcing a full scan. Pair it with a companion case-insensitive "LIKE 'prefix%'" term: the optimizer range-scans the index via the (superset) ci term, then the "LIKE BINARY" term refilters to the exact case-sensitive result. The result set is unchanged; the AND only narrows, so this is safe regardless of the chosen plan.
        $clause .= "(";
        $this->prepareClauseWithSimplePredicate($predicate, $clause, "LIKE", "", "%", escapesWildcards: true);
        $clause .= " AND ";
        $this->prepareClauseWithSimplePredicate($predicate, $clause, "LIKE BINARY", "", "%", escapesWildcards: true);
        $clause .= ")";
    }

    private function prepareEndsWith(ComparisonPredicate $predicate, string &$clause): void
    {
        $operator = "LIKE";
        if (!($predicate->options & ComparisonPredicateOptions::caseInsensitive)) {
            $operator .= " BINARY";
        }
        $this->prepareClauseWithSimplePredicate($predicate, $clause, $operator, "%", escapesWildcards: true);
    }

    private function prepareContains(ComparisonPredicate $predicate, string &$clause): void
    {
        $operator = "LIKE";
        if (!($predicate->options & ComparisonPredicateOptions::caseInsensitive)) {
            $operator .= " BINARY";
        }
        $this->prepareClauseWithSimplePredicate($predicate, $clause, $operator, "%", "%", escapesWildcards: true);
    }

    /**
     * Appends the SQL condition for a predicate to the clause under construction.
     *
     * A constant predicate (`TRUEPREDICATE` / `FALSEPREDICATE`) has no key path to compare and
     * translates to a literal condition, which is what lets it compose inside a compound predicate:
     * `FALSEPREDICATE` AND-folded into a fetch yields no rows. Emitting nothing for it would drop the
     * condition from the `WHERE` clause and widen the result set instead of narrowing it.
     *
     * An unsupported predicate is a programming error rather than an empty condition, for the same
     * reason: silently omitting it would produce a query that returns more than the caller asked for.
     */
    private function preparePredicate(Predicate $predicate, string &$clause): void
    {
        if ($predicate instanceof CompoundPredicate) {
            $this->prepareCompoundPredicate($predicate, $clause);
        } elseif ($predicate instanceof ComparisonPredicate) {
            $this->prepareComparisonPredicate($predicate, $clause);
        } elseif ($predicate instanceof TruePredicate || $predicate instanceof FalsePredicate) {
            $this->prepareConstantPredicate($predicate, $clause);
        } else {
            fatal_error("Unsupported predicate for SQL generation: $predicate");
        }
    }

    /**
     * Appends the literal condition a constant predicate translates to.
     *
     * The condition is expressed over constants rather than emitted as a bare `TRUE`/`FALSE`
     * keyword so it remains a valid operand wherever a comparison would appear.
     */
    private function prepareConstantPredicate(TruePredicate|FalsePredicate $predicate, string &$clause): void
    {
        $clause .= $predicate instanceof TruePredicate ? "1 = 1" : "1 = 0";
    }

    private function prepareCompoundPredicate(CompoundPredicate $predicate, string &$clause): void
    {
        $subpredicates = $predicate->subpredicates;
        $max = $subpredicates->indexBefore($subpredicates->endIndex);
        $type = $predicate->compoundPredicateType;
        if ($type === CompoundPredicateLogicalType::not) {
            $clause .= "NOT ";
        }
        if ($max) {
            $clause .= "(";
        }
        foreach ($subpredicates as $idx => $subpredicate) {
            $this->preparePredicate($subpredicate, $clause);
            if ($idx < $max) {
                if ($type === CompoundPredicateLogicalType::and) {
                    $clause .= " AND ";
                } elseif ($type === CompoundPredicateLogicalType::or) {
                    $clause .= " OR ";
                }
            }
        }
        if ($max) {
            $clause .= ")";
        }
    }

    private function prepareComparisonPredicate(ComparisonPredicate $predicate, string &$clause): void
    {
        if ($predicate->comparisonPredicateModifier !== ComparisonPredicateModifier::direct) {
            if ($this->isKeyPathExpression($predicate->leftExpression) || $this->isKeyPathExpression($predicate->rightExpression)) {
                $this->buildClauseWithSelectPredicate($predicate, $clause);
                return;
            }
            fatal_error("Invalid argument: invalid predicate $predicate");
        }
        $leftExpression = $predicate->leftExpression;
        $isSubquery = $leftExpression->expressionType === ExpressionType::subquery || ($this->isKeyPathExpression($leftExpression) && $leftExpression->operand instanceof SubqueryExpression);
        if ($isSubquery) {
            $isCountGreaterThanZero = $predicate->predicateOperatorType === PredicateOperatorType::greaterThan && $predicate->rightExpression->constantValue === 0;
            if ($isCountGreaterThanZero) {
                $isDeterministic = true;
                $subquerySql = $this->buildSubqueryExpression($leftExpression, $isDeterministic, true);
                $clause .= "EXISTS ($subquerySql)";
                return;
            }
        }
        $this->buildClauseWithSimplePredicate($predicate, $clause);
    }

    private function buildClauseWithSelectPredicate(ComparisonPredicate $predicate, string &$clause): void
    {
        $expressions = new ArrayClass([$predicate->leftExpression, $predicate->rightExpression]);
        $leftExpression = $expressions->first(fn(Expression $expression): bool => $this->isKeyPathExpression($expression)) ?? fatal_error("Select predicate must contain a key path expression");
        $rightExpression = ($leftExpression === $predicate->leftExpression) ? $predicate->rightExpression : $predicate->leftExpression;
        $keyPathComponents = components_from_key_path($leftExpression->description);
        $relationship = $this->entity->propertiesByName[$keyPathComponents->key];
        $remainderPath = $keyPathComponents->remainderPath;
        if ($relationship instanceof SQLToOne && $remainderPath !== null) {
            $innerPredicate = new ComparisonPredicate(Expression::expressionForKeyPath($remainderPath), $rightExpression, $predicate->predicateOperatorType, $predicate->comparisonPredicateModifier, $predicate->options);
            $clause .= $this->buildToOneSubquery($relationship, $innerPredicate);
            return;
        }
        if (!$relationship instanceof SQLToMany && !$relationship instanceof SQLManyToMany) {
            fatal_error("Unable to resolve relationship from key path \"$leftExpression->description\"");
        }
        $propertyName = $remainderPath ?? $keyPathComponents->key;
        $innerPredicate = new ComparisonPredicate(Expression::expressionForKeyPath($propertyName), $rightExpression, $predicate->predicateOperatorType);
        $clause .= match ($predicate->comparisonPredicateModifier) {
            ComparisonPredicateModifier::any => $this->buildAnySubquery($relationship, $innerPredicate),
            ComparisonPredicateModifier::all => $this->buildAllSubquery($relationship, $propertyName, $rightExpression),
            ComparisonPredicateModifier::direct => $this->buildDirectSubquery($relationship, $this->buildKeyPathExpression($leftExpression), $innerPredicate),
        };
    }

    private function buildAnySubquery(SQLToMany|SQLManyToMany $relationship, ComparisonPredicate $innerPredicate): string
    {
        $alias = $this->aliasGenerator->generateTableAlias();
        return "EXISTS " . $this->buildCorrelatedSubqueryString($this->createSubQueryGenerator($relationship, null, $this->entity->primaryKey->columnName, $alias, $innerPredicate), $relationship, $this->tableReference, $alias, true);
    }

    private function buildAllSubquery(SQLToMany|SQLManyToMany $relationship, string $propertyName, Expression $rightExpression): string
    {
        $existsAlias = $this->aliasGenerator->generateTableAlias();
        $notExistsAlias = $this->aliasGenerator->generateTableAlias();
        $outerAlias = $this->tableReference;
        return "EXISTS " . $this->buildCorrelatedSubqueryString($this->createSubQueryGenerator($relationship, null, $this->entity->primaryKey->columnName, $existsAlias), $relationship, $outerAlias, $existsAlias, true) . " AND NOT EXISTS " . $this->buildCorrelatedSubqueryString($this->createSubQueryGenerator($relationship, null, $this->entity->primaryKey->columnName, $notExistsAlias, new ComparisonPredicate(Expression::expressionForKeyPath($propertyName), $rightExpression, PredicateOperatorType::notEqualTo)), $relationship, $outerAlias, $notExistsAlias, true);
    }

    private function buildDirectSubquery(SQLToMany|SQLManyToMany $relationship, string $keyPath, ComparisonPredicate $innerPredicate): string
    {
        $alias = $this->aliasGenerator->generateTableAlias();
        return "$keyPath = " . $this->buildCorrelatedSubqueryString($this->createSubQueryGenerator($relationship, null, $this->entity->primaryKey->columnName, $alias, $innerPredicate), $relationship, $this->entity->tableName, $alias, true);
    }

    private function buildToOneSubquery(SQLToOne $relationship, ComparisonPredicate $innerPredicate): string
    {
        $statement = $this->createSubQueryGenerator($relationship, null, $relationship->destinationEntity->primaryKey->columnName, $this->aliasGenerator->generateTableAlias(), $innerPredicate)->statement ?? fatal_error("Unable to build the subquery for \"$relationship->name\"");
        $this->arguments->appendContentsOf($statement->arguments);
        return "$this->tableReference.{$relationship->foreignKey->columnName} IN ($statement->string)";
    }

    /**
     * @return array{0: SQLToMany|SQLManyToMany, 1: string, 2: string}
     */
    private function parseAndValidateKVCExpression(Expression $expression): array
    {
        [$keyPathToCollection, $collectionOperator, $keyPathToProperty] = kvc_components((string)$expression);
        $keyPathToCollection && $collectionOperator ?: fatal_error("Invalid argument: invalid expression $expression");
        /** @var SQLToMany|SQLManyToMany $relationship */
        $relationship = $this->entity->propertiesByName[$keyPathToCollection] ?? fatal_error("Invalid argument: invalid key path \"$keyPathToCollection\" for entity $this->entity");
        $relationship instanceof SQLToMany || $relationship instanceof SQLManyToMany ?: fatal_error("Invalid argument: invalid key path \"$keyPathToCollection\" for entity $this->entity");
        $hasProperty = (bool)$keyPathToProperty;
        $isCount = $collectionOperator === KeyValueOperator::countKeyValueOperator;
        $isCount !== $hasProperty ?: fatal_error("Invalid expression \"$expression\"");
        return [$relationship, $collectionOperator, $keyPathToProperty];
    }

    private function createSubQueryGenerator(SQLRelationship $relationship, ?string $keyValueOperator, ?string $keyPathToProperty, string $tableAlias, ?Predicate $predicate = null): SQLGenerator
    {
        $inverseRelationship = $relationship->inverseRelationship;
        /** @var ArrayClass<string|PropertyDescription> $propertiesToFetch */
        $propertiesToFetch = new ArrayClass();
        if ($relationship instanceof SQLManyToMany) {
            $propertiesToFetch->append($inverseRelationship->relationshipDescription);
        }
        if ($keyPathToProperty && $keyValueOperator !== KeyValueOperator::countKeyValueOperator) {
            $propertiesToFetch->append($keyPathToProperty);
        }
        /** @var SQLFetchRequestContext $requestContext */
        $requestContext = $this->requestContext;
        $managedObjectModel = $requestContext->sqlCore->persistentStoreCoordinator->managedObjectModel;
        /** @var EntityDescription $entityForFetchRequest */
        $entityForFetchRequest = $managedObjectModel->entitiesByName[$relationship->destinationEntity->entityDescription->name];
        $fetchRequest = new FetchRequest();
        $fetchRequest->entity = $entityForFetchRequest;
        $fetchRequest->predicate = $predicate;
        $fetchRequest->propertiesToFetch = $propertiesToFetch;
        if ($keyValueOperator) {
            $fetchRequest->resultType = FetchRequestResultType::countResultType;
        }
        $newContext = new SQLFetchRequestContext($fetchRequest, $requestContext->context, $requestContext->sqlCore);
        $generator = new SQLGenerator($newContext);
        $generator->isSubquery = true;
        $generator->aliasGenerator = new SQLAliasGenerator($this->aliasGenerator->nestingLevel + 1);
        $generator->tableAlias = $tableAlias;
        $generator->autoDistinct = false;
        $generator->raisesForNotApplicableKeys = false;
        $generator->keyValueOperator = $keyValueOperator;
        return $generator;
    }

    /**
     * Builds the inner page selector that resolves the LIMIT/OFFSET page as distinct primary keys of the root entity,
     * applying only the predicate and sort joins (prefetch joins are suppressed). The outer query then joins the
     * row-multiplying relationships against this page, hydrating every selected object graph in full.
     */
    private function buildPaginationKeySubquery(FetchRequest $request): SQLStatement
    {
        /** @var SQLFetchRequestContext $requestContext */
        $requestContext = $this->requestContext;
        $managedObjectModel = $requestContext->sqlCore->persistentStoreCoordinator->managedObjectModel;
        /** @var EntityDescription $entityForFetchRequest */
        $entityForFetchRequest = $managedObjectModel->entitiesByName[$request->entity?->name ?? $this->entity->entityDescription->name];
        $innerRequest = new FetchRequest();
        $innerRequest->entity = $entityForFetchRequest;
        $innerRequest->predicate = $request->predicate;
        // The primary key closes the order, unless the request already sorts by it in either direction. Without an ORDER BY the page is not a window of any sequence, and MariaDB splits the grouped subquery per outer row (split materialization), applying LIMIT and OFFSET to each object instead of to the result: the first page returned every object and the next ones none.
        /** @var ArrayClass<SortDescriptor> $sortDescriptors */
        $sortDescriptors = new ArrayClass($request->sortDescriptors ?? []);
        if (!$sortDescriptors->contains(fn(SortDescriptor $descriptor): bool => $descriptor->key === ManagedObjectObjectIDKey)) {
            $sortDescriptors->append(new SortDescriptor(ManagedObjectObjectIDKey, true));
        }
        $innerRequest->sortDescriptors = $sortDescriptors;
        $innerRequest->fetchLimit = $request->fetchLimit;
        $innerRequest->fetchOffset = $request->fetchOffset;
        $innerRequest->includesSubentities = $request->includesSubentities;
        $innerRequest->includesPropertyValues = false;
        $innerRequest->resultType = FetchRequestResultType::managedObjectIDResultType;
        $newContext = new SQLFetchRequestContext($innerRequest, $requestContext->context, $requestContext->sqlCore);
        $generator = new SQLGenerator($newContext);
        $generator->isSubquery = true;
        $generator->isPaginationKeySubquery = true;
        $generator->autoDistinct = false;
        $generator->raisesForNotApplicableKeys = false;
        $generator->aliasGenerator = new SQLAliasGenerator($this->aliasGenerator->nestingLevel + 1);
        $generator->tableAlias = $generator->aliasGenerator->generateTableAlias();
        return $generator->statement ?? fatal_error("Unable to build pagination key subquery");
    }

    /**
     * Wraps the paginated key selector in a derived table. MariaDB cannot evaluate LIMIT directly inside an IN
     * subquery, so the page of primary keys is re-selected from a materialized derived table. The wrapping SELECT is
     * produced by a dedicated generator (it FROM is the derived statement) rather than assembled by hand.
     */
    private function buildMaterialisedPaginationKeySubquery(FetchRequest $request): SQLStatement
    {
        /** @var SQLFetchRequestContext $requestContext */
        $requestContext = $this->requestContext;
        $managedObjectModel = $requestContext->sqlCore->persistentStoreCoordinator->managedObjectModel;
        /** @var EntityDescription $entityForFetchRequest */
        $entityForFetchRequest = $managedObjectModel->entitiesByName[$request->entity?->name ?? $this->entity->entityDescription->name];
        $wrappingRequest = new FetchRequest();
        $wrappingRequest->entity = $entityForFetchRequest;
        $wrappingRequest->includesPropertyValues = false;
        $wrappingRequest->resultType = FetchRequestResultType::managedObjectIDResultType;
        $newContext = new SQLFetchRequestContext($wrappingRequest, $requestContext->context, $requestContext->sqlCore);
        $generator = new SQLGenerator($newContext);
        $generator->isSubquery = true;
        $generator->autoDistinct = false;
        $generator->raisesForNotApplicableKeys = false;
        $generator->fromSubquery = $this->buildPaginationKeySubquery($request);
        $generator->tableAlias = $this->aliasGenerator->generateTableAlias();
        return $generator->statement ?? fatal_error("Unable to build materialised pagination key subquery");
    }

    /**
     * Constrains the outer query to the paginated page of primary keys.
     */
    private function appendPaginationKeyConstraintToSQL(FetchRequest $request): void
    {
        $subquery = $this->buildMaterialisedPaginationKeySubquery($request);
        $this->appendWhereClauseToSQL();
        $this->whereClause .= "$this->tableReference.{$this->entity->primaryKey->columnName} IN ($subquery->string)";
        $this->arguments->appendContentsOf($subquery->arguments);
    }

    private function buildDerivedKeyPathExpression(Expression $expression, ?string $tableAlias = null, ?bool &$isDeterministic = true): string
    {
        if ($expression->operand instanceof SubqueryExpression) {
            return "({$this->buildSubqueryExpression($expression, $isDeterministic)})";
        }
        if (!new DerivationSchemaCompatibility($expression)->usesKeyValueOperator) {
            return $this->buildKeyPathExpression($expression, $isDeterministic);
        }
        return $this->buildCorrelatedAggregateSubquery($expression, $tableAlias);
    }

    private function buildCorrelatedAggregateSubquery(Expression $expression, ?string $tableAlias = null): string
    {
        $tableAlias ??= $this->entity->tableName;
        [$relationship, $collectionOperator, $keyPathToProperty] = $this->parseAndValidateKVCExpression($expression);
        $subQueryAlias = $this->aliasGenerator->generateTableAlias();
        $generator = $this->createSubQueryGenerator($relationship, $collectionOperator, $keyPathToProperty, $subQueryAlias);
        // An aggregate reached this way can end up inside a GENERATED ALWAYS AS column, which cannot carry "?".
        return $this->buildCorrelatedSubqueryString($generator, $relationship, $tableAlias, $subQueryAlias, true, false);
    }

    /**
     * Builds a correlated subquery.
     *
     * $bindsArguments decides how the inner constants travel. Bound is the norm: the subquery keeps its "?" and its
     * arguments are appended here, at the point of construction, which is where they belong because preparePredicate
     * walks the tree in the same order the SQL text is emitted. Inlined is for the one caller that cannot bind at all
     * — a GENERATED ALWAYS AS column definition is DDL, and DDL takes no placeholders — so there the statement is
     * interpolated to literals via the formatter.
     */
    private function buildCorrelatedSubqueryString(SQLGenerator $generator, SQLToMany|SQLManyToMany $relationship, string $outerAlias, string $innerAlias, bool $wrapInParentheses = false, bool $bindsArguments = true): string
    {
        $statement = $generator->statement;
        $prefix = $bindsArguments ? $statement?->string : (string)$statement;
        $connector = $generator->whereClause ? " AND " : " WHERE ";
        $correlationCondition = $this->buildCorrelationCondition($relationship, $outerAlias, $innerAlias);
        $sql = "$prefix$connector$correlationCondition";
        if ($bindsArguments && $statement) {
            $this->arguments->appendContentsOf($statement->arguments);
        }
        return $wrapInParentheses ? "($sql)" : $sql;
    }

    private function buildCorrelationCondition(SQLToMany|SQLManyToMany $relationship, string $outerAlias, string $innerAlias): string
    {
        $entity = $this->entity;
        $outerColumnReference = "$outerAlias.{$entity->primaryKey->columnName}";
        if ($relationship instanceof SQLToMany) {
            $innerColumnReference = "$innerAlias.{$relationship->inverseToOne->foreignKey->columnName}";
        } else {
            $innerColumnReference = "{$innerAlias}_$relationship->correlationTableName.$relationship->inverseColumnName";
        }
        return "$innerColumnReference = $outerColumnReference";
    }

    public function buildDerivationExpression(Expression $expression, ?string $tableAlias = null, ?bool &$isDeterministic = true): string
    {
        return match ($expression->expressionType) {
            ExpressionType::conditional => $this->buildConditionalExpression($expression, $isDeterministic, $tableAlias),
            ExpressionType::function => $this->buildFunctionExpression($expression, $isDeterministic, $tableAlias),
            ExpressionType::keyPath => $this->buildDerivedKeyPathExpression($expression, $tableAlias, $isDeterministic),
            default => fatal_error("Invalid argument: unsupported expression \"$expression\"")
        };
    }

    private function buildFunctionExpression(Expression $expression, ?bool &$isDeterministic = true, ?string $tableAlias = null): string
    {
        $operator = $expression->operand;
        if (!$operator instanceof ExpressionOperator) {
            fatal_error("Invalid argument: unsupported expression \"$expression\"");
        }
        $isDeterministic = new DerivationSchemaCompatibility($expression)->isDeterministic;
        $arguments = $expression->arguments ?? fatal_error("Invalid argument: unsupported expression \"$expression\"");
        switch ($operator->operatorType) {
            case ExpressionOperatorType::addTo:
            case ExpressionOperatorType::fromSubtract:
            case ExpressionOperatorType::multiplyBy:
            case ExpressionOperatorType::divideBy:
            case ExpressionOperatorType::modulusBy:
            case ExpressionOperatorType::bitwiseAndWith:
            case ExpressionOperatorType::bitwiseOrWith:
            case ExpressionOperatorType::bitwiseXorWith:
            case ExpressionOperatorType::leftshiftBy:
            case ExpressionOperatorType::rightshiftBy:
                return "({$arguments->map(fn(Expression $argument): string => $this->buildExpression($argument, $isDeterministic, $tableAlias))->join(" $operator->operatorSymbol ")})";
            case ExpressionOperatorType::sum:
            case ExpressionOperatorType::count:
            case ExpressionOperatorType::min:
            case ExpressionOperatorType::max:
            case ExpressionOperatorType::stddev:
            case ExpressionOperatorType::sqrt:
            case ExpressionOperatorType::ln:
            case ExpressionOperatorType::log:
            case ExpressionOperatorType::exp:
            case ExpressionOperatorType::ceiling:
            case ExpressionOperatorType::abs:
            case ExpressionOperatorType::floor:
            case ExpressionOperatorType::cast:
            case ExpressionOperatorType::now:
            case ExpressionOperatorType::year:
            case ExpressionOperatorType::month:
            case ExpressionOperatorType::week:
            case ExpressionOperatorType::day:
            case ExpressionOperatorType::hour:
            case ExpressionOperatorType::minute:
            case ExpressionOperatorType::second:
            case ExpressionOperatorType::date:
            case ExpressionOperatorType::uuid:
            case ExpressionOperatorType::substring:
            case ExpressionOperatorType::replace:
            case ExpressionOperatorType::length:
            case ExpressionOperatorType::trim:
            case ExpressionOperatorType::lpad:
            case ExpressionOperatorType::rpad:
            case ExpressionOperatorType::left:
            case ExpressionOperatorType::right:
            case ExpressionOperatorType::instr:
            case ExpressionOperatorType::reverse:
            case ExpressionOperatorType::repeat:
            case ExpressionOperatorType::isNull:
            case ExpressionOperatorType::ifNull:
            case ExpressionOperatorType::nullIf:
            case ExpressionOperatorType::coalesce:
            case ExpressionOperatorType::greatest:
            case ExpressionOperatorType::least:
            case ExpressionOperatorType::round:
                $function = strtoupper($operator->operatorSymbol);
                break;
            case ExpressionOperatorType::average:
                $function = "AVG";
                break;
            case ExpressionOperatorType::raiseToPower:
                $function = "POW";
                break;
            case ExpressionOperatorType::random:
                $function = "RAND";
                break;
            case ExpressionOperatorType::trunc:
                $function = "TRUNCATE";
                break;
            case ExpressionOperatorType::uppercase:
                $function = "UPPER";
                break;
            case ExpressionOperatorType::lowercase:
                $function = "LOWER";
                break;
            case ExpressionOperatorType::concat:
                $function = "CONCAT_WS";
                break;
            case ExpressionOperatorType::regexpReplace:
                $function = "REGEXP_REPLACE";
                break;
            case ExpressionOperatorType::index:
                $function = "ELT";
                break;
            case ExpressionOperatorType::currentDate:
                $function = "CURDATE";
                break;
            case ExpressionOperatorType::dateFormat:
                $function = "DATE_FORMAT";
                break;
            case ExpressionOperatorType::dateDiff:
                $function = "TIMESTAMPDIFF";
                break;
            case ExpressionOperatorType::dateAdd:
                $function = "DATE_ADD";
                break;
            case ExpressionOperatorType::dateSub:
                $function = "DATE_SUB";
                break;
            case ExpressionOperatorType::quarter:
                $function = "QUARTER";
                break;
            case ExpressionOperatorType::lastDay:
                $function = "LAST_DAY";
                break;
            case ExpressionOperatorType::dayOfWeek:
                $function = "DAYOFWEEK";
                break;
            case ExpressionOperatorType::dayOfYear:
                $function = "DAYOFYEAR";
                break;
            case ExpressionOperatorType::fromUnixTime:
                $function = "FROM_UNIXTIME";
                break;
            case ExpressionOperatorType::unixTimestamp:
                $function = "UNIX_TIMESTAMP";
                break;
            case ExpressionOperatorType::addTime:
                $function = "ADDTIME";
                break;
            case ExpressionOperatorType::subTime:
                $function = "SUBTIME";
                break;
            default:
                $function = "";
                break;
        }
        $function ?: fatal_error("Invalid argument: unsupported expression \"$expression\"");
        return "$function({$arguments->map(fn(Expression $argument): string => $this->buildExpression($argument, $isDeterministic, $tableAlias))->join(match ($operator->operatorType) {
                ExpressionOperatorType::cast => " AS ",
                default => ", ",
            })})";
    }

    private function buildConditionalExpression(Expression $expression, ?bool &$isDeterministic = true, ?string $tableAlias = null): string
    {
        $string = "";
        $this->preparePredicate($expression->predicate, $string);
        $true = $this->buildExpression($expression->true, $isDeterministic, $tableAlias);
        $false = $this->buildExpression($expression->false, $isDeterministic, $tableAlias);
        $statement = new SQLStatement($string, $this->arguments);
        $predicate = $statement->description;
        $this->arguments->removeAll();
        $isDeterministic = false;
        return "IF($predicate, $true, $false)";
    }

    private function buildConstantExpression(Expression $expression, /** @noinspection PhpUnusedParameterInspection */ ?bool &$isDeterministic = true): string
    {
        $value = $expression->constantValue;
        if ($value instanceof ArrayClass) {
            return $value->join(", ");
        }
        if ($value instanceof Date) {
            return "'$value'";
        }
        return match ($value) {
            "MICROSECOND", "SECOND", "MINUTE", "HOUR", "DAY", "WEEK", "MONTH", "QUARTER", "YEAR" => $value,
            default => $expression->description
        };
    }

    private function buildSubqueryExpression(Expression $expression, ?bool &$isDeterministic, bool $asExists = false): string
    {
        $operand = $expression->operand ?? $expression;
        assert($operand instanceof SubqueryExpression);
        $isDeterministic = false;
        $collectionExpression = $operand->collectionExpression;
        $this->isKeyPathExpression($collectionExpression) ?: fatal_error("Invalid argument: invalid subquery expression $operand");
        $keyPath = $collectionExpression->keyPath;
        $variable = $operand->variable;
        $predicate = $operand->predicate;
        $entity = $this->entity;
        /** @var SQLToMany|SQLManyToMany $relationship */
        $relationship = $entity->propertiesByName[$keyPath] ?? fatal_error("Invalid argument: \"{$entity->entityDescription->name}\" does not contains a property named \"$keyPath\"");
        $relationship instanceof SQLToMany || $relationship instanceof SQLManyToMany ?: fatal_error("Invalid argument: $relationship is not a to-many relationship");
        $tableAlias = str_starts_with($variable, "\$") ? substr($variable, 1) : $variable;
        if ($tableAlias === $this->entity->tableName || $tableAlias === $this->tableReference || $this->joinedAliasesMap[$tableAlias]) {
            $tableAlias = $this->aliasGenerator->generateTableAlias();
        }
        $keyValueOperator = null;
        $keyPathToProperty = null;
        if (!$asExists) {
            $expressionKeyPath = $keyPath;
            if ($this->isKeyPathExpression($expression)) {
                $expressionKeyPath = $expression->keyPath;
            }
            [, $keyValueOperator,] = kvc_components($expressionKeyPath);
            if ($predicate instanceof ComparisonPredicate) {
                $analyser = new SQLPredicateAnalyser();
                $predicate->leftExpression->accept($analyser, PredicateVisitorFlags::all);
                $keyPathExpression = $analyser->keyPathExpressions->first ?? fatal_error("Invalid argument: $predicate");
                $keyPathComponents = components_from_key_path($keyPathExpression->keyPath);
                $keyPathToProperty = $keyPathComponents->remainderPath ?? $keyPathComponents->key;
            }
        }
        return $this->buildCorrelatedSubqueryString($this->createSubQueryGenerator($relationship, $keyValueOperator, $keyPathToProperty, $tableAlias, $predicate), $relationship, $entity->tableName, $tableAlias, false, false);
    }

    private function buildExpression(Expression $expression, ?bool &$isDeterministic = true, ?string $tableAlias = null): string
    {
        return match ($expression->expressionType) {
            ExpressionType::constantValue => $this->buildConstantExpression($expression, $isDeterministic),
            // A derived attribute reached through a relationship is read from the join's alias, not from its own table. The alias has to survive every nesting level of the derivation, or a correlated subquery buried inside one re-qualifies with the raw table name and the column resolves against nothing.
            ExpressionType::keyPath => $tableAlias !== null && new DerivationSchemaCompatibility($expression)->usesKeyValueOperator ? $this->buildCorrelatedAggregateSubquery($expression, $tableAlias) : $this->buildKeyPathExpression($expression, $isDeterministic),
            ExpressionType::function => $this->buildFunctionExpression($expression, $isDeterministic, $tableAlias),
            ExpressionType::conditional => $this->buildConditionalExpression($expression, $isDeterministic, $tableAlias),
            ExpressionType::aggregate => $this->buildAggregateExpression($expression, $isDeterministic),
            ExpressionType::subquery => $this->buildSubqueryExpression($expression, $isDeterministic),
            default => $expression->description,
        };
    }

    private function buildAggregateExpression(Expression $expression, ?bool &$isDeterministic = true): string
    {
        return $expression->collection->map(fn(Expression $argument): string => $this->buildExpression($argument, $isDeterministic))->join(", ");
    }

    private function buildGroupByClause(ArrayClass $groupByProperties): void
    {
        $this->appendGroupByClauseToSQL();
        $this->groupByClause .= $groupByProperties->map(function (PropertyDescription|string $property): string {
            if ($property instanceof FetchedPropertyDescription) {
                fatal_error("Invalid fetch request: FetchedPropertyDescription \"$property->name\" cannot be used in GROUP BY");
            }
            if ($property instanceof ExpressionDescription) {
                return $this->buildExpression($property->expression ?? fatal_error("ExpressionDescription \"$property->name\" has no expression"));
            }
            $keypath = $property instanceof PropertyDescription ? $property->name : $property;
            return $this->buildKeyPathExpression(Expression::expressionForKeyPath($keypath));
        })->join(", ");
    }

    private function buildOrderByClause(ArrayClass $descriptors): void
    {
        $raisesForNotApplicableKeys = $this->raisesForNotApplicableKeys;
        $this->raisesForNotApplicableKeys = false;
        if (!$descriptors->isEmpty) {
            $expressionAliases = $this->expressionAliasesForRequest();
            $clauses = new Set($descriptors->compactMap(fn(SortDescriptor $descriptor): ?string => $this->buildSortClause($descriptor, $expressionAliases)));
        } else {
            /** @var Set<string> $clauses */
            $clauses = new Set();
        }
        if (SS_COREDATA_USES_RELATIONSHIPS_SORT_DESCRIPTORS):
            $clauses->formUnion($this->orderClausesForOrderedRelationships());
        endif;
        if (!$clauses->isEmpty) {
            $this->appendOrderByClauseToSQL();
            $this->orderByClause .= $clauses->join(", ");
        }
        $this->raisesForNotApplicableKeys = $raisesForNotApplicableKeys;
    }

    /**
     * Builds ORDER BY clauses for ordered to-many relationships included in the request's
     * serialization or predicate. The order key lives on the related (child) table, so the clause
     * must reference the relationship's JOINED alias — built the same way the SELECT/JOIN code builds
     * it (root alias + "_" per relationship component) — not the bare order-key column nor a raw key
     * path (which buildKeyPathExpression resolves against the root table). A clause is emitted only
     * when its join alias actually exists in this query (joinedAliasesMap), so paths the query did not
     * join are skipped instead of producing invalid SQL.
     *
     * @return Set<string>
     */
    private function orderClausesForOrderedRelationships(): Set
    {
        /** @var Set<string> $clauses */
        $clauses = new Set();
        $expressions = $this->keyPathExpressionsForFetchRequestSerialization()->union($this->keyPathExpressionsForFetchRequestPredicate());
        foreach ($expressions as $expression) {
            $properties = $this->propertiesFromKeyPathExpression($expression);
            $index = $properties->lastIndex(fn(SQLProperty $property): bool => $property instanceof SQLForeignKey || $property instanceof SQLToMany);
            if ($index === null) {
                continue;
            }
            $last = $properties[$index];
            $toMany = match (true) {
                $last instanceof SQLForeignKey => $last->toOneRelationship->inverseRelationship,
                $last instanceof SQLToMany => $last,
                default => null,
            };
            if (!$toMany instanceof SQLToMany || !$toMany->isOrdered) {
                continue;
            }
            $orderColumnName = $toMany->inverseToOne->foreignOrderKey->columnName;
            $orderKeyProperty = $toMany->destinationEntity->propertiesByName[$orderColumnName];
            if (!$orderKeyProperty instanceof SQLProperty || $orderKeyProperty->isTransient) {
                continue;
            }
            // The alias stops at the ordered relationship: past it, a to-one such as "tracks.album" joins another table that does not carry the order column.
            $alias = $this->tableReference . "_" . new ArrayClass(explode(".", $expression->description))->prefix($index + 1)->join("_");
            if (!$this->joinedAliasesMap[$alias]) {
                continue;
            }
            $clauses->insert("$alias.$orderColumnName ASC");
        }
        return $clauses;
    }

    /**
     * @return ArrayClass<string>
     */
    private function expressionAliasesForRequest(): ArrayClass
    {
        // Expression aliases are only in scope for ORDER BY when GROUP BY is present; without it, they resolve as key paths and get silently dropped.
        if ($this->request->propertiesToGroupBy?->isEmpty) {
            return new ArrayClass();
        }
        /** @var ArrayClass<string> */
        return $this->request->propertiesToFetch?->filter(fn(PropertyDescription|string $p): bool => $p instanceof ExpressionDescription)?->map(fn(ExpressionDescription $p): string => $p->name) ?? new ArrayClass();
    }

    private function buildSortClause(SortDescriptor $descriptor, ArrayClass $expressionAliases): ?string
    {
        $direction = $descriptor->ascending ? "ASC" : "DESC";
        if ($expressionAliases->contains(fn(string $alias): bool => $alias === $descriptor->key)) {
            return "$descriptor->key $direction";
        }
        $columnExpression = $this->buildKeyPathExpression(Expression::expressionForKeyPath($descriptor->key));
        if (!str_contains($columnExpression, ".")) {
            return null;
        }
        if ($this->isPaginationKeySubquery && $this->keyPathTraversesToMany($descriptor->key)) {
            $aggregate = $descriptor->ascending ? "MIN" : "MAX";
            $columnExpression = "$aggregate($columnExpression)";
        }
        return "$columnExpression $direction";
    }

    private function coercedValue(ManagedObject|Dictionary $object, AttributeDescription $attribute): mixed
    {
        $value = $object->valueForKey($attribute->name);
        ManagedObject::coerceValue($value, $attribute, true);
        return $value;
    }

    /**
     * @param SQLEntity $entity
     * @param ArrayClass<ManagedObject> $insertedObjects
     */
    private function prepareInsertStatement(SQLEntity $entity, ArrayClass $insertedObjects): void
    {
        /** @var ArrayClass<mixed> $arguments */
        $arguments = new ArrayClass();
        /** @var Set<string> $columnNames */
        $columnNames = new Set([$entity->primaryKey->columnName, $entity->entityKey->columnName, $entity->optLockKey->columnName]);
        foreach ($insertedObjects as $insertedObject) {
            foreach ($entity->properties as $property) {
                if ($property instanceof SQLPrimaryKey || $property instanceof SQLEntityKey || $property instanceof SQLOptLockKey) {
                    $columnNames->insert($property->name);
                } elseif ($property instanceof SQLAttribute && !$property->isDerivedAttribute) {
                    if (!($exist = $insertedObject->changedValuesForCurrentEvent()->offsetExists($property->name)) && !$property->isOptional) {
                        $exist = $insertedObject->changedValues()->offsetExists($property->name);
                    }
                    if ($exist) {
                        if ($property->isCompositeAttribute) {
                            $columnNames->formUnion($entity->byMappingByCompositeNameAssociationTable[$property->name]?->values?->map(fn(SQLAttribute $attribute): string => $attribute->columnName) ?? []);
                        } else {
                            $columnNames->insert($property->columnName);
                        }
                    }
                } elseif ($property instanceof SQLToOne) {
                    $columnNames->insert($property->foreignKey->columnName);
                } elseif ($property instanceof SQLToMany) {
                    if ($insertedObject->entity->propertiesByName[$property->name]) {
                        /** @var Set<ManagedObject> $mutableSet */
                        $mutableSet = $insertedObject->mutableSetValueForKey($property->name);
                        foreach ($mutableSet as $managedObject) {
                            $managedObject->setPrimitiveValueForKey($insertedObject->objectID, $property->inverseToOne->foreignKey->columnName);
                        }
                    }
                }
            }
        }
        /** @var SQLSaveChangesRequestContext $requestContext */
        $requestContext = $this->requestContext;
        foreach ($insertedObjects as $insertedObject) {
            // The database checks each row as it is written, so from here on the ones that follow can point at this one, and so can the row itself. One that may collide with a stored row is the exception: its reference is not known until the collision is resolved.
            if (!$requestContext->canCollide($insertedObject)) {
                $this->unreferenceableObjects->removeValueForKey($insertedObject->objectID->hashValue);
            }
            foreach ($columnNames as $columnName) {
                $property = $entity->propertiesByName[$columnName] ?? $entity->compositeAttributeNameToSQLProperty[$columnName];
                if ($property instanceof SQLPrimaryKey) {
                    $arguments->append($insertedObject->objectID->referenceObject);
                } elseif ($property instanceof SQLEntityKey) {
                    $arguments->append($insertedObject->entity->name);
                } elseif ($property instanceof SQLOptLockKey) {
                    $arguments->append($insertedObject->version);
                } elseif ($property instanceof SQLAttribute) {
                    $arguments->append($property->isCompositeAttribute ? $insertedObject->valueForKeyPath("$property->name.$columnName") : $this->coercedValue($insertedObject, $property->attributeDescription));
                } elseif ($property instanceof SQLForeignKey) {
                    $value = $insertedObject->primitiveValueForKey($property->name);
                    if ($value instanceof ManagedObject) {
                        $value = $value->objectID;
                    }
                    if ($value instanceof ManagedObjectID) {
                        assert(!$value->isTemporaryID, "Invalid argument: \"$property->columnName\" cannot be a temporary ID");
                        if ($this->unreferenceableObjects->offsetExists($value->hashValue)) {
                            // Bound by their IDs, because a collision changes the reference between the insert and this statement.
                            $this->foreignKeyStatements->append(new SQLStatement("UPDATE `$entity->tableName` SET `$property->columnName` = ? WHERE `{$entity->primaryKey->columnName}` = ?", new ArrayClass([$value, $insertedObject->objectID])));
                            $value = null;
                        } else {
                            $value = $value->referenceObject;
                        }
                    }
                    $arguments->append($value);
                }
            }
        }
        $sqlColumns = $columnNames->map(fn(string $columnName): string => "`$columnName`")->join(", ");
        $placeholders = "(" . ArrayClass::repeating("?", $columnNames->count)->join(", ") . ")";
        $sqlValues = ArrayClass::repeating($placeholders, $insertedObjects->count)->join(", ");
        // The primary key is written on insert but must never be part of the upsert: rewriting it
        // renumbers the row a unique index collided with, orphaning every foreign key that still
        // points at the old value. The surviving row keeps its identity; resolveUpsertConflicts
        // then repoints the colliding object at it.
        $updateClause = $columnNames->filter(fn(string $columnName): bool => !($entity->propertiesByName[$columnName] instanceof SQLPrimaryKey))->map(fn(string $columnName): string => "`$columnName` = VALUES(`$columnName`)")->join(", ");
        $query = "INSERT INTO `$entity->tableName` ($sqlColumns) VALUES $sqlValues ON DUPLICATE KEY UPDATE $updateClause";
        $this->string = $query;
        $this->arguments = $arguments;
    }

    /**
     * @param SQLEntity $entity
     * @param ArrayClass<ManagedObject> $updatedObjects
     */
    private function prepareUpdateStatement(SQLEntity $entity, ArrayClass $updatedObjects): void
    {
        /** @var ArrayClass<mixed> $arguments */
        $arguments = new ArrayClass();
        /** @var Dictionary<ArrayClass<ManagedObject>> $objectsByColumnName The objects that write each column. An object fetched without an attribute holds nothing for it, so a column that only another object changed keeps what the row has. */
        $objectsByColumnName = new Dictionary();
        foreach ($updatedObjects as $updatedObject) {
            foreach ($entity->properties as $property) {
                $key = $property->name;
                /** @var ArrayClass<string> $columnNames */
                $columnNames = new ArrayClass();
                if ($property instanceof SQLOptLockKey) {
                    $columnNames->append($key);
                } elseif ($property instanceof SQLAttribute && !$property->isDerivedAttribute || $property instanceof SQLToOne) {
                    $exist = $updatedObject->changedValuesForCurrentEvent()->offsetExists($key);
                    if ($property instanceof SQLToOne) {
                        $exist = $updatedObject->changedValues()->offsetExists($key);
                    }
                    if ($exist) {
                        if ($property instanceof SQLToOne) {
                            $key = $property->foreignKey->columnName;
                        }
                        if ($property instanceof SQLAttribute && $property->isCompositeAttribute) {
                            $columnNames->appendContentsOf($entity->byMappingByCompositeNameAssociationTable[$property->name]?->values?->map(fn(SQLAttribute $attribute): string => $attribute->columnName) ?? []);
                        } else {
                            $columnNames->append($key);
                        }
                    }
                }
                foreach ($columnNames as $columnName) {
                    $objectsByColumnName[$columnName] ??= new ArrayClass();
                    $objectsByColumnName[$columnName]?->append($updatedObject);
                }
            }
        }
        $this->string = "UPDATE `$entity->tableName` SET {$objectsByColumnName->keys->map(fn(string $columnName): string => "`$columnName` = (CASE {$objectsByColumnName[$columnName]?->map(function(ManagedObject $object) use ($entity, $columnName, &$arguments): string {
            /** @var SQLProperty $property */
            $property = $entity->propertiesByName[$columnName] ?? $entity->compositeAttributeNameToSQLProperty[$columnName] ?? fatal_error("Invalid argument: \"{$entity->entityDescription->name}\" does not contains a property named \"$columnName\"");
            if ($property instanceof SQLOptLockKey) {
                $value = $object->valueForKey($entity->optLockKey->name);
            } elseif ($property instanceof SQLAttribute) {
                $value = $property->isCompositeAttribute ? $object->valueForKeyPath("$property->name.$columnName"): $this->coercedValue($object, $property->attributeDescription);
            } else {
                $value = $object->valueForKeyPath("$property->name.{$entity->primaryKey->name}");
            }
            $arguments->appendContentsOf([$object->objectID->referenceObject, $value]);
            return "WHEN `{$entity->primaryKey->columnName}` = ? THEN ?";
        })->join(" ")} ELSE `$columnName` END)")->join(", ")} WHERE `{$entity->primaryKey->columnName}` IN (" . ArrayClass::repeating("?", $updatedObjects->count)->join(",") . ")";
        $arguments->appendContentsOf($updatedObjects->map(fn(ManagedObject $object): string|int => $object->objectID->referenceObject));
        $this->arguments = $arguments;
    }

    private function prepareDeleteStatement(SQLEntity $entity, ArrayClass $objects): void
    {
        $this->string = "DELETE FROM `$entity->tableName` WHERE `{$entity->primaryKey->columnName}` IN (" . ArrayClass::repeating("?", $objects->count)->join(",") . ")";
        $this->arguments = $objects;
    }

    private function prepareStatementForBatchInsertRequest(): void
    {
        /** @var SQLBatchInsertRequestContext $requestContext */
        $requestContext = $this->requestContext;
        $request = $requestContext->request;
        $entity = $requestContext->sqlEntityForInsertRequest;
        /** @var ArrayClass<ManagedObject|Dictionary> $objectsToInsert */
        $objectsToInsert = new ArrayClass();
        if ($insertObjects = $request->objectsToInsert) {
            $objectsToInsert = $insertObjects;
        } elseif ($dictionaryHandler = $request->dictionaryHandler) {
            while (true) {
                $snapshot = new Dictionary();
                if (!$dictionaryHandler($snapshot)) {
                    break;
                }
                $managedObject = EntityDescription::insertNewObject($entity->tableName, $requestContext->context);
                $managedObject->isSuppressingKVO = true;
                $managedObject->updateFromSnapshot($snapshot);
                $managedObject->isSuppressingKVO = false;
                $objectsToInsert->append($managedObject);
            }
        } elseif ($managedObjectHandler = $request->managedObjectHandler) {
            /** @var ArrayClass<ManagedObject> $objectsToInsert */
            $objectsToInsert = new ArrayClass();
            while (true) {
                $managedObject = EntityDescription::insertNewObject($entity->tableName, $requestContext->context);
                if (!$managedObjectHandler($managedObject)) {
                    break;
                }
                $objectsToInsert->append($managedObject);
            }
        }
        /** @var ArrayClass<string> $columnNames */
        $columnNames = new ArrayClass();
        $columnNames->appendContentsOf([$entity->entityKey->columnName]);
        $firstObjectToInsert = $objectsToInsert->first ?? fatal_error("Cannot generate INSERT statement with no objects to insert");
        if ($firstObjectToInsert instanceof ManagedObject) {
            $columnNames->appendContentsOf($firstObjectToInsert->changedValues()->keys);
        }
        $columns = $entity->columnsToCreate->filter(fn(SQLColumn $column): bool => $columnNames->containsElement($column->columnName));
        $this->string = "INSERT INTO `$entity->tableName` ({$columns->map(fn(SQLColumn $column): string => "`$column->columnName`")->join(", ")}) VALUES " . ArrayClass::repeating("(" . ArrayClass::repeating("?", $columns->count)->join(", ") . ")", $objectsToInsert->count)->join(", ") . " RETURNING `{$entity->primaryKey->columnName}`";
        $this->arguments = $objectsToInsert->flatMap(fn(ManagedObject|Dictionary $object): ArrayClass => $columns->map(function (SQLColumn $column) use ($entity, $object): mixed {
            if ($column instanceof SQLEntityKey) {
                return $entity->tableName;
            }
            if ($column instanceof SQLAttribute) {
                $value = $object->valueForKey($column->name);
                ManagedObject::coerceValue($value, $column->attributeDescription, true);
                return $value;
            }
            return $object->valueForKey($column->name);
        }));
    }

    private function prepareStatementForBatchUpdateRequest(): void
    {
        $this->string = "UPDATE `{$this->entity->tableName}`";
    }

    private function appendSetStatementForBatchUpdateRequest(BatchUpdateRequest $request): void
    {
        /** @var ArrayClass<mixed> $arguments */
        $arguments = new ArrayClass();
        /** @var Dictionary<mixed> $propertiesToUpdate */
        $propertiesToUpdate = $request->propertiesToUpdate;
        $this->string .= " SET {$propertiesToUpdate->map(function (mixed $value, string $key) use (&$arguments): string {
                if (is_string($value)) {
                    if ($this->entity->attributes->contains(fn(SQLAttribute $attribute): bool => $value === $attribute->name)) {
                        return "`$key` = $value";
                    }
                    $value = match($value) {
                        "UUID()", "CURRENT_TIMESTAMP" => $value,
                        default => $this->compileExpressionString($value),
                    };
                    return "$this->tableReference.$key = $value";
                }
                $arguments->append($value);
                return "$this->tableReference.$key = ?";
            })->join(", ")}";
        $this->arguments = $arguments;
    }

    private function compileExpressionString(string $format): string
    {
        $expression = Expression::expressionWithFormat($format) ?? fatal_error("Unable to create expression \"$format\"");
        if ($this->isKeyPathExpression($expression) && !$this->entity->propertiesByName->offsetExists($expression->keyPath)) {
            $compatibility = new DerivationSchemaCompatibility($expression);
            if (!$compatibility->usesKeyValueCoding) {
                $expression = Expression::expressionForConstantValue($expression->keyPath);
            }
        }
        return $this->buildExpression($expression);
    }

    private function prepareStatementForBatchDeleteRequest(/** @noinspection PhpUnusedParameterInspection */ BatchDeleteRequest $request): void
    {
        /** @noinspection SqlWithoutWhere */
        $this->string = "DELETE `{$this->entity->tableName}` FROM `{$this->entity->tableName}`";
    }

    /**
     * @param Set $objects
     * @return Dictionary<ArrayClass>
     */
    /**
     * Dependency is transitive, so it cannot be a comparator: usort compares pairs, and an unrelated entity sorting between two related ones means the pair that matters is never compared.
     * @param Dictionary<ArrayClass> $map
     * @param iterable<ManagedObject> $objects
     * @return Dictionary<ArrayClass>
     */
    private function topologicallySortedGroups(Dictionary $map, iterable $objects): Dictionary
    {
        /** @var Dictionary<Set<string>> $dependencies */
        $dependencies = $map->keys->reduce(new Dictionary(), function (Dictionary $result, string $name): Dictionary {
            $result[$name] = new Set();
            return $result;
        });
        foreach ($objects as $object) {
            $name = $object->entity->name;
            foreach ($object->entity->relationshipsByName as $relationship) {
                // Only a to-one carries the foreign key, so only it depends on the other row.
                if ($relationship->isToMany || !($value = $object->primitiveValueForKey($relationship->name))) {
                    continue;
                }
                // The groups are named after the entity of their objects, which can be a subentity of the destination.
                $destination = $value instanceof ManagedObject || $value instanceof ManagedObjectID ? $value->entityName : $relationship->destinationEntity->name;
                if ($destination !== $name && $dependencies->offsetExists($destination)) {
                    $dependencies[$name]?->insert($destination);
                }
            }
        }
        /** @var Dictionary<ArrayClass> $sorted */
        $sorted = new Dictionary();
        while (!$dependencies->isEmpty) {
            $ready = $dependencies->keys->filter(fn(string $name): bool => !$dependencies[$name]?->contains(fn(string $destination): bool => $dependencies->offsetExists($destination)))->sort();
            if ($ready->isEmpty) {
                // A cycle satisfies no order; take them by name rather than drop them. The foreign keys left behind are completed after the inserts.
                $ready = $dependencies->keys->sort();
            }
            foreach ($ready as $name) {
                $sorted[$name] = $map[$name];
                $dependencies->removeValueForKey($name);
            }
        }
        return $sorted;
    }

    private function groupedObjects(Set $objects): Dictionary
    {
        /** @var Dictionary<ArrayClass> $map */
        $map = new Dictionary();
        $first = $objects->first;
        if ($first instanceof PersistentHistoryTransaction) {
            $map["PersistentHistoryTransaction"] = new ArrayClass($objects);
        } elseif ($first instanceof PersistentHistoryChange) {
            $map["PersistentHistoryChange"] = new ArrayClass($objects);
        } elseif ($first instanceof ManagedObject) {
            $objects = $objects->sort(fn(ManagedObject $e0, ManagedObject $e1): int => ($e0->entity->name <=> $e1->entity->name) ?: ((string)$e0->objectID->referenceObject <=> (string)$e1->objectID->referenceObject));
            foreach ($objects as $object) {
                /** @var ArrayClass $value */
                $value = $map[$object->entity->name] ?? new ArrayClass();
                if (!$value->containsElement($object)) {
                    $value->append($object);
                }
                $map[$object->entity->name] = $value;
            }
            $map = $this->topologicallySortedGroups($map, $objects);
        }
        return $map;
    }
}
