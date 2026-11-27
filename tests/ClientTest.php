<?php

declare(strict_types=1);

use DocumentToMarkdown\Client;
use DocumentToMarkdown\Config;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Exception\MissingApiKeyException;
use DocumentToMarkdown\Exception\RateLimitException;
use DocumentToMarkdown\Exception\SpendingLimitException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** @return array<string, mixed> */
function sentBody(RequestInterface $request): array
{
    /** @var array<string, mixed> */
    return json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
}

test('convert runs the actor and maps the dataset', function () {
    $history = [];
    $client = makeClient([
        runResponse(),
        jsonResponse(200, [loadFixture('document_full'), loadFixture('document_failed')]),
    ], $history);

    $result = $client->convert(['https://example.com/report.pdf', 'https://example.com/notes.txt']);

    expect($result)->toHaveCount(2)
        ->and($result[0]->isSuccessful())->toBeTrue()
        ->and($result[1]->isFailed())->toBeTrue()
        ->and($history)->toHaveCount(2);

    $post = $history[0]['request'];
    expect($post->getMethod())->toBe('POST')
        ->and($post->getUri()->getPath())->toBe('/v2/acts/bite-sized-insights~document-to-markdown/runs')
        ->and($post->getHeaderLine('Authorization'))->toBe('Bearer test-token')
        ->and(sentBody($post))->toBe([
            'urls' => ['https://example.com/report.pdf', 'https://example.com/notes.txt'],
            'ocr' => true,
            'extractTables' => true,
            'fastMode' => true,
            'chunkSize' => 0,
            'maxPagesPerDocument' => 100,
        ]);

    $get = $history[1]['request'];
    expect($get->getMethod())->toBe('GET')
        ->and($get->getUri()->getPath())->toBe('/v2/datasets/ds1/items')
        ->and($get->getHeaderLine('Authorization'))->toBe('Bearer test-token');
});

test('convert sends all options', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->convert(
        urls: ['https://example.com/a.pdf'],
        ocr: false,
        extractTables: false,
        fastMode: false,
        chunkSize: 512,
        maxPagesPerDocument: 15,
    );

    expect(sentBody($history[0]['request']))->toBe([
        'urls' => ['https://example.com/a.pdf'],
        'ocr' => false,
        'extractTables' => false,
        'fastMode' => false,
        'chunkSize' => 512,
        'maxPagesPerDocument' => 15,
    ]);
});

test('empty dataset gives an empty list', function () {
    $client = makeClient([runResponse(), jsonResponse(200, [])]);

    expect($client->convert(['https://example.com/a.pdf']))->toBe([]);
});

test('waits for a running run until it succeeds', function () {
    $history = [];
    $client = makeClient([
        runResponse('RUNNING', 'run42'),
        runResponse('RUNNING', 'run42'),
        runResponse('SUCCEEDED', 'run42'),
        jsonResponse(200, [loadFixture('document_full')]),
    ], $history);

    $result = $client->convert(['https://example.com/report.pdf']);

    expect($result)->toHaveCount(1)
        ->and($history)->toHaveCount(4)
        ->and($history[1]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run42')
        ->and($history[1]['request']->getUri()->getQuery())->toStartWith('waitForFinish=');
});

test('throws when the run does not finish in time', function () {
    $client = makeClient([runResponse('RUNNING')], config: new Config(timeout: 0));

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'did not finish within 0 seconds');
});

test('aborts the run once when the timeout expires', function () {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING'), runResponse('ABORTING')],
        $history,
        new Config(timeout: 0, maxRetries: 0),
    );

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run did not finish within 0 seconds and was aborted')
            ->and($e->runId)->toBe('run1');
    }

    expect($history)->toHaveCount(2);
    $abort = $history[1]['request'];
    expect($abort->getMethod())->toBe('POST')
        ->and($abort->getUri()->getPath())->toEndWith('/actor-runs/run1/abort')
        ->and($abort->getHeaderLine('Authorization'))->toBe('Bearer test-token');
});

test('a failing abort keeps the original timeout error', function (mixed $failure) {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING'), $failure],
        $history,
        new Config(timeout: 0, maxRetries: 0),
    );

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run did not finish within 0 seconds')
            ->and($e->runId)->toBe('run1');
    }

    expect($history)->toHaveCount(2);
})->with([
    'server error' => fn () => jsonResponse(500, []),
    'connection error' => fn () => new ConnectException('boom', new Request('POST', '/')),
]);

