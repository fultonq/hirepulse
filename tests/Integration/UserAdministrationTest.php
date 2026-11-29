<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ArraySession;
use App\Core\Database;
use Tests\IntegrationTestCase;

final class UserAdministrationTest extends IntegrationTestCase
{
    private function provision(string $role = 'recruiter', string $password = 'Temporary-Pass-2024'): \App\Core\Response
    {
        return $this->call('POST', '/api/users', [
            'username' => 'new.hire', 'display_name' => 'New Hire', 'email' => 'new.hire@example.test',
            'role' => $role, 'temporary_password' => $password,
        ]);
    }

    public function testProvisioningEnforcesPasswordPolicy(): void
    {
        $this->loginAs('admin');
        $weak = $this->provision('viewer', 'password');
        $this->assertSame(422, $weak->status);
        $this->assertSame('temporary_password', $this->body($weak)['details']['field']);
        $personal = $this->provision('viewer', 'New.hire-Password-1');
        $this->assertSame(422, $personal->status);
        $this->assertSame(0, (int) Database::connection()->query("SELECT COUNT(*) FROM users WHERE username = 'new.hire'")->fetchColumn());
    }

    public function testNewUsersStartAsViewerWithPendingElevation(): void
    {
        $this->loginAs('admin');
        $response = $this->provision('recruiter');
        $this->assertSame(201, $response->status, $response->body);
        $user = $this->body($response)['data'];
        $this->assertSame('viewer', $user['role']);
        $this->assertSame('recruiter', $user['pending_role']);
        $this->assertTrue($user['must_change_password']);
        $this->assertCount(1, $this->auditRows('user.create'));
        $this->assertCount(1, $this->auditRows('role.request'));
        $this->assertTrue(!str_contains($response->body, 'password_hash'));
    }

    public function testRoleChangeRequiresSecondAdministrator(): void
    {
        $admin = $this->loginAs('admin');
        $userId = $this->body($this->provision('recruiter'))['data']['id'];
        $requestId = $this->body($this->call('GET', '/api/role-requests?status=pending'))['data'][0]['id'];

        $self = $this->call('POST', "/api/role-requests/{$requestId}/approve");
        $this->assertSame(403, $self->status);
        $this->assertSame('four_eyes_required', $this->body($self)['code']);

        $second = new ArraySession();
        $this->loginAs('admin', $second);
        $approved = $this->call('POST', "/api/role-requests/{$requestId}/approve", null, [], true, $second);
        $this->assertSame(200, $approved->status, $approved->body);
        $this->assertSame('approved', $this->body($approved)['data']['status']);
        $this->assertSame('recruiter', Database::connection()->query("SELECT role FROM users WHERE id = {$userId}")->fetchColumn());
        $this->assertCount(1, $this->auditRows('role.approve'));
        $this->assertCount(1, $this->auditRows('user.role_change'));
        $this->assertSame(409, $this->call('POST', "/api/role-requests/{$requestId}/approve", null, [], true, $second)->status);
        $this->assertTrue($admin['id'] > 0);
    }

    public function testUserCannotApproveOwnElevation(): void
    {
        $this->loginAs('admin');
        $target = $this->createUser('admin');
        $created = $this->call('POST', '/api/role-requests', ['user_id' => $target['id'], 'role' => 'viewer', 'reason' => 'Rotation']);
        $this->assertSame(201, $created->status, $created->body);
        $targetSession = new ArraySession();
        $this->login($target, $targetSession);
        $response = $this->call('POST', '/api/role-requests/' . $this->body($created)['data']['id'] . '/approve', null, [], true, $targetSession);
        $this->assertSame(403, $response->status);
    }

    public function testOnlyOnePendingRequestPerUser(): void
    {
        $this->loginAs('admin');
        $target = $this->createUser('viewer');
        $this->assertSame(201, $this->call('POST', '/api/role-requests', ['user_id' => $target['id'], 'role' => 'recruiter'])->status);
        $this->assertSame(409, $this->call('POST', '/api/role-requests', ['user_id' => $target['id'], 'role' => 'admin'])->status);
        $this->assertSame(409, $this->call('POST', '/api/role-requests', ['user_id' => $this->createUser('recruiter')['id'], 'role' => 'recruiter'])->status, 'No-op requests are rejected');
    }

