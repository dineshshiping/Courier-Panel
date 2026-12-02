<?php
/**
 * PDO कनेक्शन (real prepared statements, exceptions, utf8mb4, IST time zone)
 * और transaction retry helper.
 */
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = (array) config('db', []);
    $dsn = !empty($c['socket'])
        ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $c['socket'], $c['name'])
        : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int) ($c['port'] ?? 3306), $c['name']);
    $pdo = new PDO($dsn, (string) $c['user'], (string) $c['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+05:30'",
    ]);
    return $pdo;
}

/** एक query चलाकर statement लौटाए */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function q_one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function q_val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

/** MySQL error code (1062, 1213...) */
function db_error_code(Throwable $e): int
{
    if ($e instanceof PDOException && isset($e->errorInfo[1])) {
        return (int) $e->errorInfo[1];
    }
    return 0;
}

/** Duplicate key / deadlock / lock wait timeout: दोबारा चलाने लायक */
function db_is_retryable(Throwable $e): bool
{
    return in_array(db_error_code($e), [1062, 1213, 1205], true);
}

/**
 * Callback को transaction में चलाए। duplicate (1062) / deadlock (1213) / lock wait (1205)
 * पर पूरा transaction दोबारा चलाए।
 */
function db_transaction(callable $fn, int $maxAttempts = 5, bool $readCommitted = true)
{
    $pdo = db();
    $attempt = 0;
    while (true) {
        $attempt++;
        try {
            if ($readCommitted) {
                // gap lock कम होते हैं, एक साथ आने वाले insert में deadlock घटते हैं
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            $pdo->beginTransaction();
            $result = $fn($pdo, $attempt);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($attempt < $maxAttempts && db_is_retryable($e)) {
                usleep(random_int(5000, 40000) * $attempt);
                continue;
            }
            throw $e;
        }
    }
}
