<?php

declare(strict_types=1);

namespace App\Service\Social\BlueskyPost\EntryEmbedWriter;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\LinkCardContent;
use App\Enum\ShareKind;
use App\Service\Content\LinkCard\EntryLinks;
use App\Service\Content\LinkCard\Support\TrailingUrl;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Foundation\Url\Support\TrackingFreeUrl;
use App\Service\Ingestion\Ingest\EntryImageWriter;
use App\Service\Ingestion\Ingest\Support\EntryMediaAssembler;
use App\Service\Ingestion\Ingest\Support\EntrySnippet;
use App\Service\Outbound\Image\Model\DeclaredImageModel;
use App\Service\Social\BlueskyPost\Model\FillOutcome;
use App\Service\Social\BlueskyPost\Model\RenderedEmbedModel;
use App\Service\Social\BlueskyPost\PostEmbedRenderer;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\BlueskyPost\Support\BlueskyRichText;
use App\Service\Social\Share\Model\SharedLinksModel;
use App\Service\Social\Share\Support\SharedLinks;

final readonly class EntryEmbedWriter implements EntryEmbedWriterInterface
{
    public function __construct(
        private PostEmbedRenderer $renderer,
        private EntrySanitizer $sanitizer,
        private EntryImageWriter $imageWriter,
        private EntryLinks $entryLinks,
    ) {
    }

    public function fill(Entry $entry, JsonNodeModel $post): FillOutcome
    {
        $embed = $this->renderer->render($post);
        if ($embed === null) {
            return $this->fillFromText($entry, $post);
        }

        $cardedUrls = array_map(static fn (LinkCardContent $card): string => $card->url, $embed->linkCards);
        $body = self::sharedBody(self::buildTextBody($entry, $post, $cardedUrls), $embed);
        $this->entryLinks->attach($entry, $embed->linkCards);
        $this->storeBody($entry, $body->linkedHtml . $embed->html);
        $summary = EntrySnippet::fromEntryAndBody($entry, $body->linkedHtml);
        $entry->recordText($entry->getText()->withSummary($summary));
        if ($embed->leadImage !== null && $entry->getImageUrl() === null) {
            $this->imageWriter->write($entry, $embed->leadImage);
        }
        $lead = $embed->linkCards === [] ? self::storedImage($entry) : null;
        $assembled = EntryMediaAssembler::assemble($lead, $embed->media, []);
        $entry->setMedia($assembled->media, $entry->getAttachments());

        $outcome = $body->uncardedBy($cardedUrls) === [] ? FillOutcome::Filled : FillOutcome::AwaitingLinkCards;
        if ($embed->quote === null) {
            $entry->setShareKind(self::classifyShareKind($embed, $outcome, $assembled->media));
        } else {
            $this->entryLinks->quote($entry, $embed->quote);
        }

        return $outcome;
    }

    private function fillFromText(Entry $entry, JsonNodeModel $post): FillOutcome
    {
        $body = self::buildTextBody($entry, $post, []);
        $shared = SharedLinks::fromBodyHtml($body);
        $pages = array_filter($shared->urls, static fn (string $url): bool => !AtPostUri::isWebUrl($url));
        if ($pages === []) {
            if ($body !== ($entry->getText()->getContentHtml() ?? '')) {
                $this->storeBody($entry, $shared->linkedHtml);
            }

            return FillOutcome::Unfilled;
        }

        $this->storeBody($entry, $shared->linkedHtml);
        $summary = EntrySnippet::fromEntryAndBody($entry, $shared->linkedHtml);
        $entry->recordText($entry->getText()->withSummary($summary));
        $entry->setShareKind(ShareKind::Link);

        return FillOutcome::AwaitingLinkCards;
    }

    private function storeBody(Entry $entry, string $html): void
    {
        $entry->recordText($entry->getText()->withContentHtml($this->sanitizer->sanitize($html)));
    }

    /**
     * An RSS body shows a link shortened; the post's own facets know where it goes.
     * A facet linking a card's URL is left out, so the card can replace that text.
     *
     * @param list<string> $cardedUrls
     */
    private static function buildTextBody(Entry $entry, JsonNodeModel $post, array $cardedUrls): string
    {
        $body = $entry->getText()->getContentHtml() ?? '';
        $record = $post->node('record');
        $cardedUrls = array_map(TrackingFreeUrl::stripTracking(...), $cardedUrls);
        $facets = array_values(array_filter(
            $record->nodes('facets'),
            static fn (JsonNodeModel $facet): bool => !self::linksCardedUrl($facet, $cardedUrls),
        ));
        if (!BlueskyRichText::hasLinkingFacet($facets)) {
            return $body;
        }

        return BlueskyRichText::asHtml($record->text('text') ?? '', $facets) ?? $body;
    }

    /** @param list<string> $cardedUrls tracking-free */
    private static function linksCardedUrl(JsonNodeModel $facet, array $cardedUrls): bool
    {
        $feature = $facet->first('features');
        $uri = $feature->string('uri');

        return $feature->type() === 'app.bsky.richtext.facet#link'
            && $uri !== null
            && \in_array(TrackingFreeUrl::stripTracking($uri), $cardedUrls, true);
    }

    /** @param list<EntryMedium> $media */
    private static function classifyShareKind(RenderedEmbedModel $embed, FillOutcome $outcome, array $media): ?ShareKind
    {
        if ($embed->linkCards !== [] || $outcome === FillOutcome::AwaitingLinkCards) {
            return ShareKind::Link;
        }

        return $media === [] ? null : ShareKind::Media;
    }

    /** The body without the URLs its cards replace, every other link it shares linked, the uncarded one included. */
    private static function sharedBody(string $html, RenderedEmbedModel $embed): SharedLinksModel
    {
        foreach ($embed->linkCards as $card) {
            $html = TrailingUrl::stripTrailingUrl($html, $card->url);
        }
        $shared = SharedLinks::fromBodyHtml($html);
        $uncarded = $embed->uncardedLink;
        if ($uncarded === null) {
            return $shared;
        }
        $cleaned = TrackingFreeUrl::stripTracking($uncarded);
        if (\in_array($cleaned, $shared->urls, true)) {
            return $shared;
        }
        $escaped = HtmlEscape::text($uncarded);

        return new SharedLinksModel(
            [...$shared->urls, $cleaned],
            $shared->linkedHtml . sprintf('<p><a href="%s">%s</a></p>', $escaped, $escaped),
            $shared->ownProse,
        );
    }

    private static function storedImage(Entry $entry): ?DeclaredImageModel
    {
        $url = $entry->getImageUrl();

        return $url === null ? null : new DeclaredImageModel($url, $entry->getImageWidth(), $entry->getImageHeight());
    }
}
