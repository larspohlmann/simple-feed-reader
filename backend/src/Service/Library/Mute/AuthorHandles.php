<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Enum\SocialNetwork;
use App\Service\Library\Mute\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Library\Mute\Model\AuthorHandleModel;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

final readonly class AuthorHandles
{
    public function __construct(
        #[AutowireLocator('app.muted_author_handle_rule')]
        private ContainerInterface $rulesByNetwork,
    ) {
    }

    public function findHandle(MatchableEntryModel $entry): ?AuthorHandleModel
    {
        if (null === $entry->network || null === $entry->authorUrl) {
            return null;
        }

        return $this->selectRule($entry->network)->parseHandle($entry->authorUrl);
    }

    private function selectRule(SocialNetwork $network): AuthorHandleRuleInterface
    {
        $rule = $this->rulesByNetwork->get($network->value);
        \assert($rule instanceof AuthorHandleRuleInterface);

        return $rule;
    }
}