test('does not abort on success or failed runs', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);
    $client->convert(['https://example.com/a.pdf']);
    expect($history)->toHaveCount(2);

    $history = [];
    $client = makeClient([runResponse('FAILED')], $history);

    try {
        $client->convert(['https://example.com/a.pdf']);
    } catch (ApiException $e) {
        expect($e->runId)->toBe('run1');
    }

    expect($history)->toHaveCount(1);
});

test('abort() posts to the abort endpoint and returns the run data', function () {
    $history = [];
    $client = makeClient([runResponse('ABORTING')], $history);

    $run = $client->abort('run/1');

    expect($run['status'])->toBe('ABORTING')
        ->and($history[0]['request']->getMethod())->toBe('POST')
        ->and($history[0]['request']->getUri()->getPath())->toEndWith('/actor-runs/run%2F1/abort');
});

test('throws on failed run status', function (string $status) {
    $client = makeClient([runResponse($status)]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, "status {$status}");
})->with(['FAILED', 'ABORTED', 'TIMED-OUT']);

test('throws on unknown run status', function () {
    $client = makeClient([runResponse('WEIRD')]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'unknown run status');
});

test('throws when a running run has no id', function () {
    $client = makeClient([jsonResponse(201, ['data' => ['status' => 'RUNNING']])]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'missing run ID');
});

test('throws when the run data is missing', function () {
    $client = makeClient([jsonResponse(201, ['foo' => 'bar'])]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'missing run data');
});

test('throws when the dataset id is missing', function () {
    $client = makeClient([runResponse(datasetId: null)]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'missing dataset ID');
});

test('429 maps to RateLimitException with Retry-After', function () {
    $client = makeClient([jsonResponse(429, ['error' => 'slow down'], ['Retry-After' => '12'])]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(12)
            ->and($e)->toBeInstanceOf(ApiException::class);
    }
});

test('429 without Retry-After defaults to 60 seconds', function () {
    $client = makeClient([jsonResponse(429, ['error' => 'slow down'])]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(60);
    }
});

function spendingBody(): array
{
    return ['error' => ['type' => 'platform-feature-disabled', 'message' => "Monthly usage hard limit\x00 exceeded"]];
}

test('402 on run start maps to SpendingLimitException without retry', function () {
    $history = [];
    $client = makeClient([jsonResponse(402, spendingBody())], $history, new Config(maxRetries: 3));

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e)->toBeInstanceOf(ApiException::class)
            ->and($e->getCode())->toBe(402)
            ->and($e->errorType)->toBe('platform-feature-disabled')
            ->and($e->getMessage())->toBe('Monthly usage hard limit exceeded')
            ->and($history)->toHaveCount(1);
    }
});

test('402 while polling maps to SpendingLimitException', function () {
    $history = [];
    $client = makeClient([
        runResponse('RUNNING'),
        jsonResponse(402, ['error' => ['type' => 'actor-is-not-rented', 'message' => 'Rent it']]),
    ], $history, new Config(maxRetries: 3));

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e->getCode())->toBe(402)
            ->and($e->errorType)->toBe('actor-is-not-rented')
            ->and($history)->toHaveCount(2);
    }
});

test('402 on dataset fetch maps to SpendingLimitException', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(402, spendingBody())], $history, new Config(maxRetries: 3));

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e->getCode())->toBe(402)
            ->and($e->errorType)->toBe('platform-feature-disabled')
            ->and($history)->toHaveCount(2);
    }
});

test('402 with an unparseable body has no errorType and a generic message', function () {
    $client = makeClient([new Response(402, [], 'not json')]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e->errorType)->toBeNull()
            ->and($e->getCode())->toBe(402)
            ->and($e->getMessage())->toContain('limit reached');
    }
});

