<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Factory\MutedTermFactory;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MutedTermEditor
{
    public const int TERMS_PER_USER = 100;

    private const int REMATCH_CHUNK_SIZE = 500;

    public function __construct(
        private MutedTermRepository $mutedTerms,
        private MutedEntryRepository $mutedEntries,
        private MutedTermCandidateRepository $candidates,
        private MutedTermFactory $termFactory,
        private MutedEntryMatcher $matcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The entries the term matches are muted later, by the backfill up to the newest entry id once the term is stored:
     * read before, an entry flushed in between would escape both its arrival match and the backfill.
     *
     * @throws MutedTermLimitReachedException
     * @throws InvalidMutedTermException
     * @throws MutedTermNotAHandleException
     * @throws MutedTermTakenException
     * @throws MutedTermTooVagueException
     */
    public function add(User $user, MutedTermDefinitionModel $definition): MutedTerm
    {
        $userId = $user->requireId();
        if ($this->mutedTerms->countForUser($userId) >= self::TERMS_PER_USER) {
            throw new MutedTermLimitReachedException(
                sprintf('A user mutes at most %d terms.', self::TERMS_PER_USER),
            );
        }
        $term = $this->termFactory->create($user, $definition);
        if ($this->mutedTerms->existsForUser($userId, $term->getKind(), $term->getNormalizedTerm())) {
            throw new MutedTermTakenException('This term is muted already.');
        }
        $this->entityManager->persist($term);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw new MutedTermTakenException('This term is muted already.', previous: $exception);
        }
        $term->startBackfillUpTo($this->candidates->findNewestEntryId());
        $this->entityManager->flush();

        return $term;
    }

    /** Its rows go with it; the entries they held are matched again against the user's other terms. */
    public function remove(MutedTerm $term): void
    {
        $entryIds = $this->mutedEntries->findEntryIdsForTerm($term->requireId());
        $userId = $term->getUser()->requireId();
        $this->entityManager->remove($term);
        $this->entityManager->flush();
        $remaining = $this->mutedTerms->findModelsForUsers([$userId]);
        if ([] === $remaining) {
            return;
        }
        foreach (array_chunk($entryIds, self::REMATCH_CHUNK_SIZE) as $chunk) {
            $this->matcher->matchTerms($remaining, $this->candidates->findMatchableEntries($chunk));
        }
    }
}
