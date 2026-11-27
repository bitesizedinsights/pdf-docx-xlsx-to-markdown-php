<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use DocumentToMarkdown\Client;
use DocumentToMarkdown\Exception\ApiException;
use DocumentToMarkdown\Results;

/**
 * File name without extension: the last path segment reduced to letters, digits, "_" and "-" (so no path separators
 * or dots), plus a hash of the whole URL to keep two "report.pdf" links apart.
 */
function markdownBaseName(string $url): string
{
    $segments = explode('/', rtrim((string) parse_url($url, PHP_URL_PATH), '/'));
    $name = (string) preg_replace('/\.[A-Za-z][A-Za-z0-9]{0,4}$/', '', (string) end($segments));
    $name = trim(substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $name), 0, 80), '-_');

    return ($name === '' ? 'document' : $name).'-'.substr(hash('sha256', $url), 0, 8);
}

/** Writes a new file and never overwrites one: a taken name gets "-2", "-3", ... Returns the path used. */
function saveNewFile(string $directory, string $baseName, string $content): string
{
    for ($number = 1; $number <= 100; $number++) {
        $path = $directory.'/'.$baseName.($number === 1 ? '' : "-{$number}").'.md';

        // Mode "x" fails on existing files; links are skipped first because PHP follows a dangling one
        if (is_link($path)) {
            continue;
        }

        $handle = @fopen($path, 'x');

        if ($handle === false) {
            if (file_exists($path)) {
                continue;
            }

            throw new RuntimeException("Could not create {$path}");
        }

        $written = fwrite($handle, $content);

        if (! fclose($handle) || $written !== strlen($content)) {
            unlink($path);

            throw new RuntimeException("Could not write {$path}");
        }

        return $path;
    }

    throw new RuntimeException("No free file name for {$baseName} in {$directory}");
}

$apiToken = getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN') ?: 'your_apify_api_token';

$client = (new Client)->setApifyKey($apiToken);

$urls = ['https://arxiv.org/pdf/1706.03762', 'https://arxiv.org/pdf/1810.04805'];
$directory = $argv[1] ?? getcwd().'/markdown';

// Create the directory before the run, so a bad path fails before anything is billed
if (! is_dir($directory) && ! mkdir($directory, 0o755, true)) {
    exit("Could not create {$directory}\n");
}

if (! is_writable($directory)) {
    exit("{$directory} is not writable\n");
}

try {
    $documents = $client->convert($urls, maxPagesPerDocument: 3);
} catch (ApiException $e) {
    fwrite(STDERR, "API error: {$e->getMessage()}\n");
    exit(1);
}

$incomplete = false;

foreach ($documents as $document) {
    if ($document->isFailed() || $document->markdown === null) {
        echo "{$document->url}: not saved ({$document->errorCode}) {$document->error}\n";
        $incomplete = true;

        continue;
    }

    $path = saveNewFile($directory, markdownBaseName($document->url), $document->markdown);
    $note = $document->isPartial() ? ' (partial result)' : ($document->truncated ? ' (first pages only)' : '');

    echo "{$document->url}: saved to {$path}{$note}\n";
}

foreach (Results::unprocessed($documents, $urls) as $url) {
    echo "{$url}: no result\n";
    $incomplete = true;
}

exit($incomplete ? 1 : 0);
