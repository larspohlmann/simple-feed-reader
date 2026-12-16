<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\FeedLanguage;
use App\Enum\SummarySource;

/** What one summary is of: an article read from a source, or a link-reader page, which has no source. */
final readonly class SummaryTarget
{
    private function __construct(private Entry|SharedLink|OpenedPage $article, public ?SummarySource $source)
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

    public static function forOpenedPage(OpenedPage $openedPage): self
    {
        return new self($openedPage, null);
    }

    public function entry(): ?Entry
    {
        return $this->article instanceof Entry ? $this->article : null;
    }

    public function sharedLink(): ?SharedLink
    {
        return $this->article instanceof SharedLink ? $this->article : null;
    }

    public function openedPage(): ?OpenedPage
    {
        return $this->article instanceof OpenedPage ? $this->article : null;
    }

    public function title(): string
    {
        return $this->article instanceof SharedLink ? $this->article->preview()->title : $this->article->getTitle();
    }

    public function language(): ?FeedLanguage
    {
        return $this->article instanceof Entry
            ? $this->article->getText()->getLanguage()
            : $this->article->getLanguage();
    }

    /** "entry-{id}", "link-{id}" or "page-{id}": which article this is, among every summary target. */
    public function key(): string
    {
        $kind = match (true) {
            $this->article instanceof Entry => 'entry',
            $this->article instanceof SharedLink => 'link',
            $this->article instanceof OpenedPage => 'page',
        };

        return $kind . '-' . $this->article->requireId();
    }
}
