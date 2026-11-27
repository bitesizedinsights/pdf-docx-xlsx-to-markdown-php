<?php

declare(strict_types=1);

use DocumentToMarkdown\DocumentFormat;
use DocumentToMarkdown\DocumentStatus;
use DocumentToMarkdown\DTO\Chunk;
use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\DTO\Page;
use DocumentToMarkdown\DTO\Table;
use DocumentToMarkdown\ErrorCode;
use DocumentToMarkdown\PageMethod;

test('fromArray maps a full document', function () {
    $doc = ConvertedDocument::fromArray(loadFixture('document_full'));

    expect($doc->url)->toBe('https://example.com/report.pdf')
        ->and($doc->status)->toBe(DocumentStatus::Success)
        ->and($doc->format)->toBe('pdf')
        ->and($doc->title)->toBe('Quarterly Report')
        ->and($doc->totalPages)->toBe(12)
        ->and($doc->pagesConverted)->toBe(2)
        ->and($doc->ocrPages)->toBe(1)
        ->and($doc->truncated)->toBeTrue()
        ->and($doc->markdown)->toStartWith('# Quarterly Report')
        ->and($doc->pages)->toHaveCount(2)
        ->and($doc->pages[0])->toBeInstanceOf(Page::class)
        ->and($doc->pages[1]->ocr)->toBeTrue()
        ->and($doc->tables[0])->toBeInstanceOf(Table::class)
        ->and($doc->tables[0]->page)->toBe(3)
        ->and($doc->tables[0]->rows[1])->toBe(['EMEA', '4.1M'])
        ->and($doc->chunks[0])->toBeInstanceOf(Chunk::class)
        ->and($doc->chunks[0]->pages)->toBe([1, 2])
        ->and($doc->chunks[0]->heading)->toBe('Quarterly Report')
        ->and($doc->chunks[0]->tokens)->toBe(480)
        ->and($doc->errorCode)->toBeNull()
        ->and($doc->error)->toBeNull();
});

test('fromArray maps a document with required fields only', function () {
    $doc = ConvertedDocument::fromArray(loadFixture('document_minimal'));

    expect($doc->format)->toBeNull()
        ->and($doc->title)->toBeNull()
        ->and($doc->totalPages)->toBeNull()
        ->and($doc->markdown)->toBeNull()
        ->and($doc->pages[0]->method)->toBeNull()
        ->and($doc->pages[0]->getMethod())->toBeNull()
        ->and($doc->tables)->toBe([])
        ->and($doc->chunks)->toBe([]);
});

test('fromArray maps a failed document', function () {
    $doc = ConvertedDocument::fromArray(loadFixture('document_failed'));

    expect($doc->isFailed())->toBeTrue()
        ->and($doc->isSuccessful())->toBeFalse()
        ->and($doc->isPartial())->toBeFalse()
        ->and($doc->getErrorCode())->toBe(ErrorCode::UnsupportedFormat)
        ->and($doc->getFormat())->toBeNull()
        ->and($doc->error)->toContain('Unsupported');
});

test('status helpers', function () {
    $partial = ConvertedDocument::fromArray([...loadFixture('document_full'), 'status' => 'partial']);

    expect($partial->isPartial())->toBeTrue()
        ->and($partial->isSuccessful())->toBeFalse()
        ->and(ConvertedDocument::fromArray(loadFixture('document_full'))->isSuccessful())->toBeTrue();
});

test('unknown status degrades to failed and keeps the raw value', function (string $raw) {
    $doc = ConvertedDocument::fromArray([...loadFixture('document_full'), 'status' => $raw]);

    expect($doc->status)->toBe(DocumentStatus::Failed)
        ->and($doc->rawStatus)->toBe($raw)
        ->and($doc->isFailed())->toBeTrue()
        ->and($doc->isSuccessful())->toBeFalse()
        ->and($doc->isPartial())->toBeFalse()
        ->and($doc->errorCode)->toBeNull()
        ->and($doc->error)->toBeNull()
        ->and($doc->markdown)->toStartWith('# Quarterly Report')
        ->and($doc->toArray()['status'])->toBe($raw)
        ->and(ConvertedDocument::fromArray($doc->toArray()))->toEqual($doc);
})->with(['skipped', 'SUCCESS', '']);

test('raw status equals the enum value for known statuses', function (string $status) {
    $doc = ConvertedDocument::fromArray([...loadFixture('document_full'), 'status' => $status]);

    expect($doc->rawStatus)->toBe($status)
        ->and($doc->status->value)->toBe($status);
})->with(['success', 'partial', 'failed']);

test('raw status defaults to the enum value in the constructor', function () {
    $doc = new ConvertedDocument('https://example.com/a.pdf', DocumentStatus::Partial, 1, 0, false, [], [], []);

    expect($doc->rawStatus)->toBe('partial')
        ->and($doc->toArray()['status'])->toBe('partial');
});

