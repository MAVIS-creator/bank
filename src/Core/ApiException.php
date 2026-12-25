<?php

declare(strict_types=1);

namespace CampusCart\Core;

use RuntimeException;

final class ApiException extends RuntimeException
{
    public readonly int $httpStatus;
    public readonly string $errorCode;
    /** @var array<string, mixed>|null */
    public readonly ?array $details;

    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(
        int $httpStatus,
        string $errorCode,
        string $message,
        ?array $details = null
    ) {
        parent::__construct($message, $httpStatus);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        $this->details = $details;
    }
}
