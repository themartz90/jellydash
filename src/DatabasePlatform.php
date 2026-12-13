<?php

declare(strict_types=1);

namespace Mk\Framework;

/**
 * Keeps the small amount of schema SQL that differs between MariaDB and
 * SQLite in one place. Application queries remain handled by Dibi.
 */
final class DatabasePlatform
{
    private bool $sqlite;
    /** @var array<string, true>|null */
    private ?array $tablesCache = null;
    /** @var array<string, array<string, true>> */
    private array $columnsCache = [];
    /** @var array<string, array<string, true>> */
    private array $indexesCache = [];

    public function __construct(private readonly \Dibi\Connection $connection)
    {
        $this->sqlite = self::isSqliteDriver((string) $connection->getConfig('driver'));
    }

    public function connection(): \Dibi\Connection
    {
        return $this->connection;
    }

    public function clearMetadataCache(): void
    {
        $this->tablesCache = null;
        $this->columnsCache = [];
        $this->indexesCache = [];
    }

    public static function isSqliteDriver(string $driver): bool
    {
        return in_array(strtolower($driver), ['sqlite', 'sqlite3'], true);
    }

    public function isSqlite(): bool
    {
        return $this->sqlite;
    }

    public function createTable(string $mariaDbSql, string $sqliteSql): void
    {
        $this->connection->query($this->sqlite ? $sqliteSql : $mariaDbSql);
        $this->tablesCache = null;
    }

    /** @phpstan-impure */
    public function tableExists(string $table): bool
    {
        if ($this->tablesCache === null) {
            $tables = [];
            foreach ($this->connection->getDriver()->getReflector()->getTables() as $info) {
                $tables[strtolower((string) $info['name'])] = true;
            }
            $this->tablesCache = $tables;
        }

        return isset($this->tablesCache[strtolower($table)]);
    }

    /** @phpstan-impure */
    public function columnExists(string $table, string $column): bool
    {
        $tableKey = strtolower($table);
        if (!isset($this->columnsCache[$tableKey])) {
            $columns = [];
            foreach ($this->connection->getDriver()->getReflector()->getColumns($table) as $info) {
                $columns[strtolower((string) $info['name'])] = true;
            }
            $this->columnsCache[$tableKey] = $columns;
        }

        return isset($this->columnsCache[$tableKey][strtolower($column)]);
    }

    public function addColumn(
        string $table,
        string $mariaDbDefinition,
        string $sqliteDefinition,
    ): void {
        unset($this->columnsCache[strtolower($table)]);
        $escapedTable = $this->connection->getDriver()->escapeIdentifier($table);
        $definition = $this->sqlite ? $sqliteDefinition : $mariaDbDefinition;
        $this->connection->query('ALTER TABLE ' . $escapedTable . ' ADD COLUMN ' . $definition);
    }

    /**
     * MariaDB schemas declare their indexes inside CREATE TABLE. SQLite needs
     * separate CREATE INDEX statements.
     *
     * @param list<string> $columns
     */
    public function createSqliteIndex(string $name, string $table, array $columns): void
    {
        if (!$this->sqlite) {
            return;
        }

        unset($this->indexesCache[strtolower($table)]);
        $driver = $this->connection->getDriver();
        $escapedColumns = array_map($driver->escapeIdentifier(...), $columns);

        $this->connection->query(sprintf(
            'CREATE INDEX IF NOT EXISTS %s ON %s (%s)',
            $driver->escapeIdentifier($name),
            $driver->escapeIdentifier($table),
            implode(', ', $escapedColumns),
        ));
    }

    /**
     * Add an ordinary index to an existing installation on either backend.
     * The recheck keeps concurrent first requests from turning a harmless
     * duplicate-index race into a failed schema initialization.
     *
     * @param list<string> $columns
     */
    public function createIndexIfMissing(string $name, string $table, array $columns): void
    {
        if ($this->indexExists($table, $name)) {
            return;
        }

        unset($this->indexesCache[strtolower($table)]);
        $driver = $this->connection->getDriver();
        $escapedColumns = array_map($driver->escapeIdentifier(...), $columns);

        try {
            $this->connection->query(sprintf(
                'CREATE INDEX %s ON %s (%s)',
                $driver->escapeIdentifier($name),
                $driver->escapeIdentifier($table),
                implode(', ', $escapedColumns),
            ));
        } catch (\Dibi\Exception $e) {
            if (!$this->indexExists($table, $name)) {
                throw $e;
            }
        }
    }

    /** @phpstan-impure */
    private function indexExists(string $table, string $name): bool
    {
        $tableKey = strtolower($table);
        if (!isset($this->indexesCache[$tableKey])) {
            $indexes = [];
            foreach ($this->connection->getDriver()->getReflector()->getIndexes($table) as $info) {
                $indexes[strtolower((string) $info['name'])] = true;
            }
            $this->indexesCache[$tableKey] = $indexes;
        }

        return isset($this->indexesCache[$tableKey][strtolower($name)]);
    }
}
