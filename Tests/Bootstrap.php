<?php

require_once(__DIR__ . '/../vendor/autoload.php');

const DEPAGE_CACHE_PATH = 'cache';
const DEPAGE_BASE = 'base';

/**
 * Returns the given test configuration entry.
 *
 * An environment variable of the same name wins over the <var> entry in
 * Tests/PhpUnit.xml, so the suite can be pointed at a different database
 * server without editing any file, e.g. in CI:
 *
 *     DB_DSN="mysql:host=127.0.0.1;dbname=test_db" \
 *     DB_USER="test_db_user" \
 *     DB_PASSWD="test_db_password" \
 *     vendor/bin/phpunit --configuration Tests/PhpUnit.xml
 */
function depage_test_setting(string $name): string
{
    $value = getenv($name);

    if ($value !== false) {
        return $value;
    }

    return $GLOBALS[$name];
}

// prepareDatabase drops and rebuilds all tables; a second suite started
// while this one runs would delete its tables mid-test. The lock has to
// be held for the whole run — the handles stay in $GLOBALS (the
// bootstrap runs inside a scope that ends right after this file).
//
// A file lock alone is not enough: runs in different containers or on
// different hosts share one database server (e.g. through
// host.docker.internal) while their /tmp are different files, so they
// never see each other's lock. The authoritative mutex is therefore a
// database named lock (GET_LOCK) on a connection that is kept open
// until the process ends; the flock only makes duplicate local runs
// wait without occupying a database connection.
$GLOBALS['testLock'] = fopen(sys_get_temp_dir() . '/depage-xmldb-test.lock', 'c');
flock($GLOBALS['testLock'], LOCK_EX);

if (!preg_match('/dbname=([^;]+)/', depage_test_setting('DB_DSN'), $matches)) {
    fwrite(STDERR, "Could not determine the database name from DB_DSN for the test lock.\n");
    exit(1);
}

$lockConnection = null;

try {
    $lockConnection = new \PDO(depage_test_setting('DB_DSN'), depage_test_setting('DB_USER'), depage_test_setting('DB_PASSWD'));
} catch (\PDOException $e) {
    // the suite needs a database for every test, so an unreachable one is a
    // setup error rather than something to skip. Report the settings that
    // were tried instead of a bare PDO stack trace.
    fwrite(STDERR, "the test database is not reachable.\n"
        . "DB_DSN=" . depage_test_setting('DB_DSN') . "\n"
        . "DB_USER=" . depage_test_setting('DB_USER') . "\n"
        . "PDO said: " . $e->getMessage() . "\n"
        . "\n"
        . "Every test in this package needs a database. Point the suite at one\n"
        . "by setting the environment variables, or start one locally:\n"
        . "\n"
        . "    docker run --name depage-xmldb-test -e MYSQL_DATABASE=test_db \\\n"
        . "        -e MYSQL_USER=test_db_user -e MYSQL_PASSWORD=test_db_password \\\n"
        . "        -e MYSQL_ROOT_PASSWORD=root -p 3306:3306 -d mariadb:11\n"
        . "\n"
        . "See Docs/Developer.md for the details.\n");
    exit(1);
}

$lockConnection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$GLOBALS['testLockConnection'] = $lockConnection;

// named locks are server wide, so the database name is part of the
// lock name; runs against different databases must not block each other
// (the timeout per round is small so that the waiting gets announced)
$lockStatement = $lockConnection->prepare('SELECT GET_LOCK(?, 2)');
$lockName = 'depage-xmldb-test:' . $matches[1];

$announced = false;
while (true) {
    $lockStatement->execute([$lockName]);
    $acquired = $lockStatement->fetchColumn();
    $lockStatement->closeCursor();

    if ($acquired === null) {
        fwrite(STDERR, "Acquiring the test lock GET_LOCK('{$lockName}') failed.\n");
        exit(1);
    }
    if ($acquired == 1) {
        break;
    }

    if (!$announced) {
        echo "Waiting for another depage-xmldb test run on database {$matches[1]} to finish...\n";
        $announced = true;
    }
}

Depage\XmlDb\Tests\XmlDbTestCase::prepareDatabase();
