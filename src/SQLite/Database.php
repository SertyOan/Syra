<?php
namespace Syra\SQLite;

use DassaultSystemes\IS4IT\Logger;
use Syra\AbstractDatabase;

/**
 * Unlike other drivers, no transaction is kept open between commits: reads run in autocommit mode and a
 * transaction starts with BEGIN IMMEDIATE on the first write. A deferred transaction that has read data
 * cannot write once another process has committed (SQLITE_BUSY_SNAPSHOT in WAL mode, raised without
 * waiting for the busy timeout); BEGIN IMMEDIATE takes the write lock up front and waits for it.
 */
class Database extends AbstractDatabase {
    private const WRITE_STATEMENT = '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|WITH)\b/i';

    protected bool $translateDialect = false;

    public function __construct(string $dsn, bool $translateDialect = false) {
        $this->dsn = $dsn;
        $this->translateDialect = $translateDialect;
    }

    public function __get($property) {
        switch ($property) {
            case 'dsn':
            case 'link':
                return $this->{$property};
            default:
                throw new \Exception('Property does not exist');
        }
    }

    /** @override */
    public function connect() {
        if ($this->isConnected()) {
            throw new \Exception('Database connection already established');
        }

        try {
            $this->link = new \PDO($this->dsn, $this->user, $this->password, $this->options);
        }
        catch (\Exception $e) {
            error_log(__METHOD__.' | Database connection failed | '.$e->getMessage());
            throw new \Exception('Could not connect to database server');
        }
    }

    public function isConnected() {
        return $this->link instanceof \PDO;
    }
    
    /** @override */
    public function commit() {
        $this->checkConnection();

        if ($this->link->inTransaction() && !$this->link->commit()) {
            throw new \Exception('Could not commit database transaction');
        }
    }

    /** @override */
    public function rollback() {
        $this->checkConnection();

        if ($this->link->inTransaction() && !$this->link->rollBack()) {
            throw new \Exception('Could not rollback database transaction');
        }
    }

    /** @override */
    public function query($sql, $params = []): \PDOStatement {
        Logger::debug($sql);
        if ($this->translateDialect) {
            $sql = self::convertMysql2SQLite($sql);
        }

        // multi-statement SQL query used for migrations scripts
        // todo implement dummy nextRowset ?
        $lastStatement = null;
        foreach (self::splitSqlStatements($sql) as $statement) {
            if(str_starts_with($statement, '--')) {
                // skip comments
                continue;
            }
            if (preg_match(self::WRITE_STATEMENT, $statement)) {
                $this->beginWriteTransaction();
            }
            $lastStatement = parent::query($statement, $params);
        }
        return $lastStatement;
    }

    private function beginWriteTransaction(): void {
        $this->checkConnection();

        if (!$this->link->inTransaction()) {
            $this->link->exec('BEGIN IMMEDIATE');
        }
    }

    public static function splitSqlStatements(string $sql): array {
        $parts = preg_split('/;\s*\n/', $sql) ?: [];

        return array_map(static fn (string $chunk) => rtrim($chunk, " \t;\n\r"), $parts);
    }

    public static function convertMysql2SQLite(string $sql): string {
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);

        $sql = preg_replace('/\)\s*ENGINE\s*=\s*InnoDB[^;]*/i', ')', $sql) ?? $sql;

        $replacements = [
            ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' => '',
            ' CHARACTER SET utf8mb4' => '',
            ' COLLATE utf8mb4_unicode_ci' => '',
            " default charset 'utf8mb4'" => '',
            ' default charset utf8mb4' => '',
            " default COLLATE 'utf8mb4_unicode_ci'" => '',
            ' DEFAULT CHARSET=utf8mb4' => '',
            ' COLLATE=utf8mb4_unicode_ci' => '',
            'MEDIUMTEXT' => 'TEXT',
            'LONGTEXT' => 'TEXT',
            'TINYINT' => 'INTEGER',
            'SMALLINT' => 'INTEGER',
            'BIGINT' => 'INTEGER',
            ' unsigned' => '',
            ' UNSIGNED' => '',
            ' ON DELETE RESTRICT' => '',
            ' ON UPDATE RESTRICT' => '',
        ];
        $sql = str_replace(array_keys($replacements), array_values($replacements), $sql);

        $sql = preg_replace(
            '/`(\w+)`\s+INT(?:EGER)?\s+NOT\s+NULL\s+AUTO_INCREMENT/i',
            '`$1` INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL',
            $sql
        ) ?? $sql;

        $sql = preg_replace(
            '/,\s*CONSTRAINT\s+`PRIMARY`\s+PRIMARY\s+KEY\s*\([^)]+\)/i',
            '',
            $sql
        ) ?? $sql;

        $sql = preg_replace(
            '/ALTER\s+TABLE\s+`([^`]+)`\s+CHANGE\s+COLUMN\s+`([^`]+)`\s+`([^`]+)`[^;]*/i',
            'ALTER TABLE `$1` RENAME COLUMN `$2` TO `$3`',
            $sql
        ) ?? $sql;

        $sql = preg_replace(
            '/\s+AFTER\s+`[^`]+`/i',
            '',
            $sql
        ) ?? $sql;

        $sql = preg_replace(
            '/^\s*ALTER\s+TABLE\s+`[^`]+`\s+MODIFY\s+COLUMN.*$/mi',
            '',
            $sql
        ) ?? $sql;

        $sql = preg_replace('/(CREATE\s+(?:UNIQUE\s+)?INDEX[^;]+)\s+ASC\b/i', '$1', $sql) ?? $sql;

        return trim($sql);
    }
    
}
