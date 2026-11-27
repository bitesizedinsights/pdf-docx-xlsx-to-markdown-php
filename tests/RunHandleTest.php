<?php

declare(strict_types=1);

use DocumentToMarkdown\Config;
use DocumentToMarkdown\DTO\Run;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Exception\RateLimitException;
use DocumentToMarkdown\Exception\SpendingLimitException;
use DocumentToMarkdown\RunStatus;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

test('start posts the input once and returns the run without polling', function () {
    $history = [];
    $client = makeClient([apifyRun('READY', ['startedAt' => '2026-11-27T10:00:00.000Z'])], $history);

    $run = $client->start(['https://example.com/a.pdf'], ocr: false, chunkSize: 512, runTimeout: 45);

    expect($run->id)->toBe('run1')
        ->and($run->status)->toBe(RunStatus::Ready)
        ->and($run->actId)->toBe('actor1')
        ->and($run->defaultDatasetId)->toBe('ds1')
        ->and($run->startedAt)->toBe('2026-11-27T10:00:00.000Z')
        ->and($run->isFinished())->toBeFalse()
        ->and($history)->toHaveCount(1);

    $request = $history[0]['request'];
    expect($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getPath())->toBe('/v2/acts/bite-sized-insights~document-to-markdown/runs')
        ->and($request->getUri()->getQuery())->toBe('timeout=45')
        ->and(json_decode((string) $request->getBody(), true))->toBe([
            'urls' => ['https://example.com/a.pdf'],
            'ocr' => false,
            'extractTables' => true,
            'fastMode' => true,
            'chunkSize' => 512,
            'maxPagesPerDocument' => 100,
        ]);
});

test('start returns a run that has already ended without throwing', function (string $status) {
    expect(makeClient([apifyRun($status)])->start(['https://example.com/a.pdf'])->status->value)->toBe($status);
})->with(['SUCCEEDED', 'FAILED', 'ABORTED']);

test('start validates its arguments before any request', function (Closure $call) {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $call($client))->toThrow(InvalidArgumentException::class)
        ->and($history)->toBe([]);
})->with([
    'no urls' => fn ($client) => $client->start([]),
    'bad chunk size' => fn ($client) => $client->start(['https://example.com/a.pdf'], chunkSize: 5),
    'bad run timeout' => fn ($client) => $client->start(['https://example.com/a.pdf'], runTimeout: -1),
]);

test('start is never repeated once the run may exist', function (Response|Throwable $failure) {
    $history = [];
    $client = makeClient([$failure, apifyRun('READY')], $history, new Config(maxRetries: 3));

    expect(fn () => $client->start(['https://example.com/a.pdf']))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(1);
})->with([
    'server error' => fn () => jsonResponse(500, []),
    'gateway timeout' => fn () => jsonResponse(504, []),
    'read timeout' => fn () => new ConnectException('cURL error 28: Operation timed out', new Request('POST', '/')),
    'malformed JSON' => fn () => new Response(201, [], '{'),
    'no run ID' => fn () => jsonResponse(201, ['data' => ['status' => 'READY']]),
    'unknown status' => fn () => apifyRun('NEW-STATUS'),
]);

test('a started run with an unreadable response still reports its ID', function (array $fields) {
    try {
        makeClient([apifyRun('READY', $fields)])->start(['https://example.com/a.pdf']);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->runId)->toBe('run1');
    }
})->with([
    'unknown status' => [['status' => 'NEW-STATUS']],
    'wrong field type' => [['defaultDatasetId' => 5]],
]);

test('getRun reads an own run once and looks the actor up only once per client', function () {
    $history = [];
    $client = makeClient([
        apifyRun('RUNNING', ['statusMessage' => 'Converting']),
        actorResponse(),
        apifyRun('SUCCEEDED'),
    ], $history);

    $first = $client->getRun('run1');
    $second = $client->getRun('run1');

    expect($first->status)->toBe(RunStatus::Running)
        ->and($first->statusMessage)->toBe('Converting')
        ->and($second->isSuccessful())->toBeTrue()
        ->and(array_map(static fn (array $h): string => $h['request']->getUri()->getPath(), $history))->toBe([
            '/v2/actor-runs/run1',
            '/v2/acts/bite-sized-insights~document-to-markdown',
            '/v2/actor-runs/run1',
        ])
        ->and($history[0]['request']->getUri()->getQuery())->toBe('');
});

