<?php

namespace Tests\Feature;

use App\Models\AccessGroup;
use App\Models\AccessGroupOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class AccessGroupManagementTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    public function test_an_admin_can_manage_groups_with_atomic_operation_records(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->get(route('access-groups.index'))->assertOk()->assertSee('还没有访问组');
        $this->get(route('access-groups.create'))->assertOk()->assertSee('访问组名称');
        $this->post(route('access-groups.store'), ['name' => '普通共享', 'is_active' => false, 'actor_id' => 999])
            ->assertRedirect();
        $group = AccessGroup::sole();
        $this->assertTrue($group->is_active);
        $this->get(route('access-groups.edit', $group))->assertOk()->assertSee('value="普通共享"', false);
        $this->put(route('access-groups.update', $group), ['name' => '日常共享', 'is_active' => false])
            ->assertRedirect(route('access-groups.edit', $group));
        $this->assertSame('日常共享', $group->fresh()->name);
        $this->assertTrue($group->fresh()->is_active);
        $this->patch(route('access-groups.status', $group), ['is_active' => '0', 'name' => '伪造名称'])
            ->assertRedirect(route('access-groups.edit', $group))->assertSessionHas('status', '访问组已停用。');
        $this->assertFalse($group->fresh()->is_active);
        $this->assertSame('日常共享', $group->fresh()->name);
        $this->get(route('access-groups.index'))->assertOk()->assertSee('日常共享')->assertSee('已停用');
        $this->patch(route('access-groups.status', $group), ['is_active' => '1'])->assertRedirect();
        $this->assertTrue($group->fresh()->is_active);

        $operations = AccessGroupOperation::orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'disabled', 'enabled'], $operations->pluck('action')->all());
        $created = ['name' => '普通共享', 'is_active' => true];
        $updated = ['name' => '日常共享', 'is_active' => true];
        $disabled = [...$updated, 'is_active' => false];
        $this->assertSame([null, $created, $updated, $disabled], $operations->pluck('values_before')->all());
        $this->assertSame([$created, $updated, $disabled, $updated], $operations->pluck('values_after')->all());
        foreach ($operations as $operation) {
            $this->assertSame($admin->id, $operation->actor->id);
            $this->assertSame($group->id, $operation->accessGroup->id);
            $this->assertTrue($operation->created_at->equalTo(now()));
        }
    }

    #[DataProvider('invalidNames')]
    public function test_invalid_names_do_not_change_groups_or_history(mixed $name): void
    {
        $group = AccessGroup::create(['name' => '普通共享', 'is_active' => true]);
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('access-groups.store'), ['name' => $name])->assertSessionHasErrors('name');
        $this->put(route('access-groups.update', $group), ['name' => $name])->assertSessionHasErrors('name');
        $this->assertSame('普通共享', $group->fresh()->name);
        $this->assertDatabaseCount('access_groups', 1);
        $this->assertDatabaseCount('access_group_operations', 0);
    }

    public static function invalidNames(): array
    {
        return [[null], [''], ['   '], [str_repeat('名', 101)], [['组']]];
    }

    #[DataProvider('invalidStatuses')]
    public function test_invalid_statuses_do_not_change_groups_or_history(mixed $status): void
    {
        $group = AccessGroup::create(['name' => '普通共享', 'is_active' => true]);
        $this->signIn(User::factory()->admin()->create());
        $this->patch(route('access-groups.status', $group), ['is_active' => $status])->assertSessionHasErrors('is_active');
        $this->assertTrue($group->fresh()->is_active);
        $this->assertDatabaseCount('access_group_operations', 0);
    }

    public static function invalidStatuses(): array
    {
        return [[null], ['enabled'], [2], [[]]];
    }

    #[DataProvider('restrictedActors')]
    public function test_restricted_actors_cannot_read_or_change_access_groups(string $actor): void
    {
        $group = AccessGroup::create(['name' => '普通共享', 'is_active' => true]);
        if ($actor !== 'guest') {
            $viewer = User::factory()->create([
                'is_admin' => $actor !== 'member', 'is_active' => $actor !== 'inactive',
            ]);
            $this->signIn($viewer);
            if ($actor === 'invalid session') {
                $this->withSession(['auth_version' => $viewer->auth_version - 1]);
            }
            if ($actor === 'member') {
                $this->get(route('usage'))->assertOk()->assertDontSee(route('access-groups.index'));
            }
        }
        foreach ([
            ['get', route('access-groups.index'), []],
            ['get', route('access-groups.create'), []],
            ['post', route('access-groups.store'), ['name' => '未授权组']],
            ['get', route('access-groups.edit', $group), []],
            ['put', route('access-groups.update', $group), ['name' => '未授权改名']],
            ['patch', route('access-groups.status', $group), ['is_active' => false]],
        ] as [$method, $url, $data]) {
            $response = $this->{$method}($url, $data);
            if ($actor === 'member') {
                $response->assertForbidden();
            } else {
                $response->assertRedirect(route('login'));
            }
        }
        $this->assertDatabaseCount('access_groups', 1);
        $this->assertDatabaseCount('access_group_operations', 0);
        $this->assertSame('普通共享', $group->fresh()->name);
        $this->assertTrue($group->fresh()->is_active);
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['member'], ['inactive'], ['invalid session']];
    }

    public function test_noop_changes_do_not_write_history_and_renaming_keeps_a_group_disabled(): void
    {
        $group = AccessGroup::create(['name' => '普通共享', 'is_active' => false]);
        $this->signIn(User::factory()->admin()->create());
        $this->put(route('access-groups.update', $group), ['name' => '普通共享'])->assertRedirect();
        $this->patch(route('access-groups.status', $group), ['is_active' => false])->assertRedirect();
        $this->assertDatabaseCount('access_group_operations', 0);
        $this->put(route('access-groups.update', $group), ['name' => '测试节点', 'is_active' => true])->assertRedirect();
        $this->assertFalse($group->fresh()->is_active);
        $this->assertDatabaseCount('access_group_operations', 1);
        $this->patch(route('access-groups.status', $group), ['is_active' => true])->assertRedirect();
        $this->patch(route('access-groups.status', $group), ['is_active' => true])->assertRedirect();
        $this->assertDatabaseCount('access_group_operations', 2);
    }

    #[DataProvider('mutations')]
    public function test_failed_history_writes_roll_back_the_change(string $mutation): void
    {
        $group = AccessGroup::create(['name' => '普通共享', 'is_active' => true]);
        $this->signIn(User::factory()->admin()->create())->withoutExceptionHandling();
        AccessGroupOperation::creating(fn () => throw new RuntimeException('History unavailable'));
        try {
            match ($mutation) {
                'create' => $this->post(route('access-groups.store'), ['name' => '新组']),
                'update' => $this->put(route('access-groups.update', $group), ['name' => '新名称']),
                'status' => $this->patch(route('access-groups.status', $group), ['is_active' => false]),
            };
            $this->fail('History failure must roll back the mutation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('History unavailable', $exception->getMessage());
        } finally {
            AccessGroupOperation::flushEventListeners();
        }
        $this->assertDatabaseCount('access_groups', 1);
        $this->assertDatabaseCount('access_group_operations', 0);
        $this->assertSame('普通共享', $group->fresh()->name);
        $this->assertTrue($group->fresh()->is_active);
    }

    public static function mutations(): array
    {
        return [['create'], ['update'], ['status']];
    }

    public function test_groups_with_history_cannot_be_deleted_from_http_or_the_database(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('access-groups.store'), ['name' => '普通共享'])->assertRedirect();
        $group = AccessGroup::sole();
        $this->delete(route('access-groups.update', $group))->assertStatus(405);
        $this->assertForeignKeyRestriction($this->assertDatabaseRestricts(fn () => $group->delete(), 'Referenced groups must be retained.'));
        $this->assertDatabaseCount('access_groups', 1);
        $this->assertDatabaseCount('access_group_operations', 1);
    }

    public function test_groups_are_paginated_names_are_escaped_and_missing_groups_return_404(): void
    {
        $this->signIn(User::factory()->admin()->create());
        for ($index = 0; $index < 16; $index++) {
            AccessGroup::create(['name' => '分组 '.$index, 'is_active' => true]);
        }
        $this->post(route('access-groups.store'), ['name' => '<script>alert(1)</script>'])->assertRedirect();
        $this->get(route('access-groups.index'))->assertOk()->assertSee('下一页')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get(route('access-groups.index', ['page' => 2]))->assertOk()->assertSee('上一页')
            ->assertViewHas('accessGroups', fn ($groups) => $groups->count() === 2);
        $this->get(route('access-groups.edit', ['accessGroup' => 99999]))->assertNotFound();
        $this->put(route('access-groups.update', ['accessGroup' => 99999]), ['name' => '不存在'])->assertNotFound();
        $this->patch(route('access-groups.status', ['accessGroup' => 99999]), ['is_active' => false])->assertNotFound();
    }
}
