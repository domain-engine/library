<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

/**
 * A parent class holding state, to show that state declared in parents is part of a snapshot.
 */
abstract class Reminding
{
    private int $reminders = 0;

    protected function remind(): void
    {
        ++$this->reminders;
    }
}
