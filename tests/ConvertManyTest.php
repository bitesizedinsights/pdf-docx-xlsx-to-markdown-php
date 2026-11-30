<?php

declare(strict_types=1);

use DocumentToMarkdown\Config;
use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\Results;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** @return list<string> */
function manyUrls(int $count): array
{
    return array_map(static fn (int $i): string => "https://example.com/{$i}.pdf", $count > 0 ? range(1, $count) : []);
}

/** @param  array<string>  $urls */
function documentRows(array $urls): Response
{
    return jsonResponse(200, array_values(array_map(
        static fn (string $url): array => array_merge(loadFixture('document_minimal'), ['url' => $url]),
        $urls,
    )));
}

/**
 * The dataset responses for these rows, page by page as the client reads them.
 *
 * @param  list<string>  $urls
 * @return list<Response>
 */
function documentPages(array $urls): array
{
    $pages = array_map(
        static fn (array $page): Response => documentRows($page)
            ->withHeader('X-Apify-Pagination-Total', (string) count($urls)),
        array_chunk($urls, 25),
    );

    // A full last page is followed by a request that returns nothing.
    return count($urls) % 25 === 0 ? [...$pages, jsonResponse(200, [])] : $pages;
}

/**
 * Responses of successful runs, one per batch, that return a row for every URL.
 *
 * @param  list<string>  $urls
 * @return list<Response>
 */
function batchResponses(array $urls, int $size = 100): array
{
    $responses = [];

    foreach (array_chunk($urls, max(1, $size)) as $number => $batch) {
        $responses[] = runResponse(id: "run{$number}", datasetId: "ds{$number}");
        array_push($responses, ...documentPages($batch));
    }

    return $responses;
}

/**
 * The JSON bodies of all run starts.
 *
 * @param  array<int, array<string, mixed>>  $history
 * @return list<array<string, mixed>>
 */
function startedRuns(array $history): array
{
    $bodies = [];

    foreach ($history as $entry) {
        $request = $entry['request'];
        assert($request instanceof RequestInterface);

        if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/runs')) {
            /** @var array<string, mixed> $body */
            $body = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $bodies[] = $body;
        }
    }

    return $bodies;
}

/** @param  list<ConvertedDocument>  $documents
 * @return list<string> */
function documentUrls(array $documents): array
{
    return array_map(static fn (ConvertedDocument $document): string => $document->url, $documents);
}

test('convertMany splits at the batch limit and aggregates all results in order', function (int $count, array $sizes) {
    $history = [];
    $urls = manyUrls($count);
    $client = makeClient(batchResponses($urls), $history);

    $result = $client->convertMany($urls);

    expect(documentUrls($result))->toBe($urls)
        ->and(array_map(static fn (array $body): int => count((array) $body['urls']), startedRuns($history)))
        ->toBe($sizes)
        // Per batch: the run start and one dataset request per page of 25 rows, plus one more after a full last page.
        ->and($history)->toHaveCount(array_sum(array_map(static fn (int $size): int => 2 + intdiv($size, 25), $sizes)))
        ->and(Results::isComplete($result, $urls))->toBeTrue();
})->with([
    'one' => [1, [1]],
    'one below the limit' => [99, [99]],
    'the limit' => [100, [100]],
    'limit plus one' => [101, [100, 1]],
    'exact multiple of two' => [200, [100, 100]],
    'exact multiple of three' => [300, [100, 100, 100]],
    'a remainder' => [250, [100, 100, 50]],
]);

test('convertMany with nothing to convert makes no request and needs no API key', function (array $urls) {
    $history = [];
    $client = makeClient([], $history, apiKey: null);

    expect($client->convertMany($urls))->toBe([])
        ->and($history)->toBe([]);
})->with(['empty list' => [[]], 'only blank entries' => [['', '   ', "\u{00A0}\u{3000}", "\u{200B}\n"]]]);

test('convertMany honours a custom batch size', function (int $count, int $size, array $sizes) {
    $history = [];
    $urls = manyUrls($count);
    $client = makeClient(batchResponses($urls, $size), $history);

    expect(documentUrls($client->convertMany($urls, batchSize: $size)))->toBe($urls)
        ->and(array_map(static fn (array $body): int => count((array) $body['urls']), startedRuns($history)))
        ->toBe($sizes);
})->with([
    'size one' => [3, 1, [1, 1, 1]],
    'exact multiple' => [6, 3, [3, 3]],
    'remainder' => [7, 3, [3, 3, 1]],
]);

