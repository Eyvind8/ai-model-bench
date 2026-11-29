<?php

namespace App\Runs;

use App\Articles\ArticleFetchException;
use App\Articles\ArticleReader;

/**
 * Ad-hoc input that is a single article URL is replaced by the article text (models cannot open links).
 * Any other text, even one containing a URL, is sent as is.
 */
final class AdhocInputResolver
{
    public function __construct(private readonly ArticleReader $reader) {}

    /**
     * @throws ArticleFetchException
     */
    public function resolve(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $trimmed = trim($input);

        return $this->isSingleUrl($trimmed) ? $this->reader->read($trimmed)->asInput() : $input;
    }

    private function isSingleUrl(string $value): bool
    {
        return preg_match('#^https?://\S+$#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }
}
