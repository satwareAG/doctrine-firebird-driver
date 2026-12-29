<?php

declare(strict_types=1);

namespace Satag\DoctrineFirebirdDriver\Platforms;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\DateIntervalUnit;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Platforms\Keywords\KeywordList;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\Identifier;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\SQL\Builder\SelectSQLBuilder;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\PhpIntegerMappingType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeProvider;
use Doctrine\DBAL\Types\Types;
use Doctrine\Deprecations\Deprecation;
use InvalidArgumentException;
use Override;
use RuntimeException;
use Satag\DoctrineFirebirdDriver\Compat\ColumnCompat;
use Satag\DoctrineFirebirdDriver\DBAL\FirebirdBooleanType;
use Satag\DoctrineFirebirdDriver\DBAL\FirebirdTypeProvider;
use Satag\DoctrineFirebirdDriver\Driver\Firebird\Exception as DriverException;
use Satag\DoctrineFirebirdDriver\Platforms\Firebird\FirebirdMetadataProvider;
use Satag\DoctrineFirebirdDriver\Platforms\Keywords\FirebirdKeywords;
use Satag\DoctrineFirebirdDriver\Platforms\SQL\Builder\FirebirdSelectSQLBuilder;
use Satag\DoctrineFirebirdDriver\Schema\FirebirdSchemaManager;
use Satag\DoctrineFirebirdDriver\ValueFormatter;

use function array_merge;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function crc32;
use function end;
use function explode;
use function floor;
use function implode;
use function interface_exists;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;
use function preg_match;
use function sprintf;
use function str_replace;
use function stripos;
use function strlen;
use function strtoupper;
use function substr_replace;

/**
 * Provides the behaviour, features and SQL dialect of the Firebird SQL server database platform
 * of the oldest supported version.
 */
class FirebirdPlatform extends AbstractPlatform
{
    /**
     * Firebird 2.5 has no native Boolean Type
     */
    protected bool $hasNativeBooleanType = false;
    /**
     * The decorated provider injected by the Connection (dbal >= 4.6 only; null otherwise).
     *
     * Kept for platform-internal type resolution via {@see ColumnCompat} without the
     * deprecated `Type::getType()` static.
     */
    protected TypeProvider|null $firebirdTypeProvider = null;

    private string $charTrue = 'Y';

    private string $charFalse = 'N';

    /**
     * If false we use CHAR(1) field instead of SMALLINT for Boolean Type
     */
    private bool $useSmallIntBoolean = true;

    /**
     * Platform configuration for customizable parameters
     */
    private FirebirdPlatformConfiguration $configuration;

    public function __construct(FirebirdPlatformConfiguration|null $configuration = null)
    {
        $this->configuration = $configuration ?? new FirebirdPlatformConfiguration();

        parent::__construct($this->configuration->getUnquotedIdentifierFolding());

        if (! interface_exists(TypeProvider::class)) {
            // dbal < 4.6: global registry override is the only registration path.
            // @phpstan-ignore staticMethod.deprecated (4.6+ branch above never reaches this line)
            Type::overrideType('boolean', FirebirdBooleanType::class);
        }

        // dbal >= 4.6: overrideType is deprecated (dbal#7342). The mapping is guaranteed
        // per-connection by {@see setTypeProvider()} decorating whatever provider the
        // Connection injects. Standalone platforms resolve via the (stock) registry.
    }

    /**
     * Guarantees the Firebird boolean mapping in whatever provider the Connection injects
     * (dbal >= 4.6 only; dbal 4.4/4.5 have no injection point and never call this).
     *
     * No `#[Override]`: on the dbal 4.4 floor the parent lacks this method and the
     * attribute would be a load-time error.
     */
    public function setTypeProvider(TypeProvider $typeProvider): void
    {
        $decorated                  = new FirebirdTypeProvider($typeProvider);
        $this->firebirdTypeProvider = $decorated;

        parent::setTypeProvider($decorated);
    }

    public function setCharTrue(string $char): FirebirdPlatform
    {
        $this->charTrue = $char;

        return $this;
    }

    public function setCharFalse(string $char): FirebirdPlatform
    {
        $this->charFalse = $char;

        return $this;
    }

    public function setUseSmallIntBoolean(bool $useSmallIntBoolean): self
    {
        $this->useSmallIntBoolean = $useSmallIntBoolean;

        return $this;
    }

    /**
     * Sets the platform configuration
     *
     * @param FirebirdPlatformConfiguration $configuration Platform configuration
     *
     * @return $this
     */
    public function setConfiguration(FirebirdPlatformConfiguration $configuration): self
    {
        $this->configuration = $configuration;

        return $this;
    }

    /**
     * Gets the platform configuration
     *
     * @psalm-suppress PossiblyUnusedMethod Used in tests and public API
     */
    public function getConfiguration(): FirebirdPlatformConfiguration
    {
        return $this->configuration;
    }

    /**
     * Returns the maximum VARCHAR length for LIKE column CAST operations
     *
     * This value can be configured via the platform configuration.
     * Default: 255 (backward compatible)
     * Range: 1-8191 (Firebird VARCHAR limit for UTF-8)
     */
    public function getLikeCastLength(): int
    {
        return $this->configuration->getLikeCastLength();
    }

    public function getName(): string
    {
        Deprecation::triggerIfCalledFromOutside(
            'doctrine/dbal',
            'https://github.com/doctrine/dbal/issues/4749',
            'FirebirdPlatform::getName() is deprecated. Identify platforms by their class.',
        );
        $classParts = explode('\\', static::class);

        return str_replace('Platform', '', end($classParts));
    }

    #[Override]
    public function getMaxIdentifierLength(): int
    {
        return 31;
    }

    /**
     * Returns the max length of constraint names
     */
    public function getMaxConstraintIdentifierLength(): int
    {
        return 27;
    }

    /**
     * Checks if the identifier exceeds the platform limit
     *
     * @param Identifier|string $aIdentifier The identifier to check
     * @param int               $maxLength   Length limit to check. Usually the result of
     *                                           {@link getMaxIdentifierLength()} should be passed
     *
     * @throws InvalidArgumentException
     */
    public function checkIdentifierLength(Identifier|string $aIdentifier, int|null $maxLength = null): void
    {
        $maxLength ?? $maxLength = $this->getMaxIdentifierLength();
        $name                    = $aIdentifier instanceof AbstractAsset ?
                $aIdentifier->getName() : $aIdentifier;

        if (strlen($name) > $maxLength) {
            throw NotSupported::new('Identifier ' . $name . ' is too long for firebird platform. Maximum identifier length is ' . $maxLength);
        }
    }

    #[Override]
    public function getRegexpExpression(): string
    {
        return 'SIMILAR TO';
    }

