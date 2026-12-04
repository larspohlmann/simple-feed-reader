<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Factory;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\Support\MutedTermText;

final readonly class MutedTermFactory
{
    public function __construct(
        private NaiveUtcClock $clock,
    ) {
    }

    /**
     * @throws InvalidMutedTermException blank, over TERM_MAX_LENGTH or holding a control character
     * @throws MutedTermTooVagueException a words or title wildcard with under two letters or digits
     * @throws MutedTermNotAHandleException
     */
    public function create(User $user, MutedTermDefinitionModel $definition): MutedTerm
    {
        if (mb_strlen($definition->term) > MutedTerm::TERM_MAX_LENGTH) {
            throw new InvalidMutedTermException(
                sprintf('A muted term is at most %d characters long.', MutedTerm::TERM_MAX_LENGTH),
            );
        }
        $normalized = MutedTermText::requireNormalized($definition->kind, $definition->term);
        if (MutedTermKind::Account === $definition->kind && !MutedTermText::isHandle($normalized)) {
            throw new MutedTermNotAHandleException('An account term is a handle, such as name@instance.');
        }

        return new MutedTerm($user, $definition->kind, $definition->term, $normalized, $this->clock->now());
    }
}
