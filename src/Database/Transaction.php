<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use Throwable;
use WeakMap;

final class Transaction
{
    /** @var WeakMap<PDO, int>|null */
    private static ?WeakMap $depths = null;

    /** Nested repository operations use savepoints inside the service's atomic operation. */
    public static function run(PDO $pdo, callable $operation): mixed
    {
        self::$depths ??= new WeakMap();
        $depth = self::$depths[$pdo] ?? 0;
        $savepoint = 'transaction_' . $depth;
        $pdo->exec($depth === 0 ? 'BEGIN IMMEDIATE' : 'SAVEPOINT ' . $savepoint);
        self::$depths[$pdo] = $depth + 1;
        try {
            $result = $operation();
            $pdo->exec($depth === 0 ? 'COMMIT' : 'RELEASE SAVEPOINT ' . $savepoint);
            return $result;
        } catch (Throwable $error) {
            $pdo->exec($depth === 0 ? 'ROLLBACK' : 'ROLLBACK TO SAVEPOINT ' . $savepoint);
            if ($depth !== 0) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $error;
        } finally {
            self::$depths[$pdo] = $depth;
        }
    }
}