test('format and error code helpers tolerate unknown values', function () {
    $doc = ConvertedDocument::fromArray([
        ...loadFixture('document_full'),
        'format' => 'epub',
        'error_code' => 'something_new',
    ]);

    expect($doc->format)->toBe('epub')
        ->and($doc->getFormat())->toBeNull()
        ->and($doc->errorCode)->toBe('something_new')
        ->and($doc->getErrorCode())->toBeNull()
        ->and(ConvertedDocument::fromArray(loadFixture('document_full'))->getFormat())->toBe(DocumentFormat::Pdf);
});

test('page text, table and chunk helpers', function () {
    $doc = ConvertedDocument::fromArray(loadFixture('document_full'));

    expect($doc->getPageText(1))->toStartWith('# Quarterly Report')
        ->and($doc->getPageText(9))->toBeNull()
        ->and($doc->getTableCount())->toBe(1)
        ->and($doc->getChunkCount())->toBe(1)
        ->and($doc->pages[0]->getMethod())->toBe(PageMethod::Fast)
        ->and($doc->pages[1]->getMethod())->toBe(PageMethod::Ocr);
});

test('table dimensions', function () {
    $table = Table::fromArray(['index' => 0, 'page' => null, 'markdown' => '', 'rows' => [['a'], ['b', 'c']]]);
    $empty = Table::fromArray(['index' => 1, 'page' => null, 'markdown' => '', 'rows' => []]);

    expect($table->page)->toBeNull()
        ->and($table->getRowCount())->toBe(2)
        ->and($table->getColumnCount())->toBe(2)
        ->and($empty->getRowCount())->toBe(0)
        ->and($empty->getColumnCount())->toBe(0);
});

test('invalid data throws InvalidArgumentException', function (array $override, string $message) {
    expect(fn () => ConvertedDocument::fromArray([...loadFixture('document_full'), ...$override]))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'missing status' => [['status' => null], "Field 'status'"],
    'status not a string' => [['status' => 1], "Field 'status'"],
    'unknown status with other bad data' => [['status' => 'weird', 'url' => null], "Field 'url'"],
    'missing url' => [['url' => null], "Field 'url'"],
    'bad pages count' => [['pages_converted' => 'x'], "Field 'pages_converted'"],
    'pages not objects' => [['pages' => ['x']], "Field 'pages' must contain objects"],
    'pages not array' => [['pages' => null], "Field 'pages' must be an array"],
    'table rows not arrays' => [['tables' => [['index' => 0, 'page' => 1, 'markdown' => '', 'rows' => ['x']]]],
        "Field 'rows' must contain arrays"],
    'table cells not strings' => [['tables' => [['index' => 0, 'page' => 1, 'markdown' => '', 'rows' => [[1]]]]],
        "Field 'rows' must contain strings"],
    'chunk pages not ints' => [['chunks' => [['index' => 0, 'text' => '', 'pages' => ['a'], 'heading' => null,
        'tokens' => 1]]], "Field 'pages' must contain integers"],
]);

test('document round trips through toArray and json', function (string $fixture) {
    $document = ConvertedDocument::fromArray(loadFixture($fixture));

    $viaArray = ConvertedDocument::fromArray($document->toArray());
    $viaJson = ConvertedDocument::fromArray(json_decode(json_encode($document, JSON_THROW_ON_ERROR), true));

    expect($viaArray)->toEqual($document)
        ->and($viaJson)->toEqual($document);
})->with(['document_full', 'document_minimal', 'document_failed']);

test('toArray uses the Actor field names', function () {
    $array = ConvertedDocument::fromArray(loadFixture('document_full'))->toArray();

    expect($array)->toHaveKeys(['total_pages', 'pages_converted', 'ocr_pages', 'error_code'])
        ->and($array['status'])->toBe('success')
        ->and($array['pages'][0])->toHaveKeys(['page', 'text', 'ocr', 'method'])
        ->and($array['tables'][0])->toHaveKeys(['index', 'page', 'markdown', 'rows'])
        ->and($array['chunks'][0])->toHaveKeys(['index', 'text', 'pages', 'heading', 'tokens']);
});

test('page, table and chunk serialize on their own and round trip', function () {
    $page = Page::fromArray(['page' => 2, 'text' => 'Hi', 'ocr' => true, 'method' => null]);
    $table = Table::fromArray(['index' => 0, 'page' => null, 'markdown' => '|a|', 'rows' => [['a', 'b']]]);
    $chunk = Chunk::fromArray(['index' => 1, 'text' => 'T', 'pages' => [1, 2], 'heading' => null, 'tokens' => 3]);

    expect(json_encode($page))->toBe('{"page":2,"text":"Hi","ocr":true,"method":null}')
        ->and(json_encode($table))->toBe('{"index":0,"page":null,"markdown":"|a|","rows":[["a","b"]]}')
        ->and(json_encode($chunk))->toBe('{"index":1,"text":"T","pages":[1,2],"heading":null,"tokens":3}')
        ->and(Page::fromArray($page->toArray()))->toEqual($page)
        ->and(Table::fromArray($table->toArray()))->toEqual($table)
        ->and(Chunk::fromArray($chunk->toArray()))->toEqual($chunk);
});
