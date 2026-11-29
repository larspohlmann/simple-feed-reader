<?php

declare(strict_types=1);

namespace App\Service\Social\AuthorHandle;

use App\Enum\SocialNetwork;
use App\Service\Social\AuthorHandle\AuthorHandleRule\AuthorHandleRuleInterface;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

final readonly class AuthorHandles
{
    public function __construct(
        #[AutowireLocator('app.author_handle_rule')]
        private ContainerInterface $rulesByNetwork,
    ) {
    }

    public function findHandle(?SocialNetwork $network, ?string $authorUrl): ?AuthorHandleModel
    {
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
