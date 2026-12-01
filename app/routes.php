<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AnalyticsController;
use App\Controllers\AuditController;
use App\Controllers\CandidateController;
use App\Controllers\DepartmentController;
use App\Controllers\HealthController;
use App\Controllers\MetaController;
use App\Controllers\PositionController;
use App\Controllers\ReportController;
use App\Controllers\RoleApprovalController;
use App\Controllers\TemplateController;
use App\Controllers\TimeToFillController;
use App\Controllers\UserController;
use App\Core\Router;

return static function (Router $r): void {
    // Probes: no session, no database for liveness.
    $probe = ['auth' => false, 'session' => false];
    $r->get('/healthz', [HealthController::class, 'healthz'], $probe);
    $r->get('/readyz', [HealthController::class, 'readyz'], $probe);

    // Authentication.
    $r->get('/api/session', [AdminController::class, 'session'], ['auth' => false]);
    $r->post('/api/login', [AdminController::class, 'login'], ['auth' => false]);
    $r->post('/api/logout', [AdminController::class, 'logout'], ['allow_pending_password' => true]);
    $r->get('/api/me', [AdminController::class, 'me'], ['allow_pending_password' => true]);
    $r->post('/api/me/password', [AdminController::class, 'changePassword'], ['allow_pending_password' => true]);
    $r->get('/api/meta', [MetaController::class, 'index']);
    $r->get('/api/meta/hiring-managers', [MetaController::class, 'hiringManagers'], ['permission' => 'positions.write']);

    // Standard CRUD resources: [path, controller, read permission, write permission, delete permission].
    $resources = [
        ['/api/departments', DepartmentController::class, 'departments.read', 'departments.write', 'departments.write'],
        ['/api/positions', PositionController::class, 'positions.read', 'positions.write', 'positions.write'],
        ['/api/candidates', CandidateController::class, 'candidates.read', 'candidates.write', 'candidates.delete'],
        ['/api/templates', TemplateController::class, 'templates.read', 'templates.write', 'templates.write'],
    ];
    foreach ($resources as [$path, $controller, $read, $write, $delete]) {
        $r->get($path, [$controller, 'index'], ['permission' => $read]);
        $r->post($path, [$controller, 'store'], ['permission' => $write]);
        $r->get("{$path}/{id}", [$controller, 'show'], ['permission' => $read]);
        $r->patch("{$path}/{id}", [$controller, 'update'], ['permission' => $write]);
        $r->delete("{$path}/{id}", [$controller, 'destroy'], ['permission' => $delete]);
    }
    $r->post('/api/candidates/{id}/stage', [CandidateController::class, 'changeStage'], ['permission' => 'candidates.advance']);
    $r->get('/api/candidates/{id}/events', [CandidateController::class, 'events'], ['permission' => 'candidates.read']);

    // Administration.
    $r->get('/api/users', [UserController::class, 'index'], ['permission' => 'users.read']);
    $r->post('/api/users', [UserController::class, 'store'], ['permission' => 'users.write']);
    $r->get('/api/users/{id}', [UserController::class, 'show'], ['permission' => 'users.read']);
    $r->patch('/api/users/{id}', [UserController::class, 'update'], ['permission' => 'users.write']);
    $r->post('/api/users/{id}/password', [UserController::class, 'resetPassword'], ['permission' => 'users.write']);

    $r->get('/api/role-requests', [RoleApprovalController::class, 'index'], ['permission' => 'roles.request']);
    $r->post('/api/role-requests', [RoleApprovalController::class, 'store'], ['permission' => 'roles.request']);
    $r->post('/api/role-requests/{id}/approve', [RoleApprovalController::class, 'approve'], ['permission' => 'roles.approve']);
    $r->post('/api/role-requests/{id}/reject', [RoleApprovalController::class, 'reject'], ['permission' => 'roles.approve']);

    $r->get('/api/audit', [AuditController::class, 'index'], ['permission' => 'audit.read']);
    $r->get('/api/reports/pipeline', [ReportController::class, 'pipeline'], ['permission' => 'reports.read']);
    $r->get('/api/reports/analytics', [AnalyticsController::class, 'analytics'], ['permission' => 'reports.read']);
    $r->get('/api/reports/time-to-fill', [TimeToFillController::class, 'timeToFill'], ['permission' => 'reports.read']);
};
