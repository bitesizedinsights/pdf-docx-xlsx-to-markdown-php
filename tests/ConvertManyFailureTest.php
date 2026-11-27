<?php

declare(strict_types=1);

use DocumentToMarkdown\Config;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Exception\BatchException;
use DocumentToMarkdown\Exception\MissingApiKeyException;
use DocumentToMarkdown\Exception\RateLimitException;
use DocumentToMarkdown\Exception\SpendingLimitException;
use DocumentToMarkdown\Results;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

// Six URLs in batches of two: batch 1, 2 and 3 are the first, a middle and the last one.

function catchBatch(Closure $call): BatchException
{
    try {
        $call();
    } catch (BatchException $e) {
        return $e;
    }

    throw new RuntimeException('Expected a BatchException');
}

/**
 * The failure modes of one batch: its responses, the class and message of the cause, and the run ID when known.
 *
 * @return array<string, array{Closure, class-string<Throwable>, string, string|null}>
 */
function failureModes(): array
{
    $unsent = new Request('POST', 'https://api.apify.com');

    return [
        'run start 500' => [fn () => [new Response(500)], ApiException::class, 'status 500', null],
        'run start read timeout' => [
            fn () => [new ConnectException('cURL error 28: Operation timed out', $unsent)],
            ApiException::class, 'cURL error 28', null,
        ],
        'run start 402' => [fn () => [new Response(402)], SpendingLimitException::class, 'limit reached', null],
        'failed run' => [fn () => [runResponse('FAILED', 'bad')], ApiException::class, 'status FAILED', 'bad'],
        'aborted run' => [fn () => [runResponse('ABORTED', 'bad')], ApiException::class, 'status ABORTED', 'bad'],
        'timed-out run' => [
            fn () => [runResponse('TIMED-OUT', 'bad')], ApiException::class, 'status TIMED-OUT', 'bad',
        ],
        'polling 404' => [
            fn () => [runResponse('RUNNING', 'bad'), new Response(404)], ApiException::class, 'status 404', 'bad',
        ],
        'polling 429' => [
            fn () => [runResponse('RUNNING', 'bad'), ...array_fill(0, 4, new Response(429))],
            RateLimitException::class, 'Rate limit', 'bad',
        ],
        'results 500' => [
            fn () => [runResponse(id: 'bad'), ...array_fill(0, 4, new Response(500))],
            ApiException::class, 'status 500', 'bad',
        ],
        'results 402' => [
            fn () => [runResponse(id: 'bad'), new Response(402)], SpendingLimitException::class, 'limit', 'bad',
        ],
        'invalid dataset item' => [
            fn () => [runResponse(id: 'bad'), jsonResponse(200, [['url' => 1]])],
            ApiException::class, 'Invalid dataset item', 'bad',
        ],
        'unexpected error on run start' => [
            fn () => [new RuntimeException('boom')], RuntimeException::class, 'boom', null,
        ],
        'PHP error while reading results' => [
            fn () => [runResponse(id: 'bad'), new Error('broken')], Error::class, 'broken', 'bad',
        ],
        'malformed JSON' => [
            fn () => [runResponse(id: 'bad'), new Response(200, [], '{')],
            ApiException::class, 'malformed JSON', 'bad',
        ],
    ];
}

