<?php

declare(strict_types=1);

namespace DocumentToMarkdown\Exception;

class RateLimitException extends ApiException
{
    public function __construct(
        string $message = 'Rate limit exceeded',
        public readonly int $retryAfter = 60,
        ?string $runId = null,
    ) {
        parent::__construct($message, runId: $runId);
    }
}
