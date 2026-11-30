<?php

declare(strict_types=1);

use DocumentToMarkdown\Client;
use DocumentToMarkdown\Config;
use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\DTO\Run;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\RunStatus;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** One dataset page with the rows numbered `$from` to `$from + $count - 1`. */
function datasetPage(int $from, int $count, ?int $total = null): Response
{
    $rows = [];

    for ($number = $from; $number < $from + $count; $number++) {
        $rows[] = array_merge(loadFixture('document_minimal'), ['url' => "https://example.com/{$number}.pdf"]);
    }

    return jsonResponse(200, $rows, $total === null ? [] : ['X-Apify-Pagination-Total' => (string) $total]);
}

/**
 * @param  array<int, array<string, mixed>>  $history
 * @return list<string>
 */
function sentQueries(array $history): array
{
    return array_map(static function (array $entry): string {
        /** @var RequestInterface $request */
        $request = $entry['request'];

        return $request->getUri()->getQuery();
    }, array_values($history));
}

function pageQuery(int $offset): string
{
    return "format=json&offset={$offset}&limit=25";
}

function succeededRun(): Run
{
    return new Run('run1', RunStatus::Succeeded, 'ds1');
}

/**
 * @param  list<ConvertedDocument>  $documents
 * @return list<int> the row numbers
 */
function rowNumbers(array $documents): array
{
    return array_map(
        static fn (ConvertedDocument $document): int => (int) basename($document->url, '.pdf'),
        $documents,
    );
}

test('results are read page by page, in order and without gaps or repeats', function (
    array $pages,
    array $offsets,
    int $rows,
) {
    $history = [];
    $client = makeClient(array_map(static fn (array $page): Response => datasetPage(...$page), $pages), $history);

    expect(rowNumbers($client->results(succeededRun())))->toBe($rows === 0 ? [] : range(1, $rows))
        ->and(sentQueries($history))->toBe(array_map(pageQuery(...), $offsets));
})->with([
    'empty dataset' => [[[1, 0, 0]], [0], 0],
    'one short page' => [[[1, 3, 3]], [0], 3],
    'short last page' => [[[1, 25, 55], [26, 25, 55], [51, 5, 55]], [0, 25, 50], 55],
    'exact multiple ends with an empty page' => [[[1, 25, 50], [26, 25, 50], [51, 0, 50]], [0, 25, 50], 50],
    'no total header, short page ends' => [[[1, 25], [26, 1]], [0, 25], 26],
    'no total header, empty page ends' => [[[1, 25], [26, 0]], [0, 25], 25],
    'a short page with rows left is followed up' => [[[1, 10, 30], [11, 20, 30]], [0, 10], 30],
    'a total lagging behind does not cut off' => [[[1, 25, 20], [26, 2, 20]], [0, 25], 27],
    'a total that is too high ends at the empty page' => [[[1, 3, 9], [4, 0, 9]], [0, 3], 3],
]);

test('convert reads every page of the dataset', function () {
    $history = [];
    $client = makeClient([runResponse(), datasetPage(1, 25, 26), datasetPage(26, 1, 26)], $history);

    expect(rowNumbers($client->convert(['https://example.com/1.pdf'])))->toBe(range(1, 26))
        ->and($history)->toHaveCount(3);
});

test('a failed page is retried at the same offset', function () {
    $history = [];
    $client = makeClient(
        [datasetPage(1, 25), new Response(503), datasetPage(26, 1)],
        $history,
        new Config(maxRetries: 1),
    );

    expect(rowNumbers($client->results(succeededRun())))->toBe(range(1, 26))
        ->and(sentQueries($history))->toBe([pageQuery(0), pageQuery(25), pageQuery(25)]);
});

test('each page has its own retries', function () {
    $client = makeClient(
        [new Response(503), datasetPage(1, 25), new Response(503), datasetPage(26, 1)],
        config: new Config(maxRetries: 1),
    );

    expect($client->results(succeededRun()))->toHaveCount(26);
});

test('a later page that fails throws instead of returning a part of the rows', function () {
    try {
        makeClient([datasetPage(1, 25), new Response(500)])->results(succeededRun());
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getCode())->toBe(500)
            ->and($e->runId)->toBe('run1');
    }
});

test('an invalid item is named by its index in the whole dataset', function () {
    $client = makeClient([datasetPage(1, 25), jsonResponse(200, [loadFixture('document_minimal'), ['nope' => 1]])]);

    expect(fn () => $client->results(succeededRun()))->toThrow(ApiException::class, 'dataset item at index 26');
});

test('no further page is requested after the deadline', function () {
    $history = [];
    $client = makeClient([datasetPage(1, 25), datasetPage(26, 1)], $history);
    // The public methods always leave at least 30 s for reading, so the passed deadline is given directly.
    $fetch = new ReflectionMethod(Client::class, 'fetchDocuments');

    expect(fn () => $fetch->invoke($client, succeededRun(), microtime(true) - 1))
        ->toThrow(ApiException::class, 'did not finish in time, 25 rows were read')
        ->and($history)->toHaveCount(1);
});

test('a last page that arrives after the deadline is still returned', function () {
    $client = makeClient([datasetPage(1, 2, 2)]);
    $fetch = new ReflectionMethod(Client::class, 'fetchDocuments');

    expect($fetch->invoke($client, succeededRun(), microtime(true) - 1))->toHaveCount(2);
});
