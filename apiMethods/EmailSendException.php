<?php

declare(strict_types=1);

final class EmailSendException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly array $details = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function details(): array
    {
        return $this->details;
    }
}
