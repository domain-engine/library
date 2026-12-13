<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

/**
 * A parent class holding protected state with a default, which subclasses may redeclare to change it.
 */
abstract class RemindingByDefault
{
    protected int $maxReminders = 3;
}
