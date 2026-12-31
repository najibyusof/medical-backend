<?php

namespace App\Services\AI;

use RuntimeException;

class DocumentProcessingException extends RuntimeException
{
    public function __construct(
        string $message,
        public string $errorCode = 'processing_error',
        public string $stage = 'pipeline',
        public bool $retryable = true,
    ) {
        parent::__construct($message);
    }
}
