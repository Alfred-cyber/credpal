<?php
// ================================================================
// CREDPAL — PDO Database Singleton
// ================================================================

class DB
{
    private static ?PDO $instance = null;

    public static function conn(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
            );
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            try {
                self::$instance = new PDO($dsn, DB_USER, DB_PASS, $options);
            } catch (PDOException $e) {
                Response::error('Database connection failed: ' . $e->getMessage(), 500);
                exit;
            }
        }
        return self::$instance;
    }

    // ---- Convenience helpers ----

    /** Run a query and return all rows */
    public static function all(string $sql, array $params = []): array
    {
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Run a query and return a single row */
    public static function row(string $sql, array $params = []): ?array
    {
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Run a query and return a single scalar value */
    public static function val(string $sql, array $params = []): mixed
    {
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** Execute (INSERT / UPDATE / DELETE), return affected rows */
    public static function run(string $sql, array $params = []): int
    {
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /** Execute INSERT and return last insert ID */
    public static function insert(string $sql, array $params = []): int
    {
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        return (int) self::conn()->lastInsertId();
    }

    /** Begin a transaction */
    public static function begin(): void
    {
        self::conn()->beginTransaction();
    }

    /** Commit a transaction */
    public static function commit(): void
    {
        self::conn()->commit();
    }

    /** Roll back a transaction */
    public static function rollback(): void
    {
        self::conn()->rollBack();
    }

    /** Paginate: returns ['data' => [...], 'meta' => [...]] */
    public static function paginate(string $sql, array $params, int $page, int $perPage): array
    {
        $countSql = 'SELECT COUNT(*) FROM (' . $sql . ') AS _count';
        $total    = (int) self::val($countSql, $params);

        $offset  = ($page - 1) * $perPage;
        $rows    = self::all($sql . " LIMIT $perPage OFFSET $offset", $params);

        return [
            'data' => $rows,
            'meta' => [
                'total'       => $total,
                'per_page'    => $perPage,
                'current_page'=> $page,
                'last_page'   => (int) ceil($total / $perPage),
            ],
        ];
    }
}
