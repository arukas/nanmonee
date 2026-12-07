<?php

namespace App\Services\Telegram;

/**
 * Normalized Telegram API response. The raw error description is kept only in
 * memory and is never written to the database or application logs.
 */
final class TelegramResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly array $result = [],
        public readonly ?int $errorCode = null,
        public readonly ?string $failure = null,
        public readonly ?int $retryAfter = null,
        public readonly ?string $description = null,
    ) {
    }

    public static function success(array $result = []): self
    {
        return new self(true, $result);
    }

    public static function failure(
        string $failure,
        ?int $errorCode = null,
        ?int $retryAfter = null,
        ?string $description = null,
    ): self {
        return new self(false, [], $errorCode, $failure, $retryAfter, $description);
    }

    public function isRateLimited(): bool
    {
        return $this->errorCode === 429;
    }

    public function isTokenFailure(): bool
    {
        return $this->errorCode === 401 || $this->errorCode === 404;
    }

    public function isTransportFailure(): bool
    {
        return $this->failure === 'connection_failed';
    }
}
