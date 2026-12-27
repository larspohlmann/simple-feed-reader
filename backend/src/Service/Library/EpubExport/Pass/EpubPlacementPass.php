<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Pass;

use App\Service\Library\EpubExport\Support\KeptAttributes;
use Dom\Element;
use Dom\Node;
use Dom\XMLDocument;
use Dom\XPath;

/** Puts each element of a finished body where XHTML lets it stand; no text is lost and the order stays. */
final readonly class EpubPlacementPass
{
    /** The only parents these elements may have; any other element stands wherever its kind may. */
    public const array WHOLES = [
        'li' => ['ul', 'ol'],
        'dt' => ['dl'],
        'dd' => ['dl'],
        'figcaption' => ['figure'],
        'caption' => ['table'],
        'thead' => ['table'],
        'tbody' => ['table'],
        'tfoot' => ['table'],
        'tr' => ['table', 'thead', 'tbody', 'tfoot'],
        'th' => ['tr'],
        'td' => ['tr'],
    ];

    public const array BLOCK_PARENTS = [
        'body', 'div', 'blockquote', 'figure', 'figcaption', 'li', 'dt', 'dd', 'caption', 'th', 'td',
    ];

    private const array LISTS = ['ul', 'ol', 'dl'];

    private const array BLOCKS = [
        'p', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', ...self::LISTS, 'pre', 'hr', 'figure', 'table', 'div',
    ];

    /** They may hold a block where their own parent may. */
    private const array TRANSPARENT_ELEMENTS = ['a', 'ins', 'del'];

    /** Page builders put items into groups of their own. */
    private const array ITEM_WRAPPERS = [
        'ul' => ':not(ul, ol, dl):has(> li)',
        'ol' => ':not(ul, ol, dl):has(> li)',
        'dl' => ':not(ul, ol, dl):has(> dt, > dd)',
    ];

    private const string FIGURE_EDGES = '//figure/node()[position() = 1 or position() = last()][self::text()]';

    public function __construct(private XMLDocument $document)
    {
    }

    /** Captions first, as moving other elements changes who stands at an edge; then from the outside in. */
    public function placeElements(Element $root): void
    {
        $root->normalize();
        foreach ($root->querySelectorAll('a a') as $link) {
            $this->unwrap($link);
        }
        $this->placeCaptions($root);
        foreach ($root->querySelectorAll('*') as $element) {
            if ($element->parentElement !== null) {
                $this->placeElement($element, $element->parentElement);
            }
        }
    }

    private function placeCaptions(Element $root): void
    {
        foreach (new XPath($this->document)->query(self::FIGURE_EDGES) as $edge) {
            if ($this->isBlank($edge)) {
                $edge->parentNode?->removeChild($edge);
            }
        }
        foreach ($root->querySelectorAll('figcaption') as $caption) {
            if ($caption !== $this->findCaption($caption->parentElement)) {
                $this->rename($caption, 'div');
                $caption->setAttribute('class', 'caption');
            }
        }
    }

    /** A figure takes one caption, as its first or its last content. */
    private function findCaption(?Element $figure): ?Node
    {
        if ($figure?->localName !== 'figure') {
            return null;
        }

        return $figure->firstChild?->nodeName === 'figcaption' ? $figure->firstChild : $figure->lastChild;
    }

    private function placeElement(Element $element, Element $parent): void
    {
        $wholes = self::WHOLES[$element->localName] ?? [$parent->localName];
        if (!\in_array($parent->localName, $wholes, true)) {
            $this->rename($element, 'div');
        }
        if (\in_array($element->localName, self::BLOCKS, true)) {
            $this->placeBlock($element, $parent);
        }

        match ($element->localName) {
            'ul', 'ol' => $this->placeItems($element),
            'dl' => $this->placeDefinitions($element),
            'pre' => $this->placePreformatted($element),
            default => null,
        };
    }

    private function rename(Element $element, string $name): void
    {
        foreach (KeptAttributes::listOwnAttributes($element->localName) as $attribute) {
            $element->removeAttribute($attribute);
        }
        $element->rename(null, $name);
    }

    /** A heading outlives a block in it, an inline element does not. */
    private function placeBlock(Element $block, Element $parent): void
    {
        if ($parent->closest('h2, h3, h4, h5, h6, pre') !== null) {
            $this->rename($block, 'span');
            $block->setAttribute('class', 'line');

            return;
        }

        $holder = $parent;
        while ($holder !== null && !\in_array($holder->localName, self::BLOCK_PARENTS, true)) {
            $outer = $holder->parentElement;
            if ($holder->localName === 'p') {
                $this->rename($holder, 'div');
            } elseif (!\in_array($holder->localName, self::TRANSPARENT_ELEMENTS, true)) {
                $this->unwrap($holder);
            }
            $holder = $outer;
        }
    }

    /** Line numbers stand beside their code in a table, which no pre may hold. */
    private function placePreformatted(Element $text): void
    {
        if ($text->querySelector('table') !== null) {
            $this->rename($text, 'div');
            $text->setAttribute('class', 'pre');
        }
    }

    /** A stray block starts an item, and so does text beside the items; a list joins the item before it. */
    private function placeItems(Element $list): void
    {
        $this->unwrapItems($list);
        $last = null;
        $item = null;
        foreach (iterator_to_array($list->childNodes) as $child) {
            if ($child->nodeName === 'li') {
                $last = $child;
                $item = null;
                continue;
            }
            if (\in_array($child->nodeName, self::BLOCKS, true)) {
                $item = \in_array($child->nodeName, self::LISTS, true) ? $last : null;
            }
            if ($item === null && $this->isBlank($child)) {
                $this->replaceWithSpace($child);
                continue;
            }
            if ($item === null) {
                $item = $this->document->createElement('li');
                $list->insertBefore($item, $child);
                $last = $item;
            }
            $item->appendChild($child);
        }
    }

    /** Terms, each followed by its definitions: anything else is no list of definitions. */
    private function placeDefinitions(Element $list): void
    {
        $this->unwrapItems($list);
        $names = '';
        $blanks = [];
        foreach ($list->childNodes as $child) {
            if (!isset(self::WHOLES[$child->nodeName]) && $this->isBlank($child)) {
                $blanks[] = $child;
            } else {
                $names .= $child->nodeName . ' ';
            }
        }

        if (preg_match('/^(?:(?:dt )++(?:dd )++)*+$/D', $names) !== 1) {
            $this->rename($list, 'div');

            return;
        }
        array_walk($blanks, $this->replaceWithSpace(...));
    }

    private function unwrapItems(Element $list): void
    {
        for ($child = $list->firstElementChild; $child !== null; $child = $next) {
            $next = $child->nextElementSibling;
            if ($child->matches(self::ITEM_WRAPPERS[$list->localName])) {
                $next = $child->firstElementChild;
                $this->unwrap($child);
            }
        }
    }

    /** XHTML takes a no-break space for content where white space may stand. */
    private function replaceWithSpace(Node $blank): void
    {
        $blank->parentNode?->replaceChild($this->document->createTextNode(' '), $blank);
    }

    private function isBlank(Node $node): bool
    {
        return mb_trim($node->textContent ?? '') === '' && $node->nodeName !== 'img'
            && (!$node instanceof Element || $node->getElementsByTagName('img')->length === 0);
    }

    private function unwrap(Element $element): void
    {
        $element->replaceWith(...$element->childNodes);
    }
}
