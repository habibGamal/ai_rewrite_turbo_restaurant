<?php

namespace App\Services\CloudBackup;

use RuntimeException;

/**
 * A failure talking to the turbo-agent. The message is Arabic and safe to
 * show to the vendor as it is.
 */
class CloudBackupException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'error', public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
