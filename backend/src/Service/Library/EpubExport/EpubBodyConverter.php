<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Enum\FeedLanguage;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\Model\EmbedKind;
use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Foundation\Url\Support\YouTubeUrl;
use App\Service\Library\EpubExport\Model\EpubChapterModel;
use App\Service\Library\EpubExport\Pass\EpubBodyPass;
use App\Service\Library\EpubExport\Pass\EpubPlacementPass;
use App\Service\Library\EpubExport\Support\AddressAttribute;
use App\Service\Library\EpubExport\Support\XmlText;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Sanitised article HTML to a fragment that is well-formed inside an XHTML body, whatever comes in. */
final readonly class EpubBodyConverter
{
    private const array BLOCK_PARENTS = [
        ...EpubPlacementPass::BLOCK_PARENTS, 'section', 'article', 'main', 'aside', 'center',
    ];

    public function __construct(
        private TranslatorInterface $translator,
        private EmbedProviders $embeds,
    ) {
    }

    /** @return list<string> absolute http(s) image addresses, each once */
    public function findImageUrls(string $html): array
    {
        $addresses = [];
        foreach ($this->parseBody($html)->querySelectorAll('img') as $image) {
            $address = AddressAttribute::read($image, 'src');
            if (AbsoluteHttpUrl::matches($address) && $image->closest('video, audio') === null) {
                $addresses[$address] = $address;
            }
        }

        return array_values($addresses);
    }

    /** @param array<string, string> $imagePaths path inside the book by image address; others are left out */
    public function convert(EpubChapterModel $chapter, array $imagePaths, string $locale): string
    {
        $document = $this->parseBody($chapter->html);
        $body = $document->body;
        if ($body === null) {
            return '';
        }

        $mediaWords = $this->buildMediaWords($document, $chapter->language, $locale);
        $this->nameEmbeds($document, $imagePaths, $mediaWords);

        return new EpubBodyPass($imagePaths, $mediaWords)->buildXhtml($body);
    }

    /** @return array{video: Node, audio: Node} */
    private function buildMediaWords(HTMLDocument $document, ?FeedLanguage $language, string $locale): array
    {
        $words = [
            'video' => $this->translator->trans('media.video', domain: 'epub', locale: $locale),
            'audio' => $this->translator->trans('media.audio', domain: 'epub', locale: $locale),
        ];
        if ($language === null || $language->value === $locale) {
            return array_map($document->createTextNode(...), $words);
        }

        return array_map(static function (string $word) use ($document, $locale): Element {
            $span = $document->createElement('span');
            $span->setAttribute('lang', $locale);
            $span->append($word);

            return $span;
        }, $words);
    }

    /**
     * The reader turns a link to a known embed into a player; in a book it needs words and a page that opens.
     *
     * @param array<string, string>           $imagePaths
     * @param array{video: Node, audio: Node} $mediaWords
     */
    private function nameEmbeds(HTMLDocument $document, array $imagePaths, array $mediaWords): void
    {
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $address = AddressAttribute::read($link, 'href');
            $target = $this->embeds->resolve($address);
            if ($target === null) {
                continue;
            }

            $this->replacePlayerAddress($link, $address);
            if (\in_array(mb_trim($link->textContent ?? ''), ['', $target->label], true)) {
                $kind = $this->embeds->findKind($target->url) ?? EmbedKind::Video;
                $poster = $this->findLoadedImage($link, $imagePaths);
                $link->replaceChildren($mediaWords[$kind->value]->cloneNode(true));
                if ($poster !== null) {
                    $link->prepend($poster, $document->createElement('br'));
                }
                $this->wrapInParagraph($document, $link);
            }
        }
    }

    /** YouTube refuses to play its player address as a page of its own. */
    private function replacePlayerAddress(Element $link, string $address): void
    {
        $video = YouTubeUrl::video($address);
        if ($video !== null && str_contains($address, '/embed/')) {
            $link->setAttribute('href', $video->pageUrl());
        }
    }

    /** @param array<string, string> $imagePaths */
    private function findLoadedImage(Element $link, array $imagePaths): ?Element
    {
        foreach ($link->querySelectorAll('img') as $image) {
            if (isset($imagePaths[AddressAttribute::read($image, 'src')])) {
                return $image;
            }
        }

        return null;
    }

    private function wrapInParagraph(HTMLDocument $document, Element $link): void
    {
        if (\in_array($link->parentElement?->localName, self::BLOCK_PARENTS, true)) {
            $paragraph = $document->createElement('p');
            $link->replaceWith($paragraph);
            $paragraph->append($link);
        }
    }

    private function parseBody(string $html): HTMLDocument
    {
        return HtmlDocumentParser::parseFragment(XmlText::clean($html));
    }
}