test('402 message is capped at 500 characters', function () {
    $client = makeClient([jsonResponse(402, ['error' => ['type' => 't', 'message' => str_repeat('x', 900)]])]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(fn (SpendingLimitException $e) => expect(mb_strlen($e->getMessage()))->toBe(500));
});

test('500 maps to ApiException with the status code', function () {
    $client = makeClient([new Response(500, [], 'boom')]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('Expected ApiException');
    } catch (ApiException $e) {
        expect($e)->not->toBeInstanceOf(RateLimitException::class)
            ->and($e->getCode())->toBe(500)
            ->and($e->getMessage())->toContain('status 500');
    }
});

test('connection errors map to ApiException', function () {
    $client = makeClient([new ConnectException('no route', new Request('POST', 'https://api.apify.com'))]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'API request failed: no route');
});

test('malformed JSON maps to ApiException', function () {
    $client = makeClient([new Response(200, [], '{not json')]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'malformed JSON');
});

test('non-object JSON maps to ApiException', function () {
    $client = makeClient([new Response(200, [], '"text"')]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'unexpected JSON');
});

test('invalid dataset item names its index', function () {
    $broken = [...loadFixture('document_full'), 'pages_converted' => 'x'];
    $client = makeClient([runResponse(), jsonResponse(200, [loadFixture('document_full'), $broken])]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'Invalid dataset item at index 1');
});

test('unknown document status does not fail the batch', function () {
    $unknown = [...loadFixture('document_full'), 'status' => 'weird'];
    $client = makeClient([
        runResponse(),
        jsonResponse(200, [loadFixture('document_full'), $unknown, loadFixture('document_minimal')]),
    ]);

    $documents = $client->convert(['https://example.com/a.pdf']);

    expect($documents)->toHaveCount(3)
        ->and($documents[0]->isSuccessful())->toBeTrue()
        ->and($documents[1]->isFailed())->toBeTrue()
        ->and($documents[1]->rawStatus)->toBe('weird');
});

test('non-object dataset item names its index', function () {
    $client = makeClient([runResponse(), jsonResponse(200, ['text'])]);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'Invalid dataset item at index 0');
});

test('custom config changes actor, base url and request timeout', function () {
    $history = [];
    $config = new Config('acme/custom', 'https://proxy.example.com/v2/', requestTimeout: 5);
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history, $config);

    $client->convert(['https://example.com/a.pdf']);

    $request = $history[0]['request'];
    expect($request->getUri()->getHost())->toBe('proxy.example.com')
        ->and($request->getUri()->getPath())->toBe('/v2/acts/acme~custom/runs')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-token');
});

test('client works with its default HTTP client', function () {
    expect(new Client)->toBeInstanceOf(Client::class);
});

test('setApifyKey is fluent and sets the bearer token', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history, apiKey: null);

    expect($client->setApifyKey('my-key'))->toBe($client);

    $client->convert(['https://example.com/a.pdf']);

    expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer my-key');
});

test('falls back to the APIFY_API_TOKEN and APIFY_TOKEN environment variables', function () {
    $previous = [getenv('APIFY_API_TOKEN'), getenv('APIFY_TOKEN')];

    try {
        putenv('APIFY_API_TOKEN');
        putenv('APIFY_TOKEN=env-token-2');
        $history = [];
        makeClient([runResponse(), jsonResponse(200, [])], $history, apiKey: null)->convert(['https://example.com/a.pdf']);
        expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer env-token-2');

        putenv('APIFY_API_TOKEN=env-token-1');
        $history = [];
        makeClient([runResponse(), jsonResponse(200, [])], $history, apiKey: null)->convert(['https://example.com/a.pdf']);
        expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer env-token-1');
    } finally {
        putenv($previous[0] === false ? 'APIFY_API_TOKEN' : 'APIFY_API_TOKEN='.$previous[0]);
        putenv($previous[1] === false ? 'APIFY_TOKEN' : 'APIFY_TOKEN='.$previous[1]);
    }
});

test('throws MissingApiKeyException when no key is set anywhere', function () {
    $previous = [getenv('APIFY_API_TOKEN'), getenv('APIFY_TOKEN')];

    try {
        putenv('APIFY_API_TOKEN');
        putenv('APIFY_TOKEN');
        $history = [];
        $client = makeClient([], $history, apiKey: null);

        expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(MissingApiKeyException::class)
            ->and($history)->toBeEmpty();
    } finally {
        putenv($previous[0] === false ? 'APIFY_API_TOKEN' : 'APIFY_API_TOKEN='.$previous[0]);
        putenv($previous[1] === false ? 'APIFY_TOKEN' : 'APIFY_TOKEN='.$previous[1]);
    }
});

