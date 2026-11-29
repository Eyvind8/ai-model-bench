<?php

namespace App\Articles;

use App\Enums\FetchStatus;
use App\Jobs\FetchArticleJob;
use App\Models\Dataset;
use App\Models\DatasetItem;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Turns URLs into dataset items: queues them, then reads the article (ArticleReader) in the worker.
 */
final class ArticleImporter
{
    public function __construct(
        private readonly ArticleReader $reader,
        private readonly Dispatcher $bus,
    ) {}

    /**
     * Creates a pending item and queues the download. Null when the URL is already in the dataset.
     *
     * @throws ArticleFetchException invalid URL
     */
    public function queue(Dataset $dataset, string $url, ?int $expectedScore = null, ?string $title = null): ?DatasetItem
    {
        $url = trim($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ArticleFetchException("Invalid URL: {$url}");
        }
        if ($dataset->items()->where('source_url', $url)->exists()) {
            return null;
        }

        $item = $dataset->items()->create([
            'source_url' => $url,
            'title' => $title,
            'expected_score' => $expectedScore,
            'fetch_status' => FetchStatus::Pending,
        ]);
        $this->bus->dispatch(new FetchArticleJob($item->id));

        return $item;
    }

    /**
     * Re-queues items; without $download the stored HTML is re-extracted when available.
     */
    public function requeue(DatasetItem $item, bool $download): void
    {
        $item->update(['fetch_status' => FetchStatus::Pending, 'fetch_error' => null]);
        $this->bus->dispatch(new FetchArticleJob($item->id, $download));
    }

    public function process(DatasetItem $item, bool $download = true): void
    {
        try {
            $article = $this->reader->read((string) $item->source_url, $download ? null : $item->source_html);
        } catch (ArticleFetchException $e) {
            $item->update(['fetch_status' => FetchStatus::Failed, 'fetch_error' => $e->getMessage()]);

            return;
        }

        $item->update([
            'title' => $item->title ?? $article->title,
            'input' => $article->text,
            'source_html' => $article->html,
            'meta_json' => $article->meta,
            'fetch_status' => FetchStatus::Ok,
            'fetch_error' => null,
        ]);
    }
}
