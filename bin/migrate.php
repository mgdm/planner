<?php

declare(strict_types=1);

use App\Database\Connection;
use App\Database\Migrator;

require dirname(__DIR__) . '/vendor/autoload.php';
$pdo = Connection::open(getenv('DB_PATH') ?: dirname(__DIR__) . '/var/planner.sqlite');
$versions = (new Migrator($pdo, dirname(__DIR__) . '/database/migrations'))->migrate();
echo $versions === [] ? "Database is up to date.\n" : 'Applied: ' . implode(', ', $versions) . "\n";
