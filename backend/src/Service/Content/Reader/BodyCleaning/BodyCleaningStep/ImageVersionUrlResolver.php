<?php

declare(strict_types=1);

namespace App\Service\Content\Reader\BodyCleaning\BodyCleaningStep;

use App\Service\Content\Reader\BodyCleaning\Pass\BodyCleaningPass;
use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Html\Model\SrcsetCandidateModel;
use App\Service\Foundation\Html\Support\Srcset;
use App\Service\Outbound\Fetch\Pass\PageUrls;

final readonly class ImageVersionUrlResolver implements BodyCleaningStepInterface
{
    public function __construct(private ImageVersions $imageVersions)
    {
    }

    public function cleanIn(BodyCleaningPass $pass): void
    {
        $page = new PageUrls($pass->input->pageUrl ?? '');
        foreach ($pass->document->querySelectorAll('img[data-srcset]') as $image) {
            $this->imageVersions->writeInto(
                $image,
                self::resolveVersions(Srcset::candidates($image->getAttribute('data-srcset')), $page),
            );
        }
    }

    /**
     * @param list<SrcsetCandidateModel> $candidates
     * @return list<SrcsetCandidateModel>
     */
    private static function resolveVersions(array $candidates, PageUrls $page): array
    {
        $resolved = [];
        foreach ($candidates as $candidate) {
            $url = $page->httpUrl($candidate->url);
            if ($url !== null) {
                $resolved[] = $candidate->withUrl($url);
            }
        }

        return $resolved;
    }
}