test('429 is retried after the Retry-After wait and then succeeds', function () {
    $history = [];
    $sleeps = [];
    $client = makeClient([
        jsonResponse(429, ['error' => 'slow'], ['Retry-After' => '5']),
        runResponse(),
        jsonResponse(200, []),
    ], $history, new Config, sleeps: $sleeps);

    expect($client->convert(['https://example.com/a.pdf']))->toBe([])
        ->and($sleeps)->toHaveCount(1)
        ->and($sleeps[0])->toBeGreaterThanOrEqual(5.0)
        ->and($history)->toHaveCount(3);
});

test('Retry-After in HTTP-date form is honoured', function () {
    $sleeps = [];
    $date = gmdate('D, d M Y H:i:s', time() + 10).' GMT';
    $client = makeClient([
        jsonResponse(429, [], ['Retry-After' => $date]),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    $client->convert(['https://example.com/a.pdf']);

    expect($sleeps)->toHaveCount(1)
        ->and($sleeps[0])->toBeGreaterThanOrEqual(8.0)
        ->and($sleeps[0])->toBeLessThanOrEqual(10.0);
});

test('429 without Retry-After falls back to backoff instead of 60 seconds', function () {
    $sleeps = [];
    $client = makeClient([
        jsonResponse(429, []),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    $client->convert(['https://example.com/a.pdf']);

    expect($sleeps)->toHaveCount(1)
        ->and($sleeps[0])->toBeBetween(0.5, 1.0);
});

test('429 with a Retry-After above the maximum delay is not waited out', function () {
    $sleeps = [];
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => '120'])], config: new Config, sleeps: $sleeps);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(RateLimitException::class)
        ->and($sleeps)->toBe([]);
});

test('GET requests retry on 5xx with growing backoff, then give up', function () {
    $sleeps = [];
    $client = makeClient([
        runResponse('RUNNING'),
        new Response(503, [], 'a'),
        new Response(502, [], 'b'),
        new Response(500, [], 'c'),
        new Response(500, [], 'd'),
    ], config: new Config(maxRetries: 3), sleeps: $sleeps);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))
        ->toThrow(ApiException::class, 'status 500')
        ->and($sleeps)->toHaveCount(3)
        ->and($sleeps[0])->toBeBetween(0.5, 1.0)
        ->and($sleeps[1])->toBeBetween(1.0, 2.0)
        ->and($sleeps[2])->toBeBetween(2.0, 4.0);
});

test('starting a run is not repeated after a 5xx', function () {
    $history = [];
    $sleeps = [];
    $client = makeClient([new Response(500, [], 'boom'), runResponse()], $history, new Config, sleeps: $sleeps);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(ApiException::class, 'status 500')
        ->and($history)->toHaveCount(1)
        ->and($sleeps)->toBe([]);
});

test('a failed connection is retried, also when starting a run', function () {
    $sleeps = [];
    $client = makeClient([
        new ConnectException('no route', new Request('POST', 'https://api.apify.com')),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    expect($client->convert(['https://example.com/a.pdf']))->toBe([])
        ->and($sleeps)->toHaveCount(1);
});

test('maxRetries 0 turns retrying off', function () {
    $history = [];
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => '1']), runResponse()], $history);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(RateLimitException::class)
        ->and($history)->toHaveCount(1);
});

test('4xx other than 429 is never retried', function () {
    $history = [];
    $client = makeClient([new Response(401, [], 'no'), runResponse()], $history, new Config);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(ApiException::class, 'status 401')
        ->and($history)->toHaveCount(1);
});

it('rejects input outside the Actor schema limits before any request', function (array $args, string $message): void {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->convert(...$args))->toThrow(InvalidArgumentException::class, $message);
    expect($history)->toBeEmpty();
})->with([
    'no urls' => [[[]], 'urls must contain 1 to 100 links, got 0'],
    'too many urls' => [[array_fill(0, 101, 'https://a.test/x.pdf')], 'got 101'],
    'non-string url' => [[['https://a.test/x.pdf', 5]], 'urls[1] must be a string'],
    'url too long' => [[['https://a.test/'.str_repeat('a', 2048)]], 'urls[0] must be at most 2048'],
    'chunk too small' => [[['https://a.test/x.pdf'], 'chunkSize' => 50], 'chunkSize must be 0'],
    'chunk too large' => [[['https://a.test/x.pdf'], 'chunkSize' => 4001], 'chunkSize must be 0'],
    'pages zero' => [[['https://a.test/x.pdf'], 'maxPagesPerDocument' => 0], 'maxPagesPerDocument must be 1 to 200'],
    'pages too large' => [
        [['https://a.test/x.pdf'], 'maxPagesPerDocument' => 201],
        'maxPagesPerDocument must be 1 to 200',
    ],
]);

