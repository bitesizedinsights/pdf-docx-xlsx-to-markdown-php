# Changelog

All notable changes to this project are documented in this file. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- The public `abort()` is now bounded by `Config::$timeout` like the other calls: a retry whose wait would pass it is skipped and the request timeout is cut to the time left plus 5 seconds.
- Retry safety: starting a run is no longer repeated after a `ConnectException` that can mean the request was already sent. Guzzle 7 reports a read timeout (cURL error 28) and an empty reply (52) that way, so a run could be started and billed twice. It is now repeated only after a 429 or when the request provably never left (cURL errors 5, 6, 7 and 35, a Guzzle 8 `ConnectTimeoutException`, or a connection failure without a cURL code that is not a timeout). On Guzzle 7 a connect timeout is therefore no longer retried on the run start.
- Retries now respect `Config::$timeout`, which covers the run start, the wait and all retries: a retry whose wait would pass it is skipped, each request's timeout is cut to the time left plus 5 seconds (reading the results of a successful run keeps at least 30 seconds), and when polling fails because the time is used up the run is aborted (best effort).
- `Retry-After` is now honoured on 503 responses too, not only on 429. One longer than `retryMaxDelay` is not waited out and the error is thrown.
- The best-effort abort after an expired `timeout` is no longer retried.
- A document with a status unknown to the library no longer makes `ConvertedDocument::fromArray()` throw and `Client::convert()` fail the whole batch. It maps to `DocumentStatus::Failed` (`errorCode` and `error` can be null), with the original string in the new `ConvertedDocument::$rawStatus` (optional last constructor argument), which `toArray()` returns as `status`. A missing or non-string status still throws.

### Changed

- Results are now read from the dataset in pages of 25 rows (`offset`/`limit`) instead of with one request; `convert()`, `convertMany()` and `results()` still return the complete list. A run with 25 or more rows takes more than one dataset request (relevant for mocked HTTP in tests). If the time limit is up and another page is still needed, an `ApiException` with the run ID is thrown instead of a partial list.
- `llm.txt` has a fixed outline; its API, DTO, enum, `Config` and exception reference is generated from the code (`composer llm`) and `composer check` fails when it is out of date.
- A run reported as `ABORTING` or `TIMING-OUT` while `convert()` waits is now polled until it has ended (and reported as `ABORTED` or `TIMED-OUT`) instead of failing with `unknown run status`. Run and dataset IDs in API responses must be alphanumeric.
- Failed, aborted and timed-out run errors now read `Actor run ended with status X: <statusMessage>` when the run has a non-empty string `statusMessage` (control characters stripped, capped at 500 characters); unchanged otherwise.
- Behavior change: starting a run now sends Apify's run `timeout` (seconds) as a query parameter of the run-start request, by default the value of `Config::$timeout`, so a run can no longer outlive the time the client is willing to wait. Set `Config::$runTimeout = 0` (or pass `runTimeout: 0` per call) to send nothing and keep the Actor's own default limit.

### Added

