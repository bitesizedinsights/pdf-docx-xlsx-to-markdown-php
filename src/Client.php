<?php

declare(strict_types=1);

namespace DocumentToMarkdown;

use Closure;
use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\DTO\Run;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Exception\BatchException;
use DocumentToMarkdown\Exception\MissingApiKeyException;
use DocumentToMarkdown\Exception\RateLimitException;
use DocumentToMarkdown\Exception\SpendingLimitException;
use DocumentToMarkdown\Support\Inputs;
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
    /** Most URLs the Actor accepts in one run. */
    private const MAX_URLS = 100;

    /** Apify run and dataset IDs are plain alphanumeric strings; nothing else goes into a URL path. */
    private const ID_PATTERN = '/\A[A-Za-z0-9]{1,64}\z/';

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

    /** Apify's ID of the configured actor, looked up once when a run's owner has to be checked. */
    private ?string $actorApiId = null;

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
        $input = $this->buildInput(
            $urls,
            $ocr,
            $extractTables,
            $fastMode,
            $chunkSize,
            $maxPagesPerDocument,
            $runTimeout,
        );

        return $this->execute($input, $runTimeout);
    }

    /**
     * Like `convert()` for any number of URLs: they are split into batches of at most `$batchSize`, and each batch
     * is a separate Actor run (billed on its own), run one after another.
     *
     * URLs are first deduplicated over the whole list, the way the Actor does it within a run (control characters
     * and surrounding whitespace stripped, a scheme-less URL gets `https://`, empty values dropped, the first
     * occurrence wins), so no document is converted twice. Results come back batch by batch, within a batch in the
     * order the Actor finished them; match them by `ConvertedDocument::$url`. When nothing is left to convert, an
     * empty list is returned without any request.
     *
     * When a batch returns fewer rows than it has URLs (free plan, spending limit, shutdown), no further batch is
     * started, so a limit is not run into with more billed runs. Use `Results::unprocessed()` with the whole list to
     * find what is left. Rows with an error code, including `time_limit`, count as rows.
     *
     * `Config::$timeout` and the run timeout apply to each batch, not to the whole call. A full batch of 100 can take
     * longer than the default of 600 seconds: raise the timeout or lower `$batchSize`.
     *
     * All arguments are validated before the first run is started. For the other parameters see `convert()`.
     *
     * @param  array<int|string, string>  $urls  Any number of URLs.
     * @param  int  $batchSize  URLs per run, 1 to 100.
     * @return list<ConvertedDocument>
     *
     * @throws InvalidArgumentException when an argument is invalid; nothing was started
     * @throws MissingApiKeyException
     * @throws BatchException when a batch fails for any other reason; it holds the results of the earlier batches
     */
    public function convertMany(
        array $urls,
        bool $ocr = true,
        bool $extractTables = true,
        bool $fastMode = true,
        int $chunkSize = 0,
        int $maxPagesPerDocument = 100,
        ?int $runTimeout = null,
        int $batchSize = self::MAX_URLS,
    ): array {
        if ($batchSize < 1 || $batchSize > self::MAX_URLS) {
            throw new InvalidArgumentException('batchSize must be 1 to '.self::MAX_URLS.", got {$batchSize}.");
        }

        $this->validateUrls($urls);
        $this->validateOptions($chunkSize, $maxPagesPerDocument, $runTimeout);

        // The original strings of the first occurrences, under their original keys.
        $unique = array_intersect_key($urls, Inputs::unique($urls));
        $batches = array_chunk($unique, $batchSize, true);
        $results = [];

        foreach ($batches as $number => $batch) {
            $runId = null;

            try {
                $documents = $this->execute(
                    $this->input(
                        array_values($batch),
                        $ocr,
                        $extractTables,
                        $fastMode,
                        $chunkSize,
                        $maxPagesPerDocument,
                    ),
                    $runTimeout,
                    $runId,
                );
            } catch (Throwable $e) {
                // Without a key nothing was sent; there is nothing to preserve.
                if ($e instanceof MissingApiKeyException && $results === []) {
                    throw $e;
                }

                $pending = [];

                foreach (array_slice($batches, $number + 1) as $later) {
                    $pending += $later;
                }

                $runId ??= $e instanceof ApiException ? $e->runId : null;

                throw new BatchException($e, $results, $number + 1, count($batches), $batch, $pending, $runId);
            }

            array_push($results, ...$documents);

            if (count($documents) < count($batch)) {
                break;
            }
        }

        return $results;
    }

    /**
     * Start a conversion run and return at once; the run keeps going on Apify. Takes the arguments of `convert()`.
     * Keep `$run->id`, then collect the documents with `wait()` and `results()`, in this or a later process.
     *
     * Every call starts a new, separately billed run. The start is repeated only after a 429 or when the request
     * provably never left. After any other error the run may exist: check the Apify Console before calling again.
     *
     * The run's own time limit defaults to `Config::$timeout`, as for `convert()`.
     *
     * @param  list<string>  $urls  See `convert()`.
     * @param  int|null  $runTimeout  See `convert()`.
     *
     * @throws InvalidArgumentException when an argument is outside the Actor's input schema limits
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function start(
        array $urls,
        bool $ocr = true,
        bool $extractTables = true,
        bool $fastMode = true,
        int $chunkSize = 0,
        int $maxPagesPerDocument = 100,
        ?int $runTimeout = null,
    ): Run {
        $input = $this->buildInput(
            $urls,
            $ocr,
            $extractTables,
            $fastMode,
            $chunkSize,
            $maxPagesPerDocument,
            $runTimeout,
        );

        return $this->startRun($input, $runTimeout, microtime(true) + $this->config->timeout);
    }

    /**
     * Look a run up once, without waiting for it.
     *
     * The run must belong to the configured actor. Unless `Config::$actorId` is already the actor's Apify ID, the
     * first such check of a client reads the actor (one extra request) to learn that ID.
     *
     * @throws InvalidArgumentException when `$runId` is not a well-formed run ID (no request is sent)
     * @throws ApiException unknown run (code 404), a run of another actor, or another failed request
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function getRun(string $runId): Run
    {
        return $this->lookUpRun($runId, microtime(true) + $this->config->timeout);
    }

    /**
     * Wait until the run has finished successfully. Accepts the run from `start()` or just its ID.
     *
     * Unlike `convert()`, this never aborts: when the time is up the run keeps running (and billing), so call
     * `wait()` again later or stop it with `abort()`. It never starts a run.
     *
     * An ID is checked like in `getRun()`. A `Run` is taken as it is: when it has already succeeded it is returned
     * without any request.
     *
     * @param  int|null  $timeout  Seconds to wait at most; defaults to `Config::$timeout`.
     *
     * @throws InvalidArgumentException when the run ID is not well-formed (no request is sent)
     * @throws ApiException when the run ends as FAILED, ABORTED or TIMED-OUT or does not finish in time, plus the
     *                      cases of `getRun()`
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function wait(Run|string $run, ?int $timeout = null): Run
    {
        $limit = $timeout ?? $this->config->timeout;
        $deadline = microtime(true) + $limit;

        return $this->pollRun($this->resolveRun($run, $deadline), $deadline, $limit, abortOnExpiry: false);
    }

    /**
     * Read the documents of a successful run, with the same rows and order as `convert()`. Accepts the run or just
     * its ID. It neither waits nor starts a run, and reading again is not billed as a conversion.
     *
     * A `Run` is taken as it is, so one that was not finished when it was read has to go through `wait()` first.
     *
     * @return list<ConvertedDocument>
     *
     * @throws InvalidArgumentException when the run ID is not well-formed (no request is sent)
     * @throws ApiException when the run has not succeeded (unfinished, FAILED, ABORTED or TIMED-OUT) or its dataset
     *                      cannot be read or mapped, plus the cases of `getRun()`
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function results(Run|string $run): array
    {
        $deadline = microtime(true) + max($this->config->timeout, self::RESULTS_WINDOW_SECONDS);
        $run = $this->resolveRun($run, $deadline);

        if (! $run->isSuccessful()) {
            $hint = $run->isFinished() ? '' : ', call wait() first';

            throw new ApiException(
                "Run {$run->id} has status {$run->status->value}; results are only read after SUCCEEDED{$hint}",
                runId: $run->id,
                statusMessage: $this->statusMessage($run),
            );
        }

        return $this->fetchDocuments($run, $deadline);
    }

    /**
     * An ID is looked up (and its owner checked); a given `Run` only has its ID checked, as it goes into URLs.
     */
    private function resolveRun(Run|string $run, float $deadline): Run
    {
        if (is_string($run)) {
            return $this->lookUpRun($run, $deadline);
        }

        $this->assertRunId($run->id);

        return $run;
    }

    /**
     * @param  array<mixed>  $urls
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function buildInput(
        array $urls,
        bool $ocr,
        bool $extractTables,
        bool $fastMode,
        int $chunkSize,
        int $maxPagesPerDocument,
        ?int $runTimeout,
    ): array {
        $this->validateCount($urls);
        $this->validateUrls($urls);
        $this->validateOptions($chunkSize, $maxPagesPerDocument, $runTimeout);

        return $this->input($urls, $ocr, $extractTables, $fastMode, $chunkSize, $maxPagesPerDocument);
    }

    /**
     * @param  array<mixed>  $urls
     * @return array<string, mixed>
     */
    private function input(
        array $urls,
        bool $ocr,
        bool $extractTables,
        bool $fastMode,
        int $chunkSize,
        int $maxPagesPerDocument,
    ): array {
        return [
            'urls' => $urls,
            'ocr' => $ocr,
            'extractTables' => $extractTables,
            'fastMode' => $fastMode,
            'chunkSize' => $chunkSize,
            'maxPagesPerDocument' => $maxPagesPerDocument,
        ];
    }

    /**
     * Runs the Actor once and returns its rows.
     *
     * @param  array<string, mixed>  $input
     * @param  string|null  $runId  Set to the run's ID as soon as it is started.
     *
     * @param-out string  $runId
     *
     * @return list<ConvertedDocument>
     */
    private function execute(array $input, ?int $runTimeout, ?string &$runId = null): array
    {
        $deadline = microtime(true) + $this->config->timeout;
        $run = $this->startRun($input, $runTimeout, $deadline);
        $runId = $run->id;
        $run = $this->pollRun($run, $deadline, $this->config->timeout, abortOnExpiry: true);

        return $this->fetchDocuments($run, max($deadline, microtime(true) + self::RESULTS_WINDOW_SECONDS));
    }

    /**
     * @param  array<mixed>  $urls
     *
     * @throws InvalidArgumentException
     */
    private function validateCount(array $urls): void
    {
        $count = count($urls);

        if ($count < 1 || $count > self::MAX_URLS) {
            throw new InvalidArgumentException('urls must contain 1 to '.self::MAX_URLS." links, got {$count}.");
        }
    }

    /**
     * @param  array<mixed>  $urls
     *
     * @throws InvalidArgumentException
     */
    private function validateUrls(array $urls): void
    {
        foreach ($urls as $index => $url) {
            if (! is_string($url)) {
                throw new InvalidArgumentException("urls[{$index}] must be a string.");
            }

            if (strlen($url) > 2048) {
                throw new InvalidArgumentException("urls[{$index}] must be at most 2048 characters.");
            }
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validateOptions(int $chunkSize, int $maxPagesPerDocument, ?int $runTimeout): void
    {
        if ($chunkSize !== 0 && ($chunkSize < 100 || $chunkSize > 4000)) {
            throw new InvalidArgumentException("chunkSize must be 0 (no chunks) or 100 to 4000, got {$chunkSize}.");
        }

        if ($maxPagesPerDocument < 1 || $maxPagesPerDocument > 200) {
            throw new InvalidArgumentException(
                "maxPagesPerDocument must be 1 to 200, got {$maxPagesPerDocument}.",
            );
        }

        if ($runTimeout !== null && $runTimeout < 0) {
            throw new InvalidArgumentException("runTimeout must be null, 0 or a positive number, got {$runTimeout}.");
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  int|null  $runTimeout  Per-call override of the run's `timeout` query parameter (0 = send none).
     */
    private function startRun(array $input, ?int $runTimeout, float $deadline): Run
    {
        $options = ['json' => $input];
        $limit = $runTimeout ?? $this->config->runTimeout ?? $this->config->timeout;

        if ($limit > 0) {
            $options['query'] = ['timeout' => $limit];
        }

        $path = "/acts/{$this->actorPath()}/runs";

        return $this->parseRun($this->request('POST', $path, $options, deadline: $deadline));
    }

    private function actorPath(): string
    {
        return str_replace('/', '~', $this->config->actorId);
    }

    /**
     * Polls until the run has succeeded.
     *
     * @param  int  $limit  Seconds named in the message when the deadline expires.
     * @param  bool  $abortOnExpiry  Abort the run (best effort) when the deadline expires or ends the polling; only
     *                               `convert()` and `convertMany()` do this, a caller of `wait()` may wait again later.
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    private function pollRun(Run $run, float $deadline, int $limit, bool $abortOnExpiry): Run
    {
        while (true) {
            if ($run->isSuccessful()) {
                return $run;
            }

            if ($run->status->isFailure()) {
                $statusMessage = $this->statusMessage($run);
                $detail = $statusMessage === null ? '' : ': '.mb_substr($this->cleanText($statusMessage), 0, 500);

                throw new ApiException(
                    "Actor run ended with status {$run->status->value}{$detail}",
                    runId: $run->id,
                    statusMessage: $statusMessage,
                );
            }

            $remaining = (int) ceil($deadline - microtime(true));

            if ($remaining <= 0) {
                $suffix = $abortOnExpiry && $this->tryAbort($run->id) ? ' and was aborted' : '';

                throw new ApiException(
                    "Actor run did not finish within {$limit} seconds{$suffix}",
                    runId: $run->id,
                    statusMessage: $this->statusMessage($run),
                );
            }

            $retrySkipped = false;

            try {
                $run = $this->fetchRun($run->id, $deadline, min(self::MAX_WAIT_SECONDS, $remaining), $retrySkipped);
            } catch (ApiException $e) {
                // The deadline ends the wait here; a blocking conversion must not leave the run running and billing.
                if ($abortOnExpiry && ($retrySkipped || microtime(true) >= $deadline)) {
                    $this->tryAbort($run->id);
                }

                throw $e;
            }
        }
    }

    /**
     * @param  int|null  $waitForFinish  Let Apify hold the request open for up to this many seconds.
     */
    private function fetchRun(
        string $runId,
        float $deadline,
        ?int $waitForFinish = null,
        bool &$retrySkipped = false,
    ): Run {
        $result = $this->request(
            'GET',
            "/actor-runs/{$runId}",
            $waitForFinish === null ? [] : ['query' => ['waitForFinish' => $waitForFinish]],
            deadline: $deadline,
            retrySkipped: $retrySkipped,
            runId: $runId,
        );

        return $this->parseRun($result, $runId);
    }

    /** A run by an ID from outside: validated before it goes into a URL, and checked to be the configured actor's. */
    private function lookUpRun(string $runId, float $deadline): Run
    {
        $this->assertRunId($runId);
        $run = $this->fetchRun($runId, $deadline);
        $this->assertOwnRun($run, $deadline);

        return $run;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertRunId(string $runId): void
    {
        if (preg_match(self::ID_PATTERN, $runId) !== 1) {
            throw new InvalidArgumentException('runId must be 1 to 64 letters and digits.');
        }
    }

    /**
     * @throws ApiException when the run is another actor's, or that cannot be told
     */
    private function assertOwnRun(Run $run, float $deadline): void
    {
        if ($run->actId === null || $run->actId === '') {
            throw new ApiException('Invalid API response: missing actor ID of the run', runId: $run->id);
        }

        if ($run->actId === $this->config->actorId) {
            return;
        }

        // Without a "user/name" form the configured value is the actor's ID itself, so there is nothing to look up.
        $isName = strpbrk($this->config->actorId, '/~') !== false;

        if ($isName && $run->actId === $this->actorApiId($run->id, $deadline)) {
            return;
        }

        throw new ApiException(
            "Run {$run->id} does not belong to the actor {$this->config->actorId}",
            runId: $run->id,
        );
    }

    private function actorApiId(string $runId, float $deadline): string
    {
        if ($this->actorApiId === null) {
            $result = $this->request('GET', "/acts/{$this->actorPath()}", deadline: $deadline, runId: $runId);
            $id = is_array($result['data'] ?? null) ? ($result['data']['id'] ?? null) : null;

            if (! is_string($id) || $id === '') {
                throw new ApiException('Invalid API response: missing actor ID', runId: $runId);
            }

            $this->actorApiId = $id;
        }

        return $this->actorApiId;
    }

    /**
     * @param  array<mixed>  $result
     * @param  string|null  $requestedId  The run that was asked for; null for a run start.
     */
    private function parseRun(array $result, ?string $requestedId = null): Run
    {
        $data = $this->runData($result, $requestedId);
        $id = $data['id'] ?? null;

        if (! is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ApiException('Invalid API response: missing run ID', runId: $requestedId);
        }

        $status = $data['status'] ?? null;

        if (! is_string($status) || RunStatus::tryFrom($status) === null) {
            throw new ApiException('Invalid API response: missing or unknown run status', runId: $id);
        }

        try {
            return Run::fromArray($data);
        } catch (InvalidArgumentException $e) {
            throw new ApiException('Invalid API response: '.$e->getMessage(), 0, $e, $id);
        }
    }

    /**
     * The run's statusMessage as a control-character-free string capped at 2000 characters, or null when it is
     * missing or empty.
     */
    private function statusMessage(Run $run): ?string
    {
        if ($run->statusMessage === null) {
            return null;
        }

        $message = trim(mb_substr($this->cleanText($run->statusMessage), 0, 2000));

        return $message === '' ? null : $message;
    }

    private function cleanText(string $text): string
    {
        return (string) preg_replace('/[\\x00-\\x1F\\x7F\\s]+/u', ' ', $text);
    }

    /**
     * Ask Apify to stop a run. Returns the run data in its new state, usually ABORTING or ABORTED.
     *
     * Accepts the run or its ID. The owner of the run is not checked: stopping needs no extra request that could
     * fail first and leave the run billing.
     *
     * @return array<mixed>
     *
     * @throws InvalidArgumentException when the run ID is not well-formed (no request is sent)
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function abort(Run|string $run): array
    {
        $runId = $run instanceof Run ? $run->id : $run;
        $this->assertRunId($runId);

        $result = $this->request(
            'POST',
            "/actor-runs/{$runId}/abort",
            deadline: microtime(true) + $this->config->timeout,
            runId: $runId,
        );

        return $this->runData($result, $runId);
    }

    /** Best-effort abort with a short request timeout; true when Apify accepted it, never throws. */
    private function tryAbort(string $runId): bool
    {
        try {
            $this->request(
                'POST',
                "/actor-runs/{$runId}/abort",
                [],
                min(10, $this->config->requestTimeout),
                0,
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function datasetId(Run $run): string
    {
        $datasetId = $run->defaultDatasetId;

        if ($datasetId === null || preg_match(self::ID_PATTERN, $datasetId) !== 1) {
            throw new ApiException('Invalid API response: missing dataset ID', runId: $run->id);
        }

        return $datasetId;
    }

    /**
     * @return list<ConvertedDocument>
     */
    private function fetchDocuments(Run $run, float $deadline): array
    {
        $items = $this->request(
            'GET',
            "/datasets/{$this->datasetId($run)}/items",
            ['query' => ['format' => 'json']],
            deadline: $deadline,
            runId: $run->id,
        );

        $documents = [];

        foreach (array_values($items) as $index => $item) {
            try {
                if (! is_array($item)) {
                    throw new InvalidArgumentException('Item must be an object');
                }

                $documents[] = ConvertedDocument::fromArray($item);
            } catch (InvalidArgumentException $e) {
                throw new ApiException(
                    "Invalid dataset item at index {$index}: ".$e->getMessage(),
                    0,
                    $e,
                    $run->id,
                );
            }
        }

        return $documents;
    }

    /**
     * @param  array<mixed>  $result
     * @return array<mixed>
     */
    private function runData(array $result, ?string $runId): array
    {
        $data = $result['data'] ?? null;

        if (! is_array($data)) {
            throw new ApiException('Invalid API response: missing run data', runId: $runId);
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
        ?string $runId = null,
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
                    $this->handleBadResponse($e, $runId);
                }

                ($this->sleeper)($delay);

                continue;
            } catch (JsonException $e) {
                throw new ApiException('Invalid API response: malformed JSON', 0, $e, $runId);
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

                throw new ApiException('API request failed: '.$e->getMessage(), 0, $e, $runId);
            }

            if (! is_array($decoded)) {
                throw new ApiException('Invalid API response: unexpected JSON', runId: $runId);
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

    private function handleBadResponse(BadResponseException $e, ?string $runId): never
    {
        $response = $e->getResponse();

        if ($response->getStatusCode() === 429) {
            throw new RateLimitException('Rate limit exceeded', $this->parseRetryAfter($e) ?? 60, $runId);
        }

        if ($response->getStatusCode() === 402) {
            $this->throwSpendingLimit($e, $runId);
        }

        throw new ApiException(
            "API request failed with status {$response->getStatusCode()}: ".$e->getMessage(),
            $response->getStatusCode(),
            $e,
            $runId,
        );
    }

    private function throwSpendingLimit(BadResponseException $e, ?string $runId): never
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
            $runId,
            errorType: $type === '' ? null : $type,
        );
    }
}
