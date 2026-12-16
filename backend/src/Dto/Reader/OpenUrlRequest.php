<?php

declare(strict_types=1);

namespace App\Dto\Reader;

use App\Entity\LinkCardContent;
use App\Service\Foundation\Url\Support\EnteredUrl;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class OpenUrlRequest
{
    #[Assert\NotBlank]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: true)]
    #[Assert\Length(max: LinkCardContent::URL_MAX)]
    public string $url;

    public function __construct(string $url = '')
    {
        $this->url = EnteredUrl::withScheme($url);
    }
}
