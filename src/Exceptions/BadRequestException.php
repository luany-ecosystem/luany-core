<?php

namespace Luany\Core\Exceptions;

/**
 * The client sent a request that cannot be processed, such as an invalid Host
 * header. luany/framework 1.18.2 and later answers 400.
 */
class BadRequestException extends \InvalidArgumentException
{
    public function __construct(string $message = 'Bad Request', ?\Throwable $previous = null)
    {
        parent::__construct($message, 400, $previous);
    }
}
