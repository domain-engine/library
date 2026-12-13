<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process\Exception;

use DomainEngine\Library\Workflow\Process\Correlation;

/**
 * Thrown by a ProcessStore asked to store a continued process with a correlation that already identifies another
 * stored process of its class: a correlation identifies one process, so storing it would make one of them unfindable.
 */
final class CorrelationTaken extends CorrelationConflict
{
    public static function for(string $process, Correlation $correlation): self
    {
        return new self(sprintf(
            'A process %s cannot be stored correlated with %s: another stored process of that class already is. '
            . 'Check where the value of its property $%s comes from.',
            $process,
            $correlation->describe(),
            $correlation->property,
        ));
    }
}
