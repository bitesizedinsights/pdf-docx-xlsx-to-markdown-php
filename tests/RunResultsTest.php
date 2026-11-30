<?php

declare(strict_types=1);

use DocumentToMarkdown\Config;
use DocumentToMarkdown\DTO\Run;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Exception\BatchException;
use DocumentToMarkdown\Exception\RateLimitException;
use DocumentToMarkdown\Exception\SpendingLimitException;
use DocumentToMarkdown\RunStatus;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * @param  array<int, array<string, mixed>>  $history
 * @return list<string>
 */
function sentRequests(array $history): array
{
    return array_map(static function (array $entry): string {
        /** @var RequestInterface $request */
        $request = $entry['request'];

        return $request->getMethod().' '.$request->getUri()->getPath();
    }, array_values($history));
}

test('start, wait and results use one run start and one dataset read', function () {
    $history = [];
    $client = makeClient([
        apifyRun('READY'),
        apifyRun('RUNNING'),
        apifyRun('SUCCEEDED'),
        jsonResponse(200, [loadFixture('document_full'), loadFixture('document_failed')]),
    ], $history);

    $documents = $client->results($client->wait($client->start(['https://example.com/report.pdf'])));

    expect($documents)->toHaveCount(2)
        ->and($documents[0]->isSuccessful())->toBeTrue()
        ->and(sentRequests($history))->toBe([
            'POST /v2/acts/bite-sized-insights~document-to-markdown/runs',
            'GET /v2/actor-runs/run1',
            'GET /v2/actor-runs/run1',
            'GET /v2/datasets/ds1/items',
        ])
        ->and($history[1]['request']->getUri()->getQuery())->toStartWith('waitForFinish=');
});

test('wait by ID looks the run up, checks its owner and long polls', function () {
    $history = [];
    $client = makeClient([apifyRun('RUNNING'), actorResponse(), apifyRun('SUCCEEDED')], $history);

    expect($client->wait('run1')->isSuccessful())->toBeTrue()
        ->and(sentRequests($history))->toBe([
            'GET /v2/actor-runs/run1',
            'GET /v2/acts/bite-sized-insights~document-to-markdown',
            'GET /v2/actor-runs/run1',
        ])
        ->and($history[2]['request']->getUri()->getQuery())->toBe('waitForFinish=60');
});

test('wait returns a succeeded Run without any request', function () {
    $history = [];
    $run = new Run('run1', RunStatus::Succeeded, 'ds1');

    expect(makeClient([], $history)->wait($run))->toBe($run)
        ->and($history)->toBe([]);
});

test('wait never aborts when its time is up, and can be called again', function () {
    $history = [];
    $client = makeClient([apifyRun('SUCCEEDED')], $history);
    $running = new Run('run1', RunStatus::Running, statusMessage: 'Converting');

    try {
        $client->wait($running, timeout: 0);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run did not finish within 0 seconds')
            ->and($e->runId)->toBe('run1')
            ->and($e->statusMessage)->toBe('Converting')
            ->and($history)->toBe([]);
    }

    expect($client->wait($running)->isSuccessful())->toBeTrue()
        ->and(sentRequests($history))->toBe(['GET /v2/actor-runs/run1']);
});

test('wait uses Config::$timeout when no timeout is given', function () {
    expect(fn () => makeClient([], config: new Config(timeout: 0))->wait(new Run('run1', RunStatus::Ready)))
        ->toThrow(ApiException::class, 'did not finish within 0 seconds');
});

test('wait does not abort when its deadline ends a failing poll', function () {
    $history = [];
    $client = makeClient(
        [jsonResponse(503, [], ['Retry-After' => '20'])],
        $history,
        new Config(maxRetries: 3),
    );

    try {
        $client->wait(new Run('run1', RunStatus::Running), timeout: 2);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getCode())->toBe(503)
            ->and($e->runId)->toBe('run1');
    }

    expect(sentRequests($history))->toBe(['GET /v2/actor-runs/run1']);
});

test('wait reports failed runs and does not abort them', function (string $status) {
    $history = [];
    $client = makeClient([apifyRun($status, ['statusMessage' => "Out of\nmemory"])], $history);

    try {
        $client->wait(new Run('run1', RunStatus::Running));
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe("Actor run ended with status {$status}: Out of memory")
            ->and($e->runId)->toBe('run1')
            ->and($e->statusMessage)->toBe('Out of memory');
    }

    expect($history)->toHaveCount(1);
})->with(['FAILED', 'ABORTED', 'TIMED-OUT']);