    public function getLocateExpression(string $string, string $substring, string|null $start = null): string
    {
        if ($start === null) {
            return 'POSITION (' . $substring . ' in ' . $string . ')';
        }

        return 'POSITION (' . $substring . ', ' . $string . ', ' . $start . ')';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getDateAddDaysExpression($date, $days): string
    {
        return 'DATEADD(' . $days . ' DAY TO ' . $date . ')';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getBitAndComparisonExpression($value1, $value2): string
    {
        return 'BIN_AND (' . $value1 . ', ' . $value2 . ')';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getBitOrComparisonExpression($value1, $value2): string
    {
        return 'BIN_OR (' . $value1 . ', ' . $value2 . ')';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getDateSubDaysExpression($date, $days): string
    {
        return 'DATEADD(-' . $days . ' DAY TO ' . $date . ')';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getDateAddMonthExpression($date, $months): string
    {
        return 'DATEADD(' . $months . ' MONTH TO ' . $date . ')';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getDateSubMonthExpression($date, $months): string
    {
        return 'DATEADD(-' . $months . ' MONTH TO ' . $date . ')';
    }

    public function getDateDiffExpression(string $date1, string $date2): string
    {
        return 'DATEDIFF(day, ' . $date2 . ',' . $date1 . ')';
    }

    public function supportsForeignKeyConstraints(): bool
    {
        return true;
    }

    #[Override]
    public function supportsSequences(): bool
    {
        return true;
    }

    public function usesSequenceEmulatedIdentityColumns(): bool
    {
        return true;
    }

    public function getIdentitySequenceName(string $tableName, string $columnName): string
    {
        return $this->generateIdentifier([$tableName], 'D2IS', $this->getMaxIdentifierLength())->getQuotedName($this);
    }

    public function getIdentitySequenceTriggerName(string|AbstractAsset $tableName): string
    {
        return $this->generateIdentifier([$tableName], 'D2IT', $this->getMaxIdentifierLength())->getQuotedName($this);
    }

    public function supportsViews(): bool
    {
        return true;
    }

    #[Override]
    public function supportsIdentityColumns(): bool
    {
        return false;
    }

    #[Override]
    public function supportsInlineColumnComments(): bool
    {
        return false;
    }

    /**
     * Compares column definitions for equality in the Firebird context.
     *
     * Firebird's {@see _getCommonIntegerTypeDeclarationSQL()} returns '' (no
     * inline autoincrement keyword) because Firebird emulates identity columns
     * via sequences + triggers, not via an inline SQL clause. As a result, the
     * parent {@see AbstractPlatform::columnsEqual()} cannot detect autoincrement
     * changes by comparing SQL declarations - both produce 'INTEGER NOT NULL'.
     *
     * This override adds an explicit autoincrement comparison so that adding or
     * removing identity-column behaviour produces a ColumnDiff.
     */
    #[Override]
    public function columnsEqual(Column $column1, Column $column2): bool
    {
        if (! parent::columnsEqual($column1, $column2)) {
            return false;
        }

        return $column1->getAutoincrement() === $column2->getAutoincrement();
    }

    #[Override]
    public function supportsCommentOnStatement(): bool
    {
        return true;
    }

    public function supportsCreateDropDatabase(): bool
    {
        return true;
    }

    #[Override]
    public function supportsSavepoints(): bool
    {
        return true;
    }

    /**
     * Signals that the firebird driver supports limited rows
     *
     * The SQL is build in doModifyLimitQuery
     */
    public function supportsLimitOffset(): bool
    {
        return true;
    }

    public function prefersIdentityColumns(): bool
    {
        return false;
    }

    public function getListTablesSQL(): string
    {
        return 'SELECT TRIM(RDB$RELATION_NAME) AS RDB$RELATION_NAME
                FROM RDB$RELATIONS
                WHERE
                    (RDB$SYSTEM_FLAG=0 OR RDB$SYSTEM_FLAG IS NULL) and
                    (RDB$VIEW_BLR IS NULL)';
    }

    public function getListViewsSQL(string $database): string
    {
        return 'SELECT
                    TRIM(RDB$RELATION_NAME) AS RDB$RELATION_NAME,
                    TRIM(RDB$VIEW_SOURCE) AS RDB$VIEW_SOURCE
                FROM RDB$RELATIONS
                WHERE
                    (RDB$SYSTEM_FLAG=0 OR RDB$SYSTEM_FLAG IS NULL) and
                    (RDB$RELATION_TYPE = 1)';
    }

    /**
     * {@inheritDoc}
     *
     * See: How to run a select without table? https://www.firebirdfaq.org/faq30/
     */
    #[Override]
    public function getDummySelectSQL(string $expression = '1'): string
    {
        return sprintf('SELECT %s FROM RDB$DATABASE', $expression);
    }

    #[Override]
    public function getCreateViewSQL(string $name, string $sql): string
    {
        return 'CREATE VIEW ' . $name . ' AS ' . $sql;
    }

    #[Override]
    public function getDropViewSQL(string $name): string
    {
        return 'DROP VIEW ' . $name;
    }

    /**
     * Generates a PSQL-Statement to drop all views of a table
     *
     * Note: This statement needs a variable TMP_VIEW_NAME VARCHAR(255) declared
     */
    public function getDropAllViewsOfTablePSqlSnippet(string|Table $table, bool $inBlock = false): string
    {
        $result = 'FOR SELECT TRIM(v.RDB$VIEW_NAME) ' .
                'FROM RDB$VIEW_RELATIONS v, RDB$RELATIONS r ' .
                'WHERE ' .
                'TRIM(UPPER(v.RDB$RELATION_NAME)) = TRIM(UPPER(' . $this->quoteStringLiteral($this->unquotedIdentifierName($table)) . ')) AND ' .
                'v.RDB$RELATION_NAME = r.RDB$RELATION_NAME AND ' .
                '(r.RDB$SYSTEM_FLAG IS DISTINCT FROM 1) AND ' .
                '(r.RDB$RELATION_TYPE = 0) INTO :TMP_VIEW_NAME DO BEGIN ' .
                'EXECUTE STATEMENT \'DROP VIEW "\'||:TMP_VIEW_NAME||\'"\'; END';

        if ($inBlock) {
            $result = $this->getExecuteBlockSql(
                [
                    'statements' => $result,
                    'formatLineBreak' => false,
                    'blockVars' => ['TMP_VIEW_NAME' => 'varchar(255)'],
                ],
            );
        }

        return $result;
    }

    #[Override]
    public function getCreateSequenceSQL(Sequence $sequence): string
    {
        if ($sequence->getInitialValue() === 1) {
            return 'CREATE SEQUENCE ' . $sequence->getQuotedName($this);
        }

        // Firebird 2.5 only supports setting a start Value for an generator
        if ($sequence->getAllocationSize() > 1) {
            throw NotSupported::new(__METHOD__);
        }

        if ($sequence->getCacheSize() !== null) {
            throw NotSupported::new(__METHOD__);
        }

        return $this->getExecuteBlockWithExecuteStatementsSql([
            'statements' => [
                'CREATE SEQUENCE ' . $sequence->getQuotedName($this),
                'SET GENERATOR ' . $sequence->getQuotedName($this) . ' TO ' . $sequence->getInitialValue(),
            ],
            'formatLineBreak' => true,
        ]);
    }

    #[Override]
    public function getEmptyIdentityInsertSQL(string $quotedTableName, string $quotedIdentifierColumnName): string
    {
        return 'INSERT INTO ' . $quotedTableName . ' DEFAULT VALUES';
    }

    #[Override]
    public function getAlterSequenceSQL(Sequence $sequence): string
    {
        return 'ALTER SEQUENCE ' . $sequence->getQuotedName($this) .
                ' RESTART WITH ' . ($sequence->getInitialValue() - 1);
    }

    #[Override]
    public function getDropSequenceSQL(string $sequence): string
    {
        assert($sequence !== '');

        $sequenceObj  = Sequence::editor()
            ->setUnquotedName($sequence)
            ->create();
        $sequenceName = $sequenceObj->getQuotedName($this);
        if (stripos($sequenceName, '_D2IS') !== false) {
            // Seems to be a autoinc-sequence. Try to drop trigger before
            $triggerName = str_replace('_D2IS', '_D2IT', $sequenceName);

            return $this->getExecuteBlockWithExecuteStatementsSql([
                'statements' => [
                    $this->getDropTriggerIfExistsPSql($triggerName, true),
                    $this->getDropSequenceIfExistsPSql($sequenceObj, true),
                ],
                'formatLineBreak' => false,
            ]);
        }

        return parent::getDropSequenceSQL($sequenceName);
    }

    /**
     * {@inheritDoc}
     *
     * Foreign keys are identified via constraint names in firebird
     */
    #[Override]
    public function getDropForeignKeySQL(string $foreignKey, string $table): string
    {
        return $this->getDropConstraintSQL($foreignKey, $table);
    }

    /**
     * Returns just the function used to get the next value of a sequence
     */
    public function getSequenceNextValFunctionSQL(string $sequenceName): string
    {
        return 'NEXT VALUE FOR ' . $sequenceName;
    }

    /**
     * {@inheritDoc}
     *
     * @param string $sequence
     */
    #[Override]
    public function getSequenceNextValSQL($sequence): string
    {
        return 'SELECT ' . $this->getSequenceNextValFunctionSQL($sequence) . ' FROM RDB$DATABASE';
    }

    /**
     * {@inheritDoc}
     *
     * It's not possible to set a default isolation level or change the isolation level of of
     * a running transaction on Firebird, because the SET TRANSACTION command starts a new
     * transaction
     *
     * @throws DriverException
     */
    public function getSetTransactionIsolationSQL($level): string
    {
        return match ($level) {
            TransactionIsolationLevel::READ_UNCOMMITTED
            => 'SET TRANSACTION READ WRITE ISOLATION LEVEL READ UNCOMMITTED RECORD_VERSION',
            TransactionIsolationLevel::READ_COMMITTED
            => 'SET TRANSACTION READ WRITE ISOLATION LEVEL READ COMMITTED RECORD_VERSION',
            TransactionIsolationLevel::REPEATABLE_READ
            => 'SET TRANSACTION READ WRITE ISOLATION LEVEL SNAPSHOT',
            TransactionIsolationLevel::SERIALIZABLE
            => 'SET TRANSACTION READ WRITE ISOLATION LEVEL SNAPSHOT TABLE STABILITY',
            default => throw new DriverException(sprintf(
                'Isolation level %s is not supported',
                ValueFormatter::cast($level),
            )),
        };
    }

    /**
     * {@inheritDoc}
     */
    public function getBooleanTypeDeclarationSQL(array $column): string
    {
        return $this->hasNativeBooleanType ? 'BOOLEAN' : 'SMALLINT';
    }

    /**
     * {@inheritDoc}
     */
    public function getIntegerTypeDeclarationSQL(array $column): string
    {
        return 'INTEGER' . $this->_getCommonIntegerTypeDeclarationSQL($column);
    }

    /**
     * {@inheritDoc}
     */
    public function getBigIntTypeDeclarationSQL(array $column): string
    {
        return 'BIGINT' . $this->_getCommonIntegerTypeDeclarationSQL($column);
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-suppress DocblockTypeContradiction
     * NOTE: This statement also tries to drop related views and the trigger used to simulate autoinc-fields
     */
    #[Override]
    public function getDropTableSQL(string $table): string
    {
        $statements = [];

        $statements[] = $this->getDropTriggerIfExistsPSql($this->getIdentitySequenceTriggerName($table), true);
        $statements[] = $this->getDropAllViewsOfTablePSqlSnippet($table, true);

        $dropAutoincrementSql = $this->getDropAutoincrementSql($table);
        if ($dropAutoincrementSql !== '') {
            $statements[] = $dropAutoincrementSql;
        }

        $statements[] =
        $this->getExecuteBlockWithExecuteStatementsSql([
            'statements' => [
                parent::getDropTableSQL($table),
            ],
            'formatLineBreak' => false,
        ]);

        return $this->getExecuteBlockWithExecuteStatementsSql(['statements' => $statements]);
    }

    #[Override]
    public function getTruncateTableSQL(string $tableName, bool $cascade = false): string
    {
        $identifier = new Identifier($tableName);
        $tableName  = $identifier->getQuotedName($this);

        return 'DELETE FROM ' . $this->normalizeIdentifier($tableName)->getQuotedName($this);
    }

    #[Override]
    public function getDateTimeFormatString(): string
    {
        return 'Y-m-d H:i:s';
    }

    /**
     * {@inheritDoc}
     *
     * Taken from the PostgreSql-Driver and adapted for Firebird
     */
    public function getAlterTableSQL(TableDiff $diff): array
    {
        $sql         = [];
        $commentsSQL = [];
        $columnSql   = [];

        $table        = $diff->getOldTable();
        $tableNameSQL = $table->getQuotedName($this);

        foreach ($diff->getAddedColumns() as $addedColumn) {
            $query = 'ADD ' . $this->getColumnDeclarationSQL(
                $addedColumn->getQuotedName($this),
                $addedColumn->toArray(),
            );

            $sql[] = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;

            $comment = $addedColumn->getComment();

            if ($comment === null || $comment === '') {
                continue;
            }

            $commentsSQL[] = $this->getCommentOnColumnSQL(
                $tableNameSQL,
                $addedColumn->getQuotedName($this),
                $comment,
            );
        }

        foreach ($diff->getDroppedColumns() as $droppedColumn) {
            $query = 'DROP ' . $droppedColumn->getQuotedName($this);
            $sql[] = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;
        }

        foreach ($diff->getChangedColumns() as $columnDiff) {
            $oldColumn = $columnDiff->getOldColumn();
            $newColumn = $columnDiff->getNewColumn();

            $oldColumnName = $oldColumn->getQuotedName($this);

            if (
                $columnDiff->hasTypeChanged()
                || $columnDiff->hasPrecisionChanged()
                || $columnDiff->hasScaleChanged()
                || $columnDiff->hasFixedChanged()
            ) {
                $type                              = ColumnCompat::type($newColumn, $this->firebirdTypeProvider);
                $columnDefinition                  = $newColumn->toArray();
                $columnDefinition['autoincrement'] = false;

                $query = 'ALTER COLUMN ' . $oldColumnName . ' TYPE ' . $type->getSQLDeclaration($columnDefinition, $this);
                $sql[] = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;
            }

            if ($columnDiff->hasDefaultChanged()) {
                $defaultClause = $newColumn->getDefault() === null
                    ? ' DROP DEFAULT'
                    : ' SET' . $this->getDefaultValueDeclarationSQL($newColumn->toArray());
                $query         = 'ALTER ' . $oldColumnName . $defaultClause;
                $sql[]         = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;
            }

            if ($columnDiff->hasNotNullChanged()) {
                // Firebird 2.5 requires direct manipulation of system tables for NOT NULL changes
                // See: https://www.firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref25/fblangref25-ddl-tbl.html
                // Note: Firebird 3.0+ overrides this method to use ALTER COLUMN ... SET/DROP NOT NULL
                $newNullFlag = $newColumn->getNotnull() ? '1' : 'NULL';
                $sql[]       = 'UPDATE RDB$RELATION_FIELDS SET RDB$NULL_FLAG = ' . $newNullFlag .
                        " WHERE UPPER(RDB\$FIELD_NAME) = UPPER('" . $this->unquotedIdentifierName($oldColumnName) . "')" .
                        " AND UPPER(RDB\$RELATION_NAME) = UPPER('" . $this->unquotedIdentifierName($tableNameSQL) . "')";
            }

            if ($columnDiff->hasAutoIncrementChanged()) {
                if ($newColumn->getAutoincrement()) {
                    // add autoincrement
                    /** @phpstan-ignore method.deprecated (self-referential call; getIdentitySequenceName is our own deprecated method) */
                    $seqName = $this->getIdentitySequenceName($table->getName(), $oldColumnName);

                    $sql[] = 'CREATE SEQUENCE ' . $seqName;
                    $sql[] = "SELECT setval('" . $seqName . "', (SELECT MAX(" . $oldColumnName . ') FROM ' . $tableNameSQL . '))';
                    $query = 'ALTER ' . $oldColumnName . " SET DEFAULT nextval('" . $seqName . "')";
                    $sql[] = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;
                } else {
                    // Drop autoincrement, but do NOT drop the sequence. It might be re-used by other tables or have
                    $query = 'ALTER ' . $oldColumnName . ' DROP DEFAULT';
                    $sql[] = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;
                }
            }

            $oldComment = $this->getOldColumnComment($columnDiff);
            $newComment = $newColumn->getComment();
            if (
                $columnDiff->hasCommentChanged()
                || ($columnDiff->getOldColumn() !== null && $oldComment !== $newComment)
            ) {
                $commentsSQL[] = $this->getCommentOnColumnSQL(
                    $tableNameSQL,
                    $newColumn->getQuotedName($this),
                    $newComment,
                );
            }

            if (! $columnDiff->hasLengthChanged()) {
                continue;
            }

            $query = 'ALTER ' . $oldColumnName . ' TYPE '
                . ColumnCompat::type($newColumn, $this->firebirdTypeProvider)->getSQLDeclaration($newColumn->toArray(), $this);
            $sql[] = 'ALTER TABLE ' . $tableNameSQL . ' ' . $query;
        }

        foreach ($diff->getRenamedColumns() as $oldColumnName => $column) {
            $oldColumnName = new Identifier($oldColumnName);

            $sql[] = 'ALTER TABLE ' . $tableNameSQL .
                    ' ALTER COLUMN ' . $oldColumnName->getQuotedName($this) . ' TO ' . $column->getQuotedName($this);
        }

        $sql = array_merge($sql, $commentsSQL);

        $sql = array_merge(
            $this->getPreAlterTableIndexForeignKeySQL($diff),
            $sql,
            $this->getPostAlterTableIndexForeignKeySQL($diff),
        );

        return array_values(array_merge($sql, $columnSql));
    }

    /**
     * {@inheritDoc}
     *
     * Actually Firebird can store up to 32K bytes in a varchar, but we assume UTF8, thus the limit is 8191
     * https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-datatypes-chartypes.html
     */
    public function getVarcharMaxLength(): int
    {
        return $this->getBinaryMaxLength();
    }

    /**
     * {@inheritDoc}
     *
     * Varchars character set binary are used for small blob/binary fields.
     */
    public function getBinaryMaxLength(): int
    {
        return 8191;
    }

    /**
     * {@inheritDoc}
     */
    public function getSmallIntTypeDeclarationSQL(array $column): string
    {
        return 'SMALLINT';
    }

    /** @inheritDoc */
    public function getClobTypeDeclarationSQL(array $column): string
    {
        if (
            isset($column['length']) && is_numeric($column['length']) &&
                $column['length'] <= $this->getVarcharMaxLength()
        ) {
            return 'VARCHAR(' . $column['length'] . ')';
        }

        return 'BLOB SUB_TYPE TEXT';
    }

    /**
     * {@inheritDoc}
     */
    public function getBlobTypeDeclarationSQL(array $column): string
    {
        return 'BLOB';
    }

    /**
     * {@inheritDoc}
     */
    public function getDateTimeTypeDeclarationSQL(array $column): string
    {
        return 'TIMESTAMP';
    }

    /**
     * {@inheritDoc}
     */
    public function getTimeTypeDeclarationSQL(array $column): string
    {
        return 'TIME';
    }

    /** @inheritDoc */
    public function getDateTypeDeclarationSQL(array $column): string
    {
        return 'DATE';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getColumnCharsetDeclarationSQL($charset): string
    {
        if ($charset !== '') {
            return ' CHARACTER SET ' . $charset;
        }

        return '';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getColumnDeclarationSQL($name, array $column): string
    {
        // DBAL >= 4.5 (dbal#7490) omits the Type instance from platform column
        // arrays and carries the type name only; feature-detect both shapes.
        $isBinary = ($column['type'] ?? null) instanceof BinaryType
            || ($column['typeName'] ?? null) === Types::BINARY;
        if ($isBinary) {
            $column['charset'] = 'octets';
        }

        return parent::getColumnDeclarationSQL($name, $column);
    }

    #[Override]
    public function getDefaultValueDeclarationSQL(array $column): string
    {
        // DBAL4's getDefaultValueDeclarationSQL() calls quoteStringLiteral($default) for
        // string/other types, which requires a string argument and throws TypeError for PHP bool.
        // Integer types use string concatenation (no TypeError; false → ''), and BooleanType
        // uses convertBooleans() — both handle bools natively without quoteStringLiteral.
        // We therefore only convert bool defaults to string for non-integer, non-boolean columns.
        if (isset($column['default']) && is_bool($column['default'])) {
            $type = $column['type'] ?? null;
            if (! ($type instanceof PhpIntegerMappingType) && ! ($type instanceof BooleanType)) {
                $column['default'] = $column['default'] ? '1' : '0';
            }
        }

        return parent::getDefaultValueDeclarationSQL($column);
    }

    #[Override]
    public function getCreateTemporaryTableSnippetSQL(): string
    {
        return 'CREATE GLOBAL TEMPORARY TABLE';
    }

    public function getTemporaryTableSQL(): string
    {
        return 'GLOBAL TEMPORARY';
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getCreateTableSQL(Table $table): array
    {
        if (! $this->hasNativeBooleanType) {
            foreach ($table->getColumns() as $column) {
                if (! (ColumnCompat::type($column, $this->firebirdTypeProvider) instanceof BooleanType)) {
                    continue;
                }

                // Inline getDoctrineTypeComment() — avoids calling deprecated DBAL method
                $column->setComment(($column->getComment() ?? '') . '(DC2Type:boolean)');
                if ($this->useSmallIntBoolean) {
                    continue;
                }

                ColumnCompat::setName($column, Types::STRING);
                $column->setLength(1);
            }
        }

        return parent::getCreateTableSQL($table);
    }

    /** @return string[] */
    public function getCreateAutoincrementSql(string|AbstractAsset $column, string|AbstractAsset $tableName): array
    {
        $sql = [];

        if (! $column instanceof AbstractAsset) {
            $column = $this->normalizeIdentifier($column);
        }

        if (! $tableName instanceof AbstractAsset) {
            $tableName = $this->normalizeIdentifier($tableName);
        }

        $sequenceName = $this->getIdentitySequenceName($tableName->getName(), $column->getName());
        $triggerName  = $this->getIdentitySequenceTriggerName($tableName);
        assert($sequenceName !== '');
        $sequence = Sequence::editor()
            ->setUnquotedName($sequenceName)
            ->setAllocationSize(1)
            ->setInitialValue(1)
            ->create();

        $sql[] = $this->getCreateSequenceSQL($sequence);

        $sql[] = 'CREATE TRIGGER ' . $triggerName . ' FOR ' . $tableName->getQuotedName($this) . '
            BEFORE INSERT
            AS
            BEGIN
                IF ((NEW.' . $column->getQuotedName($this) . ' IS NULL) OR
                   (NEW.' . $column->getQuotedName($this) . ' = 0)) THEN
                BEGIN
                    NEW.' . $column->getQuotedName($this) . ' = NEXT VALUE FOR ' . $sequence->getQuotedName($this) . ';
                END
            END;';

        return $sql;
    }

    public function getDropAutoincrementSql(string $table): string
    {
        $table                = $this->normalizeIdentifier($table);
        $identitySequenceName = $this->getIdentitySequenceName(
            $table->isQuoted() ? $table->getQuotedName($this) : $table->getName(),
            '',
        );

        return $this->getDropSequenceSQL($identitySequenceName);
    }

    #[Override]
    public function getListSequencesSQL(string $database): string
    {
        return 'select trim(rdb$generator_name) as rdb$generator_name, trim(RDB$DESCRIPTION) as comment from rdb$generators where rdb$system_flag is distinct from 1';
    }

    /**
     * {@inheritDoc}
     *
     * @param mixed       $table
     * @param string|null $database
     */
    public function getListTableColumnsSQL($table, $database = null): string
    {
        $table = $this->normalizeIdentifier($table);
        $table = $this->quoteStringLiteral($table->getName());

        $query = <<<'___query___'
SELECT TRIM(r.RDB$FIELD_NAME) AS "FIELD_NAME",
TRIM(f.RDB$FIELD_NAME) AS "FIELD_DOMAIN",
TRIM(f.RDB$FIELD_TYPE) AS "FIELD_TYPE",
TRIM(typ.RDB$TYPE_NAME) AS "FIELD_TYPE_NAME",
f.RDB$FIELD_SUB_TYPE AS "FIELD_SUB_TYPE",
f.RDB$FIELD_LENGTH AS "FIELD_LENGTH",
f.RDB$CHARACTER_LENGTH AS "FIELD_CHAR_LENGTH",
f.RDB$FIELD_PRECISION AS "FIELD_PRECISION",
f.RDB$FIELD_SCALE AS "FIELD_SCALE",
MIN(TRIM(rc.RDB$CONSTRAINT_TYPE)) AS "FIELD_CONSTRAINT_TYPE",
MIN(TRIM(i.RDB$INDEX_NAME)) AS "FIELD_INDEX_NAME",
r.RDB$NULL_FLAG as "FIELD_NOT_NULL_FLAG",
r.RDB$DEFAULT_SOURCE AS "FIELD_DEFAULT_SOURCE",
r.RDB$FIELD_POSITION AS "FIELD_POSITION",
r.RDB$DESCRIPTION AS "FIELD_DESCRIPTION",
f.RDB$CHARACTER_SET_ID as "CHARACTER_SET_ID",
TRIM(cs.RDB$CHARACTER_SET_NAME) as "CHARACTER_SET_NAME",
f.RDB$COLLATION_ID as "COLLATION_ID",
TRIM(cl.RDB$COLLATION_NAME) as "COLLATION_NAME"
FROM RDB$RELATION_FIELDS r
LEFT OUTER JOIN RDB$FIELDS f ON r.RDB$FIELD_SOURCE = f.RDB$FIELD_NAME
LEFT OUTER JOIN RDB$INDEX_SEGMENTS s ON s.RDB$FIELD_NAME=r.RDB$FIELD_NAME
LEFT OUTER JOIN RDB$INDICES i ON i.RDB$INDEX_NAME = s.RDB$INDEX_NAME 
                              AND i.RDB$RELATION_NAME = r.RDB$RELATION_NAME
LEFT OUTER JOIN RDB$RELATION_CONSTRAINTS rc ON rc.RDB$INDEX_NAME = s.RDB$INDEX_NAME 
                                            AND rc.RDB$INDEX_NAME = i.RDB$INDEX_NAME 
                                            AND rc.RDB$RELATION_NAME = i.RDB$RELATION_NAME
LEFT OUTER JOIN RDB$REF_CONSTRAINTS REFC ON rc.RDB$CONSTRAINT_NAME = refc.RDB$CONSTRAINT_NAME
LEFT OUTER JOIN RDB$TYPES typ ON typ.RDB$FIELD_NAME = 'RDB$FIELD_TYPE' 
                              AND typ.RDB$TYPE = f.RDB$FIELD_TYPE
LEFT OUTER JOIN RDB$TYPES sub ON sub.RDB$FIELD_NAME = 'RDB$FIELD_SUB_TYPE' 
                              AND sub.RDB$TYPE = f.RDB$FIELD_SUB_TYPE
LEFT OUTER JOIN RDB$CHARACTER_SETS cs ON cs.RDB$CHARACTER_SET_ID = f.RDB$CHARACTER_SET_ID
LEFT OUTER JOIN RDB$COLLATIONS cl ON cl.RDB$CHARACTER_SET_ID = f.RDB$CHARACTER_SET_ID 
                                  AND cl.RDB$COLLATION_ID = f.RDB$COLLATION_ID
WHERE UPPER(r.RDB$RELATION_NAME) = UPPER(:TABLE)
GROUP BY "FIELD_NAME", "FIELD_DOMAIN", "FIELD_TYPE", "FIELD_TYPE_NAME", "FIELD_SUB_TYPE",  "FIELD_LENGTH",
         "FIELD_CHAR_LENGTH", "FIELD_PRECISION", "FIELD_SCALE", "FIELD_NOT_NULL_FLAG", "FIELD_DEFAULT_SOURCE",
         "FIELD_POSITION","FIELD_DESCRIPTION", 
         "CHARACTER_SET_ID", "CHARACTER_SET_NAME", "COLLATION_ID", "COLLATION_NAME"
ORDER BY "FIELD_POSITION"
___query___;

        return str_replace(':TABLE', $table, $query);
    }

    public function getListTableForeignKeysSQL(string $table): string
    {
        $table = $this->normalizeIdentifier($table);
        $table = $this->quoteStringLiteral($table->getName());

        $query = <<<'___query___'
      SELECT TRIM(rc.RDB$CONSTRAINT_NAME) AS constraint_name,
      TRIM(i.RDB$RELATION_NAME) AS table_name,
      TRIM(s.RDB$FIELD_NAME) AS field_name,
      TRIM(i.RDB$DESCRIPTION) AS description,
      TRIM(rc.RDB$DEFERRABLE) AS is_deferrable,
      TRIM(rc.RDB$INITIALLY_DEFERRED) AS is_deferred,
      TRIM(refc.RDB$UPDATE_RULE) AS on_update,
      TRIM(refc.RDB$DELETE_RULE) AS on_delete,
      TRIM(refc.RDB$MATCH_OPTION) AS match_type,
      TRIM(i2.RDB$RELATION_NAME) AS references_table,
      TRIM(s2.RDB$FIELD_NAME) AS references_field,
      (s.RDB$FIELD_POSITION + 1) AS field_position
      FROM RDB$INDEX_SEGMENTS s
      LEFT JOIN RDB$INDICES i ON i.RDB$INDEX_NAME = s.RDB$INDEX_NAME
      LEFT JOIN RDB$RELATION_CONSTRAINTS rc ON rc.RDB$INDEX_NAME = s.RDB$INDEX_NAME
      LEFT JOIN RDB$REF_CONSTRAINTS refc ON rc.RDB$CONSTRAINT_NAME = refc.RDB$CONSTRAINT_NAME
      LEFT JOIN RDB$RELATION_CONSTRAINTS rc2 ON rc2.RDB$CONSTRAINT_NAME = refc.RDB$CONST_NAME_UQ
      LEFT JOIN RDB$INDICES i2 ON i2.RDB$INDEX_NAME = rc2.RDB$INDEX_NAME
      LEFT JOIN RDB$INDEX_SEGMENTS s2 ON i2.RDB$INDEX_NAME = s2.RDB$INDEX_NAME AND s.RDB$FIELD_POSITION = s2.RDB$FIELD_POSITION
      WHERE rc.RDB$CONSTRAINT_TYPE = 'FOREIGN KEY' and UPPER(i.RDB$RELATION_NAME) = UPPER(:TABLE)
      ORDER BY rc.RDB$CONSTRAINT_NAME, s.RDB$FIELD_POSITION
___query___;

        return str_replace(':TABLE', $table, $query);
    }

    /**
     * {@inheritDoc}
     *
     * @link http://ezcomponents.org/docs/api/trunk/DatabaseSchema/ezcDbSchemaOracleReader.html
     *
     * @param mixed       $table
     * @param string|null $database
     */
    public function getListTableIndexesSQL($table, $database = null): string
    {
        $table = $this->normalizeIdentifier($table);
        $table = $this->quoteStringLiteral($table->getName());
        $query = <<<'___query___'
      SELECT
        TRIM(RDB$INDEX_SEGMENTS.RDB$FIELD_NAME) AS field_name,
        TRIM(RDB$INDICES.RDB$DESCRIPTION) AS description,
        TRIM(RDB$RELATION_CONSTRAINTS.RDB$CONSTRAINT_NAME)  as constraint_name,
        TRIM(RDB$RELATION_CONSTRAINTS.RDB$CONSTRAINT_TYPE) as constraint_type,
        TRIM(RDB$INDICES.RDB$INDEX_NAME) as index_name,
        RDB$INDICES.RDB$UNIQUE_FLAG as unique_flag,
        RDB$INDICES.RDB$INDEX_TYPE as index_type,
        (RDB$INDEX_SEGMENTS.RDB$FIELD_POSITION + 1) AS field_position,
        RDB$INDICES.RDB$INDEX_INACTIVE as index_inactive,
        TRIM(RDB$INDICES.RDB$FOREIGN_KEY) as foreign_key
     FROM RDB$INDEX_SEGMENTS
     LEFT JOIN RDB$INDICES ON RDB$INDICES.RDB$INDEX_NAME = RDB$INDEX_SEGMENTS.RDB$INDEX_NAME
     LEFT JOIN RDB$RELATION_CONSTRAINTS ON RDB$RELATION_CONSTRAINTS.RDB$INDEX_NAME = RDB$INDEX_SEGMENTS.RDB$INDEX_NAME
     WHERE UPPER(RDB$INDICES.RDB$RELATION_NAME) = UPPER(:TABLE)
     ORDER BY RDB$INDICES.RDB$INDEX_NAME, RDB$RELATION_CONSTRAINTS.RDB$CONSTRAINT_NAME, RDB$INDEX_SEGMENTS.RDB$FIELD_POSITION
___query___;

        return str_replace(':TABLE', $table, $query);
    }

    public function getCurrentDatabaseExpression(): string
    {
        return 'rdb$get_context(\'SYSTEM\', \'DB_NAME\')';
    }

    #[Override]
    public function getRenameTableSQL(string $oldName, string $newName): string
    {
        throw new RuntimeException(__METHOD__ . ' Cannot rename tables because firebird does not support it');
        // return parent::getRenameTableSQL($oldName, $newName);
    }

    public function createSchemaManager(Connection $connection): AbstractSchemaManager
    {
        return new FirebirdSchemaManager($connection, $this);
    }

    #[Override]
    public function createMetadataProvider(Connection $connection): FirebirdMetadataProvider
    {
        return new FirebirdMetadataProvider($connection, $this);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getLengthExpression($column): string
    {
        $max = $this->getVarcharMaxCastLength();

        return $column === '?' ? 'CHAR_LENGTH(CAST(? AS VARCHAR(' . $max . ')))' : 'CHAR_LENGTH(' . $column . ')';
    }

    #[Override]
    public function supportsColumnCollation(): bool
    {
        return true;
    }

    public function getNowExpression(): string
    {
        return 'CURRENT_TIMESTAMP';
    }

    #[Override]
    public function createSelectSQLBuilder(): SelectSQLBuilder
    {
        return new FirebirdSelectSQLBuilder($this, 'WITH LOCK', null);
    }

    public function getListTableConstraintsSQL(string $table): string
    {
        $table = $this->normalizeIdentifier($table);
        $table = $this->quoteStringLiteral($table->getName());

        return sprintf(
            <<<'SQL'
SELECT
    cc.RDB$CONSTRAINT_NAME AS constraint_name,
    rc.RDB$CONSTRAINT_TYPE AS constraint_type,
    cc.RDB$TRIGGER_SOURCE AS check_condition
FROM
    RDB$CHECK_CONSTRAINTS cc
JOIN
    RDB$RELATION_CONSTRAINTS rc ON cc.RDB$CONSTRAINT_NAME = rc.RDB$CONSTRAINT_NAME
WHERE
    rc.RDB$RELATION_NAME = %s
SQL
            ,
            $table,
        );
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getGuidTypeDeclarationSQL(array $column): string
    {
        $column['length'] = 36;
        $column['fixed']  = false;

        return $this->getStringTypeDeclarationSQL($column);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function convertBooleans($item): mixed
    {
        if (is_array($item)) {
            foreach ($item as $k => $value) {
                if (! is_bool($value)) {
                    continue;
                }

                $item[$k] = $this->getBooleanDatabaseValue($value);
            }
        } elseif (is_bool($item)) {
            $item = $this->getBooleanDatabaseValue($item);
        }

        return $item;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function convertFromBoolean($item): bool|null
    {
        // Handle both SMALLINT and CHAR representations
        if ($item === null) {
            return null;
        }

        if ($this->hasNativeBooleanType) {
            return (bool) $item;
        }

        if ($this->useSmallIntBoolean) {
            return (bool) $item; // SMALLINT (0, 1)
        }

        return $item === $this->charTrue;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function convertBooleansToDatabaseValue($item): mixed
    {
        if ($this->hasNativeBooleanType) {
            return (bool) $item;
        }

        return $this->convertBooleans($item);
    }

    public function getBinaryDefaultLength(): int
    {
        return $this->getVarcharMaxCastLength();
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    public function supportsAlterTable(): bool
    {
        return true;
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    public function hasNativeJsonType(): bool
    {
        return false;
    }

    #[Override]
    public function createReservedKeywordsList(): KeywordList
    {
        return new FirebirdKeywords();
    }

    public static function assertValidIdentifier(string $identifier): void
    {
        $pattern = '(^(([a-zA-Z]{1}[a-zA-Z0-9_$#]{0,})|("[^"]+"))$)';
        if (preg_match($pattern, $identifier) === 0) {
            throw new InvalidArgumentException(sprintf('Invalid Firebird identifier %s provided', $identifier));
        }
    }

    /**
     * Generates an internal ID based on the table name and a suffix
     *
     * @param string[]|string|AbstractAsset|AbstractAsset[] $prefix    Name, Identifier object or array of names or
     *                                                                 identifier objects to use as prefix.
     * @param int                                           $maxLength Length limit to check. Usually the result of
     *                                                                     {@link getMaxIdentifierLength()} should be passed
     */
    protected function generateIdentifier(array|string|AbstractAsset $prefix, string $suffix, int $maxLength): Identifier
    {
        $needQuote = false;
        $fullId    = '';
        $shortId   = '';
        $prefix    = is_array($prefix) ? $prefix : [$prefix];
        $ml        = (int) floor(($maxLength - strlen($suffix)) / count($prefix));
        foreach ($prefix as $p) {
            if (! $p instanceof AbstractAsset) {
                $p = $this->normalizeIdentifier($p);
            }

            $fullId .= $p->getName() . '_';
            if (strlen($p->getName()) >= $ml) {
                $c        = crc32($p->getName());
                $shortId .= substr_replace($p->getName(), sprintf('X%04x', $c & 0xFFFF), $ml - 6) . '_';
            } else {
                $shortId .= $p->getName() . '_';
            }

            if ($needQuote) {
                continue;
            }

            $needQuote = $p->isQuoted();
        }

        $fullId  .= $suffix;
        $shortId .= $suffix;
        if (strlen($fullId) > $maxLength) {
            return new Identifier($needQuote ? $this->quoteIdentifier($shortId) : $shortId);
        }

        return new Identifier($needQuote ? $this->quoteIdentifier($fullId) : $fullId);
    }

    /**
     * Quotes a SQL-Statement
     */
    protected function quoteSql(string $statement): string
    {
        return $this->quoteStringLiteral($statement);
    }

    /**
     * Returns a primary key constraint name for the table
     *
     * The format is tablename_PK. If the combined name exceeds the length limit, the table name gets shortened.
     *
     * @param Identifier|string $aTable Table name or identifier
     */
    protected function generatePrimaryKeyConstraintName(Identifier|string $aTable): string
    {
        return $this->generateIdentifier([$aTable], 'PK', $this->getMaxConstraintIdentifierLength())->getQuotedName($this);
    }

    #[Override]
    protected function getDateArithmeticIntervalExpression(
        string $date,
        string $operator,
        string|int $interval,
        DateIntervalUnit $unit,
    ): string {
        if ($unit === DateIntervalUnit::QUARTER) {
            // Firebird does not support QUARTER - convert to month
            $interval = (int) $interval * 3;
            $unit     = DateIntervalUnit::MONTH;
        }

        if ($operator === '-') {
            $interval = (int) $interval * -1;
        }

        return 'DATEADD(' . $unit->value . ', ' . $interval . ', ' . $date . ')';
    }

    protected function getTemporaryColumnName(string $columnName): string
    {
        return $this->generateIdentifier('tmp', $columnName, $this->getMaxIdentifierLength())->getQuotedName($this);
    }

    #[Override]
    protected function doModifyLimitQuery(string $query, int|null $limit, int $offset): string
    {
        if ($limit === null && $offset <= 0) {
            return $query;
        }

        if ($offset === 0) {
            return $query . ' FETCH FIRST ' . $limit . ' ROWS ONLY';
        }

        if ($limit === null) {
            return $query . ' OFFSET ' . $offset . ' ROWS';
        }

        return $query . ' OFFSET ' . $offset . ' ROWS FETCH NEXT ' . $limit . ' ROWS ONLY';
    }

    /**
     * Generates simple sql expressions usually used in metadata-queries
     *
     * @param array<int|string, mixed> $expressions
     */
    protected function makeSimpleMetadataSelectExpression(array $expressions): string
    {
        $result = '(';
        $i      = 0;
        foreach ($expressions as $f => $v) {
            if ($i > 0) {
                $result .= ' AND ';
            }

            if (
                ($v instanceof AbstractAsset) ||
                    (is_string($v))
            ) {
                $result .= 'UPPER(' . $f . ') = UPPER(\'' . $this->unquotedIdentifierName($v) . '\')';
            } else {
                if ($v === null) {
                    $result .= $f . ' IS NULL';
                } else {
                    $result .= $f . ' = ' . $v;
                }
            }

            $i++;
        }

        return $result . ')';
    }

    /**
     * Combines multiple statements into an execute block statement
     *
     * @param array<string, mixed> $params
     */
    protected function getExecuteBlockSql(array $params = []): string
    {
        $params = array_merge(
            [
                'blockParams' => [],
                'blockVars' => [],
                'statements' => [],
                'formatLineBreak' => true,
            ],
            $params,
        );

        if ($params['formatLineBreak'] === true) {
            $break  = "\n";
            $indent = '  ';
        } else {
            $break  = ' ';
            $indent = '';
        }

        $result = 'EXECUTE BLOCK ';
        if (isset($params['blockParams']) && is_array($params['blockParams']) && count($params['blockParams']) > 0) {
            $result .= '(';
            $n       = 0;
            foreach ($params['blockParams'] as $paramName => $paramDelcaration) {
                if ($n > 0) {
                    $result .= ', ';
                }

                $result .= $paramName . ' ' . $paramDelcaration;
                $n++;
            }

            $result .= ') ' . $break;
        }

        $result .= 'AS' . $break;
        if (is_array($params['blockVars'])) {
            foreach ($params['blockVars'] as $variableName => $variableDeclaration) {
                $result .= $indent . 'DECLARE ' . $variableName . ' ' . $variableDeclaration . '; ' . $break;
            }
        }

        $result .= 'BEGIN' . $break;
        foreach ((array) $params['statements'] as $stm) {
            $result .= $indent . $stm . $break;
        }

        $result .= 'END' . $break;

        return $result;
    }

    /**
     * Builds an Execute Block statement with a bunch of Execute Statement calls
     *
     * @param array<string, mixed> $params
     */
    protected function getExecuteBlockWithExecuteStatementsSql(array $params = []): string
    {
        $params     = array_merge(
            [
                'blockParams' => [],
                'blockVars' => [],
                'statements' => [],
                'formatLineBreak' => true,
            ],
            $params,
        );
        $statements = [];
        foreach ((array) $params['statements'] as $s) {
            $statements[] = $this->getExecuteStatementPSql($s) . ';';
        }

        $params['statements'] = $statements;

        return $this->getExecuteBlockSql($params);
    }

    /**
     * Generates a execute statement PSQL-Statement
     */
    protected function getExecuteStatementPSql(string $aStatement): string
    {
        return 'EXECUTE STATEMENT ' . $this->quoteSql($aStatement);
    }

    /**
     * Returns a simple DROP TRIGGER statement
     */
    protected function getDropTriggerSql(string $aTrigger): string
    {
        return 'DROP TRIGGER ' . $this->getQuotedNameOf($aTrigger);
    }

    protected function getDropTriggerIfExistsPSql(string $aTrigger, bool $inBlock = false): string
    {
        $result = sprintf(
            'IF (EXISTS (SELECT 1 FROM RDB$TRIGGERS WHERE %s)) THEN BEGIN %s; END',
            $this->makeSimpleMetadataSelectExpression([
                'RDB$TRIGGER_NAME' => $aTrigger,
                'RDB$SYSTEM_FLAG' => 0,
            ]),
            $this->getExecuteStatementPSql($this->getDropTriggerSql($aTrigger)),
        );
        if ($inBlock) {
            return $this->getExecuteBlockSql([
                'statements' => $result,
                'formatLineBreak' => false,
            ]);
        }

        return $result;
    }

    protected function getDropSequenceIfExistsPSql(Sequence|string $aSequence, bool $inBlock = false): string
    {
        $result = sprintf(
            'IF (EXISTS(SELECT 1 FROM RDB$GENERATORS 
                              WHERE (UPPER(TRIM(RDB$GENERATOR_NAME)) = UPPER(\'%s\') 
                                AND (RDB$SYSTEM_FLAG IS DISTINCT FROM 1))
                              )) THEN BEGIN %s; END',
            $this->unquotedIdentifierName($aSequence),
            $this->getExecuteStatementPSql(parent::getDropSequenceSQL(
                $aSequence instanceof Sequence ? $aSequence->getQuotedName($this) : $aSequence,
            )),
        );
        if ($inBlock) {
            return $this->getExecuteBlockSql([
                'statements' => $result,
                'formatLineBreak' => false,
            ]);
        }

        return $result;
    }

    #[Override]
    protected function initializeDoctrineTypeMappings(): void
    {
        $this->doctrineTypeMapping = [
            'boolean'       => TYPES::SMALLINT,
            'blob'          => Types::BLOB,
            'binary'        =>  Types::BLOB,
            'blob sub_type text' => Types::TEXT,
            'blob sub_type binary' => Types::BLOB,
            'cstring'       => Types::STRING,
            'char'          => Types::STRING,
            'double'        => Types::FLOAT,
            'decimal'       => Types::DECIMAL,
            'date'          => 'date', // Types::DATE_MUTABLE value; constant deprecated dbal 4.6
            'float'         => Types::SMALLFLOAT,
            'int'           => Types::INTEGER,
            'integer'       => Types::INTEGER,
            'int64'         => Types::BIGINT,
            'long'          => Types::INTEGER, // YES, really. Not bigint.
            'longvarchar'   => Types::STRING,
            'mediumint'     => Types::INTEGER,
            'numeric'       => Types::DECIMAL,
            'smallint'      => TYPES::SMALLINT,
            'serial'        => Types::INTEGER,
            'tinyint'       => TYPES::SMALLINT,
            'text'          => Types::STRING, // Yes, really. 'char' is internally called text.
            'time'          => 'time', // Types::TIME_MUTABLE value; constant deprecated dbal 4.6
            'real'          => Types::SMALLFLOAT,
            'short'         => TYPES::SMALLINT,
            'timestamp'     => 'datetime', // Types::DATETIME_MUTABLE value; constant deprecated dbal 4.6
            'varchar'       => Types::STRING,
            'varying'       => Types::STRING,
        ];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function _getCommonIntegerTypeDeclarationSQL(array $column): string
    {
        return '';
    }

    #[Override]
    protected function getCharTypeDeclarationSQLSnippet(int|null $length): string
    {
        if ($length !== null && $length > 0) {
            return 'CHAR(' . $length . ')';
        }

        return 'CHAR(255)';
    }

    #[Override]
    protected function getVarcharTypeDeclarationSQLSnippet(int|null $length): string
    {
        if ($length !== null && $length > 0) {
            return 'VARCHAR(' . $length . ')';
        }

        return 'VARCHAR(255)';
    }

    #[Override]
    protected function getBinaryTypeDeclarationSQLSnippet(int|null $length): string
    {
        if ($length !== null && $length > $this->getBinaryMaxLength()) {
            return 'BLOB';
        }

        if ($length === null) {
            return 'CHAR(255)';
        }

        return 'CHAR(' . ($length > 0 ? $length : $this->getBinaryMaxLength()) . ')';
    }

    /**
     * {@inheritDoc}
     *
     * Varchars character set binary are used for small blob/binary fields.
     */
    #[Override]
    protected function getVarbinaryTypeDeclarationSQLSnippet(int|null $length): string
    {
        if ($length !== null && $length > $this->getBinaryMaxLength()) {
            return 'BLOB';
        }

        if ($length === null) {
            return 'VARCHAR(255)';
        }

        return 'VARCHAR(' . ($length > 0 ? $length : $this->getBinaryMaxLength()) . ')';
    }

    /**
     * {@inheritDoc}
     */

    /** @param array<string, mixed> $options */
    #[Override]
    protected function _getCreateTableSQL(string $name, array $columns, array $options = []): array
    {
        $this->checkIdentifierLength($name, $this->getMaxIdentifierLength());

        $isTemporary = isset($options['temporary']) && $options['temporary'] === true;

        $indexes            = $options['indexes'] ?? [];
        $options['indexes'] = [];

        $columnListSql = $this->getColumnDeclarationListSQL($columns);

        if (! empty($options['uniqueConstraints'])) {
            foreach ($options['uniqueConstraints'] as $definition) {
                $columnListSql .= ', ' . $this->getUniqueConstraintDeclarationSQL($definition);
            }
        }

        if (! empty($options['primary'])) {
            $columnListSql .= ', CONSTRAINT ' . $this->generatePrimaryKeyConstraintName($name) . ' PRIMARY KEY (' . implode(', ', array_unique(array_values($options['primary']))) . ')';
        }

        $query = 'CREATE ' .
                ($isTemporary ? $this->getTemporaryTableSQL() . ' ' : '') .
                'TABLE ' . $name;

        $query .= ' (' . $columnListSql;

        // Extract column-level CHECK constraints (DBAL4's getCheckDeclarationSQL()
        // handles table-level only; column-level checks need manual extraction).
        $checkConstraints = [];
        foreach ($columns as $column) {
            if (! isset($column['check']) || ! is_string($column['check']) || $column['check'] === '') {
                continue;
            }

            $checkConstraints[] = 'CHECK (' . $column['check'] . ')';
        }

        if (! empty($checkConstraints)) {
            $query .= ', ' . implode(', ', $checkConstraints);
        }

        $query .= ')';

        if ($isTemporary) {
            $query .= ' ON COMMIT PRESERVE ROWS';   // Session level temporary tables
        }

        $sql   = [];
        $sql[] = $query;

        // Create sequences and a trigger for autoinc-fields if necessary
        foreach ($columns as $column) {
            $columnName = $column['name'];
            if (isset($column['sequence'])) {
                $sql[] = $this->getCreateSequenceSQL($column['sequence']);
            }

            if (! (isset($column['autoincrement']) && $column['autoincrement'])) {
                continue;
            }

            $sql = array_merge($sql, $this->getCreateAutoincrementSql($columnName, $name));
        }

        if (isset($options['foreignKeys'])) {
            foreach ((array) $options['foreignKeys'] as $definition) {
                $sql[] = $this->getCreateForeignKeySQL($definition, $name);
            }
        }

        foreach ($indexes as $index) {
            $sql[] = $this->getCreateIndexSQL($index, $name);
        }

        return array_values($sql);
    }

    protected function unquotedIdentifierName(string|AbstractAsset $name): string
    {
        if (! ($name instanceof AbstractAsset)) {
            $name = new Identifier($name);
        }

        return $name->getName();
    }

    /**
     * Returns a quoted name if necessary
     */
    protected function getQuotedNameOf(string|Identifier $name): string
    {
        if ($name instanceof AbstractAsset) {
            return $name->getQuotedName($this);
        }

        $id = new Identifier($name);

        return $id->getQuotedName($this);
    }

    /**
     * Normalize the identifier
     *
     * Firebird converts identifiers to uppercase if not quoted. This function converts the identifier to uppercase
     * if it is *not* quoted *and* does not not contain any Uppercase characters. Otherwise the function
     * quotes the identifier.
     *
     * @param string $name Identifier
     *
     * @return Identifier The normalized identifier.
     */
    protected function normalizeIdentifier(string $name): Identifier
    {
        $identifier = new Identifier($name);

        return $identifier->isQuoted() ? $identifier : new Identifier(strtoupper($name));
    }

    protected function getOldColumnComment(ColumnDiff $columnDiff): string|null
    {
        return $columnDiff->getOldColumn()->getComment();
    }

    protected function getVarcharMaxCastLength(): int
    {
        return $this->configuration->getLikeCastLength();
    }

    private function getBooleanDatabaseValue(bool $value): bool|int|string
    {
        if ($this->hasNativeBooleanType) {
            return $value;
        }

        return $this->useSmallIntBoolean ? (int) $value : ( $value ? $this->charTrue : $this->charFalse);
    }
}
