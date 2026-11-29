<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\AuditLogger;
use App\Services\StageMachine;
use App\Services\Validator;
use PDO;

/**
 * Candidate records (PII). Hiring managers only see candidates for positions they manage.
 * Stage changes go through the dedicated stage endpoint so every move is validated
 * against the pipeline rules and recorded in stage_events and the audit log.
 */
final class CandidateController extends CrudController
{
    protected function table(): string
    {
        return 'candidates';
    }

    protected function entity(): string
    {
        return 'candidate';
    }

    protected function fields(): array
    {
        return ['position_id', 'first_name', 'last_name', 'email', 'phone', 'source', 'notes'];
    }

    protected function from(): string
    {
        return 'candidates c JOIN positions p ON p.id = c.position_id';
    }

    protected function idColumn(): string
    {
        return 'c.id';
    }

    protected function selectList(): string
    {
        return 'c.id, c.position_id, p.title AS position_title, c.first_name, c.last_name, c.email, c.phone, '
            . 'c.source, c.notes, c.current_stage, c.stage_entered_at, c.created_by, c.created_at, c.updated_at';
    }

    protected function filters(Request $request): array
    {
        $where = [];
        $params = [];
        $positionId = $request->queryInt('position_id', 0, 0, PHP_INT_MAX);
        if ($positionId > 0) {
            $where[] = 'c.position_id = :position_id';
            $params['position_id'] = $positionId;
        }
        $stage = $request->queryString('stage', 20);
        if ($stage !== null) {
            $where[] = 'c.current_stage = :stage';
            $params['stage'] = Validator::enum($stage, 'stage', StageMachine::STAGES);
        }
        $q = $request->queryString('q');
        if ($q !== null) {
            $where[] = '(c.first_name LIKE :q1 OR c.last_name LIKE :q2 OR c.email LIKE :q3)';
            $params += ['q1' => self::like($q), 'q2' => self::like($q), 'q3' => self::like($q)];
        }
        return [$where, $params];
    }

    protected function scope(Request $request): array
    {
        $user = $request->user();
        if ($user !== null && $user['role'] === 'hiring_manager') {
            return [['p.hiring_manager_id = :scope_manager'], ['scope_manager' => $user['id']]];
        }
        return [[], []];
    }

    protected function insertDefaults(Request $request): array
    {
        return ['current_stage' => 'applied', 'created_by' => $request->userId()];
    }

    protected function afterCreate(PDO $db, int $id, array $data, Request $request): void
    {
        $db->prepare(
            "INSERT INTO stage_events (candidate_id, from_stage, to_stage, actor_id) VALUES (:id, NULL, 'applied', :actor)"
        )->execute(['id' => $id, 'actor' => $request->userId()]);
    }

    protected function validate(array $input, ?array $existing, Request $request): array
    {
        $data = [];
        if (self::wants($input, 'position_id', $existing)) {
            $positionId = Validator::int($input['position_id'] ?? null, 'position_id', 1, PHP_INT_MAX);
            if ($existing === null || $positionId !== $existing['position_id']) {
                $stmt = Database::connection()->prepare('SELECT status FROM positions WHERE id = :id');
                $stmt->execute(['id' => $positionId]);
                $status = $stmt->fetchColumn();
                if ($status === false) {
                    throw new ValidationException('position_id', 'position_id does not reference an existing position');
                }
                if ($status !== 'open') {
                    throw new ValidationException('position_id', 'Candidates can only be added to open positions');
                }
            }
            $data['position_id'] = $positionId;
        }
        if (self::wants($input, 'first_name', $existing)) {
            $data['first_name'] = Validator::text($input['first_name'] ?? null, 'first_name', 100);
        }
        if (self::wants($input, 'last_name', $existing)) {
            $data['last_name'] = Validator::text($input['last_name'] ?? null, 'last_name', 100);
        }
        if (self::wants($input, 'email', $existing)) {
            $data['email'] = Validator::email($input['email'] ?? null);
        }
        if (self::wants($input, 'phone', $existing)) {
            $data['phone'] = Validator::phone($input['phone'] ?? null);
        }
        if (self::wants($input, 'source', $existing)) {
            $data['source'] = Validator::optionalText($input['source'] ?? null, 'source', 100);
        }
        if (self::wants($input, 'notes', $existing)) {
            $data['notes'] = Validator::optionalText($input['notes'] ?? null, 'notes', 10000);
        }
        return $data;
    }

    /**
     * POST /api/candidates/{id}/stage  {"stage": "...", "note": "..."}
     *
     * @param array<string, int> $params
     */
    public function changeStage(Request $request, array $params): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['stage', 'note']);
        $to = Validator::enum($input['stage'] ?? null, 'stage', StageMachine::STAGES);
        $note = Validator::optionalText($input['note'] ?? null, 'note', 1000);

        Database::transaction(function (PDO $db) use ($request, $params, $to, $note): void {
            $candidate = $this->find($request, $params['id'], true);
            $from = (string) $candidate['current_stage'];
            if ($from === $to) {
                throw new ValidationException('stage', "Candidate is already in the {$to} stage");
            }
            if (!StageMachine::canTransition($from, $to)) {
                throw new HttpException(409, "A candidate cannot move from {$from} to {$to}", 'invalid_transition', [
                    'allowed' => StageMachine::allowedFrom($from),
                ]);
            }
            $db->prepare('UPDATE candidates SET current_stage = :stage, stage_entered_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute(['stage' => $to, 'id' => $params['id']]);
            $db->prepare(
                'INSERT INTO stage_events (candidate_id, from_stage, to_stage, note, actor_id) '
                . 'VALUES (:id, :from, :to, :note, :actor)'
            )->execute(['id' => $params['id'], 'from' => $from, 'to' => $to, 'note' => $note, 'actor' => $request->userId()]);
            AuditLogger::record('candidate.stage_change', 'candidate', $params['id'], ['from' => $from, 'to' => $to], $request);
        });

        return $this->show($request, $params);
    }

    /**
     * GET /api/candidates/{id}/events — the candidate's stage history, oldest first.
     *
     * @param array<string, int> $params
     */
    public function events(Request $request, array $params): Response
    {
        $this->find($request, $params['id']);
        $stmt = Database::connection()->prepare(
            'SELECT e.id, e.from_stage, e.to_stage, e.note, e.entered_at, e.actor_id, u.display_name AS actor_name '
            . 'FROM stage_events e LEFT JOIN users u ON u.id = e.actor_id '
            . 'WHERE e.candidate_id = :id ORDER BY e.entered_at ASC, e.id ASC'
        );
        $stmt->execute(['id' => $params['id']]);
        return JsonResponse::make(['data' => $stmt->fetchAll()]);
    }
}
