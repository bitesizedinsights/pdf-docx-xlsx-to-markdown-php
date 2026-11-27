<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use DocumentToMarkdown\Client;
use DocumentToMarkdown\Exception\ApiException;

$apiToken = getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN') ?: 'your_apify_api_token';

$client = (new Client)->setApifyKey($apiToken);

// Pass a run ID to collect an earlier run; without one a new, billed run is started
$runId = $argv[1] ?? null;

try {
    if ($runId === null) {
        $run = $client->start(['https://arxiv.org/pdf/1706.03762'], maxPagesPerDocument: 2);
        echo "Started run {$run->id}\n";
        $runId = $run->id;
    }

    $run = $client->getRun($runId);
    echo "Status: {$run->status->value}\n";

    // wait() never aborts: if it gives up, run this script again with the run ID
    $documents = $client->results($client->wait($run, timeout: 300));
} catch (ApiException $e) {
    $hint = $e->runId === null ? '' : " (run {$e->runId})";

    exit("API error{$hint}: {$e->getMessage()}\n");
}

foreach ($documents as $document) {
    echo "{$document->url}: {$document->status->value}, {$document->pagesConverted} pages\n";
}
