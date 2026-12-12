<?php

namespace App\Exceptions;

use RuntimeException;

/** A reassignment that cannot be made, with the HTTP status the caller should answer with (404, 409 or 422). */
class InquiryReassignmentException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