test('a failing batch keeps the earlier results and nothing is repeated or started after it', function (
    int $failing,
    string $mode,
) {
    [$responses, $cause, $message, $runId] = failureModes()[$mode];
    $urls = manyUrls(6);
    $before = array_slice(batchResponses($urls, 2), 0, 2 * ($failing - 1));
    $history = [];
    // Default retries are on. The spare success responses show that nothing else is requested.
    $client = makeClient(
        [...$before, ...$responses(), runResponse(), jsonResponse(200, [])],
        $history,
        new Config,
    );

    $e = catchBatch(fn () => $client->convertMany($urls, batchSize: 2));

    expect(documentUrls($e->results))->toBe(array_slice($urls, 0, 2 * ($failing - 1)))
        ->and($e->batch)->toBe($failing)
        ->and($e->batchCount)->toBe(3)
        ->and($e->failedUrls)->toBe(array_slice($urls, 2 * ($failing - 1), 2, true))
        ->and($e->pendingUrls)->toBe(array_slice($urls, 2 * $failing, null, true))
        ->and($e->runId)->toBe($runId)
        ->and($e->getPrevious())->toBeInstanceOf($cause)
        ->and($e->getMessage())->toStartWith("Batch {$failing} of 3 failed: ")->toContain($message)
        ->and($e->getCode())->toBe($e->getPrevious()?->getCode())
        ->and(startedRuns($history))->toHaveCount($failing)
        ->and($history)->toHaveCount(count($before) + count($responses()));
})->with([1, 2, 3])->with(array_keys(failureModes()));

test('a batch that does not finish in time is aborted and keeps the earlier results', function (int $failing) {
    $urls = manyUrls(6);
    $history = [];
    $client = makeClient(
        [
            ...array_slice(batchResponses($urls, 2), 0, 2 * ($failing - 1)),
            jsonResponse(201, ['data' => ['id' => 'slow', 'status' => 'RUNNING', 'statusMessage' => 'Processed 1/2']]),
            runResponse('ABORTING', 'slow'),
            runResponse(),
        ],
        $history,
        new Config(timeout: 0),
    );

    $e = catchBatch(fn () => $client->convertMany($urls, batchSize: 2));

    expect($e->results)->toHaveCount(2 * ($failing - 1))
        ->and($e->getMessage())->toContain('did not finish within 0 seconds and was aborted')
        ->and($e->runId)->toBe('slow')
        ->and($e->statusMessage)->toBe('Processed 1/2')
        ->and($e->pendingUrls)->toHaveCount(2 * (3 - $failing))
        ->and(startedRuns($history))->toHaveCount($failing)
        ->and($history[count($history) - 1]['request']->getUri()->getPath())->toEndWith('/actor-runs/slow/abort');
})->with([1, 2, 3]);

test('every batch gets the full timeout, not what earlier batches left over', function () {
    $urls = manyUrls(2);
    $history = [];
    $slow = static function (): Response {
        usleep(1_100_000);

        return documentRows(['https://example.com/1.pdf']);
    };
    $client = makeClient(
        [runResponse(), $slow, runResponse('RUNNING'), runResponse(), documentRows([$urls[1]])],
        $history,
        new Config(timeout: 1, maxRetries: 0),
    );

    expect(documentUrls($client->convertMany($urls, batchSize: 1)))->toBe($urls)
        ->and($history)->toHaveCount(5);
});

test('a rate-limited run start is retried within its batch, since no run was started', function () {
    $urls = manyUrls(2);
    $history = [];
    $client = makeClient(
        [runResponse(), documentRows([$urls[0]]), new Response(429), runResponse(), documentRows([$urls[1]])],
        $history,
        new Config,
    );

    expect(documentUrls($client->convertMany($urls, batchSize: 1)))->toBe($urls)
        ->and(array_column(startedRuns($history), 'urls'))->toBe([[$urls[0]], [$urls[1]], [$urls[1]]]);
});

test('a URL that cannot be encoded fails its batch and keeps the earlier results', function () {
    $urls = ['https://example.com/1.pdf', "https://example.com/\xB1.pdf"];
    $history = [];
    $client = makeClient([runResponse(), documentRows([$urls[0]])], $history);

    $e = catchBatch(fn () => $client->convertMany($urls, batchSize: 1));

    expect(documentUrls($e->results))->toBe([$urls[0]])
        ->and($e->failedUrls)->toBe([1 => $urls[1]])
        ->and($history)->toHaveCount(2);
});

