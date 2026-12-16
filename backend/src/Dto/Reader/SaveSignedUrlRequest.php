<?php

declare(strict_types=1);

namespace App\Dto\Reader;

use App\Entity\LinkCardContent;
use App\Service\Library\Reading\Model\EntryStateChangeModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SaveSignedUrlRequest
{
    private const string FAVORITE = 'favorite';
    private const string KEPT = 'kept';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: LinkCardContent::URL_MAX)]
        public string $url = '',
        #[Assert\NotBlank]
        public string $token = '',
        #[Assert\Choice(choices: [self::FAVORITE, self::KEPT])]
        public string $mark = '',
    ) {
    }

    public function toChange(): EntryStateChangeModel
    {
        return $this->mark === self::FAVORITE
            ? new EntryStateChangeModel(isFavorite: true, isViewed: true)
            : new EntryStateChangeModel(isKept: true, isViewed: true);
    }
}
