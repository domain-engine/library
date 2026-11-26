<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

use LogicException;

/**
 * Always runs: on a database file, so that several connections share it.
 */
final class SqlitePdoProcessStoreTest extends PdoProcessStoreTestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'process-store-') ?: throw new LogicException('No temporary file.');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    protected function database(): array
    {
        return ['sqlite:' . $this->file, null, null];
    }

    protected function schema(): array
    {
        return PdoProcessStore::SCHEMA;
    }

    protected function locksRows(): bool
    {
        return false;
    }
}