test('the exception keeps the original keys and the strings as written', function () {
    $client = makeClient([runResponse(), jsonResponse(200, [['url' => 1]])]);

    $e = catchBatch(fn () => $client->convertMany(
        [10 => 'example.com/a', 20 => 'https://example.com/a', 30 => ' b.test ', 40 => 'c.test'],
        batchSize: 2,
    ));

    expect($e->failedUrls)->toBe([10 => 'example.com/a', 30 => ' b.test '])
        ->and($e->pendingUrls)->toBe([40 => 'c.test'])
        ->and($e)->toBeInstanceOf(ApiException::class);
});

test('what failed and what is pending can be converted again without paying twice for the rest', function () {
    $urls = manyUrls(6);
    $client = makeClient([
        ...array_slice(batchResponses($urls, 2), 0, 2),
        runResponse('FAILED'),
        ...batchResponses(array_slice($urls, 2), 2),
    ]);

    $e = catchBatch(fn () => $client->convertMany($urls, batchSize: 2));
    $rest = $client->convertMany([...$e->failedUrls, ...$e->pendingUrls], batchSize: 2);

    expect(documentUrls([...$e->results, ...$rest]))->toBe($urls)
        ->and(Results::isComplete([...$e->results, ...$rest], $urls))->toBeTrue();
});

test('a missing API key is not wrapped, as nothing was started', function () {
    putenv('APIFY_API_TOKEN');
    putenv('APIFY_TOKEN');
    $history = [];
    $client = makeClient([], $history, apiKey: null);

    expect(fn () => $client->convertMany(manyUrls(3), batchSize: 1))->toThrow(MissingApiKeyException::class)
        ->and($history)->toBe([]);
});

test('a batch with missing rows ends the call without starting more runs', function (int $short, int $rows) {
    $urls = manyUrls(6);
    $history = [];
    $client = makeClient(
        [
            ...array_slice(batchResponses($urls, 2), 0, 2 * ($short - 1)),
            runResponse(),
            documentRows(array_slice($urls, 2 * ($short - 1), $rows)),
            runResponse(),
            jsonResponse(200, []),
        ],
        $history,
    );

    $result = $client->convertMany($urls, batchSize: 2);
    $done = 2 * ($short - 1) + $rows;

    expect(documentUrls($result))->toBe(array_slice($urls, 0, $done))
        ->and(startedRuns($history))->toHaveCount($short)
        ->and(Results::unprocessed($result, $urls))->toBe(array_slice($urls, $done, null, true));
})->with([1, 2, 3])->with(['no rows' => 0, 'one of two rows' => 1]);

test('the free plan cap of 3 documents uses only one of the free runs', function () {
    $urls = manyUrls(250);
    $history = [];
    $client = makeClient([runResponse(), documentRows(array_slice($urls, 0, 3))], $history);

    expect($client->convertMany($urls))->toHaveCount(3)
        ->and(startedRuns($history))->toHaveCount(1);
});

test('failed documents, also time_limit ones, are rows and do not stop the batches', function () {
    $urls = manyUrls(2);
    $row = array_merge(loadFixture('document_failed'), ['url' => $urls[0], 'error_code' => 'time_limit']);
    $history = [];
    $client = makeClient(
        [runResponse(), jsonResponse(200, [$row]), runResponse(), documentRows([$urls[1]])],
        $history,
    );

    $result = $client->convertMany($urls, batchSize: 1);

    expect($result)->toHaveCount(2)
        ->and($result[0]->isFailed())->toBeTrue()
        ->and(startedRuns($history))->toHaveCount(2);
});

test('convert keeps its own limits and throws no BatchException', function () {
    $history = [];
    $client = makeClient([new Response(500)], $history);

    expect(fn () => $client->convert(manyUrls(101)))->toThrow(InvalidArgumentException::class, 'got 101');

    try {
        $client->convert(manyUrls(1));
    } catch (ApiException $e) {
        expect($e)->not->toBeInstanceOf(BatchException::class);
    }

    expect($history)->toHaveCount(1);
});
