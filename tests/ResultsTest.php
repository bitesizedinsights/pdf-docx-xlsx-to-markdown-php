<?php

declare(strict_types=1);

use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\ErrorCode;
use DocumentToMarkdown\Results;

/**
 * @param  list<string>  $urls
 * @return list<ConvertedDocument>
 */
function docRows(array $urls, ?string $errorCode = null): array
{
    $rows = [];

    foreach ($urls as $url) {
        $data = loadFixture('document_full');
        $data['url'] = $url;

        if ($errorCode !== null) {
            $data = loadFixture('document_failed');
            $data['url'] = $url;
            $data['error_code'] = $errorCode;
        }

        $rows[] = ConvertedDocument::fromArray($data);
    }

    return $rows;
}

test('complete result has nothing missing', function () {
    $urls = ['https://a.test/1.pdf', 'https://a.test/2.pdf'];
    $rows = docRows($urls);

    expect(Results::isComplete($rows, $urls))->toBeTrue()
        ->and(Results::missingIndexes($rows, $urls))->toBe([])
        ->and(Results::unprocessed($rows, $urls))->toBe([]);
});

test('truncated result keeps keys and matches regardless of row order', function () {
    $urls = ['a.test/1.pdf', 'https://a.test/2.pdf', 'https://a.test/3.pdf', 'https://a.test/4.pdf'];
    $rows = docRows(['https://a.test/2.pdf', 'https://a.test/1.pdf']);

    expect(Results::isComplete($rows, $urls))->toBeFalse()
        ->and(Results::missingIndexes($rows, $urls))->toBe([3, 4])
        ->and(Results::unprocessed($rows, $urls))->toBe([2 => 'https://a.test/3.pdf', 3 => 'https://a.test/4.pdf']);
});

test('duplicates collapse and the count is deduplicated', function () {
    $urls = ['https://a.test/1.pdf', " a.test/1.pdf\n", 'https://a.test/1.pdf', 'https://a.test/2.pdf', ' '];

    expect(Results::inputCount($urls))->toBe(2);

    $rows = docRows(['https://a.test/1.pdf']);

    expect(Results::missingIndexes($rows, $urls))->toBe([2])
        ->and(Results::unprocessed($rows, $urls))->toBe([3 => 'https://a.test/2.pdf']);
});

test('error and time_limit rows count as processed', function () {
    $urls = ['https://a.test/1.pdf', 'https://a.test/2.pdf'];
    $rows = [...docRows([$urls[0]]), ...docRows([$urls[1]], 'time_limit')];

    expect($rows[1]->errorCode)->toBe('time_limit')
        ->and($rows[1]->getErrorCode())->toBe(ErrorCode::TimeLimit)
        ->and($rows[1]->isFailed())->toBeTrue()
        ->and(Results::isComplete($rows, $urls))->toBeTrue();
});

test('empty input is complete', function () {
    expect(Results::inputCount([]))->toBe(0)
        ->and(Results::isComplete([], []))->toBeTrue()
        ->and(Results::missingIndexes([], []))->toBe([])
        ->and(Results::unprocessed([], []))->toBe([]);
});

test('no rows means every document is missing', function () {
    $urls = [5 => 'https://a.test/1.pdf', 9 => 'https://a.test/2.pdf'];

    expect(Results::missingIndexes([], $urls))->toBe([1, 2])
        ->and(Results::unprocessed([], $urls))->toBe($urls);
});
