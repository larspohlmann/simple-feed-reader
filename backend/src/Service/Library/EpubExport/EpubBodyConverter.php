<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Library\EpubExport\Pass\EpubBodyPass;
use App\Service\Library\EpubExport\Support\AddressAttribute;
use App\Service\Library\EpubExport\Support\XmlText;
use Dom\HTMLDocument;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Sanitised article HTML to a fragment that is well-formed inside an XHTML body, whatever comes in. */
final readonly class EpubBodyConverter
{
    public function __construct(private TranslatorInterface $translator)
    {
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
    public function convert(string $html, array $imagePaths, string $locale): string
    {
        $body = $this->parseBody($html)->body;
        if ($body === null) {
            return '';
        }

        $mediaWords = [
            'video' => $this->translator->trans('media.video', domain: 'epub', locale: $locale),
            'audio' => $this->translator->trans('media.audio', domain: 'epub', locale: $locale),
        ];

        return new EpubBodyPass($imagePaths, $mediaWords)->buildXhtml($body);
    }

    private function parseBody(string $html): HTMLDocument
    {
        return HtmlDocumentParser::parseFragment(XmlText::clean($html));
    }
}
