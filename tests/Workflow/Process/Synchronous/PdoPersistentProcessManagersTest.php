<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use DomainEngine\Library\Tests\Workflow\Process\Store\PdoProcessStore;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use PDO;

/**
 * The same requests on the reference PDO store, so continuing a process goes through its update path.
 */
final class PdoPersistentProcessManagersTest extends PersistentProcessManagersTestCase
{
    protected function newStore(): ProcessStore
    {
        $pdo = new PDO('sqlite::memory:');

        foreach (PdoProcessStore::SCHEMA as $table) {
            $pdo->exec($table);
        }

        return new PdoProcessStore($pdo);
    }
}
