<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Pass;

use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Library\EpubExport\Support\AddressAttribute;
use App\Service\Library\EpubExport\Support\XmlText;
use Dom\Element;
use Dom\Node;
use Dom\Text;
use Dom\XMLDocument;

/**
 * One body copied into an XML document, allowed names only. The walk keeps its own stack, so no nesting depth in a
 * feed can exhaust PHP's.
 */
final class EpubBodyPass
{
    private const array KEPT_ELEMENTS = [
        'p', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'pre', 'code', 'em',
        'strong', 'b', 'i', 'u', 's', 'small', 'sub', 'sup', 'mark', 'br', 'hr', 'figure', 'figcaption', 'img', 'a',
        'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'span', 'div', 'q', 'cite', 'abbr', 'del',
        'ins', 'kbd', 'samp', 'var',
    ];

    private const array CELL_ATTRIBUTES = ['colspan', 'rowspan'];

    public const array KEPT_ATTRIBUTES = [
        'ol' => ['start'],
        'th' => self::CELL_ATTRIBUTES,
        'td' => self::CELL_ATTRIBUTES,
    ];

    private const array GLOBAL_ATTRIBUTES = ['lang', 'dir', 'title'];

    private const array REMOVED_WHEN_EMPTIED = ['figure', 'a', 'p', 'div', 'span'];

    /** libxml, and e-readers built on it, refuse a document nested deeper than 256. */
    private const int MAX_DEPTH = 100;

    private const array ELEMENTS_WITHOUT_DEPTH = ['br', 'hr'];

    private readonly XMLDocument $document;

    /** @var \SplObjectStorage<Element, null> */
    private readonly \SplObjectStorage $imageHolders;

    /**
     * @param array<string, string>               $imagePaths
     * @param array{video: string, audio: string} $mediaWords
     */
    public function __construct(private readonly array $imagePaths, private readonly array $mediaWords)
    {
        $this->document = XMLDocument::createEmpty();
        $this->imageHolders = new \SplObjectStorage();
    }

    public function buildXhtml(Element $body): string
    {
        $root = $this->document->createElement('body');
        $this->document->appendChild($root);
        $this->copyTree($body, $root);
        $this->removeEmptiedHolders();
        new EpubPlacementPass($this->document)->placeElements($root);

        $xhtml = '';
        foreach ($root->childNodes as $node) {
            $xhtml .= $this->document->saveXml($node);
        }

        return $xhtml;
    }

    private function copyTree(Element $body, Element $root): void
    {
        $pending = $this->listPendingChildren($body, $root, 1);
        while ($pending !== []) {
            [$source, $target, $depth] = array_pop($pending);
            if ($source instanceof Text) {
                $target->appendChild($this->document->createTextNode(XmlText::clean($source->data)));
            } elseif ($source instanceof Element) {
                array_push($pending, ...$this->copyElement($source, $target, $depth));
            }
        }
    }

    /** @return list<array{Node, Element, int}> last child first, as a stack takes them */
    private function listPendingChildren(Element $source, Element $target, int $depth): array
    {
        $pending = [];
        for ($child = $source->lastChild; $child !== null; $child = $child->previousSibling) {
            $pending[] = [$child, $target, $depth];
        }

        return $pending;
    }

    /** @return list<array{Node, Element, int}> the children still to copy */
    private function copyElement(Element $source, Element $target, int $depth): array
    {
        $name = $source->localName === 'h1' ? 'h2' : $source->localName;
        if ($name === 'video' || $name === 'audio') {
            $this->appendMediaLink($source, $target, $this->mediaWords[$name]);

            return [];
        }

        if ($name === 'img') {
            $this->appendImage($source, $target);

            return [];
        }

        if (!$this->isKept($name, $target, $depth)) {
            return $this->listPendingChildren($source, $target, $depth);
        }

        $copy = $this->appendElement($target, $name);
        $this->copyAttributes($source, $copy, self::KEPT_ATTRIBUTES[$name] ?? []);
        if ($name === 'a') {
            $this->copyLinkAddress($source, $copy);
        }

        return $this->listPendingChildren($source, $copy, $depth + 1);
    }

