<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\EntryText;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Enum\FeedLanguage;
use App\Repository\LinkCardRepository;
use App\Repository\ThreadChainRepository;
use App\Service\Content\Reader\OriginalHeroResolver;
use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
use App\Service\Foundation\Text\Support\HtmlAnchor;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Library\EpubExport\Support\AddressAttribute;
use Symfony\Contracts\Translation\TranslatorInterface;

/** What the feed itself holds of an article or a post, in the order the reader shows it. */
final readonly class EpubFeedTextComposer
{
    public function __construct(
        private OriginalHeroResolver $heroResolver,
        private ThreadChainRepository $threadChains,
        private LinkCardRepository $linkCards,
        private TranslatorInterface $translator,
        private ServedHtmlSanitizer $sanitizer,
    ) {
    }

    public function buildHtml(Entry $entry, string $locale, ?FeedLanguage $language): string
    {
        $html = $this->buildHero($entry) . $this->buildBody($entry->getText());
        if ($entry->isTitleDerived()) {
            $html = $this->appendMedia($html, $entry->getMedia());
        }
        $quote = $entry->getQuotedPost();
        if ($quote !== null) {
            $html .= $this->buildQuotation($quote, $locale, $language);
        }
        $entryId = $entry->requireId();
        foreach ($this->linkCards->contentsByEntryIds([$entryId])[$entryId] ?? [] as $card) {
            $html = $this->appendLinkCard($html, $card);
        }

        return $this->sanitizer->sanitize($this->appendThread($html, $entryId));
    }

    private function buildHero(Entry $entry): string
    {
        $hero = $this->heroResolver->resolve($entry);

        return $hero === null ? '' : $this->buildImage($hero->url, '');
    }

    /** The summary is plain text, unlike the body. */
    private function buildBody(EntryText $text): string
    {
        return $text->getContentHtml() ?? $this->buildParagraph($text->getSummary() ?? '');
    }

    private function appendThread(string $html, int $entryId): string
    {
        foreach ($this->threadChains->findChainsByRootIds([$entryId])[$entryId] ?? [] as $post) {
            $html .= '<hr>' . $this->appendLinkCard($this->appendMedia($post->html, $post->media), $post->linkCard);
        }

        return $html;
    }

    private function buildQuotation(QuotedPostContent $quote, string $locale, ?FeedLanguage $language): string
    {
        $text = $this->buildParagraph($quote->authorName) . $this->buildParagraph($quote->text);
        $post = $this->appendLinkCard($this->appendMedia($text, $quote->media), $quote->linkCard);
        $words = $this->translator->trans('quoted_post', domain: 'epub', locale: $locale);
        $isForeign = $language !== null && $language->value !== $locale;
        $paragraph = $isForeign ? sprintf('<p lang="%s">', HtmlEscape::text($locale)) : '<p>';

        return '<blockquote>' . $post . $paragraph . HtmlAnchor::to($quote->url, $words) . '</p></blockquote>';
    }

    private function appendLinkCard(string $html, ?LinkCardContent $card): string
    {
        if ($card === null || \in_array($card->url, $this->collectAddresses($html, 'a', 'href'), true)) {
            return $html;
        }

        return $html . $this->buildLink($card->url, trim($card->title) === '' ? $card->url : $card->title);
    }

    private function buildLink(string $address, string $text): string
    {
        return '<p>' . HtmlAnchor::to($address, $text) . '</p>';
    }

    private function buildParagraph(string $text): string
    {
        return $text === '' ? '' : '<p>' . nl2br(HtmlEscape::text($text), false) . '</p>';
    }

    /** @param list<EntryMedium> $media */
    private function appendMedia(string $html, array $media): string
    {
        $shown = $this->collectAddresses($html, 'img, video, source', 'src');
        foreach ($media as $medium) {
            if (AbsoluteHttpUrl::matches($medium->url) && !\in_array($medium->url, $shown, true)) {
                $html .= $this->buildMedium($medium);
            }
        }

        return $html;
    }

    /** @return list<string> */
    private function collectAddresses(string $html, string $selector, string $attribute): array
    {
        $addresses = [];
        foreach (HtmlDocumentParser::parseFragment($html)->querySelectorAll($selector) as $element) {
            $addresses[] = AddressAttribute::read($element, $attribute);
        }

        return $addresses;
    }

    private function buildMedium(EntryMedium $medium): string
    {
        return $medium->kind === 'video'
            ? sprintf('<p><video src="%s"></video></p>', HtmlEscape::text($medium->url))
            : $this->buildImage($medium->url, $medium->alt ?? '');
    }

    private function buildImage(string $address, string $alt): string
    {
        return sprintf('<p><img src="%s" alt="%s"></p>', HtmlEscape::text($address), HtmlEscape::text($alt));
    }
}
