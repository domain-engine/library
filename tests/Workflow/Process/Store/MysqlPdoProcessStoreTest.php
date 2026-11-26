<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

/**
 * Runs on MySQL when PROCESS_STORE_MYSQL_DSN names an empty test database, e.g.
 * "mysql:host=127.0.0.1;dbname=test;charset=utf8mb4", with PROCESS_STORE_MYSQL_USER and PROCESS_STORE_MYSQL_PASSWORD.
 * spec/tools/database-tests.sh starts one in Docker.
 */
final class MysqlPdoProcessStoreTest extends PdoProcessStoreTestCase
{
    protected function environmentPrefix(): string
    {
        return 'MYSQL';
    }

    protected function schema(): array
    {
        return PdoProcessStore::SCHEMA_MYSQL;
    }
}
