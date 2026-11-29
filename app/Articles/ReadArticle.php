<?php

namespace App\Articles;

final readonly class ReadArticle
{
    /**
     * @param  array<string, mixed>  $meta  site, author, published_at, lang, chars, truncated
     */
    public function __construct(
        public ?string $title,
        public string $text,
        public array $meta,
        public string $html,
    ) {}

    /**
     * Title + text as one block, for inputs that have no separate title field (playground).
     */
    public function asInput(): string
    {
        return $this->title !== null ? $this->title."\n\n".$this->text : $this->text;
    }
}
