<?php

declare(strict_types=1);

namespace App\Service\Library\Label\DigestSource;

use App\Repository\RuleDigestRepository;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** The unread posts published since the last mail that a rule in the digest labelled, one section per label. */
#[AsTaggedItem(priority: 10)]
final readonly class LabelDigestSource implements DigestSourceInterface
{
    public function __construct(private RuleDigestRepository $digestRules)
    {
    }

    public function findSections(int $userId, \DateTimeImmutable $since): array
    {
        $sections = [];
        foreach ($this->digestRules->findIncludedLabels($userId) as $label) {
            $entryIds = $this->digestRules->findUnreadIdsForLabel($userId, $label->requireId(), $since);
            if ($entryIds !== []) {
                $sections[] = new DigestSectionModel(
                    'digest.part_rules',
                    $label->getName(),
                    '?view=labeled&label=' . $label->requireId(),
                    $entryIds,
                );
            }
        }

        return $sections;
    }
}
