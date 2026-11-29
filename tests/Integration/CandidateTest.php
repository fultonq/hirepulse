<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ArraySession;
use Tests\IntegrationTestCase;

final class CandidateTest extends IntegrationTestCase
{
    private function newCandidate(int $positionId, string $email = 'ada@example.test'): array
    {
        $response = $this->call('POST', '/api/candidates', [
            'position_id' => $positionId, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => $email, 'phone' => '+44 20 7946 0000', 'source' => 'Referral',
        ]);
        $this->assertSame(201, $response->status, $response->body);
        return $this->body($response)['data'];
    }

    public function testCreateRecordsInitialStageEvent(): void
    {
        $this->loginAs('recruiter');
        $positionId = $this->createPosition($this->createDepartment());
        $candidate = $this->newCandidate($positionId);
        $this->assertSame('applied', $candidate['current_stage']);
        $this->assertSame('Engineer', $candidate['position_title']);

        $events = $this->body($this->call('GET', "/api/candidates/{$candidate['id']}/events"))['data'];
        $this->assertCount(1, $events);
        $this->assertNull($events[0]['from_stage']);
        $this->assertSame('applied', $events[0]['to_stage']);

        $audit = $this->auditRows('candidate.create');
        $this->assertCount(1, $audit);
        $this->assertTrue(!str_contains((string) $audit[0]['metadata'], 'ada@'), 'Audit metadata must not contain PII');
    }

    public function testCandidatesOnlyForOpenPositions(): void
    {
        $this->loginAs('recruiter');
        $closed = $this->createPosition($this->createDepartment(), 'closed');
        $response = $this->call('POST', '/api/candidates', ['position_id' => $closed, 'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test']);
        $this->assertSame(422, $response->status);
        $this->assertStringContains('open positions', $this->body($response)['error']);
    }

    public function testDuplicateApplicationRejected(): void
    {
        $this->loginAs('recruiter');
        $positionId = $this->createPosition($this->createDepartment());
        $this->newCandidate($positionId);
        $dup = $this->call('POST', '/api/candidates', ['position_id' => $positionId, 'first_name' => 'A', 'last_name' => 'B', 'email' => 'ADA@example.test']);
        $this->assertSame(409, $dup->status);
    }

    public function testCurrentStageCannotBeSetDirectly(): void
    {
        $this->loginAs('recruiter');
        $candidate = $this->newCandidate($this->createPosition($this->createDepartment()));
        $response = $this->call('PATCH', "/api/candidates/{$candidate['id']}", ['current_stage' => 'hired']);
        $this->assertSame(422, $response->status);
    }

    public function testStageTransitionsFollowPipelineRules(): void
    {
        $this->loginAs('recruiter');
        $candidate = $this->newCandidate($this->createPosition($this->createDepartment()));
        $id = $candidate['id'];

        $skip = $this->call('POST', "/api/candidates/{$id}/stage", ['stage' => 'hired']);
        $this->assertSame(409, $skip->status);
        $this->assertSame(['screening', 'rejected', 'withdrawn'], $this->body($skip)['details']['allowed']);

        foreach (['screening', 'interview', 'offer', 'hired'] as $stage) {
            $moved = $this->call('POST', "/api/candidates/{$id}/stage", ['stage' => $stage, 'note' => "to {$stage}"]);
            $this->assertSame(200, $moved->status, $moved->body);
            $this->assertSame($stage, $this->body($moved)['data']['current_stage']);
        }
        $this->assertSame(409, $this->call('POST', "/api/candidates/{$id}/stage", ['stage' => 'rejected'])->status, 'Hired is terminal');
        $this->assertSame(422, $this->call('POST', "/api/candidates/{$id}/stage", ['stage' => 'hired'])->status);

        $events = $this->body($this->call('GET', "/api/candidates/{$id}/events"))['data'];
        $this->assertCount(5, $events);
        $this->assertSame('offer', $events[4]['from_stage']);
        $audit = $this->auditRows('candidate.stage_change');
        $this->assertCount(4, $audit);
        $meta = json_decode($audit[3]['metadata'], true);
        $this->assertSame('offer', $meta['from']);
        $this->assertSame('hired', $meta['to']);
    }

    public function testHiringManagerSeesOnlyOwnPositions(): void
    {
        $manager = $this->createUser('hiring_manager');
        $deptId = $this->createDepartment();
        $mine = $this->createPosition($deptId, 'open', $manager['id']);
        $theirs = $this->createPosition($deptId, 'open');

        $this->loginAs('recruiter');
        $own = $this->newCandidate($mine, 'own@example.test');
        $other = $this->newCandidate($theirs, 'other@example.test');

        $hm = new ArraySession();
        $this->login($manager, $hm);
        $list = $this->body($this->call('GET', '/api/candidates', null, [], true, $hm));
        $this->assertSame(1, $list['meta']['total']);
        $this->assertSame($own['id'], $list['data'][0]['id']);
        $this->assertSame(404, $this->call('GET', "/api/candidates/{$other['id']}", null, [], true, $hm)->status);
        $this->assertSame(404, $this->call('POST', "/api/candidates/{$other['id']}/stage", ['stage' => 'screening'], [], true, $hm)->status);
        $this->assertSame(200, $this->call('POST', "/api/candidates/{$own['id']}/stage", ['stage' => 'screening'], [], true, $hm)->status);
        $this->assertSame(403, $this->call('DELETE', "/api/candidates/{$own['id']}", null, [], true, $hm)->status);
    }

    public function testSearchAndDeleteCascadesHistory(): void
    {
        $this->loginAs('recruiter');
        $positionId = $this->createPosition($this->createDepartment());
        $candidate = $this->newCandidate($positionId);
        $this->assertSame(1, $this->body($this->call('GET', '/api/candidates?q=lovel'))['meta']['total']);
        $this->assertSame(0, $this->body($this->call('GET', '/api/candidates?stage=offer'))['meta']['total']);

        $this->assertSame(204, $this->call('DELETE', "/api/candidates/{$candidate['id']}")->status);
        $this->assertSame(0, (int) \App\Core\Database::connection()->query('SELECT COUNT(*) FROM stage_events')->fetchColumn());
        $this->assertCount(1, $this->auditRows('candidate.delete'));
    }

    public function testPipelineReport(): void
    {
        $this->loginAs('recruiter');
        $positionId = $this->createPosition($this->createDepartment());
        $a = $this->newCandidate($positionId, 'a@example.test');
        $this->newCandidate($positionId, 'b@example.test');
        $this->call('POST', "/api/candidates/{$a['id']}/stage", ['stage' => 'rejected']);

        $report = $this->body($this->call('GET', '/api/reports/pipeline'))['data'];
        $this->assertSame(1, $report['stages']['applied']);
        $this->assertSame(1, $report['stages']['rejected']);
        $this->assertSame(1, $report['active_candidates']);
        $this->assertSame(2, $report['applications_last_30_days']);
        $this->assertSame(0.0, (float) $report['hire_rate']);
        $this->assertSame(1, $report['positions']['open']);
        $this->assertSame(1, $report['departments'][0]['active_candidates']);
    }
}
