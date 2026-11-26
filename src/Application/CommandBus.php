<?php
declare(strict_types=1);

namespace DomainEngine\Library\Application;

/**
 * Delivers a command to its single handler.
 */
interface CommandBus
{
    public function dispatch(Command $command): void;
}
