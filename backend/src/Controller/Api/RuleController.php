<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\Attribute\ListCacheEffect;
use App\Dto\Rule\RuleRequest;
use App\Dto\Rule\UpdateRuleDigestRequest;
use App\Entity\User;
use App\Http\RuleJson;
use App\Repository\RuleRepository;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Library\Rule\RuleActions;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleDigestInclusion;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Rule\RuleProgress;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/me/rules')]
final readonly class RuleController
{
    public function __construct(
        private RuleRepository $rules,
        private RuleActions $actions,
        private RuleEditor $editor,
        private RuleBackfill $backfill,
        private RuleDigestInclusion $digestInclusion,
        private RuleProgress $progress,
    ) {
    }

    #[Route('', name: 'api_rules_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $userId = $user->requireId();

        $rules = $this->rules->findForUser($userId);

        return new JsonResponse(RuleJson::list(
            $rules,
            $this->actions->countByRule($userId),
            $this->progress->findShares($rules),
        ));
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('', name: 'api_rules_create', methods: ['POST'])]
    public function create(#[CurrentUser] User $user, #[MapRequestPayload] RuleRequest $request): JsonResponse
    {
        $rule = $this->editor->add($user, $request->toDefinition(), $request->toFeeds());
        $this->digestInclusion->applyChoice($rule, $request->includeInDigest);
        $this->backfill->matchNow($rule);

        return new JsonResponse(
            ['rule' => RuleJson::one($rule, $this->actions->countForRule($rule), $this->progress->findShare($rule))],
            Response::HTTP_CREATED,
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_rules_change', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function change(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] RuleRequest $request,
    ): JsonResponse {
        $rule = $this->rules->requireOneForUser($user->requireId(), $id);
        $this->editor->change($rule, $request->toDefinition(), $request->toFeeds());
        $this->digestInclusion->applyChoice($rule, $request->includeInDigest);
        $this->backfill->matchNow($rule);

        return new JsonResponse(
            ['rule' => RuleJson::one($rule, $this->actions->countForRule($rule), $this->progress->findShare($rule))],
        );
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/{id}', name: 'api_rules_digest', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function changeDigestInclusion(
        int $id,
        #[CurrentUser] User $user,
        #[MapRequestPayload] UpdateRuleDigestRequest $request,
    ): JsonResponse {
        $this->digestInclusion->change($user->requireId(), $id, $request->includeInDigest);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[ListCacheEffect(ListCacheWriteEffect::ReaderWide)]
    #[Route('/{id}', name: 'api_rules_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(
        int $id,
        #[CurrentUser] User $user,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] bool $keepLabels = false,
    ): JsonResponse {
        $rule = $this->rules->requireOneForUser($user->requireId(), $id);
        if ($keepLabels) {
            $this->editor->removeKeepingLabels($rule);
        } else {
            $this->editor->remove($rule);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
