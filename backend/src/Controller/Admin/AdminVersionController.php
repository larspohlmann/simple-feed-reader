<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Attribute\ListCacheEffect;
use App\Http\VersionJson;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use App\Service\Operations\Version\VersionReporter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/version')]
final readonly class AdminVersionController
{
    public function __construct(private VersionReporter $reporter)
    {
    }

    #[ListCacheEffect(ListCacheWriteEffect::None)]
    #[Route('/check', name: 'api_admin_version_check', methods: ['POST'])]
    public function check(): JsonResponse
    {
        return new JsonResponse(VersionJson::from($this->reporter->freshReport()));
    }
}
