<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

final readonly class EpubImageModel
{
    public function __construct(
        public string $pathInBook,
        public string $file,
    ) {
    }
}
