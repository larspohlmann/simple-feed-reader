<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Http\Admin\OverdueTasksJson;
use App\Http\Admin\PlannedTasksJson;
use App\Service\Operations\PlannedTask\OverdueTasks;
use App\Service\Operations\PlannedTask\PlannedTaskOverview;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/tasks')]
final readonly class AdminTaskController
{
    public function __construct(
        private PlannedTaskOverview $overview,
        private OverdueTasks $overdueTasks,
    ) {
    }

    #[Route('', name: 'api_admin_tasks', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(PlannedTasksJson::from($this->overview->list(), $this->overdueTasks->findOverdue()));
    }

    #[Route('/overdue-count', name: 'api_admin_tasks_overdue_count', methods: ['GET'])]
    public function overdueCount(): JsonResponse
    {
        return new JsonResponse(OverdueTasksJson::from(count($this->overdueTasks->findOverdue()->tasks)));
    }
}
