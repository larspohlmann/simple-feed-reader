<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\Entry;
use App\Enum\SocialNetwork;
use App\Service\Library\Mute\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Library\Mute\Model\AuthorHandleModel;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

final readonly class AuthorHandles
{
    public function __construct(
        #[AutowireLocator('app.muted_author_handle_rule')]
        private ContainerInterface $rulesByNetwork,
    ) {
    }

    public function findHandle(Entry $entry): ?AuthorHandleModel
    {
        $network = $entry->getFeed()->getNetwork();
        $authorUrl = $entry->getAuthorUrl();
        if (null === $network || null === $authorUrl) {
            return null;
        }

        return $this->selectRule($network)->parseHandle($authorUrl);
    }

    private function selectRule(SocialNetwork $network): AuthorHandleRuleInterface
    {
        $rule = $this->rulesByNetwork->get($network->value);
        \assert($rule instanceof AuthorHandleRuleInterface);

        return $rule;
    }
}
