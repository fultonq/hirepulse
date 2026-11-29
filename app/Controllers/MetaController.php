<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Services\Rbac;
use App\Services\StageMachine;

/** Reference data the UI needs (single source of truth stays on the server). */
final class MetaController
{
    public function index(Request $request): Response
    {
        return JsonResponse::make(['data' => [
            'stages' => StageMachine::STAGES,
            'transitions' => StageMachine::transitions(),
            'roles' => Rbac::ROLES,
            'position_statuses' => PositionController::STATUSES,
            'template_categories' => TemplateController::CATEGORIES,
        ]]);
    }

    /** Minimal user lookup (id + name only) for assigning hiring managers to positions. */
    public function hiringManagers(Request $request): Response
    {
        $rows = Database::connection()->query(
            "SELECT id, display_name, role FROM users WHERE is_active = 1 "
            . "AND role IN ('admin','recruiter','hiring_manager') ORDER BY display_name"
        )->fetchAll();
        return JsonResponse::make(['data' => $rows]);
    }
}
