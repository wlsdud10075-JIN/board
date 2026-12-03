<?php

namespace Tests\Feature;

use App\Exceptions\ViewerReadOnlyException;
use App\Models\BoardAuditLog;
use App\Models\Claim;
use App\Models\PurchaseListing;
use App\Models\User;
use App\Models\WorkJournal;
use App\Services\BizmAlimtalkService;
use App\Services\CarErpReadService;
use App\Support\AlimtalkRecipients;
use App\Support\ViewerGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 👁️ 뷰어(읽기 전용) 계정 (Jin 2026-12-03, car-erp `ViewerAccountTest` 미러) — 최고관리자와 같은 메뉴, 쓰기 · 발송 · 결재 · 엑셀 불가.
 * ⚠️ 뷰어로 로그인한 뒤에는 이 테스트도 DB 에 못 쓴다 — 준비 데이터는 actingAs 전에 만든다.
 */
class ViewerAccountTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function mk(string $name, string $permission = 'admin', array $extra = [], string $role = 'manager'): User
    {
        $u = User::create(array_merge([
            'name' => $name, 'email' => 'v'.(++$this->seq).'@t.test', 'password' => 'password',
            'role' => $role, 'permission' => $permission, 'is_active' => true, 'email_verified_at' => now(),
        ], $extra));
        if (isset($extra['is_viewer'])) {
            $u->is_viewer = $extra['is_viewer'];
            $u->save();
        }

        return $u;
    }

    private function viewer(array $extra = []): User
    {
        return $this->mk('사외이사', 'admin', $extra + ['is_viewer' => true]);
    }

    public function test_flag_only_counts_on_top_manager_accounts(): void
    {
        $this->assertTrue($this->viewer()->isViewer());
        $this->assertFalse($this->mk('업무관리자', 'manager', ['is_viewer' => true])->isViewer());
        $this->assertFalse($this->mk('최고관리자', 'admin')->isViewer());
    }

    public function test_viewer_opens_every_screen_of_a_top_manager_without_writing(): void
    {
        $v = $this->viewer();
        $this->actingAs($v);
        $before = DB::table('board_audit_logs')->where('action', '!=', 'assistant_query')->count();

        // 클레임 화면은 기능설정에서 지정된 담당자만 연다(최고관리자도 지정 없이는 403) — 여기선 뺀다.
        foreach (['today', 'listings', 'forwarding', 'verdicts', 'inspection', 'auction', 'portal', 'manage', 'users', 'audit',
            'work-journal.approvals', 'transport.companies', 'guides.index', 'settings.profile', 'settings.password'] as $route) {
            $r = $this->get(route($route));
            $this->assertSame(200, $r->status(), $route.': '.mb_substr(strip_tags((string) $r->getContent()), 0, 300));
            $r->assertSee(__('common.viewer_badge'), false);
        }
        $this->assertSame($before, DB::table('board_audit_logs')->where('action', '!=', 'assistant_query')->count());
    }

    public function test_banner_is_not_shown_to_a_normal_top_manager(): void
    {
        $this->actingAs($this->mk('최고관리자'))->get(route('today'))->assertOk()->assertDontSee(__('common.viewer_badge'));
    }

    public function test_save_named_actions_stop_before_running(): void
    {
        $v = $this->viewer();
        $this->actingAs($v);
        Volt::test('users.index')->call('openCreate')
            ->set('name', '새사람')->set('email', 'new@t.test')->set('password', 'secret12')
            ->call('save')->assertDispatched('viewer-blocked');
        $this->assertDatabaseMissing('users', ['email' => 'new@t.test']);
    }

    public function test_writes_with_other_names_are_caught_by_the_db_guard(): void
    {
        $sales = $this->mk('김영업', 'user', [], 'sales');
        $v = $this->viewer();
        $this->actingAs($v);
        Volt::test('users.index')->call('toggleActive', $sales->id)->assertDispatched('viewer-blocked');
        $this->assertTrue($sales->fresh()->is_active);
    }

    public function test_db_guard_allows_only_own_login_columns_and_audit_rows(): void
    {
        $other = $this->mk('다른사람', 'user', [], 'sales');
        $v = $this->viewer();
        $this->actingAs($v);

        $v->update(['password' => 'newpass12', 'locale' => 'en']);   // 본인 비밀번호 · 언어 = 허용
        $this->assertSame('en', $v->fresh()->locale);
        BoardAuditLog::create(['user_id' => $v->id, 'action' => 'x_test', 'field' => 'x_test']);   // 기록 = 허용

        foreach ([
            fn () => $other->update(['locale' => 'en']),                 // 남의 행
            fn () => $v->update(['name' => '이름바꿈']),                   // 본인이라도 다른 칸
            fn () => PurchaseListing::query()->where('id', '>', 0)->update(['status' => 'draft']),   // bulk
            fn () => DB::table('settings')->insert(['key' => 'k', 'value' => 'v']),
        ] as $write) {
            try {
                $write();
                $this->fail('write was not blocked');
            } catch (ViewerReadOnlyException) {
                $this->addToAssertionCount(1);
            }
        }
        Auth::logout();
        $this->assertSame('다른사람', $other->fresh()->name);
        $this->assertSame('ko', $other->fresh()->locale);
    }

    public function test_requests_upload_push_and_excel_are_refused_but_logout_and_locale_pass(): void
    {
        $writer = $this->mk('김영업', 'user', [], 'sales');
        $journal = WorkJournal::create(['user_id' => $writer->id, 'date' => '2026-12-01', 'status' => 'submitted', 'submitted_at' => now()]);
        $admin = $this->mk('최고관리자');
        $v = $this->viewer();

        $this->actingAs($admin)->get(route('work-journal.excel', $journal))->assertOk();   // 대조 — 같은 등급은 받는다
        $this->actingAs($v)->get(route('work-journal.excel', $journal))->assertForbidden();
        $this->actingAs($v)->post(route('push.subscribe'), ['endpoint' => 'https://x'])->assertForbidden();
        $this->actingAs($v)->post(route('locale.update'), ['locale' => 'en'])->assertRedirect();
        $this->actingAs($v)->post(route('logout'))->assertRedirect();
    }

    public function test_external_writes_are_refused_at_the_service_entrance(): void
    {
        $this->actingAs($this->viewer());
        $this->expectException(ViewerReadOnlyException::class);
        app(CarErpReadService::class)->sendClaim('a@b.c', ['x' => 1]);
    }

    public function test_alimtalk_is_refused_at_the_service_entrance(): void
    {
        $this->actingAs($this->viewer());
        $this->expectException(ViewerReadOnlyException::class);
        app(BizmAlimtalkService::class)->send('board_claim_decision', '01012345678');
    }

    public function test_portal_document_download_is_allowed_and_logged(): void
    {
        $v = $this->viewer();
        $this->actingAs($v);
        Volt::test('portal.index')->call('downloadDocs', [101], 'roro', 'sales_contract')->assertNotDispatched('viewer-blocked');
        $this->assertDatabaseHas('board_audit_logs', ['user_id' => $v->id, 'action' => 'erp_document_download']);
    }

    public function test_viewer_is_left_out_of_approval_lines_and_notifications(): void
    {
        $v = $this->viewer(['approval_title' => '대표', 'phone' => '010-1111-2222']);
        $ceo = $this->mk('대표님', 'admin', ['approval_title' => '대표', 'phone' => '010-3333-4444']);

        $this->assertSame($ceo->id, Claim::lineCandidates()['대표']?->id);
        $this->assertFalse($v->isJournalApprover());
        $groupQuery = (new \ReflectionClass(AlimtalkRecipients::class))->getMethod('groupQuery');
        $ids = $groupQuery->invoke(null, 'admin')->pluck('id')->all();
        $this->assertContains($ceo->id, $ids);
        $this->assertNotContains($v->id, $ids);
    }

    public function test_only_super_switches_the_flag_and_it_clears_the_approval_title(): void
    {
        $super = $this->mk('시스템관리자', 'super');
        $target = $this->mk('사외이사', 'admin', ['approval_title' => '상무']);

        $this->actingAs($super);
        Volt::test('users.index')->call('openEdit', $target->id)->set('is_viewer', true)->call('save')->assertHasNoErrors();
        $target->refresh();
        $this->assertTrue($target->isViewer());
        $this->assertNull($target->approval_title);
        $this->assertTrue(BoardAuditLog::where('action', 'user_permission')->where('new_value', 'like', '%"is_viewer":true%')->exists());

        // 최고관리자가 저장해도 표시는 그대로(바꿀 권한 없음)
        $admin = $this->mk('부장', 'admin');
        $this->actingAs($admin);
        Volt::test('users.index')->call('openEdit', $target->id)->set('is_viewer', false)->call('save');
        $this->assertTrue($target->fresh()->isViewer());

        // 최고관리자가 아니게 되면 꺼진다
        $this->actingAs($super);
        Volt::test('users.index')->call('openEdit', $target->id)->set('tier', 'manager')->call('save');
        $this->assertFalse((bool) $target->fresh()->is_viewer);
    }

    public function test_mutating_prefix_matching(): void
    {
        foreach (['save', 'saveAmount', 'sendBundle', 'conclude', 'dismiss', 'requestBalance', 'addRow', 'selfApprove', 'cancelBl'] as $m) {
            $this->assertTrue(ViewerGuard::isMutatingCall($m), $m);
        }
        foreach (['openEdit', 'closeDrawer', 'setTab', 'pickPerm', 'reload', 'downloadDocs', 'searchNow', 'toggleGroup', 'updatePassword', 'added'] as $m) {
            $this->assertFalse(ViewerGuard::isMutatingCall($m), $m);
        }
    }
}
