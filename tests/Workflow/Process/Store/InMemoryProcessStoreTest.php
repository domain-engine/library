<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

use DomainEngine\Library\Workflow\Process\ProcessStore;

final class InMemoryProcessStoreTest extends ProcessStoreContractTestCase
{
    protected function store(): ProcessStore
    {
        return new InMemoryProcessStore();
    }
}