    private function isKept(string $name, Element $target, int $depth): bool
    {
        if (!\in_array($name, self::KEPT_ELEMENTS, true)) {
            return false;
        }

        return $depth <= self::MAX_DEPTH || \in_array($name, self::ELEMENTS_WITHOUT_DEPTH, true)
            || \in_array($target->localName, EpubPlacementPass::WHOLES[$name] ?? [], true);
    }

    private function appendElement(Element $target, string $name): Element
    {
        $element = $this->document->createElement($name);
        $target->appendChild($element);

        return $element;
    }

    /** @param list<string> $ownAttributes */
    private function copyAttributes(Element $source, Element $copy, array $ownAttributes): void
    {
        foreach ([...$ownAttributes, ...self::GLOBAL_ATTRIBUTES] as $attribute) {
            $value = $source->getAttribute($attribute);
            if ($value !== null) {
                $copy->setAttribute($attribute, XmlText::clean($value));
            }
        }
    }

    private function copyLinkAddress(Element $source, Element $copy): void
    {
        $address = AddressAttribute::read($source, 'href');
        $isLinked = AbsoluteHttpUrl::matches($address) || str_starts_with(strtolower($address), 'mailto:');
        $uri = $isLinked ? AddressAttribute::buildUri($address) : null;
        if ($uri !== null) {
            $copy->setAttribute('href', $uri);
        }
    }

    private function appendImage(Element $source, Element $target): void
    {
        $path = $this->imagePaths[AddressAttribute::read($source, 'src')] ?? null;
        if ($path === null) {
            $this->imageHolders->offsetSet($target);

            return;
        }

        $image = $this->appendElement($target, 'img');
        $image->setAttribute('src', $path);
        $this->copyAttributes($source, $image, ['alt']);
    }

    private function appendMediaLink(Element $media, Element $target, string $word): void
    {
        $address = $this->findMediaAddress($media);
        if ($address === null) {
            return;
        }

        $link = $this->appendElement($this->startMediaLine($media, $target), 'a');
        $link->setAttribute('href', $address);
        $link->appendChild($this->document->createTextNode($word));
    }

    private function startMediaLine(Element $media, Element $target): Element
    {
        if (\in_array($target->localName, EpubPlacementPass::BLOCK_PARENTS, true)) {
            return $this->appendElement($target, 'p');
        }
        $siblings = [$media->previousSibling, $media->nextSibling];
        if ($media->parentElement?->localName === 'p' && $siblings === [null, null]) {
            return $target;
        }

        $line = $this->appendElement($target, 'span');
        $line->setAttribute('class', 'line');

        return $line;
    }

    private function findMediaAddress(Element $media): ?string
    {
        foreach ([$media, ...$media->children] as $candidate) {
            if ($candidate !== $media && $candidate->localName !== 'source') {
                continue;
            }

            $address = AddressAttribute::read($candidate, 'src');
            $uri = AbsoluteHttpUrl::matches($address) ? AddressAttribute::buildUri($address) : null;
            if ($uri !== null) {
                return $uri;
            }
        }

        return null;
    }

    private function removeEmptiedHolders(): void
    {
        foreach ($this->imageHolders as $holder) {
            $this->removeWhileEmptied($holder);
        }
    }

    private function removeWhileEmptied(Element $element): void
    {
        $parent = $element->parentElement;
        while ($parent !== null && $this->isEmptied($element)) {
            $element->remove();
            $element = $parent;
            $parent = $element->parentElement;
        }
    }

    private function isEmptied(Element $element): bool
    {
        return \in_array($element->localName, self::REMOVED_WHEN_EMPTIED, true)
            && $element->getElementsByTagName('img')->length === 0
            && mb_trim($element->textContent ?? '') === '';
    }
}