- `Client::convertMany()`: converts any number of URLs in batches of at most `batchSize` (1 to 100, default 100), one separately billed run each. The whole list is deduplicated first, all arguments are validated before the first run, no further batch is started after one that returns fewer rows than URLs, and no batch is repeated. `Config::$timeout` applies per batch.
- `BatchException` (extends `ApiException`, final): a failed batch of `convertMany()` keeps the earlier results (`$results`) and names the URLs of the failed batch (`$failedUrls`) and of those never started (`$pendingUrls`), with `$batch`, `$batchCount`, `$runId` and the cause as `getPrevious()`.
- Docs: timeouts of large batches.
- Retry hook: an optional fourth `Client` constructor argument `$onRetry` receives a `DTO\RetryEvent` (method, path with masked IDs, retry number, delay, HTTP status or cURL error, `message()`; no token or query) before the wait of each retry, for logging. What it throws is ignored. The retry rules now live in one internal class, `Support\Retrier`.
- Docs: saving results to files (README and `examples/07-save-to-file.php`) and when the `too_many_pages` and `service_unavailable` error codes occur.
- Run handles: `Client::start()` (the arguments of `convert()`) starts a run and returns a `Run` at once, `Client::getRun()` looks a run up once. New `Run` DTO and `RunStatus` enum. `getRun()` rejects malformed run IDs with `InvalidArgumentException` before any request and runs of another actor with `ApiException`.
- `Client::wait()` (polls until the run succeeded, never aborts) and `Client::results()` (documents of a succeeded run; `ApiException` for any other status). Both take a `Run` or a run ID; an ID is validated and checked like in `getRun()`. `convert()` behaves as before on the same code paths.
- `RateLimitException` takes an optional third constructor argument `$runId`; errors of requests that belong to a known run (polling, results) now carry `ApiException::$runId`.
- `ErrorCode::TimeLimit` (`time_limit`): a document the Actor skipped because too little time was left in the run (not billed); `getErrorCode()` now returns it instead of null.
- `Results` helpers for documents without a result row: `inputCount()`, `missingIndexes()`, `isComplete()` and `unprocessed()`, matching rows by normalized `url`. `convert()` returns one row per processed document, in the Actor's finishing order, with fewer rows on the free plan (first 3), with duplicate URLs, at the spending limit or after a shutdown. A row with an error code, including `time_limit`, counts as processed. Docblock, README and llm.txt no longer say "one result per URL, in order".
- `SpendingLimitException` (extends `ApiException`, final): thrown for HTTP 402 (Apify monthly usage or spending limit reached) instead of a generic `ApiException`. Code 402, `$errorType` (`?string`, Apify's error `type`, null if the body is unparseable), message from the API (control characters stripped, capped at 500 characters). Never retried.
- `ApiException::$statusMessage` (`?string`, last optional constructor argument): the run's own status message, capped at 2000 characters, set for failed runs and for timeout errors when known.
- `Config::$runTimeout` (`?int` seconds, default null = `Config::$timeout`, 0 = none, negative values throw `InvalidArgumentException`) and the optional last argument `runTimeout` of `Client::convert()` to override it per call. Applied only to the run-start request, never to polling, abort or dataset requests; separate from `Config::$requestTimeout`.
- When `Config::$timeout` expires while waiting for a run, the client now aborts the run (best effort, request timeout at most 10 seconds, abort errors are swallowed) so it no longer keeps running and billing. The thrown `ApiException` says `and was aborted` only when the abort succeeded.
- `Client::abort(Run|string $run)` to stop a run. A malformed run ID throws `InvalidArgumentException` before any request.
- `ApiException::$runId`, set for run-related errors.

## [0.2.0] - 2026-11-15

### Changed

- Guzzle 8 supported, Guzzle 7 still allowed (`guzzlehttp/guzzle` `^7.0 || ^8.0`).
- Breaking: the Apify API key is no longer a `Client` constructor argument or a `Config` property. Use `(new Client())->setApifyKey($apiToken)`. Without it the client reads `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment.

### Added

- Docs: free-plan limits (5 runs in total, at most 3 documents of 5 pages each per run, same cap for Console test runs).
- `toArray()` and `JsonSerializable` on `ConvertedDocument`, `Page`, `Table` and `Chunk`, in the Actor's field names, so results can be stored and restored with `fromArray()`.
- Client-side validation in `Client::convert()`: `InvalidArgumentException` before any request for `urls` outside 1 to 100 entries, non-string or over-2048-character URLs, `chunkSize` not 0 or 100 to 4000 and `maxPagesPerDocument` outside 1 to 200.
- Automatic retrying with exponential backoff and jitter (`Config::$maxRetries`, `$retryBaseDelay`, `$retryMaxDelay`): rate limits honour `Retry-After` (seconds or HTTP date, backoff when missing), 5xx and connection failures are retried, and starting a run is not repeated after a 5xx or timeout.
- `Client::setApifyKey()` and `MissingApiKeyException`, thrown on the first API call when no key is available.

## [0.1.0] - 2026-11-08

### Added

- `Client::convert()` for converting PDF, Word, PowerPoint, Excel, HTML and image documents to Markdown with OCR, table, fast mode, chunk size and page limit options.
- Typed DTOs `ConvertedDocument`, `Page`, `Table` and `Chunk`.
- Enums `DocumentStatus`, `DocumentFormat`, `PageMethod` and `ErrorCode`.
- `ApiException` and `RateLimitException`.
- Injectable Guzzle client for testing.
