<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\EntryText;
use App\Entity\QuotedPostContent;
use App\Repository\ThreadChainRepository;
use App\Service\Content\Reader\OriginalHeroResolver;
use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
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
        private TranslatorInterface $translator,
        private ServedHtmlSanitizer $sanitizer,
    ) {
    }

    public function buildHtml(Entry $entry, string $locale): string
    {
        $html = $this->appendMedia(
            $this->buildHero($entry) . $this->buildBody($entry->getText()),
            $entry->getMedia(),
        );
        $quote = $entry->getQuotedPost();
        if ($quote !== null) {
            $html .= $this->buildQuotation($quote, $locale);
        }

        return $this->sanitizer->sanitize($this->appendThread($html, $entry->requireId()));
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
            $html = $this->appendMedia($html . '<hr>' . $post->html, $post->media);
        }

        return $html;
    }

    private function buildQuotation(QuotedPostContent $quote, string $locale): string
    {
        $text = $this->buildParagraph($quote->authorName) . $this->buildParagraph($quote->text);
        $link = sprintf(
            '<p><a href="%s">%s</a></p>',
            HtmlEscape::text($quote->url),
            HtmlEscape::text($this->translator->trans('quoted_post', domain: 'epub', locale: $locale)),
        );

        return '<blockquote>' . $this->appendMedia($text, $quote->media) . $link . '</blockquote>';
    }

    private function buildParagraph(string $text): string
    {
        return $text === '' ? '' : '<p>' . nl2br(HtmlEscape::text($text), false) . '</p>';
    }

    /** @param list<EntryMedium> $media */
    private function appendMedia(string $html, array $media): string
    {
        $shown = $this->collectAddresses($html);
        foreach ($media as $medium) {
            if (AbsoluteHttpUrl::matches($medium->url) && !\in_array($medium->url, $shown, true)) {
                $html .= $this->buildMedium($medium);
            }
        }

        return $html;
    }

    /** @return list<string> */
    private function collectAddresses(string $html): array
    {
        $addresses = [];
        foreach (HtmlDocumentParser::parseFragment($html)->querySelectorAll('img, video, source') as $element) {
            $addresses[] = AddressAttribute::read($element, 'src');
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
