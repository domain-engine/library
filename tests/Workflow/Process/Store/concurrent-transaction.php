<?php
declare(strict_types=1);

/**
 * One transaction of PdoProcessStore in its own PHP process, for the locking tests of PdoProcessStoreTestCase.
 * It prints "ready" once it holds its locks, keeps them for a second, then commits.
 *
 * Usage: php concurrent-transaction.php continue|start <dsn> <user> <password>
 *   continue — finds the process of order-1, then stores it with quantity 3;
 *   start    — stores a new process of order-1 with quantity 5.
 */

use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Store\PdoProcessStore;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;

require __DIR__ . '/../../../../vendor/autoload.php';

$action = $argv[1] ?? '';
$pdo = new PDO($argv[2] ?? '', ($argv[3] ?? '') ?: null, ($argv[4] ?? '') ?: null);
$store = new PdoProcessStore($pdo);
$order = Correlation::of('orderId', 'order-1');
$pdo->beginTransaction();

if (!in_array($action, ['continue', 'start'], true)) {
    throw new LogicException(sprintf('Unknown action "%s".', $action));
}

$continued = null;

if ('continue' === $action) {
    $continued = $store->find(PrepaidOrderFulfilling::class, $order)
        ?? throw new LogicException('There is no process of order-1 to continue.');
}

if (null === $continued) {
    $store->save(new ProcessSnapshot(PrepaidOrderFulfilling::class, [$order], ['quantity' => 5], true));
}

fwrite(STDOUT, "ready\n");
usleep(1_000_000);

if (null !== $continued) {
    $store->save(new ProcessSnapshot($continued->process, $continued->correlations, ['quantity' => 3]));
}

$pdo->commit();