it('accepts the boundary values of the Actor schema', function (): void {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->convert(array_fill(0, 100, 'https://a.test/x.pdf'), chunkSize: 4000, maxPagesPerDocument: 200);

    expect($history)->toHaveCount(2);
});

test('run timeout defaults to the client timeout and only goes on the run start', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(timeout: 240, maxRetries: 0));

    $client->convert(['https://example.com/a.pdf']);

    parse_str($history[0]['request']->getUri()->getQuery(), $post);
    expect($post)->toBe(['timeout' => '240'])
        ->and($history[1]['request']->getUri()->getQuery())->not->toContain('timeout');
});

test('explicit Config runTimeout wins over the client timeout', function () {
    $history = [];
    $client = makeClient(
        [runResponse(), jsonResponse(200, [])],
        $history,
        new Config(timeout: 240, maxRetries: 0, runTimeout: 90),
    );

    $client->convert(['https://example.com/a.pdf']);

    expect($history[0]['request']->getUri()->getQuery())->toBe('timeout=90');
});

test('per-call runTimeout wins over Config', function () {
    $history = [];
    $client = makeClient(
        [runResponse(), jsonResponse(200, [])],
        $history,
        new Config(timeout: 240, maxRetries: 0, runTimeout: 90),
    );

    $client->convert(['https://example.com/a.pdf'], runTimeout: 45);

    expect($history[0]['request']->getUri()->getQuery())->toBe('timeout=45');
});

test('runTimeout 0 sends no timeout, in Config and per call', function () {
    $history = [];
    $client = makeClient(
        [runResponse(), jsonResponse(200, []), runResponse(), jsonResponse(200, [])],
        $history,
        new Config(timeout: 240, maxRetries: 0, runTimeout: 0),
    );

    $client->convert(['https://example.com/a.pdf']);
    $client->convert(['https://example.com/a.pdf'], runTimeout: 0);

    expect($history[0]['request']->getUri()->getQuery())->toBe('')
        ->and($history[2]['request']->getUri()->getQuery())->toBe('');
});

test('per-call runTimeout 0 opts out of the derived default', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->convert(['https://example.com/a.pdf'], runTimeout: 0);

    expect($history[0]['request']->getUri()->getQuery())->toBe('');
});

test('convert rejects a negative runTimeout before any request', function () {
    $history = [];
    $client = makeClient([], $history);

    try {
        $client->convert(['https://example.com/a.pdf'], runTimeout: -5);
    } finally {
        expect($history)->toBe([]);
    }
})->throws(InvalidArgumentException::class, 'runTimeout must be null, 0 or a positive');

function failedRun(mixed $statusMessage, string $status = 'FAILED'): Response
{
    return jsonResponse(201, ['data' => ['id' => 'run1', 'status' => $status, 'statusMessage' => $statusMessage]]);
}

test('failed run exposes the statusMessage in message and property', function () {
    $client = makeClient([failedRun("Proxy\nblocked\x00 by site")]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run ended with status FAILED: Proxy blocked by site')
            ->and($e->statusMessage)->toBe('Proxy blocked by site')
            ->and($e->runId)->toBe('run1');
    }
});

test('failed run without a usable statusMessage keeps the plain message', function (mixed $value) {
    $client = makeClient([failedRun($value, 'TIMED-OUT')]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run ended with status TIMED-OUT')
            ->and($e->statusMessage)->toBeNull();
    }
})->with(['missing' => [null], 'empty' => [''], 'blank' => ['  '], 'array' => [['x']], 'number' => [42]]);

test('long statusMessage is capped in the message and in the property', function () {
    $client = makeClient([failedRun(str_repeat('a', 3000), 'ABORTED')]);

    try {
        $client->convert(['https://example.com/a.pdf']);
        $this->fail('expected ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run ended with status ABORTED: '.str_repeat('a', 500))
            ->and(strlen((string) $e->statusMessage))->toBe(2000);
    }
});