test('convertMany rejects an invalid batch size before any request', function (int $size) {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->convertMany(manyUrls(2), batchSize: $size))
        ->toThrow(InvalidArgumentException::class, 'batchSize must be 1 to 100')
        ->and(fn () => $client->convertMany([], batchSize: $size))->toThrow(InvalidArgumentException::class)
        ->and($history)->toBe([]);
})->with([0, -1, 101]);

test('convertMany validates everything before the first run', function (array $urls, array $options, string $message) {
    $history = [];
    $client = makeClient(batchResponses(manyUrls(200)), $history);

    expect(fn () => $client->convertMany($urls, ...$options))->toThrow(InvalidArgumentException::class, $message)
        ->and($history)->toBe([]);
})->with([
    'too long URL in the last batch' => [
        [...manyUrls(150), 'https://example.com/'.str_repeat('a', 2048)], [], 'urls[150]',
    ],
    'non-string URL in the last batch' => [[...manyUrls(150), 5], [], 'urls[150] must be a string'],
    'chunk size' => [manyUrls(150), ['chunkSize' => 99], 'chunkSize'],
    'page limit' => [manyUrls(150), ['maxPagesPerDocument' => 201], 'maxPagesPerDocument'],
    'run timeout' => [manyUrls(150), ['runTimeout' => -1], 'runTimeout'],
    'options with empty input' => [[], ['chunkSize' => 1], 'chunkSize'],
]);

test('convertMany sends every option to every batch', function () {
    $history = [];
    $urls = manyUrls(5);
    $client = makeClient(batchResponses($urls, 2), $history);

    $client->convertMany(
        $urls,
        ocr: false,
        extractTables: false,
        fastMode: false,
        chunkSize: 512,
        maxPagesPerDocument: 15,
        runTimeout: 321,
        batchSize: 2,
    );

    $bodies = startedRuns($history);
    expect($bodies)->toHaveCount(3);

    foreach ($bodies as $number => $body) {
        expect($body)->toBe([
            'urls' => array_slice($urls, $number * 2, 2),
            'ocr' => false,
            'extractTables' => false,
            'fastMode' => false,
            'chunkSize' => 512,
            'maxPagesPerDocument' => 15,
        ]);
    }

    foreach ([0, 2, 4] as $start) {
        expect($history[$start]['request']->getUri()->getQuery())->toBe('timeout=321');
    }
});

test('every batch gets the Config run timeout and its own dataset', function () {
    $history = [];
    $urls = manyUrls(3);
    $client = makeClient(batchResponses($urls, 1), $history, new Config(timeout: 900, maxRetries: 0));

    $client->convertMany($urls, batchSize: 1);

    foreach ([0, 1, 2] as $number) {
        expect($history[2 * $number]['request']->getUri()->getQuery())->toBe('timeout=900')
            ->and($history[2 * $number + 1]['request']->getUri()->getPath())->toBe("/v2/datasets/ds{$number}/items");
    }
});

test('duplicates are converted once, also across batch borders', function () {
    $history = [];
    $a = 'https://example.com/a.pdf';
    $b = 'https://example.com/b.pdf';
    $c = 'https://example.com/c.pdf';
    $urls = [$a, $b, 'example.com/a.pdf', '', " {$b}\n", "\u{00A0}{$a}\u{3000}", "\u{FEFF}{$b}", $c, $a];
    $client = makeClient(batchResponses([$a, $b, $c], 2), $history);

    $result = $client->convertMany($urls, batchSize: 2);

    expect(array_column(startedRuns($history), 'urls'))->toBe([[$a, $b], [$c]])
        ->and(documentUrls($result))->toBe([$a, $b, $c])
        ->and(Results::inputCount($urls))->toBe(3)
        ->and(Results::isComplete($result, $urls))->toBeTrue();
});

test('the first occurrence is sent as written, as a JSON list even for other array keys', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->convertMany(['x' => 'example.com/a.pdf', 7 => 'https://example.com/a.pdf', 3 => ' https://b.test/b ']);

    expect(startedRuns($history)[0]['urls'])->toBe(['example.com/a.pdf', ' https://b.test/b '])
        ->and((string) $history[0]['request']->getBody())->toStartWith('{"urls":["');
});

test('rows keep the order of their batch and of the batches', function () {
    $urls = manyUrls(4);
    $client = makeClient([
        runResponse(), documentRows([$urls[1], $urls[0]]),
        runResponse(), documentRows([$urls[3], $urls[2]]),
    ]);

    expect(documentUrls($client->convertMany($urls, batchSize: 2)))
        ->toBe([$urls[1], $urls[0], $urls[3], $urls[2]]);
});
