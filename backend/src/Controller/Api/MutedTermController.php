<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\MutedTerm\MutedTermFeedsRequest;
use App\Dto\MutedTerm\MutedTermRequest;
use App\Entity\User;
use App\Http\MutedTermJson;
use App\Repository\MutedEntryRepository;
use App\Repository\RuleRepository;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleEditor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/me/muted-terms')]
final readonly class MutedTermController
{
    public function __construct(
        private RuleRepository $rules,
        private MutedEntryRepository $mutedEntries,
        private RuleEditor $editor,
        private RuleBackfill $backfill,
    ) {
    }

    #[Route('', name: 'api_muted_terms_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $userId = $user->requireId();

        return new JsonResponse(MutedTermJson::list(
            $this->rules->findForUser($userId),
            $this->mutedEntries->countHiddenByRuleForUser($userId),
        ));
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('', name: 'api_muted_terms_create', methods: ['POST'])]
    public function create(
        #[CurrentUser] User $user,
        #[MapRequestPayload] MutedTermRequest $request,
    ): JsonResponse {
        $rule = $this->editor->add($user, $request->toDefinition(), $request->toFeeds());
        $this->backfill->matchChosenFeedsNow($rule);
        $mutedCounts = $this->mutedEntries->countHiddenByRuleForUser($user->requireId());

        return new JsonResponse(
            ['term' => MutedTermJson::one($rule, $mutedCounts[$rule->requireId()] ?? 0)],
            Response::HTTP_CREATED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_muted_terms_change_feeds', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function changeFeeds(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] MutedTermFeedsRequest $request,
    ): JsonResponse {
        $userId = $user->requireId();
        $rule = $this->rules->requireOneForUser($userId, $id);
        $this->editor->change($rule, RuleDefinitionModel::fromRule($rule), $request->toFeeds());
        $this->backfill->matchChosenFeedsNow($rule);
        $mutedCounts = $this->mutedEntries->countHiddenByRuleForUser($userId);

        return new JsonResponse(['term' => MutedTermJson::one($rule, $mutedCounts[$rule->requireId()] ?? 0)]);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_muted_terms_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $this->editor->remove($this->rules->requireOneForUser($user->requireId(), $id));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
