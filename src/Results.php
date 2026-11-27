<?php

declare(strict_types=1);

namespace DocumentToMarkdown;

use DocumentToMarkdown\DTO\ConvertedDocument;
use DocumentToMarkdown\Support\Inputs;

/**
 * Helpers to find documents that got no result row in the list returned by `Client::convert()`.
 *
 * `convert()` returns one row per processed document, in the order the Actor finished them (not necessarily the input
 * order). Fewer rows come back on the free plan (first 3 documents), when duplicate URLs collapse, at the spending
 * limit or after a shutdown. Rows carry no index, so they are matched by `ConvertedDocument::$url`, which is the URL
 * as the Actor normalized it (control characters and surrounding whitespace stripped, a scheme-less URL gets
 * `https://`); repeated URLs are processed once. A row with an error code, including `time_limit` (document skipped
 * for lack of time), is a processed row and counts as processed.
 */
final class Results
{
    /**
     * Number of documents the Actor sees for these URLs: normalized, empty values and repeats dropped.
     *
     * @param  array<int, string>  $urls
     */
    public static function inputCount(array $urls): int
    {
        return count(Inputs::unique($urls));
    }

    /**
     * 1-based positions in the Actor's deduplicated URL list that have no result row, in ascending order.
     *
     * @param  list<ConvertedDocument>  $results
     * @param  array<int, string>  $urls  The URLs passed to `convert()`.
     * @return list<int>
     */
    public static function missingIndexes(array $results, array $urls): array
    {
        $done = self::processed($results);
        $missing = [];
        $position = 0;

        foreach (Inputs::unique($urls) as $value) {
            $position++;

            if (! isset($done[$value])) {
                $missing[] = $position;
            }
        }

        return $missing;
    }

    /**
     * True when every document of the deduplicated input has a result row (an empty input is complete).
     *
     * @param  list<ConvertedDocument>  $results
     * @param  array<int, string>  $urls  The URLs passed to `convert()`.
     */
    public static function isComplete(array $results, array $urls): bool
    {
        return self::missingIndexes($results, $urls) === [];
    }

    /**
     * URLs without a result row, in input order with their original array keys, ready for a second `convert()` call.
     * URLs are matched by their normalized value, so duplicates of a processed document count as processed; a
     * repeated unprocessed URL is returned once.
     *
     * @param  list<ConvertedDocument>  $results
     * @param  array<int, string>  $urls  The URLs passed to `convert()`.
     * @return array<int, string>
     */
    public static function unprocessed(array $results, array $urls): array
    {
        $done = self::processed($results);
        $pending = [];

        foreach (Inputs::unique($urls) as $key => $value) {
            if (! isset($done[$value])) {
                $pending[$key] = $urls[$key];
            }
        }

        return $pending;
    }

    /**
     * @param  list<ConvertedDocument>  $results
     * @return array<string, true>
     */
    private static function processed(array $results): array
    {
        $done = [];

        foreach ($results as $document) {
            $done[Inputs::normalize($document->url)] = true;
        }

        return $done;
    }
}
