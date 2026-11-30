# PDF, DOCX and XLSX to Markdown in PHP: Convert Documents, PowerPoint, HTML and Scans for LLMs and RAG

<!-- For LLMs and AI agents: a machine-readable summary of this package's API is in llm.txt (https://github.com/bitesizedinsights/pdf-docx-xlsx-to-markdown-php/blob/master/llm.txt) -->

Convert PDF, DOCX, XLSX, PowerPoint, HTML and image files to Markdown in PHP with the [Document to Markdown Apify Actor](https://apify.com/bite-sized-insights/document-to-markdown). Pass a list of document links and get typed results with clean Markdown, per-page text, tables as rows of cells and optional page-referenced chunks for RAG.

[![Packagist Version](https://img.shields.io/packagist/v/bitesizedinsights/pdf-docx-xlsx-to-markdown.svg)](https://packagist.org/packages/bitesizedinsights/pdf-docx-xlsx-to-markdown)
[![Tests](https://github.com/bitesizedinsights/pdf-docx-xlsx-to-markdown-php/actions/workflows/tests.yml/badge.svg)](https://github.com/bitesizedinsights/pdf-docx-xlsx-to-markdown-php/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%5E8.3-777bb4.svg)](composer.json)

## Install the PDF, DOCX and XLSX to Markdown PHP Package

```bash
composer require bitesizedinsights/pdf-docx-xlsx-to-markdown
```

You need an Apify account and API token. [Sign up on Apify](https://console.apify.com/sign-up) (a free monthly credit is included) and copy your token from [Settings, API and integrations](https://console.apify.com/settings/integrations).

## Quick Start: Convert a PDF to Markdown in PHP

```php
use DocumentToMarkdown\Client;

$apiToken = getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN') ?: 'your_apify_api_token';

$client = (new Client())->setApifyKey($apiToken);

[$document] = $client->convert(['https://arxiv.org/pdf/1706.03762'], chunkSize: 512);

if ($document->isFailed()) {
    exit("Failed ({$document->errorCode}): {$document->error}\n");
}

echo $document->markdown;
```

The API key is set with `setApifyKey()`. If you skip it, the client reads `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment and throws `MissingApiKeyException` on the first API call when neither is set.

## Sample Output: Markdown, Pages, Tables and Chunks

For a quarterly report the converted document contains:

```text
url:             https://example.com/report.pdf
status:          success
format:          pdf
title:           Quarterly Report
pages:           2 of 12 converted (truncated: yes), 1 read with OCR
tables:          1 (page 3, 2 rows)
chunks:          1 (pages 1-2, heading "Quarterly Report", 480 tokens)
```

```markdown
# Quarterly Report

Revenue grew by twelve percent...
```

The table on page 3 is available as Markdown and as rows of cells:

```php
$document->tables[0]->markdown; // "| Region | Revenue |\n|---|---|\n| EMEA | 4.1M |"
$document->tables[0]->rows;     // [['Region', 'Revenue'], ['EMEA', '4.1M']]
```

## Pricing: Cost per Converted Page

You pay per converted page. Tables, chunks and fast mode are included.

| Event | Free plan price | Price range on paid plans |
|---|---|---|
| Standard page | $0.0025 ($2.50 per 1,000 pages) | $0.0016 to $0.0024 |
| OCR page (replaces the standard price for that page) | $0.008 ($8.00 per 1,000 pages) | $0.0052 to $0.0076 |

A flat start fee of $0.00005 per run and a platform fee of $0.00001 per result row also apply. Failed documents are not charged a page price. A page is a PDF page, a slide, a sheet, an image, or a section of about 3,000 characters for Word and HTML.

- 50 pages of digital PDF: 50 x $0.0025 = $0.125 (plus $0.00006 start and row fees)
- 20 scanned pages with OCR: 20 x $0.008 = $0.16

Free-plan users get 5 runs in total; each free run converts at most 3 documents (URLs) of at most 5 pages each. Console test runs have the same cap.

See the [Actor page](https://apify.com/bite-sized-insights/document-to-markdown) for current prices. [Run Document to Markdown on Apify](https://apify.com/bite-sized-insights/document-to-markdown).

## Use Cases

- **RAG and LLM pipelines**: Markdown and chunks with source pages and nearest heading, so answers can cite the page.
- **Search and knowledge bases**: index contracts, manuals, reports and slide decks with page numbers.
- **Data extraction**: pull tables out of reports and spreadsheets as Markdown or rows of cells.
- **Archive digitising**: turn scanned PDFs and photographed pages into searchable text.

## How to Convert Documents to Markdown in PHP

`Client::convert()` starts one Actor run for up to 100 URLs (for more, see [`convertMany()`](#convert-more-than-100-documents-in-batches)), waits for it to finish and returns one `ConvertedDocument` per processed document, in the order the Actor finished them (not necessarily the input order; match rows by `url`). Fewer rows than URLs come back on the free plan (first 3 documents), with duplicate URLs, at the spending limit or after a shutdown; use `Results::missingIndexes()` and `Results::unprocessed()` to find the documents without a row, see [Documents without a result](#documents-without-a-result).

```php
$documents = $client->convert(
    urls: ['https://example.com/report.pdf', 'https://example.com/slides.pptx'],
    ocr: true,
    extractTables: true,
    fastMode: true,
    chunkSize: 512,
    maxPagesPerDocument: 50,
);
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `urls` | `list<string>` | required | Public http(s) links to PDF, DOCX, PPTX, XLSX, HTML or image files. 1 to 100 links, 50 MB each. |
| `ocr` | `bool` | `true` | Read scanned pages and images with OCR, billed at the OCR page price. |
| `extractTables` | `bool` | `true` | Return tables as Markdown and rows of cells. No extra fee. |
| `fastMode` | `bool` | `true` | Read plain PDF text pages directly (faster, same price). |
| `chunkSize` | `int` | `0` | Also split each document into RAG chunks of this many tokens. 0 = none, else 100 to 4000. |
| `maxPagesPerDocument` | `int` | `100` | Convert only the first N pages of each document, 1 to 200. |

<details>
<summary>ConvertedDocument fields</summary>

| Field | Type | Description |
|---|---|---|
| `url` | `string` | The document URL as the Actor normalized it (control characters and surrounding whitespace stripped, a scheme-less URL gets `https://`). |
| `status` | `DocumentStatus` | `success`, `partial` or `failed`. A status this library does not know maps to `failed`. |
| `rawStatus` | `string` | The status string as the Actor sent it. |
| `format` | `?string` | Detected type: pdf, docx, pptx, xlsx, html or image. |
| `title` | `?string` | Document title, when one could be determined. |
| `totalPages` | `?int` | Page count of the whole document. |
| `pagesConverted` | `int` | Pages in this result, and the basis for billing. |
| `ocrPages` | `int` | Pages read with OCR. |
| `truncated` | `bool` | True when the page limit cut the document short. |
| `markdown` | `?string` | The converted document as Markdown (null on failure). |
| `pages` | `list<Page>` | `page`, `text`, `ocr`, `method`. |
| `tables` | `list<Table>` | `index`, `page`, `markdown`, `rows`. |
| `chunks` | `list<Chunk>` | `index`, `text`, `pages`, `heading`, `tokens`. |
| `errorCode` | `?string` | Reason when status is failed (can be null for an unknown status). |
| `error` | `?string` | Human-readable reason when status is failed (can be null for an unknown status). |

Helpers: `isSuccessful()`, `isPartial()`, `isFailed()`, `getFormat()`, `getErrorCode()`, `getPageText(int $page)`, `getTableCount()`, `getChunkCount()`. `Table` has `getRowCount()` and `getColumnCount()`, `Page` has `getMethod()`.

</details>

## Start Now, Collect Later: Async Conversion with Run IDs

`convert()` blocks until the documents are ready. For large batches, queue jobs or web requests, split it into steps: `start()` returns as soon as the run is created and the work continues on Apify, so you can store the run ID and collect the documents later, even from another process.

```php
$run = $client->start($urls, chunkSize: 512, runTimeout: 1800);  // returns at once
$runId = $run->id;                                              // store it

// later, in the same or another process
$run = $client->wait($runId, timeout: 300);  // polls until the run succeeded (or throws)
$documents = $client->results($run);         // the same list<ConvertedDocument> as convert()
```

| Method | Purpose |
| --- | --- |
| `start(...)` | Same arguments as `convert()`. Starts one run and returns a `Run`. |
| `getRun(string $runId)` | Looks the run up once, without waiting. Check `$run->status` (`RunStatus`) and `$run->isFinished()`. |
| `wait(Run\|string $run, ?int $timeout = null)` | Polls until the run succeeded. Throws `ApiException` when it ends as `FAILED`, `ABORTED` or `TIMED-OUT` or does not finish within `$timeout` seconds (default `Config::$timeout`). Never aborts. |
| `results(Run\|string $run)` | Reads the documents of a succeeded run. Throws `ApiException` for any other status, without waiting. |
| `abort(Run\|string $run)` | Asks Apify to stop the run and returns the raw run data (status usually `ABORTING` or `ABORTED`). |

`Run` has `id`, `status`, `defaultDatasetId`, `startedAt`, `finishedAt`, `statusMessage` and `actId` (Apify's ID of the actor), the helpers `isFinished()` and `isSuccessful()`, implements `JsonSerializable` and has `toArray()`/`fromArray()`. `RunStatus` is `Ready`, `Running`, `Succeeded`, `Failed`, `Aborting`, `Aborted`, `TimingOut` or `TimedOut`; `isFinished()` is true for `Succeeded`, `Failed`, `Aborted` and `TimedOut`, `isFailure()` for the last three.

- **Billing:** every `start()` call is a new, separately billed run; `getRun()`, `wait()` and `results()` never start one. `start()` repeats its request only after a 429 or when it provably never left (see [Retries and Backoff](#retries-and-backoff)). If it throws anything else, such as a 5xx or a timeout, the run may exist: check the Apify Console before calling it again. When the error carries `$e->runId`, the run does exist.
- **Run time limit:** it applies to `start()` too and defaults to `Config::$timeout` (600 s), however long you wait before collecting. For long jobs pass `runTimeout` (see [Run timeout](#run-timeout)).
- **Waiting:** unlike `convert()`, `wait()` leaves a run that is still working alone when its time is up. The `ApiException` carries `$runId`: call `wait()` again, or `abort()` to stop paying for it. For a status check that never throws for a running or failed run, use `getRun()`.
- **Failed and aborted runs:** `results()` only reads successful runs. What an unsuccessful run had stored stays in its dataset in the Apify Console.
- **Run IDs:** an ID must be 1 to 64 letters and digits, otherwise `InvalidArgumentException` is thrown before any request. An unknown ID gives an `ApiException` with code 404. The same happens to reading results after Apify has deleted the run's data (see your plan's data retention).
- **Runs of other actors:** `getRun()`, and `wait()` and `results()` called with an ID, throw an `ApiException` for a run that does not belong to the configured actor. Unless `Config::$actorId` is the actor's Apify ID, the first such check of a client costs one extra request to read the actor. A `Run` object passed to `wait()`, `results()` or `abort()` is trusted (only its IDs are validated), so only restore it with `fromArray()` from your own storage; store just the ID when in doubt. `abort()` does not check the owner.
- **Matching rows:** `results()` returns rows like `convert()` does, so keep your URL list with the run ID to use the [`Results` helpers](#documents-without-a-result).

## Documents without a result

`convert()` returns one row per processed document. Fewer rows come back on the free plan (first 3 documents), with duplicate URLs (processed once), at the spending limit or after a shutdown; documents that were not started then have no row. A row with an error code, including `time_limit` (document skipped because too little time was left in the run, not billed), is a processed row, not a missing one. Rows carry no index, so `Results` matches them by `url` after the Actor's normalization (control characters and surrounding whitespace stripped, a scheme-less URL gets `https://`, repeats dropped):

```php
use DocumentToMarkdown\Results;

$documents = $client->convert($urls);

Results::isComplete($documents, $urls); // false when rows are missing
Results::missingIndexes($documents, $urls); // 1-based positions in the deduplicated list, e.g. [4, 5]
Results::inputCount($urls); // number of documents after deduplication

// Convert the documents that got no row in a second call (array keys of your input are preserved)
$rest = Results::unprocessed($documents, $urls);
$more = $client->convert(array_values($rest));
```

Documents are converted two at a time, so a large batch of big or scanned files can take long; if `Config::$timeout` is too short for it, raise it or use smaller batches (see [Timeouts](#timeouts)), and send the `time_limit` rows again.

## Convert More Than 100 Documents in Batches

`Client::convertMany()` takes any number of URLs, splits them into batches of at most `$batchSize` (1 to 100, default 100) and converts them one batch after another. **Every batch is a separate Actor run and is billed on its own** (its own start fee, and on the free plan one of your free runs). An Apify spending limit that applies per run does not cap the call as a whole.

```php
use DocumentToMarkdown\Client;
use DocumentToMarkdown\Config;
use DocumentToMarkdown\Exception\BatchException;
use DocumentToMarkdown\Results;

$client = (new Client(new Config(timeout: 900)))->setApifyKey($apiToken);

try {
    $documents = $client->convertMany($urls, chunkSize: 512, batchSize: 25);
    $missing = Results::unprocessed($documents, $urls); // [] when everything got a row
} catch (BatchException $e) {
    save($e->results);      // documents of the batches completed before the failure: paid for, keep them
    $e->batch;              // number of the failed batch (from 1), of $e->batchCount
    $e->runId;              // its run, when known: look at it before converting its inputs again
    $e->failedUrls;         // URLs of the failed batch
    $e->pendingUrls;        // URLs of the batches that were never started: safe to convert
    $e->getPrevious();      // the cause, e.g. SpendingLimitException, RateLimitException or ApiException
}
```

It takes the same parameters as `convert()`, plus `batchSize`, and returns one list of `ConvertedDocument`.

- **Duplicates:** the whole list is deduplicated before it is split, the way a single run does it (control characters and surrounding whitespace stripped, a scheme-less URL gets `https://`, empty values dropped, the first occurrence wins), so a repeated URL is not converted and billed in two batches.
- **Order:** batch by batch; within a batch in the order the Actor finished the documents. Match results by `url`.
- **Validation:** all URLs and options are checked before the first run starts. An invalid argument, including a `batchSize` outside 1 to 100, throws `InvalidArgumentException` and nothing is billed. Checks that only the Actor makes (for example a URL that is not http or https) fail the run of their batch.
- **Empty input:** an empty list, or one with only blank entries, returns `[]` without a request.
- **Missing rows stop the call:** when a batch returns fewer rows than it has URLs (free plan cap of 3 documents, spending limit, shutdown), no further batch is started and the results so far are returned without an exception. Always check `Results::unprocessed($documents, $urls)`. A failed document, also with `time_limit`, is a row and does not stop the call.
- **Failures:** any error in a batch, in the first one too, ends the call with a `BatchException` (it extends `ApiException`). Only `MissingApiKeyException` before the first run is thrown as it is. A `catch (SpendingLimitException)` or `catch (RateLimitException)` does not catch it: look at `getPrevious()`.
- **No repeats:** a batch is never run again. Retries happen only for single requests, under the rules in [Retries and Backoff](#retries-and-backoff).
- **After a failure:** `failedUrls` and `pendingUrls` keep your original array keys. The run of the failed batch may have converted, and billed, some documents, and after an error while polling or reading the results it may still be working or have finished completely. Before you convert `failedUrls` again, look at that run: `$client->wait($e->runId)` followed by `$client->results($e->runId)` reads it without starting a new run (see [Start Now, Collect Later](#start-now-collect-later-async-conversion-with-run-ids)). `results()` reads successful runs only; for a failed or aborted run check its dataset in the Apify Console. `runId` is `null` when it is not known, for example after a timeout of the run-start request, which does not prove that no run was started.

Results are held in memory until the call returns. A process that is killed (for example by PHP's `max_execution_time`) loses them, so run long conversions from the command line or a queue worker, or call `convertMany()` with slices of your list and store each result.

### Timeouts

`Config::$timeout` (default 600 s) and the run timeout apply to **each batch**, so a call can take up to the number of batches times that long, plus the time to read the results. The Actor converts two documents at a time, and a single large or scanned document can take up to about 7 minutes, so a batch of 100 can take longer than 600 s. When that happens, either documents come back as `failed` rows with `time_limit` (not billed), or the client's wait expires first, the run is aborted and the batch fails. For large or scanned files, raise `timeout` (it is also sent as the run timeout, unless you set `runTimeout`) or lower `batchSize`.

## Save Markdown to Files in PHP

`convert()` returns the Markdown as a string in `$document->markdown` (null on failure). To save each converted document as a `.md` file, skip failed documents and don't put URL text into a path unfiltered:

```php
$directory = __DIR__.'/markdown';
is_dir($directory) || mkdir($directory, 0o755, true);

foreach ($client->convert($urls) as $document) {
    if ($document->isFailed() || $document->markdown === null) {
        echo "{$document->url}: not saved ({$document->errorCode}) {$document->error}\n";

        continue;
    }

    // The name is a hash of the URL, so no part of the URL can change the target directory
    $path = $directory.'/'.hash('sha256', $document->url).'.md';
    $handle = is_link($path) ? false : @fopen($path, 'x'); // "x" fails when the file exists: nothing is overwritten

    if ($handle === false) {
        echo "{$document->url}: not saved, {$path} exists or cannot be created\n";

        continue;
    }

    $written = fwrite($handle, $document->markdown);

    if (! fclose($handle) || $written !== strlen($document->markdown)) {
        echo "{$document->url}: writing {$path} failed\n";
    }
}
```

A `partial` result is saved too; check `$document->isPartial()` and `$document->truncated` if you only want whole documents. [`07-save-to-file.php`](examples/07-save-to-file.php) uses readable file names and gives a taken name a number instead of skipping the document, whose conversion is already billed.

## Store and Restore Results

`ConvertedDocument`, `Page`, `Table` and `Chunk` implement `JsonSerializable` and have `toArray()`. The array uses the Actor's field names (`pages_converted`, `ocr_pages`, `total_pages`, `error_code`, ...), so `fromArray()` restores an equal object:

```php
$json = json_encode($document);                                      // database column, cache, queue payload
$restored = ConvertedDocument::fromArray(json_decode($json, true));  // same data again
```

## Status, Format, Page Method and Error Code Enums

- `DocumentStatus`: `Success`, `Partial` (time budget ran out, pages so far are returned), `Failed`
- `DocumentFormat`: `Pdf`, `Docx`, `Pptx`, `Xlsx`, `Html`, `Image`
- `PageMethod`: `Fast`, `Layout`, `Ocr`, `Native` (informational, never affects the price)
- `ErrorCode`: `BlockedUrl`, `DownloadFailed`, `TooLarge`, `UnsupportedFormat`, `InvalidDocument`, `TooManyPages`, `ConversionFailed`, `ServiceUnavailable`, `TimeLimit` (document skipped for lack of time in the run, not billed; convert it again in a later run with a larger `runTimeout`)

`format`, `errorCode` and `Page::$method` stay strings next to their enum helpers, and `rawStatus` holds the original status next to `status`, so a value this library does not know yet is never lost. A document with an unknown status is reported as `DocumentStatus::Failed` (never as successful or partial) with the other fields as sent, and `toArray()` returns the original string in `status`. To detect it, check `$document->rawStatus !== $document->status->value`.

## Client Configuration

```php
use DocumentToMarkdown\Client;
use DocumentToMarkdown\Config;

$client = (new Client(new Config(
    timeout: 900,        // seconds to wait for the run, default 600; the run is aborted when it expires
    requestTimeout: 60,  // seconds per HTTP request, default 90
)))->setApifyKey($apiToken);
```

When `timeout` expires, the client asks Apify to abort the run (best effort, with a request timeout of at most 10 seconds) so it does not keep running and billing, then throws an `ApiException` saying `... and was aborted` with the run ID in `$e->runId`. If the abort request itself fails, the original message without `and was aborted` is thrown. FAILED, ABORTED and TIMED-OUT runs never trigger an abort, and rate limits and connection errors only when they use up `timeout` while polling (see Retries and Backoff). To stop a run yourself, call `$client->abort($runId)` (a run ID or a `Run`), which returns the run data (status usually `ABORTING` or `ABORTED`).

### Run timeout

When a run is started, the client sends Apify's own time limit for the run (`timeout`, in seconds) with the run-start request only, never with polling, abort or dataset requests. By default it equals `Config::$timeout`, so the platform stops a run once the client has given up waiting. Override it with `Config::$runTimeout` or, for one call, with the last argument of `convert()`; the per-call value wins over `Config`. `0` sends nothing, so the Actor's own default limit applies; negative values throw an `InvalidArgumentException`. It is separate from `requestTimeout`, the timeout of a single HTTP request.

```php
$client = (new Client(new Config(timeout: 900, runTimeout: 600)))->setApifyKey($apiToken);
$client->convert($urls, runTimeout: 300);  // this call only
$client->convert($urls, runTimeout: 0);    // keep the Actor's default limit
```

`Config` also takes `actorId` (default `bite-sized-insights/document-to-markdown`) and `baseUrl`. The second `Client` argument accepts any Guzzle `ClientInterface`.

## Retries and Backoff

Failed requests are retried automatically, by default up to 3 times with exponential backoff (1 s, 2 s, 4 s, each with 50 to 100 percent jitter, at most 30 s):

- **Rate limits (429):** retried after at least the `Retry-After` time (seconds or HTTP date; backoff if the header is missing). If the server asks for more than `retryMaxDelay`, a `RateLimitException` is thrown right away.
- **Server errors (5xx) and connection failures:** retried for polling and reading results. A `Retry-After` on a 503 is honoured the same way (a longer one than `retryMaxDelay` throws an `ApiException` right away).
- **Starting a run:** only retried after a 429, or after a connection failure that shows the request was never sent (DNS, connect or TLS error, and on Guzzle 8 a connect timeout). After a 5xx or any other timeout the run may already exist, and a repeat would be billed twice, so the error is thrown instead. Guzzle 7 reports a connect timeout like a read timeout (cURL error 28), so there neither is repeated.
- **Spending or usage limit (402):** never retried, a `SpendingLimitException` is thrown right away.
- **Other errors (4xx, including 408):** never retried.

**Overall time limit:** `Config::$timeout` also bounds the retries. For `convert()` it covers the run start, the wait for the run and all retries: no retry is started whose wait would pass it, and the timeout of each request is cut to the time left plus 5 seconds. Reading the results of a successful run always gets at least 30 seconds, so a call can take somewhat longer than `timeout`. If polling fails because this time is used up (a skipped retry, or a request that outlived it), the client aborts the run (best effort) and the error of that last request is thrown.

**Reading results in pages:** `convert()`, `convertMany()` and `results()` read the run's dataset in pages of 25 rows (`offset`/`limit`) and still return one complete list, so there is nothing to configure. A run with 25 or more rows takes more than one dataset request. Reading ends with an empty page, or with a short one unless Apify's `X-Apify-Pagination-Total` header says that rows are left. All pages share the time limit and each has its own retries. If the time is up and another page is still needed, an `ApiException` with `$runId` is thrown instead of returning a part of the rows; read the run again with `results($e->runId)`, which starts no run, and raise `timeout` if needed. The list is still held in memory as a whole.

`start()`, `getRun()`, `wait()`, `results()` and `abort()` called on their own each get this limit (`wait()` uses its `$timeout` argument if given, `results()` allows at least 30 seconds). `wait()` never aborts.

```php
$client = (new Client(new Config(maxRetries: 5, retryBaseDelay: 2.0, retryMaxDelay: 60.0)))->setApifyKey($apiToken);
// new Config(maxRetries: 0) turns retrying off
```

**Long `Retry-After`:** a wait above `retryMaxDelay` is neither waited out nor shortened to it. Retrying earlier than the server asks would most likely be rejected again and use up the retries, so the error is thrown at once: wait as long as you need before calling again, or raise `retryMaxDelay`.

**Logging retries:** pass a callback as the fourth `Client` argument. It gets a `RetryEvent` (`DocumentToMarkdown\DTO\RetryEvent`) before the wait of each retry, with `method`, `path`, `retry` (from 1), `maxRetries`, `delay` (seconds), `status` (HTTP status or null), `curlError` (cURL error number or null) and `message()`. It is safe to log: it holds no token, query or body, and IDs in the path are masked. Anything the callback throws is ignored.

```php
$client = new Client(onRetry: static fn (\DocumentToMarkdown\DTO\RetryEvent $event) => error_log($event->message()));
```

## Error Handling for Document Conversion in PHP

- `InvalidArgumentException`: thrown before any request for a malformed run ID, or when `urls` has fewer than 1 or more than 100 entries, a URL is not a string or is longer than 2048 characters, `chunkSize` is not 0 or 100 to 4000, or `maxPagesPerDocument` is outside 1 to 200.
- `BatchException` (extends `ApiException`): thrown by `convertMany()` only, when a batch fails; it keeps the results of the earlier batches, see [Convert More Than 100 Documents](#convert-more-than-100-documents-in-batches).
- `MissingApiKeyException` (extends `ApiException`): no key via `setApifyKey()` and neither `APIFY_API_TOKEN` nor `APIFY_TOKEN` is set.
- `RateLimitException` (extends `ApiException`): HTTP 429, with `retryAfter` in seconds.
- `SpendingLimitException` (extends `ApiException`): HTTP 402, the Apify account reached its monthly usage or spending limit (or the feature is not available to it). Thrown on any request (run start, polling, dataset, abort) and never retried. `getCode()` is 402, `$e->errorType` holds Apify's error `type` from the response body (for example `platform-feature-disabled`, `actor-is-not-rented`; `null` if the body cannot be parsed) and the message is the API's message (control characters stripped, capped at 500 characters). To fix it, raise the spending or monthly usage limit in the Apify Console. Catch it before `ApiException`: `catch (SpendingLimitException $e) { ... } catch (ApiException $e) { ... }`.
- `ApiException`: failed requests, malformed responses, runs that end as `FAILED`, `ABORTED` or `TIMED-OUT`, runs that exceed `timeout` (aborted, see above), and dataset items that cannot be mapped (the message names the item index). `ApiException::$runId` holds the Apify run ID when a run is involved. When a run ends as `FAILED`, `ABORTED` or `TIMED-OUT`, the message reads `Actor run ended with status FAILED: <statusMessage>` and `$e->statusMessage` holds the Actor's own reason (control characters stripped, capped at 2000 characters; the message part is capped at 500). Without a non-empty string status message the message is just `Actor run ended with status FAILED` and `$e->statusMessage` is `null`; it is also set on timeout errors when the last polled run carried one.

```php
try {
    $client->convert($urls);
} catch (ApiException $e) {
    error_log("run {$e->runId} failed: ".($e->statusMessage ?? $e->getMessage()));
}
```

A single bad document does not throw: it comes back with `status` `failed`, an `errorCode` and an `error` message. A document with a status unknown to this library does not throw either: it comes back as `failed` with the original string in `rawStatus`, and `errorCode` and `error` can be null.

### Failed documents: `too_many_pages` and `service_unavailable`

Both arrive as a failed row, not as an exception: `isFailed()` is true, `errorCode` holds the code (`getErrorCode()` returns `ErrorCode::TooManyPages` or `ErrorCode::ServiceUnavailable`), `error` the reason and `markdown` is null. Neither is charged a page price; the platform fee per result row and the run start fee still apply (see [Pricing](#pricing-cost-per-converted-page)). The client's automatic retries cover its requests to the Apify API only and never resend a failed document.

| Error code | When | Send it again? |
|---|---|---|
| `too_many_pages` | A PDF, PowerPoint or Excel file has more than 2000 pages, slides or sheets, or a multi-page image (TIFF) has more than 200 frames. A lower `maxPagesPerDocument` does not help: the whole file's count is checked. | Not unchanged. Split the file and convert the parts. |
| `service_unavailable` | No usable conversion result was received for this document: the request failed, timed out, was rejected or could not be processed in time. `error` has the reason. | Yes, in a later `convert()` call (a new run). If it keeps failing, check `error`. |

A failed row counts as processed, so `Results::unprocessed()` does not return it. To send the `service_unavailable` documents again:

```php
use DocumentToMarkdown\ErrorCode;

$again = [];

foreach ($documents as $document) {
    if ($document->getErrorCode() === ErrorCode::ServiceUnavailable) {
        $again[] = $document->url;
    }
}

$retried = $again === [] ? [] : $client->convert($again); // pass the same options as in the first call
```

## PHP Document Conversion Examples

Runnable scripts in [`examples/`](examples):

- [`01-basic.php`](examples/01-basic.php): convert one PDF and print the Markdown
- [`02-tables.php`](examples/02-tables.php): list tables and print one as Markdown
- [`03-public-domain-file.php`](examples/03-public-domain-file.php): fetch a public PDF once, show its size, convert it by URL
- [`04-rag-chunks.php`](examples/04-rag-chunks.php): chunks with source pages and headings for a vector database
- [`05-scans-and-ocr.php`](examples/05-scans-and-ocr.php): scanned documents versus digital files
- [`06-error-handling.php`](examples/06-error-handling.php): rate limits, API errors and failed documents
- [`07-save-to-file.php`](examples/07-save-to-file.php): save each document as a Markdown file, without overwriting files (target directory as optional argument, default `./markdown`)
- [`08-async-run.php`](examples/08-async-run.php): start a run, keep its ID and collect the documents later

## FAQ

### How do I convert a PDF to Markdown in PHP?

Install the package, create a `Client` with your Apify token and call `convert(['https://example.com/file.pdf'])`. The Markdown is in `$document->markdown`, per page in `$document->pages`.

### How much does it cost to convert documents?

$0.0025 per page on the Free plan ($2.50 per 1,000 pages), $0.008 per scanned page read with OCR, less on paid plans. A 50-page digital PDF costs about $0.125. `pagesConverted` and `ocrPages` show what was billed.

### How do I convert DOCX and XLSX to Markdown in PHP?

The same call handles them: `convert(['https://example.com/contract.docx', 'https://example.com/figures.xlsx'])`. The type is detected from the file itself. Word files are paged in sections of about 3,000 characters, Excel files give one page per sheet, and PowerPoint files one page per slide.

### What input does it accept?

Public http(s) links to PDF, DOCX, PPTX, XLSX, HTML or image files (PNG, JPEG, TIFF, BMP, WebP). Local files cannot be uploaded: host the file at a public or signed URL. Links that need a login fail with `DownloadFailed`.

### What are the limits?

Up to 100 URLs per run (`convert()`; `convertMany()` takes more and starts one run per 100), 50 MB per file, and 1 to 200 converted pages per document (`maxPagesPerDocument`). Legacy DOC, PPT and XLS files, plain text, archives and password-protected files are not supported.

### How do I prepare documents for a RAG pipeline?

Set `chunkSize` to 256 to 512 and use `$document->chunks`. Each chunk has its text, source `pages`, nearest `heading` and a token estimate.

### Does it read scanned documents?

Yes. With `ocr: true` (the default) scanned PDF pages and images are read with OCR. Turn it off for files with real text to avoid the higher OCR page price.

### Are tables charged extra?

No. Tables, chunks and the per-page text are part of the page price.

## Requirements

- PHP 8.3 or newer
- Guzzle 7 or 8
- An [Apify API token](https://console.apify.com/settings/integrations)

Contributing and running the tests: see [CONTRIBUTING.md](CONTRIBUTING.md).

## Related

- [Audio & video transcription for PHP](https://github.com/bitesizedinsights/audio-transcription-php): speech to text with SRT and VTT subtitles.

## Powered by the Document to Markdown Apify Actor

This package calls the [Document to Markdown Actor](https://apify.com/bite-sized-insights/document-to-markdown) on Apify, which converts PDF, Word, PowerPoint, Excel, HTML and images to Markdown with tables and RAG chunks. [Sign up on Apify](https://console.apify.com/sign-up) to get a free monthly credit.

## License

MIT, see [LICENSE](LICENSE).
