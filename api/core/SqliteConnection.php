<?php
/**
 * PDO connection to SQLite that avoids "database is locked" with parallel
 * requests.
 *
 * In WAL mode a write fails at once (without waiting for busy_timeout) when
 * the own connection still holds a stale read snapshot and another request has
 * written in the meantime. Such a snapshot is held by
 *  - transactions that start with PDO's "BEGIN" (deferred) and read first, and
 *  - SELECT statements whose result was not read completely (typically a
 *    single fetch() on a one-row query).
 *
 * Transactions therefore start with "BEGIN IMMEDIATE" here (the write lock is
 * awaited at the start). Since PDO does not track such transactions itself
 * (before PHP 8.4 inTransaction() does not report them), the connection keeps
 * the state. Before every write outside a transaction open read statements are
 * closed. If code keeps reading from a statement closed that way, the
 * connection throws a LogicException with OWNSHIFT_DB_STRICT=1 (tests), so no
 * rows go missing unnoticed.
 */
class SqliteConnection extends PDO {
    /** @var array<int, WeakReference<SqliteStatement>> */
    private array $openReads = [];
    private bool $strict;
    private bool $transactionOpen = false;

    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null) {
        parent::__construct($dsn, $username, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SqliteStatement::class, [$this]]);
        $this->strict = getenv('OWNSHIFT_DB_STRICT') === '1';
    }

    public function isStrict(): bool {
        return $this->strict;
    }

    public function beginTransaction(): bool {
        $this->beforeWrite();
        $this->transactionOpen = parent::exec('BEGIN IMMEDIATE') !== false;
        return $this->transactionOpen;
    }

    public function commit(): bool {
        // If COMMIT fails (e.g. locked), the transaction stays open
        if (parent::exec('COMMIT') === false) {
            return false;
        }
        $this->transactionOpen = false;
        return true;
    }

    /**
     * If SQLite already rolled the transaction back after an error (e.g. out
     * of memory), rollBack() returns false instead of a new error that would
     * hide the original one.
     */
    public function rollBack(): bool {
        try {
            return parent::exec('ROLLBACK') !== false;
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'no transaction is active') === false) {
                throw $e;
            }
            return false;
        } finally {
            $this->transactionOpen = false;
        }
    }

    public function inTransaction(): bool {
        return $this->transactionOpen;
    }

    public function exec(string $statement): int|false {
        if (self::isWrite($statement)) {
            $this->beforeWrite();
        }
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $writes = self::isWrite($query);
        if ($writes) {
            $this->beforeWrite();
        }
        $stmt = $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
        if ($stmt instanceof SqliteStatement && !$writes) {
            $this->readOpened($stmt);
        }
        return $stmt;
    }

    /** @internal */
    public function readOpened(SqliteStatement $stmt): void {
        if ($stmt->columnCount() > 0) {
            $this->openReads[spl_object_id($stmt)] = WeakReference::create($stmt);
        }
    }

    /** @internal */
    public function readClosed(SqliteStatement $stmt): void {
        unset($this->openReads[spl_object_id($stmt)]);
    }

    /**
     * Closes open read statements so the following write does not fail on a
     * stale snapshot. Not needed inside a transaction.
     *
     * @internal
     */
    public function beforeWrite(): void {
        if ($this->inTransaction()) {
            return;
        }
        foreach ($this->openReads as $reference) {
            $reference->get()?->closedBeforeWrite();
        }
        $this->openReads = [];
    }

    public static function isWrite(string $sql): bool {
        return (bool)preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP)\b/i', $sql);
    }
}

/**
 * Statement that tells its connection whether it still holds an open read cursor.
 */
class SqliteStatement extends PDOStatement {
    private SqliteConnection $connection;
    private bool $closedAutomatically = false;

    protected function __construct(SqliteConnection $connection) {
        $this->connection = $connection;
    }

    public function execute(?array $params = null): bool {
        $writes = SqliteConnection::isWrite($this->queryString);
        if ($writes) {
            $this->connection->beforeWrite();
        }
        $this->closedAutomatically = false;
        $result = parent::execute($params);
        if (!$writes) {
            $this->connection->readOpened($this);
        }
        return $result;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        $this->assertNotClosedAutomatically();
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if ($row === false) {
            $this->connection->readClosed($this);
        }
        return $row;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        $this->assertNotClosedAutomatically();
        $rows = parent::fetchAll($mode, ...$args);
        $this->connection->readClosed($this);
        return $rows;
    }

    public function fetchColumn(int $column = 0): mixed {
        $this->assertNotClosedAutomatically();
        return parent::fetchColumn($column);
    }

    public function closeCursor(): bool {
        $this->connection->readClosed($this);
        return parent::closeCursor();
    }

    /** @internal */
    public function closedBeforeWrite(): void {
        parent::closeCursor();
        $this->closedAutomatically = true;
    }

    private function assertNotClosedAutomatically(): void {
        if ($this->closedAutomatically && $this->connection->isStrict()) {
            throw new LogicException(
                'Read statement was closed before a write and is still being read. '
                . 'Read it completely first (fetchAll), then write: ' . trim($this->queryString)
            );
        }
    }
}
