<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\IntegrationTestCase;

final class CrudAndRbacTest extends IntegrationTestCase
{
    public function testDepartmentLifecycleIsAudited(): void
    {
        $this->loginAs('admin');
        $created = $this->call('POST', '/api/departments', ['name' => ' Engineering ', 'description' => 'Builds things']);
        $this->assertSame(201, $created->status, $created->body);
        $id = $this->body($created)['data']['id'];
        $this->assertSame('Engineering', $this->body($created)['data']['name']);

        $updated = $this->call('PATCH', "/api/departments/{$id}", ['description' => 'Builds and runs things']);
        $this->assertSame('Builds and runs things', $this->body($updated)['data']['description']);
        $this->call('PATCH', "/api/departments/{$id}", ['description' => 'Builds and runs things']); // no-op: no audit

        $this->assertSame(204, $this->call('DELETE', "/api/departments/{$id}")->status);
        $this->assertSame(404, $this->call('GET', "/api/departments/{$id}")->status);

        $create = $this->auditRows('department.create');
        $this->assertCount(1, $create);
        $this->assertSame(['fields' => ['name', 'description']], json_decode($create[0]['metadata'], true));
        $update = $this->auditRows('department.update');
        $this->assertCount(1, $update);
        $this->assertSame(['fields' => ['description']], json_decode($update[0]['metadata'], true));
        $this->assertCount(1, $this->auditRows('department.delete'));
        $this->assertSame('203.0.113.10', $create[0]['ip']);
        $this->assertTrue($create[0]['request_id'] !== null);
    }

    public function testValidationAndUnknownFields(): void
    {
        $this->loginAs('admin');
        $missing = $this->call('POST', '/api/departments', ['description' => 'x']);
        $this->assertSame(422, $missing->status);
        $this->assertSame('name', $this->body($missing)['details']['field']);
        $unknown = $this->call('POST', '/api/departments', ['name' => 'X', 'id' => 99]);
        $this->assertSame('Unknown field: id', $this->body($unknown)['error']);
        $empty = $this->call('PATCH', '/api/departments/1', []);
        $this->assertSame(422, $empty->status);
    }

    public function testDuplicateAndInUseConflicts(): void
    {
        $this->loginAs('admin');
        $this->call('POST', '/api/departments', ['name' => 'Sales']);
        $dup = $this->call('POST', '/api/departments', ['name' => 'Sales']);
        $this->assertSame(409, $dup->status);
        $this->assertSame('duplicate', $this->body($dup)['code']);

        $deptId = $this->createDepartment('Ops');
        $this->createPosition($deptId);
        $inUse = $this->call('DELETE', "/api/departments/{$deptId}");
        $this->assertSame(409, $inUse->status);
        $this->assertSame('in_use', $this->body($inUse)['code']);
        $this->assertCount(0, $this->auditRows('department.delete'), 'Failed mutations are not audited');
    }

    public function testPositionsCrudFiltersAndValidation(): void
    {
        $this->loginAs('recruiter');
        $deptId = $this->createDepartment();
        $bad = $this->call('POST', '/api/positions', ['department_id' => 999, 'title' => 'Ghost']);
        $this->assertSame(422, $bad->status);
        $this->assertSame('invalid_reference', $this->body($bad)['code']);

        $created = $this->call('POST', '/api/positions', ['department_id' => $deptId, 'title' => 'Backend Engineer', 'status' => 'open', 'headcount' => 2]);
        $this->assertSame(201, $created->status, $created->body);
        $this->assertSame('Engineering', $this->body($created)['data']['department_name']);
        $this->call('POST', '/api/positions', ['department_id' => $deptId, 'title' => 'Designer']);

        $open = $this->body($this->call('GET', '/api/positions?status=open'));
        $this->assertSame(1, $open['meta']['total']);
        $search = $this->body($this->call('GET', '/api/positions?q=design'));
        $this->assertSame('Designer', $search['data'][0]['title']);
        $this->assertSame('draft', $search['data'][0]['status']);
        $this->assertSame(422, $this->call('GET', '/api/positions?status=bogus')->status);
        $this->assertSame(422, $this->call('PATCH', '/api/positions/' . $this->body($created)['data']['id'], ['status' => null])->status);
        $this->assertCount(2, $this->auditRows('position.create'));
    }

    public function testLikeWildcardsAreEscaped(): void
    {
        $this->loginAs('admin');
        $this->createDepartment('Alpha');
        $this->createDepartment('100% Remote');
        $result = $this->body($this->call('GET', '/api/departments?q=%25'));
        $this->assertSame(1, $result['meta']['total']);
        $this->assertSame('100% Remote', $result['data'][0]['name']);
    }

    public function testPaginationMeta(): void
    {
        $this->loginAs('admin');
        foreach (['A', 'B', 'C'] as $name) {
            $this->createDepartment($name);
        }
        $page = $this->body($this->call('GET', '/api/departments?limit=2&offset=2'));
        $this->assertSame(['total' => 3, 'limit' => 2, 'offset' => 2], $page['meta']);
        $this->assertCount(1, $page['data']);
    }

    public function testTemplatesCrudIsAudited(): void
    {
        $this->loginAs('recruiter');
        $created = $this->call('POST', '/api/templates', ['name' => 'Offer', 'category' => 'offer', 'subject' => 'Your offer', 'body' => 'Hello']);
        $this->assertSame(201, $created->status, $created->body);
        $id = $this->body($created)['data']['id'];
        $this->call('PATCH', "/api/templates/{$id}", ['body' => 'Hello again']);
        $this->call('DELETE', "/api/templates/{$id}");
        $this->assertCount(1, $this->auditRows('template.create'));
        $this->assertCount(1, $this->auditRows('template.update'));
        $this->assertCount(1, $this->auditRows('template.delete'));
    }

    public function testRoleBasedAccessIsEnforcedServerSide(): void
    {
        $this->loginAs('recruiter');
        $this->assertSame(403, $this->call('POST', '/api/departments', ['name' => 'Nope'])->status);
        $this->assertSame(403, $this->call('GET', '/api/users')->status);
        $this->assertSame(403, $this->call('GET', '/api/audit')->status);

        $viewer = new \App\Core\ArraySession();
        $this->loginAs('viewer', $viewer);
        $this->assertSame(403, $this->call('GET', '/api/candidates', null, [], true, $viewer)->status);
        $this->assertSame(200, $this->call('GET', '/api/positions', null, [], true, $viewer)->status);
        $this->assertSame(200, $this->call('GET', '/api/reports/pipeline', null, [], true, $viewer)->status);
        $this->assertSame(403, $this->call('POST', '/api/templates', ['name' => 'x', 'body' => 'y'], [], true, $viewer)->status);
        $this->assertSame(401, $this->call('GET', '/api/positions', null, [], true, new \App\Core\ArraySession())->status);
    }

    public function testMutationsWithoutCsrfAreRejected(): void
    {
        $this->loginAs('admin');
        $response = $this->call('POST', '/api/departments', ['name' => 'X'], [], false);
        $this->assertSame(403, $response->status);
        $this->assertSame(0, (int) \App\Core\Database::connection()->query('SELECT COUNT(*) FROM departments')->fetchColumn());
    }
}
