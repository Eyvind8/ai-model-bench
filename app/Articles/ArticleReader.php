<?php

namespace App\Articles;

use App\Contracts\ArticleExtractorInterface;
use App\Contracts\ArticleFetcherInterface;
use Illuminate\Contracts\Config\Repository;

/**
 * URL (or already downloaded HTML) -> clean article text with metadata.
 * Shared by dataset import and ad-hoc inputs.
 */
final class ArticleReader
{
    public function __construct(
        private readonly ArticleFetcherInterface $fetcher,
        private readonly ArticleExtractorInterface $extractor,
        private readonly ArticleTextNormalizer $normalizer,
        private readonly LanguageDetector $languages,
        private readonly Repository $config,
    ) {}

    /**
     * @param  string|null  $html  stored HTML to re-extract without downloading
     *
     * @throws ArticleFetchException
     */
    public function read(string $url, ?string $html = null): ReadArticle
    {
        $html ??= $this->fetcher->fetch($url)->html;
        $article = $this->extractor->extract($html, $url);
        $normalized = $this->normalizer->normalize($article->text, (int) $this->config->get('bench.articles.max_chars', 12000));
        $minChars = (int) $this->config->get('bench.articles.min_chars', 500);

        if ($normalized->originalChars < $minChars) {
            throw new ArticleFetchException(sprintf(
                'Text too short (%d chars, min %d): paywall, JS rendering or empty page. Fill the text manually.',
                $normalized->originalChars,
                $minChars,
            ));
        }

        return new ReadArticle($article->title, $normalized->text, array_filter([
            'site' => parse_url($url, PHP_URL_HOST),
            'author' => $article->author,
            'published_at' => $article->publishedAt,
            'lang' => $article->lang ?? $this->languages->detect($normalized->text),
            'chars' => $normalized->originalChars,
            'truncated' => $normalized->truncated ?: null,
        ], fn ($v) => $v !== null), $html);
    }
}