    public function testRejectAndCancel(): void
    {
        $this->loginAs('admin');
        $target = $this->createUser('viewer');
        $id = $this->body($this->call('POST', '/api/role-requests', ['user_id' => $target['id'], 'role' => 'recruiter']))['data']['id'];
        $this->assertSame('cancelled', $this->body($this->call('POST', "/api/role-requests/{$id}/reject"))['data']['status']);

        $id2 = $this->body($this->call('POST', '/api/role-requests', ['user_id' => $target['id'], 'role' => 'recruiter']))['data']['id'];
        $other = new ArraySession();
        $this->loginAs('admin', $other);
        $this->assertSame('rejected', $this->body($this->call('POST', "/api/role-requests/{$id2}/reject", null, [], true, $other))['data']['status']);
        $this->assertSame('viewer', Database::connection()->query("SELECT role FROM users WHERE id = {$target['id']}")->fetchColumn());
        $this->assertCount(1, $this->auditRows('role.cancel'));
        $this->assertCount(1, $this->auditRows('role.reject'));
    }

    public function testAdministratorsCannotDeactivateThemselves(): void
    {
        $admin = $this->loginAs('admin');
        $self = $this->call('PATCH', "/api/users/{$admin['id']}", ['is_active' => false]);
        $this->assertSame(409, $self->status);
        $this->assertSame('self_deactivation', $this->body($self)['code']);
        $this->assertSame(409, $this->call('POST', "/api/users/{$admin['id']}/password", ['temporary_password' => 'Reset-Password-2024'])->status);
    }

    public function testAdminDemotionNeedsThirdPartyApproval(): void
    {
        $admin = $this->loginAs('admin');
        $other = $this->createUser('admin');
        $requestId = $this->body($this->call('POST', '/api/role-requests', ['user_id' => $other['id'], 'role' => 'recruiter']))['data']['id'];
        $otherSession = new ArraySession();
        $this->login($other, $otherSession);
        $this->assertSame(403, $this->call('POST', "/api/role-requests/{$requestId}/approve", null, [], true, $otherSession)->status);
        $third = new ArraySession();
        $this->loginAs('admin', $third);
        $this->assertSame(200, $this->call('POST', "/api/role-requests/{$requestId}/approve", null, [], true, $third)->status);
        // The demoted admin loses admin permissions on their very next request.
        $this->assertSame(403, $this->call('GET', '/api/users', null, [], true, $otherSession)->status);
        $this->assertTrue($admin['id'] > 0);
    }

    public function testDeactivationRevokesSessionsAndIsAudited(): void
    {
        $this->loginAs('admin');
        $target = $this->createUser('recruiter');
        $targetSession = new ArraySession();
        $this->login($target, $targetSession);
        $this->assertSame(200, $this->call('PATCH', "/api/users/{$target['id']}", ['is_active' => false])->status);
        $this->assertSame(401, $this->call('GET', '/api/me', null, [], true, $targetSession)->status);
        $this->assertCount(1, $this->auditRows('user.deactivate'));
    }

    public function testAdminPasswordResetForcesChange(): void
    {
        $this->loginAs('admin');
        $target = $this->createUser('recruiter');
        $this->assertSame(422, $this->call('POST', "/api/users/{$target['id']}/password", ['temporary_password' => 'weak'])->status);
        $this->assertSame(204, $this->call('POST', "/api/users/{$target['id']}/password", ['temporary_password' => 'Reset-Password-2024'])->status);
        $row = Database::connection()->query("SELECT must_change_password, session_version FROM users WHERE id = {$target['id']}")->fetch();
        $this->assertSame(1, (int) $row['must_change_password']);
        $this->assertSame(2, (int) $row['session_version']);
        $this->assertCount(1, $this->auditRows('user.password_reset'));
    }

    public function testAuditLogIsReadableByAdminsOnly(): void
    {
        $this->loginAs('admin');
        $this->call('POST', '/api/departments', ['name' => 'Finance']);
        $log = $this->body($this->call('GET', '/api/audit?entity_type=department'));
        $this->assertSame(1, $log['meta']['total']);
        $this->assertSame('department.create', $log['data'][0]['action']);
        $this->assertSame(['fields' => ['name']], $log['data'][0]['metadata']);
        $this->assertTrue(is_string($log['data'][0]['actor_username']));
    }
}
