<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class AnnouncementManagementTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    private const array CONTENT = ['title' => '使用提醒', 'body' => "第一行\n第二行"];

    public function test_an_admin_can_create_edit_publish_withdraw_and_republish_with_history(): void
    {
        $this->travelTo(now()->startOfSecond());
        $initialTime = now()->toJSON();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->get(route('announcements.index'))->assertOk()->assertSee('还没有公告');
        $this->get(route('announcements.create'))->assertOk()->assertSee('保存为草稿');
        $this->post(route('announcements.store'), [
            ...self::CONTENT, 'is_published' => true, 'published_at' => '2000-01-01', 'actor_id' => 999,
        ])->assertRedirect()->assertSessionHas('status', '公告已保存为草稿。');
        $announcement = Announcement::sole();
        $this->assertFalse($announcement->is_published);
        $this->assertNull($announcement->published_at);
        $this->get(route('announcements.edit', $announcement))->assertOk()->assertSee('发布公告');

        $edited = ['title' => '日常使用提醒', 'body' => "更新第一行\n更新第二行"];
        $this->put(route('announcements.update', $announcement), [...$edited, 'is_published' => true])
            ->assertRedirect(route('announcements.edit', $announcement));
        $this->assertFalse($announcement->fresh()->is_published);
        $this->patch(route('announcements.publication', $announcement), [
            'is_published' => '1', 'title' => '伪造标题', 'body' => '伪造正文',
        ])->assertRedirect(route('announcements.edit', $announcement));
        $this->assertTrue($announcement->fresh()->is_published);
        $this->assertSame($edited['title'], $announcement->fresh()->title);
        $this->assertSame($initialTime, $announcement->fresh()->published_at->toJSON());
        $this->get(route('announcements.index'))->assertOk()->assertSee('已发布')->assertSee($edited['body']);
        $this->patch(route('announcements.publication', $announcement), ['is_published' => '0'])
            ->assertRedirect()->assertSessionHas('status', '公告已撤回，成员不再可见。');
        $this->assertFalse($announcement->fresh()->is_published);
        $this->assertSame($initialTime, $announcement->fresh()->published_at->toJSON());
        $this->travel(1)->hours();
        $this->patch(route('announcements.publication', $announcement), ['is_published' => true])->assertRedirect();
        $this->assertSame(now()->toJSON(), $announcement->fresh()->published_at->toJSON());

        $created = [...self::CONTENT, 'is_published' => false, 'published_at' => null];
        $updated = [...$edited, 'is_published' => false, 'published_at' => null];
        $published = [...$edited, 'is_published' => true, 'published_at' => $initialTime];
        $withdrawn = [...$published, 'is_published' => false];
        $republished = [...$published, 'published_at' => now()->toJSON()];
        $operations = AnnouncementOperation::orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'published', 'unpublished', 'published'], $operations->pluck('action')->all());
        $this->assertSame([null, $created, $updated, $published, $withdrawn], $operations->pluck('values_before')->all());
        $this->assertSame([$created, $updated, $published, $withdrawn, $republished], $operations->pluck('values_after')->all());
        $this->assertSame(
            [$initialTime, $initialTime, $initialTime, $initialTime, now()->toJSON()],
            $operations->map(fn ($operation) => $operation->created_at->toJSON())->all()
        );
        foreach ($operations as $operation) {
            $this->assertSame($admin->id, $operation->actor->id);
            $this->assertSame($announcement->id, $operation->announcement->id);
        }
    }

    public function test_members_only_read_published_announcements_and_cannot_manage_them(): void
    {
        $draft = Announcement::create([...self::CONTENT, 'title' => '私有草稿', 'body' => '私有正文']);
        $published = Announcement::create([
            ...self::CONTENT, 'title' => '已公开公告', 'is_published' => true, 'published_at' => now(),
        ]);
        $member = User::factory()->create();
        $this->signIn($member);
        $this->get(route('announcements.index'))->assertOk()->assertSee('已公开公告')->assertSee(self::CONTENT['body'])
            ->assertDontSee('私有草稿')->assertDontSee('私有正文')->assertDontSee('新建公告')
            ->assertDontSee(route('announcements.edit', $published))
            ->assertViewHas('announcements', fn ($items) => $items->total() === 1);
        $this->get(route('usage'))->assertOk()->assertSee(route('announcements.index'));
        foreach ([
            ['get', route('announcements.create'), []],
            ['post', route('announcements.store'), self::CONTENT],
            ['get', route('announcements.edit', $draft), []],
            ['get', route('announcements.edit', $published), []],
            ['put', route('announcements.update', $published), ['title' => '越权标题', 'body' => '越权正文']],
            ['patch', route('announcements.publication', $draft), ['is_published' => true]],
            ['patch', route('announcements.publication', $published), ['is_published' => false]],
        ] as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertForbidden();
        }
        $this->assertDatabaseCount('announcement_operations', 0);
        $this->assertFalse($draft->fresh()->is_published);
        $this->assertTrue($published->fresh()->is_published);
        $this->assertSame('已公开公告', $published->fresh()->title);

        $this->signIn(User::factory()->admin()->create());
        $this->patch(route('announcements.publication', $published), ['is_published' => false])->assertRedirect();
        $this->signIn($member);
        $this->get(route('announcements.index'))->assertOk()->assertSee('暂无已发布公告')
            ->assertDontSee('私有正文')->assertDontSee('已公开公告')->assertDontSee(self::CONTENT['body'])
            ->assertViewHas('announcements', fn ($items) => $items->total() === 0);
    }

    #[DataProvider('invalidContent')]
    public function test_invalid_content_does_not_change_announcements_or_history(string $field, mixed $value): void
    {
        $announcement = Announcement::create(self::CONTENT);
        $this->signIn(User::factory()->admin()->create());
        $data = [...self::CONTENT, $field => $value];
        $this->from(route('announcements.create'))->post(route('announcements.store'), $data)->assertSessionHasErrors($field);
        $this->get(route('announcements.create'))->assertOk();
        $this->put(route('announcements.update', $announcement), $data)->assertSessionHasErrors($field);
        $this->assertSame(self::CONTENT, $announcement->fresh()->only(['title', 'body']));
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('announcement_operations', 0);
    }

    public static function invalidContent(): array
    {
        return [
            ['title', null], ['title', ''], ['title', '   '], ['title', str_repeat('题', 121)], ['title', ['标题']],
            ['body', null], ['body', ''], ['body', " \n\t "], ['body', "\u{3000}\u{00A0}"],
            ['body', str_repeat('文', 10001)], ['body', ['正文']],
        ];
    }

    public function test_content_at_the_character_limits_is_accepted_and_outer_whitespace_is_trimmed(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $data = ['title' => str_repeat('题', 120), 'body' => str_repeat('文', 10000)];
        $this->post(route('announcements.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $announcement = Announcement::sole();
        $this->assertSame($data, $announcement->only(['title', 'body']));
        $this->put(route('announcements.update', $announcement), ['title' => '  使用提醒  ', 'body' => " \n第一行\n第二行\n "])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(self::CONTENT, $announcement->fresh()->only(['title', 'body']));
    }

    #[DataProvider('invalidStatuses')]
    public function test_invalid_publication_states_do_not_publish_or_write_history(mixed $status): void
    {
        $announcement = Announcement::create(self::CONTENT);
        $this->signIn(User::factory()->admin()->create());
        $this->patch(route('announcements.publication', $announcement), ['is_published' => $status])
            ->assertSessionHasErrors('is_published');
        $this->assertFalse($announcement->fresh()->is_published);
        $this->assertNull($announcement->fresh()->published_at);
        $this->assertDatabaseCount('announcement_operations', 0);
    }

    public static function invalidStatuses(): array
    {
        return [[null], ['published'], [2], [[]]];
    }

    #[DataProvider('restrictedActors')]
    public function test_account_restrictions_apply_to_reading_and_managing_announcements(string $actor): void
    {
        $announcement = Announcement::create(self::CONTENT);
        if ($actor !== 'guest') {
            $viewer = User::factory()->admin()->create(['is_active' => $actor !== 'inactive']);
            $this->signIn($viewer);
            if ($actor === 'invalid session') {
                $this->withSession(['auth_version' => $viewer->auth_version - 1]);
            }
        }
        foreach ([
            ['get', route('announcements.index'), []],
            ['get', route('announcements.create'), []],
            ['post', route('announcements.store'), self::CONTENT],
            ['get', route('announcements.edit', $announcement), []],
            ['put', route('announcements.update', $announcement), self::CONTENT],
            ['patch', route('announcements.publication', $announcement), ['is_published' => true]],
        ] as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect(route('login'));
        }
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('announcement_operations', 0);
        $this->assertFalse($announcement->fresh()->is_published);
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['inactive'], ['invalid session']];
    }

    public function test_noop_writes_do_not_add_history_and_editing_published_content_keeps_its_publication_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $announcement = Announcement::create(self::CONTENT);
        $this->signIn(User::factory()->admin()->create());
        $this->put(route('announcements.update', $announcement), self::CONTENT)->assertRedirect();
        $this->patch(route('announcements.publication', $announcement), ['is_published' => false])->assertRedirect();
        $this->assertDatabaseCount('announcement_operations', 0);
        $this->patch(route('announcements.publication', $announcement), ['is_published' => true])->assertRedirect();
        $publishedAt = $announcement->fresh()->published_at->toJSON();
        $this->travel(1)->hours();
        $this->patch(route('announcements.publication', $announcement), ['is_published' => true])->assertRedirect();
        $this->assertDatabaseCount('announcement_operations', 1);
        $this->put(route('announcements.update', $announcement), [
            ...self::CONTENT, 'body' => '修改正文', 'is_published' => false, 'published_at' => null,
        ])->assertRedirect();
        $this->assertTrue($announcement->fresh()->is_published);
        $this->assertSame($publishedAt, $announcement->fresh()->published_at->toJSON());
        $this->assertDatabaseCount('announcement_operations', 2);
        $this->signIn(User::factory()->create());
        $this->get(route('announcements.index'))->assertOk()->assertSee('修改正文')->assertDontSee(self::CONTENT['body']);
    }

    #[DataProvider('mutations')]
    public function test_failed_operation_records_roll_back_content_and_publication_changes(string $mutation): void
    {
        $announcement = Announcement::create(self::CONTENT);
        $this->signIn(User::factory()->admin()->create())->withoutExceptionHandling();
        AnnouncementOperation::creating(fn () => throw new RuntimeException('History unavailable'));
        try {
            match ($mutation) {
                'create' => $this->post(route('announcements.store'), self::CONTENT),
                'update' => $this->put(route('announcements.update', $announcement), [...self::CONTENT, 'body' => '不应保存']),
                'publication' => $this->patch(route('announcements.publication', $announcement), ['is_published' => true]),
            };
            $this->fail('History failure must roll back the mutation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('History unavailable', $exception->getMessage());
        } finally {
            AnnouncementOperation::flushEventListeners();
        }
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('announcement_operations', 0);
        $this->assertSame(self::CONTENT, $announcement->fresh()->only(['title', 'body']));
        $this->assertFalse($announcement->fresh()->is_published);
        $this->assertNull($announcement->fresh()->published_at);
    }

    public static function mutations(): array
    {
        return [['create'], ['update'], ['publication']];
    }

    public function test_member_pagination_only_counts_published_entries_and_orders_by_publication_time(): void
    {
        for ($index = 0; $index < 12; $index++) {
            Announcement::create([
                ...self::CONTENT, 'title' => '已发布 '.$index, 'is_published' => true, 'published_at' => now()->subMinutes($index),
            ]);
            Announcement::create([...self::CONTENT, 'title' => '仅管理员草稿 '.$index]);
        }
        $member = User::factory()->create();
        $this->signIn($member);
        $this->get(route('announcements.index'))->assertOk()->assertSee('下一页')->assertDontSee('仅管理员草稿')
            ->assertViewHas('announcements', fn ($items) => $items->total() === 12 && $items->count() === 10 && $items->first()->title === '已发布 0');
        $this->get(route('announcements.index', ['page' => 2]))->assertOk()->assertSee('上一页')->assertDontSee('仅管理员草稿')
            ->assertViewHas('announcements', fn ($items) => $items->total() === 12 && $items->count() === 2);
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('announcements.index'))->assertOk()->assertSee('仅管理员草稿 11')
            ->assertViewHas('announcements', fn ($items) => $items->total() === 24 && $items->first()->title === '仅管理员草稿 11');
    }

    public function test_content_is_escaped_in_reading_and_editing_views_and_missing_announcements_return_404(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $data = ['title' => '<script>alert(1)</script>', 'body' => "</textarea><script>alert(2)</script>\n第二行 & <b>纯文本</b>"];
        $this->post(route('announcements.store'), $data)->assertRedirect();
        $announcement = Announcement::sole();
        foreach ([route('announcements.index'), route('announcements.edit', $announcement)] as $url) {
            $this->get($url)->assertOk()->assertSee(e($data['title']), false)->assertSee(e($data['body']), false)
                ->assertDontSee($data['title'], false)->assertDontSee('</textarea><script>', false);
        }
        $this->patch(route('announcements.publication', $announcement), ['is_published' => true])->assertRedirect();
        $this->signIn(User::factory()->create());
        $this->get(route('announcements.index'))->assertOk()->assertSee(e($data['body']), false)->assertDontSee('<script>alert(2)</script>', false);
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('announcements.edit', ['announcement' => 99999]))->assertNotFound();
        $this->put(route('announcements.update', ['announcement' => 99999]), self::CONTENT)->assertNotFound();
        $this->patch(route('announcements.publication', ['announcement' => 99999]), ['is_published' => true])->assertNotFound();
    }

    public function test_announcements_and_actors_with_history_cannot_be_hard_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->post(route('announcements.store'), self::CONTENT)->assertRedirect();
        $announcement = Announcement::sole();
        $this->delete(route('announcements.update', $announcement))->assertStatus(405);
        foreach ([$announcement, $admin] as $model) {
            $this->assertForeignKeyRestriction($this->assertDatabaseRestricts(fn () => $model->delete(), 'History references must be retained.'));
        }
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('announcement_operations', 1);
        $this->assertModelExists($admin);
    }
}
