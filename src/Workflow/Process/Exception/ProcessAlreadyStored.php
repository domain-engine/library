<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process\Exception;

use DomainEngine\Library\Workflow\Process\Correlation;

/**
 * Thrown by a ProcessStore asked to store a new process whose correlation already identifies a stored one —
 * usually because the event that starts the process was delivered twice.
 */
final class ProcessAlreadyStored extends CorrelationConflict
{
    public static function for(string $process, Correlation $correlation): self
    {
        return new self(sprintf(
            'A process %s correlated with %s is already stored, and a new one would replace it. '
            . 'The event that starts it was probably delivered twice.',
            $process,
            $correlation->describe(),
        ));
    }
}
