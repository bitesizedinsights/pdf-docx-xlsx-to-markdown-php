<?php

declare(strict_types=1);

namespace DocumentToMarkdown;

use Closure;
use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Exception\MissingApiKeyException;
use DocumentToMarkdown\Exception\RateLimitException;
use DocumentToMarkdown\Exception\SpendingLimitException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class Client
{
    private const FAILED_STATUSES = ['FAILED', 'ABORTED', 'TIMED-OUT'];

    private const RUNNING_STATUSES = ['READY', 'RUNNING'];

    /** Seconds a request may run past the deadline, so a long poll of the remaining time can still answer. */
    private const DEADLINE_GRACE_SECONDS = 5;

    /** Minimum seconds for reading the results of a successful run, even when the deadline is nearly used up. */
    private const RESULTS_WINDOW_SECONDS = 30;

    /** cURL errors raised before the request is sent: resolve proxy (5) or host (6), connect (7), TLS (35). */
    private const UNSENT_CURL_ERRORS = [5, 6, 7, 35];

    /** Longest wait Apify allows per request. */
    private const MAX_WAIT_SECONDS = 60;

    private readonly Config $config;

    private readonly ClientInterface $http;

    private ?string $apiKey = null;

    /** @var Closure(float): void */
    private readonly Closure $sleeper;

    /**
     * @param  (Closure(float): void)|null  $sleeper  Waits the given seconds between retries; replaced in tests.
     */
    public function __construct(?Config $config = null, ?ClientInterface $http = null, ?Closure $sleeper = null)
    {
        $this->config = $config ?? new Config;
        $this->http = $http ?? new HttpClient;
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * Set the Apify API key. Without it, `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment is used.
     */
    public function setApifyKey(string $apiKey): static
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * Convert documents to Markdown and return one result per processed document.
     *
     * Rows come back in the order the Actor finished them, not necessarily the input order; match them by
     * `ConvertedDocument::$url`. Fewer rows than URLs come back on the free plan (first 3 documents), with duplicate
     * URLs (processed once), at the spending limit or after a shutdown. Use `Results::missingIndexes()`,
     * `Results::unprocessed()` and `Results::isComplete()` to find documents without a row. A row with an error
     * code, including `time_limit` (skipped for lack of time), counts as processed.
     *
     * @param  list<string>  $urls  Public http(s) links to PDF, DOCX, PPTX, XLSX, HTML or image files, 1 to 100,
     *                              up to 50 MB each.
     * @param  bool  $ocr  Read scanned pages and images with OCR (billed at the OCR page price).
     * @param  bool  $extractTables  Return tables as Markdown and rows of cells.
     * @param  bool  $fastMode  Read plain PDF text pages directly (faster, same price).
     * @param  int  $chunkSize  Also split into RAG chunks of this many tokens; 0 = none, else 100 to 4000.
     * @param  int  $maxPagesPerDocument  Convert only the first N pages of each document, 1 to 200.
     * @param  int|null  $runTimeout  Apify's time limit of this run in seconds; overrides `Config::$runTimeout`.
     *                                Null = use the Config value, 0 = send none (the Actor's own default applies).
     * @return list<ConvertedDocument>
     *
     * @throws InvalidArgumentException when an argument is outside the Actor's input schema limits
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function convert(
        array $urls,
        bool $ocr = true,
        bool $extractTables = true,
        bool $fastMode = true,
        int $chunkSize = 0,
        int $maxPagesPerDocument = 100,
        ?int $runTimeout = null,
    ): array {
        $this->validateInput($urls, $chunkSize, $maxPagesPerDocument);

        if ($runTimeout !== null && $runTimeout < 0) {
            throw new InvalidArgumentException("runTimeout must be null, 0 or a positive number, got {$runTimeout}.");
        }

        $input = [
            'urls' => $urls,
            'ocr' => $ocr,
            'extractTables' => $extractTables,
            'fastMode' => $fastMode,
            'chunkSize' => $chunkSize,
            'maxPagesPerDocument' => $maxPagesPerDocument,
        ];

        $deadline = microtime(true) + $this->config->timeout;
        $run = $this->startRun($input, $runTimeout, $deadline);
        $run = $this->awaitRun($run, $deadline);

        $datasetId = $this->datasetId($run);

        return $this->fetchDocuments($datasetId, max($deadline, microtime(true) + self::RESULTS_WINDOW_SECONDS));
    }

    /**
     * @param  array<mixed>  $urls
     *
     * @throws InvalidArgumentException
     */
    private function validateInput(array $urls, int $chunkSize, int $maxPagesPerDocument): void
    {
        $count = count($urls);

        if ($count < 1 || $count > 100) {
            throw new InvalidArgumentException("urls must contain 1 to 100 links, got {$count}.");
        }

        foreach ($urls as $index => $url) {
            if (! is_string($url)) {
                throw new InvalidArgumentException("urls[{$index}] must be a string.");
            }

            if (strlen($url) > 2048) {
                throw new InvalidArgumentException("urls[{$index}] must be at most 2048 characters.");
            }
        }

        if ($chunkSize !== 0 && ($chunkSize < 100 || $chunkSize > 4000)) {
            throw new InvalidArgumentException("chunkSize must be 0 (no chunks) or 100 to 4000, got {$chunkSize}.");
        }

        if ($maxPagesPerDocument < 1 || $maxPagesPerDocument > 200) {
            throw new InvalidArgumentException(
                "maxPagesPerDocument must be 1 to 200, got {$maxPagesPerDocument}.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  int|null  $runTimeout  Per-call override of the run's `timeout` query parameter (0 = send none).
     * @return array<mixed>
     */
    private function startRun(array $input, ?int $runTimeout, float $deadline): array
    {
        $actor = str_replace('/', '~', $this->config->actorId);
        $options = ['json' => $input];
        $limit = $runTimeout ?? $this->config->runTimeout ?? $this->config->timeout;

        if ($limit > 0) {
            $options['query'] = ['timeout' => $limit];
        }

        $result = $this->request('POST', "/acts/{$actor}/runs", $options, deadline: $deadline);

        return $this->runData($result);
    }

    /**
     * @param  array<mixed>  $run
     * @return array<mixed>
     */
    private function awaitRun(array $run, float $deadline): array
    {
        while (true) {
            $status = $run['status'] ?? null;

            if ($status === 'SUCCEEDED') {
                return $run;
            }

            if (is_string($status) && in_array($status, self::FAILED_STATUSES, true)) {
                $failedId = $run['id'] ?? null;
                $statusMessage = $this->statusMessage($run);
                $detail = $statusMessage === null ? '' : ': '.mb_substr($this->cleanText($statusMessage), 0, 500);

                throw new ApiException(
                    "Actor run ended with status {$status}{$detail}",
                    runId: is_string($failedId) ? $failedId : null,
                    statusMessage: $statusMessage,
                );
            }

            if (! is_string($status) || ! in_array($status, self::RUNNING_STATUSES, true)) {
                throw new ApiException('Invalid API response: missing or unknown run status');
            }

            $runId = $run['id'] ?? null;

            if (! is_string($runId)) {
                throw new ApiException('Invalid API response: missing run ID');
            }

            $remaining = (int) ceil($deadline - microtime(true));

            if ($remaining <= 0) {
                $suffix = $this->tryAbort($runId) ? ' and was aborted' : '';

                throw new ApiException(
                    "Actor run did not finish within {$this->config->timeout} seconds{$suffix}",
                    runId: $runId,
                    statusMessage: $this->statusMessage($run),
                );
            }

            $retrySkipped = false;

            try {
                $result = $this->request('GET', "/actor-runs/{$runId}", [
                    'query' => ['waitForFinish' => min(self::MAX_WAIT_SECONDS, $remaining)],
                ], deadline: $deadline, retrySkipped: $retrySkipped);
            } catch (ApiException $e) {
                // The deadline ends the wait here, so the run must not keep running and billing.
                if ($retrySkipped || microtime(true) >= $deadline) {
                    $this->tryAbort($runId);
                }

                throw $e;
            }

            $run = $this->runData($result);
        }
    }

    /**
     * The run's statusMessage as a control-character-free string capped at 2000 characters, or null when it is
     * missing, not a string or empty.
     *
     * @param  array<mixed>  $run
     */
    private function statusMessage(array $run): ?string
    {
        $message = $run['statusMessage'] ?? null;

        if (! is_string($message)) {
            return null;
        }

        $message = trim(mb_substr($this->cleanText($message), 0, 2000));

        return $message === '' ? null : $message;
    }

    private function cleanText(string $text): string
    {
        return (string) preg_replace('/[\\x00-\\x1F\\x7F\\s]+/u', ' ', $text);
    }

    /**
     * Ask Apify to stop a run. Returns the run data in its new state, usually ABORTING or ABORTED.
     *
     * @return array<mixed>
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function abort(string $runId): array
    {
        return $this->runData($this->request('POST', '/actor-runs/'.rawurlencode($runId).'/abort'));
    }

    /** Best-effort abort with a short request timeout; true when Apify accepted it, never throws. */
    private function tryAbort(string $runId): bool
    {
        try {
            $this->request(
                'POST',
                '/actor-runs/'.rawurlencode($runId).'/abort',
                [],
                min(10, $this->config->requestTimeout),
                0,
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<mixed>  $run
     */
    private function datasetId(array $run): string
    {
        $datasetId = $run['defaultDatasetId'] ?? null;

        if (! is_string($datasetId) || $datasetId === '') {
            throw new ApiException('Invalid API response: missing dataset ID');
        }

        return $datasetId;
    }

    /**
     * @return list<ConvertedDocument>
     */
    private function fetchDocuments(string $datasetId, float $deadline): array
    {
        $items = $this->request(
            'GET',
            "/datasets/{$datasetId}/items",
            ['query' => ['format' => 'json']],
            deadline: $deadline,
        );

        $documents = [];

        foreach (array_values($items) as $index => $item) {
            try {
                if (! is_array($item)) {
                    throw new InvalidArgumentException('Item must be an object');
                }

                $documents[] = ConvertedDocument::fromArray($item);
            } catch (InvalidArgumentException $e) {
                throw new ApiException("Invalid dataset item at index {$index}: ".$e->getMessage(), 0, $e);
            }
        }

        return $documents;
    }

    /**
     * @param  array<mixed>  $result
     * @return array<mixed>
     */
    private function runData(array $result): array
    {
        $data = $result['data'] ?? null;

        if (! is_array($data)) {
            throw new ApiException('Invalid API response: missing run data');
        }

        return $data;
    }

    /**
     * @throws MissingApiKeyException
     */
    private function resolveApiKey(): string
    {
        $key = $this->apiKey ?: (getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN'));

        if (! is_string($key) || $key === '') {
            throw new MissingApiKeyException;
        }

        return $key;
    }

    /**
     * Sends a request and retries what is safe to repeat: rate limits (429, the request was not processed), server
     * errors (5xx) and connection failures. Starting a run (POST) is only repeated after a 429 or a failed
     * connection, because after a 5xx or a timeout the run may already exist and a repeat would bill it twice.
     *
     * With a deadline, no retry is started whose wait would pass it and each request's timeout is cut to the time left.
     *
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    private function request(
        string $method,
        string $path,
        array $options = [],
        ?int $timeout = null,
        ?int $maxRetries = null,
        ?float $deadline = null,
        bool &$retrySkipped = false,
    ): array {
        $maxRetries ??= $this->config->maxRetries;
        $options['headers'] = [
            'Authorization' => 'Bearer '.$this->resolveApiKey(),
            'Accept' => 'application/json',
        ];
        $baseTimeout = $timeout ?? $this->config->requestTimeout;

        for ($attempt = 0; ; $attempt++) {
            $options['timeout'] = $this->cappedTimeout($baseTimeout, $deadline);

            try {
                $response = $this->http->request($method, rtrim($this->config->baseUrl, '/').$path, $options);
                $decoded = json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
            } catch (BadResponseException $e) {
                $status = $e->getResponse()->getStatusCode();
                $retryable = $status === 429 || ($status >= 500 && $method !== 'POST');
                $retryAfter = in_array($status, [429, 503], true) ? $this->parseRetryAfter($e) : null;
                $delay = $retryable && $attempt < $maxRetries ? $this->retryDelay($attempt, $retryAfter) : null;

                if ($delay !== null && ! $this->endsBeforeDeadline($delay, $deadline)) {
                    $retrySkipped = true;
                    $delay = null;
                }

                if ($delay === null) {
                    $this->handleBadResponse($e);
                }

                ($this->sleeper)($delay);

                continue;
            } catch (JsonException $e) {
                throw new ApiException('Invalid API response: malformed JSON', 0, $e);
            } catch (GuzzleException $e) {
                // A run start is only repeated when the request provably never reached the server.
                $retryable = $method !== 'POST' || $this->neverSent($e);

                if ($retryable && $attempt < $maxRetries) {
                    $delay = $this->retryDelay($attempt, null) ?? 0.0;

                    if ($this->endsBeforeDeadline($delay, $deadline)) {
                        ($this->sleeper)($delay);

                        continue;
                    }

                    $retrySkipped = true;
                }

                throw new ApiException('API request failed: '.$e->getMessage(), 0, $e);
            }

            if (! is_array($decoded)) {
                throw new ApiException('Invalid API response: unexpected JSON');
            }

            return $decoded;
        }
    }

    /**
     * True only when the failure proves that the request never reached the server, so repeating it cannot start a
     * second run. A `ConnectException` alone is not enough: Guzzle 7 also throws it when a sent request times out
     * (cURL error 28) or gets no reply (52).
     */
    private function neverSent(GuzzleException $e): bool
    {
        if (! $e instanceof ConnectException) {
            return false;
        }

        if ($e instanceof ConnectTimeoutException) {
            return true;
        }

        if (preg_match('/^cURL error (\d+):/', $e->getMessage(), $match) === 1) {
            return in_array((int) $match[1], self::UNSENT_CURL_ERRORS, true);
        }

        return preg_match('/timed?[ -]?out/i', $e->getMessage()) !== 1;
    }

    /** The per-request timeout, cut to the time left until the deadline (plus a short grace period). */
    private function cappedTimeout(int $timeout, ?float $deadline): int
    {
        if ($deadline === null) {
            return $timeout;
        }

        $left = (int) ceil(max(0.0, $deadline - microtime(true))) + self::DEADLINE_GRACE_SECONDS;

        return $timeout > 0 ? min($timeout, $left) : $left;
    }

    /** Whether a wait of this many seconds ends before the deadline. */
    private function endsBeforeDeadline(float $delay, ?float $deadline): bool
    {
        return $deadline === null || microtime(true) + $delay < $deadline;
    }

    /**
     * Seconds to wait before the next retry: exponential from the base delay with 50 to 100 percent jitter, at least
     * the server's `Retry-After`. Null when the server asks for a longer wait than the configured maximum.
     */
    private function retryDelay(int $attempt, ?int $retryAfter): ?float
    {
        if ($retryAfter !== null && $retryAfter > $this->config->retryMaxDelay) {
            return null;
        }

        $backoff = min($this->config->retryMaxDelay, $this->config->retryBaseDelay * (2 ** $attempt));
        $jittered = $backoff * (random_int(500, 1000) / 1000);

        return max($jittered, (float) ($retryAfter ?? 0));
    }

    /**
     * `Retry-After` in seconds, from either the numeric or the HTTP-date form; null when missing or invalid.
     */
    private function parseRetryAfter(BadResponseException $e): ?int
    {
        $value = trim($e->getResponse()->getHeaderLine('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    private function handleBadResponse(BadResponseException $e): never
    {
        $response = $e->getResponse();

        if ($response->getStatusCode() === 429) {
            throw new RateLimitException('Rate limit exceeded', $this->parseRetryAfter($e) ?? 60);
        }

        if ($response->getStatusCode() === 402) {
            $this->throwSpendingLimit($e);
        }

        throw new ApiException(
            "API request failed with status {$response->getStatusCode()}: ".$e->getMessage(),
            $response->getStatusCode(),
            $e,
        );
    }

    private function throwSpendingLimit(BadResponseException $e): never
    {
        $error = null;

        try {
            $decoded = json_decode((string) $e->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $error = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : null;
        } catch (JsonException) {
        }

        $type = is_string($error['type'] ?? null) ? mb_substr($this->cleanText($error['type']), 0, 100) : null;
        $message = is_string($error['message'] ?? null) ? mb_substr($this->cleanText($error['message']), 0, 500) : '';

        throw new SpendingLimitException(
            $message === '' ? 'Apify spending or usage limit reached (HTTP 402)' : $message,
            402,
            $e,
            errorType: $type === '' ? null : $type,
        );
    }
}
