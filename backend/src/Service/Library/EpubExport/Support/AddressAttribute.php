<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Support;

use Dom\Element;

final class AddressAttribute
{
    public static function read(Element $element, string $name): string
    {
        return trim(XmlText::clean($element->getAttribute($name) ?? ''));
    }

    private function __construct()
    {
    }
}
