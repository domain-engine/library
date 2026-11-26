<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

/**
 * Runs on PostgreSQL when PROCESS_STORE_PGSQL_DSN names an empty test database, e.g.
 * "pgsql:host=127.0.0.1;dbname=test", with PROCESS_STORE_PGSQL_USER and PROCESS_STORE_PGSQL_PASSWORD.
 * spec/tools/database-tests.sh starts one in Docker.
 */
final class PostgresPdoProcessStoreTest extends PdoProcessStoreTestCase
{
    protected function environmentPrefix(): string
    {
        return 'PGSQL';
    }

    protected function schema(): array
    {
        return PdoProcessStore::SCHEMA;
    }
}
