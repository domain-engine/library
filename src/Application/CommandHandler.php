<?php
declare(strict_types=1);

namespace DomainEngine\Library\Application;

use Attribute;

/**
 * Marks the method that handles the command in its parameter type; the application's command bus routes
 * commands to it.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class CommandHandler
{
}