test('starting a run is not repeated when the request may have reached the server', function (string $message) {
    $history = [];
    $sleeps = [];
    $failure = new ConnectException($message, new Request('POST', 'https://api.apify.com'));
    $client = makeClient([$failure, runResponse()], $history, new Config, sleeps: $sleeps);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(1)
        ->and($sleeps)->toBe([]);
})->with([
    'Guzzle 7 read timeout' => 'cURL error 28: Operation timed out after 90000 milliseconds with 0 bytes received',
    'empty reply' => 'cURL error 52: Empty reply from server',
    'timeout without a cURL code' => 'Connection timed out',
]);

test('starting a run is retried when the request was provably never sent', function (string $message) {
    $history = [];
    $sleeps = [];
    $failure = new ConnectException($message, new Request('POST', 'https://api.apify.com'));
    $client = makeClient([$failure, runResponse(), jsonResponse(200, [])], $history, new Config, sleeps: $sleeps);

    $client->convert(['https://example.com/a.pdf']);

    expect($history)->toHaveCount(3)->and($sleeps)->toHaveCount(1);
})->with([
    'DNS' => 'cURL error 6: Could not resolve host: api.apify.com',
    'connect' => 'cURL error 7: Failed to connect to api.apify.com port 443',
    'TLS' => 'cURL error 35: TLS connect error',
]);

test('a retry whose wait would pass the overall timeout is skipped', function () {
    $history = [];
    $sleeps = [];
    $client = makeClient(
        [jsonResponse(429, [], ['Retry-After' => '20']), runResponse()],
        $history,
        new Config(timeout: 10),
        sleeps: $sleeps,
    );

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(RateLimitException::class)
        ->and($history)->toHaveCount(1)
        ->and($sleeps)->toBe([]);
});

test('the overall timeout bounds all retries together, cuts request timeouts and aborts the run', function () {
    $history = [];
    $sleeps = [];
    $limited = static fn () => jsonResponse(429, [], ['Retry-After' => '1']);
    $stack = HandlerStack::create(new MockHandler([
        runResponse('RUNNING'), $limited(), $limited(), $limited(), runResponse('ABORTING'),
    ]));
    $stack->push(Middleware::history($history));
    $client = (new Client(
        new Config(timeout: 3, retryBaseDelay: 0.1),
        new HttpClient(['handler' => $stack]),
        static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
            usleep((int) ($seconds * 1_000_000));
        },
    ))->setApifyKey('test-token');

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(RateLimitException::class)
        ->and($sleeps)->toBe([1.0, 1.0])
        ->and($history)->toHaveCount(5)
        ->and($history[1]['options']['timeout'])->toBe(8)
        ->and($history[3]['options']['timeout'])->toBe(6)
        ->and($history[4]['request']->getUri()->getPath())->toEndWith('/actor-runs/run1/abort');
});

test('request timeouts are cut to the time left, and reading the results keeps a minimum window', function () {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING'), runResponse(), jsonResponse(200, [])],
        $history,
        new Config(timeout: 10),
    );

    $client->convert(['https://example.com/a.pdf']);

    expect(array_map(static fn (array $h): mixed => $h['options']['timeout'], $history))->toBe([15, 15, 35]);
});

test('a 503 Retry-After is waited out while polling', function () {
    $sleeps = [];
    $client = makeClient(
        [runResponse('RUNNING'), jsonResponse(503, [], ['Retry-After' => '5']), runResponse(), jsonResponse(200, [])],
        config: new Config,
        sleeps: $sleeps,
    );

    $client->convert(['https://example.com/a.pdf']);

    expect($sleeps)->toBe([5.0]);
});

test('a 408 is not retried, neither on the run start nor while polling', function (array $responses, int $requests) {
    $history = [];
    $sleeps = [];
    $client = makeClient($responses, $history, new Config, sleeps: $sleeps);

    expect(fn () => $client->convert(['https://example.com/a.pdf']))->toThrow(ApiException::class, 'status 408')
        ->and($history)->toHaveCount($requests)
        ->and($sleeps)->toBe([]);
})->with([
    'run start' => [fn () => [jsonResponse(408, []), runResponse()], 1],
    'poll' => [fn () => [runResponse('RUNNING'), jsonResponse(408, []), runResponse()], 2],
]);
