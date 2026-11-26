<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process\Exception;

use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use RuntimeException;

/**
 * A ProcessStore refused a snapshot because one of its correlations identifies another stored process of its class:
 * ProcessAlreadyStored for a new snapshot, CorrelationTaken for a continued one.
 */
abstract class CorrelationConflict extends RuntimeException
{
    /**
     * What a store throws when $taken, a correlation of $snapshot, identifies another stored process.
     */
    public static function of(ProcessSnapshot $snapshot, Correlation $taken): self
    {
        return $snapshot->new
            ? ProcessAlreadyStored::for($snapshot->process, $taken)
            : CorrelationTaken::for($snapshot->process, $taken);
    }
}
