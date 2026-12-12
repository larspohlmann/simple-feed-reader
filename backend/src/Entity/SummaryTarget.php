<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SummarySource;

/** What one summary is of: an article read from a source, or a link-reader page, which has no source. */
final readonly class SummaryTarget
{
    private function __construct(private Entry|SharedLink $article, public ?SummarySource $source)
    {
    }

    public static function forEntry(Entry $entry, SummarySource $source): self
    {
        return new self($entry, $source);
    }

    public static function forLink(SharedLink $sharedLink): self
    {
        return new self($sharedLink, null);
    }

    public function entry(): ?Entry
    {
        return $this->article instanceof Entry ? $this->article : null;
    }

    public function sharedLink(): ?SharedLink
    {
        return $this->article instanceof SharedLink ? $this->article : null;
    }

    /** "entry-{id}" or "link-{id}": which article this is, among every summary target. */
    public function key(): string
    {
        return $this->article instanceof Entry
            ? 'entry-' . $this->article->requireId()
            : 'link-' . $this->article->requireId();
    }
}