test('polling errors map to the exception types and keep the run ID', function (mixed $failure, string $class) {
    try {
        makeClient([$failure])->wait(new Run('run1', RunStatus::Running));
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e)->toBeInstanceOf($class)
            ->and($e->runId)->toBe('run1');
    }
})->with([
    'rate limit' => [fn () => jsonResponse(429, []), RateLimitException::class],
    'spending limit' => [fn () => jsonResponse(402, []), SpendingLimitException::class],
    'gone' => [fn () => jsonResponse(404, []), ApiException::class],
    'connection' => [fn () => new ConnectException('boom', new Request('GET', '/')), ApiException::class],
    'no run data' => [fn () => jsonResponse(200, []), ApiException::class],
]);

test('results by ID reads the dataset of an own succeeded run', function () {
    $history = [];
    $client = makeClient([apifyRun(), actorResponse(), jsonResponse(200, [loadFixture('document_full')])], $history);

    expect($client->results('run1'))->toHaveCount(1)
        ->and(sentRequests($history)[2])->toBe('GET /v2/datasets/ds1/items')
        ->and($history[2]['request']->getUri()->getQuery())->toBe('format=json&offset=0&limit=25');
});

test('wait and results never touch a run of another actor', function (string $method) {
    $history = [];
    $client = makeClient([apifyRun('RUNNING', ['actId' => 'other']), actorResponse()], $history);

    expect(fn () => $client->{$method}('run1'))->toThrow(ApiException::class, 'does not belong to the actor')
        ->and($history)->toHaveCount(2);
})->with(['wait', 'results']);

test('results refuses runs that have not succeeded, without reading the dataset', function (RunStatus $status) {
    $history = [];
    $client = makeClient([], $history);
    $hint = $status->isFinished() ? '' : ', call wait() first';

    try {
        $client->results(new Run('run1', $status, 'ds1', statusMessage: 'why'));
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())
            ->toBe("Run run1 has status {$status->value}; results are only read after SUCCEEDED{$hint}")
            ->and($e->runId)->toBe('run1')
            ->and($e->statusMessage)->toBe('why');
    }

    expect($history)->toBe([]);
})->with(array_values(array_filter(RunStatus::cases(), static fn (RunStatus $s) => $s !== RunStatus::Succeeded)));

test('results by ID refuses an unfinished run without waiting', function () {
    $history = [];
    $client = makeClient([apifyRun('RUNNING'), actorResponse()], $history);

    expect(fn () => $client->results('run1'))->toThrow(ApiException::class, 'call wait() first')
        ->and($history)->toHaveCount(2);
});

test('results rejects a missing or unsafe dataset ID before the dataset request', function (?string $datasetId) {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->results(new Run('run1', RunStatus::Succeeded, $datasetId)))
        ->toThrow(ApiException::class, 'missing dataset ID')
        ->and($history)->toBe([]);
})->with([null, '', '../acts', 'ds1?token=x', "ds1\n"]);

test('results maps dataset errors and keeps the run ID', function (Response $response, string $message) {
    try {
        makeClient([$response])->results(new Run('run1', RunStatus::Succeeded, 'ds1'));
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain($message)
            ->and($e->runId)->toBe('run1');
    }
})->with([
    'expired dataset' => fn () => [jsonResponse(404, []), 'status 404'],
    'invalid item' => fn () => [jsonResponse(200, [['nope' => 1]]), 'Invalid dataset item at index 0'],
    'non-object JSON' => fn () => [new Response(200, [], '1'), 'unexpected JSON'],
]);

test('wait, results and abort reject malformed run IDs before any request', function (string $method, Closure $run) {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->{$method}($run()))->toThrow(InvalidArgumentException::class, 'runId must be')
        ->and($history)->toBe([]);
})->with(['wait', 'results', 'abort'])->with([
    'empty' => [fn () => ''],
    'traversal' => [fn () => '../../acts'],
    'slash' => [fn () => 'run/1'],
    'query' => [fn () => 'run1?x=1'],
    'unsafe Run' => [fn () => new Run('a/../b', RunStatus::Succeeded, 'ds1')],
]);

test('abort accepts a Run, is sent once and needs no owner lookup', function () {
    $history = [];
    $client = makeClient([apifyRun('ABORTING', ['actId' => 'other'])], $history);

    expect($client->abort(new Run('run1', RunStatus::Running))['status'])->toBe('ABORTING')
        ->and(sentRequests($history))->toBe(['POST /v2/actor-runs/run1/abort']);
});

test('a failed abort carries the run ID', function () {
    try {
        makeClient([jsonResponse(404, [])])->abort('run1');
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->runId)->toBe('run1');
    }
});

test('convertMany still aborts a batch whose time is up', function () {
    $history = [];
    $client = makeClient(
        [apifyRun('RUNNING'), apifyRun('ABORTING')],
        $history,
        new Config(timeout: 0, maxRetries: 0),
    );

    expect(fn () => $client->convertMany(['https://example.com/a.pdf']))
        ->toThrow(BatchException::class, 'was aborted')
        ->and(sentRequests($history)[1])->toBe('POST /v2/actor-runs/run1/abort');
});