test('getRun needs no actor lookup when the configured actor ID is the Apify ID', function () {
    $history = [];
    $client = makeClient([apifyRun()], $history, new Config(actorId: 'actor1', maxRetries: 0));

    expect($client->getRun('run1')->id)->toBe('run1')
        ->and($history)->toHaveCount(1);
});

test('getRun rejects a run of another actor', function (Config $config, array $responses) {
    try {
        makeClient($responses, config: $config)->getRun('run1');
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe("Run run1 does not belong to the actor {$config->actorId}")
            ->and($e->runId)->toBe('run1');
    }
})->with([
    'actor name' => fn () => [new Config(maxRetries: 0), [apifyRun(fields: ['actId' => 'other']), actorResponse()]],
    'actor ID' => fn () => [new Config(actorId: 'actor9', maxRetries: 0), [apifyRun()]],
]);

test('getRun fails closed when the owner cannot be told', function (array $responses, string $message) {
    expect(fn () => makeClient($responses)->getRun('run1'))->toThrow(ApiException::class, $message);
})->with([
    'run without actId' => fn () => [[apifyRun(fields: ['actId' => null])], 'missing actor ID of the run'],
    'actor without id' => fn () => [[apifyRun(), jsonResponse(200, ['data' => []])], 'missing actor ID'],
    'actor lookup fails' => fn () => [[apifyRun(), jsonResponse(403, [])], 'status 403'],
]);

test('getRun rejects malformed run IDs before any request', function (string $runId) {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->getRun($runId))->toThrow(InvalidArgumentException::class, 'runId must be')
        ->and($history)->toBe([]);
})->with(['', ' ', '../acts', 'run/1', 'run%2F1', 'run1?token=x', 'run1#a', '..', "run1\n", str_repeat('a', 65)]);

test('getRun maps API errors and keeps the run ID', function (Response $response, string $class, int $code) {
    try {
        makeClient([$response])->getRun('nope1');
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e)->toBeInstanceOf($class)
            ->and($e->getCode())->toBe($code)
            ->and($e->runId)->toBe('nope1');
    }
})->with([
    'unknown run' => fn () => [jsonResponse(404, []), ApiException::class, 404],
    'server error' => fn () => [jsonResponse(500, []), ApiException::class, 500],
    'spending limit' => fn () => [jsonResponse(402, []), SpendingLimitException::class, 402],
    'rate limit' => fn () => [jsonResponse(429, []), RateLimitException::class, 0],
    'malformed JSON' => fn () => [new Response(200, [], '{'), ApiException::class, 0],
]);

test('a response with a run ID that is no plain ID is rejected', function () {
    expect(fn () => makeClient([apifyRun(fields: ['id' => '../x'])])->start(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'missing run ID');
});

test('convert keeps polling an aborting run and reports how it ended', function (string $between, string $final) {
    $history = [];
    $client = makeClient([apifyRun('RUNNING'), apifyRun($between), apifyRun($final)], $history);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, "status {$final}")
        ->and($history)->toHaveCount(3);
})->with([['ABORTING', 'ABORTED'], ['TIMING-OUT', 'TIMED-OUT']]);

test('convert does not look the actor up', function () {
    $history = [];
    makeClient([apifyRun(), jsonResponse(200, [])], $history)->convert(['https://example.com/a.pdf']);

    expect($history)->toHaveCount(2);
});

test('a Run survives serialization', function () {
    $run = new Run('run1', RunStatus::TimingOut, 'ds1', '2026-11-27T10:00:00Z', null, 'msg', 'actor1');

    expect(Run::fromArray(json_decode((string) json_encode($run), true)))->toEqual($run);
});

test('Run::fromArray rejects an unknown status', function () {
    expect(fn () => Run::fromArray(['id' => 'a', 'status' => 'WEIRD']))
        ->toThrow(InvalidArgumentException::class, 'unknown value');
});

test('RunStatus knows final and failed states', function () {
    $final = array_filter(RunStatus::cases(), static fn (RunStatus $s): bool => $s->isFinished());
    $failed = array_filter(RunStatus::cases(), static fn (RunStatus $s): bool => $s->isFailure());

    expect(array_values(array_map(static fn (RunStatus $s): string => $s->value, $final)))
        ->toEqualCanonicalizing(['SUCCEEDED', 'FAILED', 'ABORTED', 'TIMED-OUT'])
        ->and($failed)->toHaveCount(3);
});
