<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

/** Thrown when something tries to change a visit that has already been signed. */
final class VisitLockedException extends \RuntimeException
{
    public function __construct(string $message = 'This visit has been signed and can no longer be changed. Add an addendum instead.')
    {
        parent::__construct($message);
    }
}
