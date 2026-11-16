<?php

declare(strict_types=1);

namespace DocumentToMarkdown\Exception;

use Throwable;

/**
 * HTTP 402: the Apify account reached its monthly usage or spending limit (or the feature is not available to it).
 * Never retried; raise the limit in the Apify Console and run again.
 */
final class SpendingLimitException extends ApiException
{
    /**
     * @param  string|null  $errorType  Apify's error `type` from the response body, e.g. `platform-feature-disabled`.
     */
    public function __construct(
        string $message = 'Apify spending or usage limit reached',
        int $code = 402,
        ?Throwable $previous = null,
        ?string $runId = null,
        ?string $statusMessage = null,
        public readonly ?string $errorType = null,
    ) {
        parent::__construct($message, $code, $previous, $runId, $statusMessage);
    }
}
