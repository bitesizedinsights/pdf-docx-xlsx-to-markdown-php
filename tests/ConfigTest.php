<?php

declare(strict_types=1);

use DocumentToMarkdown\Config;

test('config has defaults', function () {
    $config = new Config;

    expect($config->actorId)->toBe('bite-sized-insights/document-to-markdown')
        ->and($config->baseUrl)->toBe('https://api.apify.com/v2')
        ->and($config->timeout)->toBe(600)
        ->and($config->requestTimeout)->toBe(90);
});

test('config accepts overrides', function () {
    $config = new Config('me/other', 'https://example.com/v2', 30, 10);

    expect($config->actorId)->toBe('me/other')
        ->and($config->baseUrl)->toBe('https://example.com/v2')
        ->and($config->timeout)->toBe(30)
        ->and($config->requestTimeout)->toBe(10);
});

test('config runTimeout defaults to null and rejects negative values', function () {
    expect((new Config)->runTimeout)->toBeNull()
        ->and((new Config(runTimeout: 0))->runTimeout)->toBe(0)
        ->and((new Config(runTimeout: 120))->runTimeout)->toBe(120);

    new Config(runTimeout: -1);
})->throws(InvalidArgumentException::class, 'runTimeout must be null, 0 or a positive');
