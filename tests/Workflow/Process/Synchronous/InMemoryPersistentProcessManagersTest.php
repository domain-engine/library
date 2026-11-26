<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use DomainEngine\Library\Tests\Workflow\Process\Store\InMemoryProcessStore;
use DomainEngine\Library\Workflow\Process\ProcessStore;

final class InMemoryPersistentProcessManagersTest extends PersistentProcessManagersTestCase
{
    protected function newStore(): ProcessStore
    {
        return new InMemoryProcessStore();
    }
}
