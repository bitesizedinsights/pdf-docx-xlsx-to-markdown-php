<?php

declare(strict_types=1);

namespace DocumentToMarkdown\Exception;

use DocumentToMarkdown\DTO\ConvertedDocument;
use Throwable;

/**
 * A batch of `Client::convertMany()` failed. Every batch is a separate, billed run, so this exception keeps the
 * results of the batches that completed before. The original error is `getPrevious()`; `getCode()`, `$runId` and
 * `$statusMessage` come from the failed batch. No further batch is started and nothing is repeated.
 */
final class BatchException extends ApiException
{
    /**
     * @param  list<ConvertedDocument>  $results  Results of all batches completed before the failure.
     * @param  int  $batch  Number of the failed batch, starting at 1.
     * @param  int  $batchCount  Number of batches of the whole call.
     * @param  array<int|string, string>  $failedUrls  URLs of the failed batch, with their original keys. Its run may
     *                                                 have been started, may have converted (and billed) some of them
     *                                                 and may still be working: look at it before converting
     *                                                 them again.
     * @param  array<int|string, string>  $pendingUrls  URLs of the batches that were never started, original keys.
     * @param  string|null  $runId  Run of the failed batch. Null when unknown, which does not prove that none was
     *                              started (for example after a timeout of the run-start request).
     */
    public function __construct(
        Throwable $previous,
        public readonly array $results,
        public readonly int $batch,
        public readonly int $batchCount,
        public readonly array $failedUrls,
        public readonly array $pendingUrls,
        ?string $runId = null,
    ) {
        parent::__construct(
            "Batch {$batch} of {$batchCount} failed: {$previous->getMessage()}",
            (int) $previous->getCode(),
            $previous,
            $runId,
            $previous instanceof ApiException ? $previous->statusMessage : null,
        );
    }
}
