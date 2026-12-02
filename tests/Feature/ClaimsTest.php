<?php

namespace Tests\Feature;

use App\Models\AlimtalkLog;
use App\Models\BoardAuditLog;
use App\Models\Claim;
use App\Models\ClaimFile;
use App\Models\Setting;
use App\Models\User;
use App\Services\CarErpReadService;
use App\Services\ClaimService;
use App\Support\AlimtalkConfig;
use App\Support\AlimtalkRecipients;
use App\Support\AlimtalkTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 클레임 탭 1차(2026-11-10 Jin, 정본 = meetings/plan-claims-2026-11.md) — 접수 → 담당자 → 대표 서명 링크 → 결과 → 종결.
 * ERP 는 Http::fake(by-buyer·sales·settlements), BizM 도 Http::fake — 외부 호출 0.
 */
class ClaimsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    /** 클레임 ERP 미러 가짜 응답 — 테스트마다 바꾼다(fakeErp 의 `*` 보다 먼저 매칭되게 같은 fake 안에 둔다). */
    private ?array $claimMirror = null;

    private const BIZM = 'https://alimtalk-api.bizmsg.kr/v2/sender/send';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['board.photo_disk' => 'public', 'services.car_erp.base_url' => 'https://carerp.test', 'services.car_erp.read_hmac_secret' => 'rs']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mk(string $name, string $role = 'sales', string $permission = 'user', array $extra = []): User
    {
        return User::create(array_merge([
            'name' => $name, 'email' => 'u'.(++$this->seq).'@t.test', 'password' => 'password',
            'role' => $role, 'permission' => $permission, 'is_active' => true, 'email_verified_at' => now(),
        ], $extra));
    }

    private function handler(): User
    {
        $h = $this->mk('담당자', 'manager');
        Setting::updateOrCreate(['key' => 'claim_handler_user_ids'], ['value' => (string) $h->id, 'type' => 'string']);

        return $h;
    }

    private function ceo(string $phone = '010-1111-2222'): User
    {
        return $this->mk('홍대표', 'manager', 'admin', ['approval_title' => '대표', 'phone' => $phone]);
    }

    private function fakeErp(): void
    {
        Http::fake([
            self::BIZM => Http::response([['code' => 'success', 'data' => ['msgid' => 'WEB1'], 'message' => 'K000']], 200),
            '*/by-buyer*' => Http::response(['data' => [['buyer_id' => 7, 'buyer' => 'Arif', 'vehicle_count' => 12]]], 200),
            '*/sales*' => Http::response(['data' => [
                ['vehicle_id' => 55, 'vehicle_number' => '12가3456', 'vin' => 'VIN55', 'brand' => 'Audi', 'model_type' => 'A6', 'buyer' => 'Arif', 'sale_price' => 12000, 'currency' => 'EUR', 'sale_date' => now()->subMonths(2)->format('Y-m-d'), 'eta_date' => now()->subDays(5)->format('Y-m-d')],
                ['vehicle_id' => 56, 'vehicle_number' => '34나5678', 'buyer' => 'Arif', 'sale_price' => 9000, 'currency' => 'EUR', 'sale_date' => now()->subMonths(20)->format('Y-m-d')],
                ['vehicle_id' => 57, 'vehicle_number' => '56다0000', 'buyer' => 'Other', 'sale_price' => 1, 'currency' => 'USD', 'sale_date' => now()->format('Y-m-d')],
            ]], 200),
            '*/buyers/7/credit*' => Http::response(['data' => ['buyer_id' => 7, 'credit_grade' => 'B', 'credit_score' => 72, 'credit_available' => true]], 200),
            '*/api/internal/board/claims*' => fn () => Http::response($this->claimMirror['body'] ?? ['erp_claim_id' => 41, 'status' => 'created'], $this->claimMirror['status'] ?? 201),
            '*/settlements*' => Http::response(['data' => [['vehicle_id' => 55, 'vehicle_number' => '12가3456', 'margin_rate' => 0.0347, 'status' => 'paid']]], 200),
            '*' => Http::response(['data' => []], 200),
        ]);
    }

    private function row(): array
    {
        // sale_price 99999 = 브라우저가 조작한 값 — 스냅샷은 ERP 행(12000)으로 덮어써야 한다.
        return ['vehicle_id' => 55, 'vehicle_number' => '12가3456', 'vin' => 'VIN55', 'brand' => 'Audi', 'model_type' => 'A6', 'buyer' => 'Arif', 'buyer_id' => 7,
            'sale_price' => 99999, 'currency' => 'EUR', 'sale_date' => now()->subMonths(2)->format('Y-m-d'), 'eta_date' => now()->subDays(5)->format('Y-m-d')];
    }

    /** 영업이 포털 드로어로 접수(필수 5종 전부). */
    private function intake(User $sales, ?User $actor = null, array $over = []): Claim
    {
        $this->actingAs($actor ?? $sales);
        $t = Volt::test('claims.intake')->call('openFor', $this->row(), $sales->id)
            ->set('arrived_at', $over['arrived_at'] ?? now()->subDays(3)->format('Y-m-d'))
            ->set('received_km', '123456')->set('content', '엔진 소음 · 바이어 정비소 점검')
            ->set('odometer', [UploadedFile::fake()->image('odo.jpg')])
            ->set('damage', [UploadedFile::fake()->image('dmg.jpg'), UploadedFile::fake()->create('dmg.mp4', 100, 'video/mp4')])
            ->set('invoice', [UploadedFile::fake()->create('inv.pdf', 10, 'application/pdf')])
            ->call('save')->assertHasNoErrors();

        return Claim::latest('id')->firstOrFail();
    }

    // ── 접수 ──

    /** ERP 가 Proforma Invoice(xlsx)를 주는 가짜 — fakeErp 보다 먼저 걸어야 그 주소가 이쪽으로 온다. */
    private function fakeProforma(int $status = 200, mixed $body = "PK\x03\x04demo-xlsx"): void
    {
        Http::fake(['*/documents/invoice*' => is_string($body)
            ? Http::response($body, $status, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            : Http::response($body, $status)]);
    }

    /** 접수하면 그 차의 Proforma Invoice 를 명의 영업 이메일로 ERP 에서 받아 붙인다(2026-11-27 Jin). 감사 행 1. */
    public function test_intake_attaches_proforma_invoice_from_erp(): void
    {
        $this->fakeProforma();
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['car_erp_salesman_email' => 'kim@ce.test']);
        $this->handler();

        $c = $this->intake($sales);

        $pf = $c->files()->where('kind', ClaimFile::KIND_PROFORMA)->get();
        $this->assertCount(1, $pf);
        $this->assertStringEndsWith('.xlsx', $pf[0]->original_name);
        Storage::disk('public')->assertExists($pf[0]->s3_path);
        $this->assertStringStartsWith('PK', Storage::disk('public')->get($pf[0]->s3_path));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/documents/invoice') && $r['ids'] === '55' && $r['salesman_email'] === 'kim@ce.test');
        $this->assertTrue(BoardAuditLog::where('field', 'claim_proforma_fetch')->exists());
        $this->assertFalse(in_array(ClaimFile::KIND_PROFORMA, ClaimFile::KINDS, true));   // 바이어 증빙 묶음(보고서·결재 링크)엔 안 섞인다
    }

    /** ERP 가 거절하거나 xlsx 가 아닌 것을 주면 접수는 그대로 되고 서류만 안 붙는다. 담당자가 드로어에서 다시 가져온다. 직접 올렸으면 ERP 를 안 부른다. */
    public function test_proforma_failure_does_not_block_intake_and_handler_can_fetch_or_sales_can_upload(): void
    {
        $this->fakeProforma(422, ['message' => 'No sale price: 12가3456']);
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['car_erp_salesman_email' => 'kim@ce.test']);
        $h = $this->handler();

        $c = $this->intake($sales);
        $this->assertSame(0, $c->files()->where('kind', ClaimFile::KIND_PROFORMA)->count());
        $this->assertSame(4, $c->files()->count());
        $this->assertStringContainsString('No sale price', (string) BoardAuditLog::where('field', 'claim_proforma_failed')->value('new_value'));

        $this->actingAs($h);
        Volt::test('claims.index')->call('openDetail', $c->id)->assertSeeHtml('data-claim-proforma')
            ->call('fetchProforma')->assertSee('No sale price')->assertDontSeeHtml('data-claim-proforma-file');

        // 영업이 직접 올린 건 — ERP 를 부르지 않는다
        $this->actingAs($sales);
        Volt::test('claims.intake')->call('openFor', $this->row(), $sales->id)
            ->set('arrived_at', now()->subDays(3)->format('Y-m-d'))->set('received_km', '1000')->set('content', '직접 올림')
            ->set('odometer', [UploadedFile::fake()->image('odo.jpg')])->set('damage', [UploadedFile::fake()->image('dmg.jpg')])
            ->set('invoice', [UploadedFile::fake()->create('inv.pdf', 10, 'application/pdf')])
            ->set('proforma', [UploadedFile::fake()->create('pi-sent.pdf', 10, 'application/pdf')])
            ->call('save')->assertHasNoErrors();
        $c2 = Claim::latest('id')->firstOrFail();
        $this->assertSame(['pi-sent.pdf'], $c2->files()->where('kind', ClaimFile::KIND_PROFORMA)->pluck('original_name')->all());
        $this->assertSame(2, BoardAuditLog::whereIn('field', ['claim_proforma_failed', 'claim_proforma_fetch'])->count());   // 접수 1 + 담당자 1, 직접 올린 건 0
    }

    /** 바이어 추가 정보(2026-11-27 Jin) — 접수 때 ERP 의 바이어 전체 기준 요약을 받은 그대로 보관하고 담당자 창 상자에 그린다. 못 받으면 「연동 대기」. */
    public function test_buyer_summary_is_snapshotted_and_shown_in_handler_drawer(): void
    {
        Http::fake(['*/buyers/7/summary*' => Http::response(['data' => [
            'buyer_id' => 7, 'vehicle_count' => 15, 'vehicle_count_12m' => 6, 'first_sale_date' => '2024-03-11',
            'by_currency' => [['currency' => 'USD', 'vehicle_count' => 10, 'sale_total' => 123000, 'unpaid' => 12000, 'paid_ratio' => 0.902]],
            'paid_ratio' => 0.934, 'unpaid_vehicle_count' => 2, 'fx_missing_count' => 1,
            'vehicle' => ['vehicle_id' => 55, 'currency' => 'USD', 'sale_total' => 12000, 'unpaid' => 3000, 'unpaid_ratio' => 0.25, 'fully_paid' => false, 'margin_rate' => 0.0412, 'total_margin_krw' => 1234000],
        ]], 200)]);
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['car_erp_salesman_email' => 'kim@ce.test']);
        $h = $this->handler();

        $c = $this->intake($sales);

        $this->assertSame(15, $c->buyer_summary['vehicle_count']);
        $this->assertNotNull($c->buyer_summary_at);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/buyers/7/summary') && (string) $r['vehicle_id'] === '55');

        $this->actingAs($h);
        Volt::test('claims.index')->call('openDetail', $c->id)
            ->assertSeeHtml('data-claim-buyer-summary')->assertDontSeeHtml('data-claim-buyer-summary-pending')
            ->assertSee('15대')->assertSee('93.4%')->assertSee('12,000')->assertSee('90.2%')
            ->assertSee('환율 미입력 1대')->assertSee('미수 USD 3,000')->assertSee('75%')
            ->assertSee('판매 마진율 4.1%')->assertSee('마진 ₩1,234,000');
    }

    public function test_buyer_summary_shows_pending_note_when_erp_has_no_endpoint(): void
    {
        Http::fake(['*/buyers/7/summary*' => Http::response(['message' => 'Not Found'], 404)]);
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['car_erp_salesman_email' => 'kim@ce.test']);
        $h = $this->handler();

        $c = $this->intake($sales);
        $this->assertNull($c->buyer_summary);

        $this->actingAs($h);
        Volt::test('claims.index')->call('openDetail', $c->id)->assertSeeHtml('data-claim-buyer-summary-pending')->assertSee('총 12대');
    }

    public function test_intake_creates_claim_with_files_snapshot_and_audit(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['car_erp_salesman_email' => 'kim@ce.test']);
        $h = $this->handler();

        $c = $this->intake($sales);

        $this->assertSame(Claim::RECEIVED, $c->status);
        $this->assertSame(55, $c->car_erp_vehicle_id);
        $this->assertSame('Arif', $c->buyer_name);
        $this->assertSame(7, $c->car_erp_buyer_id);
        $this->assertSame('EUR', $c->sale_currency);
        $this->assertEquals(12000, $c->sale_price);   // ERP 행이 권위(브라우저 값 99999 무시)
        $this->assertSame(123456, $c->received_km);
        $this->assertSame($sales->id, $c->salesman_user_id);
        $this->assertSame(4, $c->files()->count());
        $this->assertSame(['damage', 'damage', 'invoice', 'odometer'], $c->files->pluck('kind')->sort()->values()->all());
        Storage::disk('public')->assertExists($c->files->first()->s3_path);
        // ERP 스냅샷 — 총 12대 · 12개월 1대(20개월 전 건 제외, 다른 바이어 제외) · 첫 판매 연도 · 마진율
        $this->assertSame(12, $c->total_purchase_count);
        $this->assertSame(1, $c->year_purchase_count);
        $this->assertSame((int) now()->subMonths(20)->format('Y'), $c->member_since);
        $this->assertSame('12가3456', $c->purchase_history[0]['vehicle_number']);
        $this->assertEquals(0.0347, (float) $c->margin_rate);
        $this->assertSame('3.5%', $c->marginDisplay());
        $this->assertSame('B', $c->buyer_credit_grade);   // BUYER PRIORITY = ERP 신용도
        $this->assertSame(72, $c->buyer_credit_score);
        $this->assertSame('72점 (B)', $c->creditDisplay());
        $this->assertSame(1, $c->yearClaimCount());       // 자동 카운트(이번 건)
        $this->assertFalse($c->isOverdue());
        // 감사 1행(접수) — action=claim, field=claim_intake
        $this->assertDatabaseHas('board_audit_logs', ['action' => 'claim', 'field' => 'claim_intake', 'user_id' => $sales->id]);
    }

    public function test_intake_requires_each_evidence_kind_and_fields(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $this->actingAs($sales);
        Volt::test('claims.intake')->call('openFor', $this->row(), $sales->id)
            ->set('arrived_at', now()->format('Y-m-d'))->set('received_km', '1')->set('content', 'x')
            ->set('odometer', [UploadedFile::fake()->image('o.jpg')])
            ->set('damage', [UploadedFile::fake()->image('d.jpg')])
            ->call('save')->assertHasErrors(['invoice']);
        $this->assertSame(0, Claim::count());
    }

    public function test_intake_blocked_for_work_manager_viewing_others(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $wm = $this->mk('업무관리자', 'manager', 'manager');
        $this->actingAs($wm);
        Volt::test('claims.intake')->call('openFor', $this->row(), $sales->id)->assertSet('open', false);
        // super 는 대리 접수 가능 — 명의는 영업, 접수자는 super
        $super = $this->mk('super', 'manager', 'super');
        $c = $this->intake($sales, $super);
        $this->assertSame($sales->id, $c->salesman_user_id);
        $this->assertSame($super->id, $c->created_by_user_id);
    }

    public function test_overdue_is_flag_only_on_intake(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $c = $this->intake($sales, null, ['arrived_at' => now()->subDays(20)->format('Y-m-d')]);
        $this->assertTrue($c->isOverdue());
        $this->assertSame(20, $c->daysAfterArrival());
    }

    // ── 담당자 탭 ──

    public function test_claims_tab_only_for_designated_handlers(): void
    {
        $super = $this->mk('super', 'manager', 'super');
        $this->actingAs($super)->get(route('claims'))->assertForbidden();   // 지정 없이는 super 도 못 본다(첫 예외)
        $h = $this->handler();
        $this->actingAs($h)->get(route('claims'))->assertOk();
        $this->assertTrue($h->isClaimHandler());
        $this->assertFalse($super->fresh()->isClaimHandler());
    }

    public function test_request_approval_requires_ceo_and_overdue_reason_and_sends_button_link(): void
    {
        $this->fakeErp();
        Setting::updateOrCreate(['key' => 'alimtalk_enabled'], ['value' => '1', 'type' => 'boolean']);
        Setting::updateOrCreate(['key' => 'alimtalk_userid'], ['value' => 'uid', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_profile'], ['value' => '@p', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_tmpl_board_claim_approval_request'], ['value' => 'TMPL_REQ', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_toggle_board_claim_approval_request'], ['value' => '1', 'type' => 'boolean']);   // 기본 OFF → 켜고 시험
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $c = $this->intake($sales, null, ['arrived_at' => now()->subDays(20)->format('Y-m-d')]);
        $svc = app(ClaimService::class);

        $ceo = $this->ceo();
        try {
            $svc->requestApproval($c, $h, ['대표' => $ceo->id]);
            $this->fail('overdue expected');
        } catch (\DomainException $e) {
            $this->assertSame('overdue_reason_required', $e->getMessage());   // 기한 초과 사유가 먼저
        }
        $c->forceFill(['overdue_reason' => '바이어 요청·귀책 가능성 있음'])->save();
        try {
            $svc->requestApproval($c, $h, []);   // 결재선 비움
            $this->fail('no_line expected');
        } catch (\DomainException $e) {
            $this->assertSame('no_line', $e->getMessage());
        }
        try {
            $svc->requestApproval($c, $h, ['부장' => $ceo->id]);   // 대표를 부장 칸에 — 그 직급 사람이 아님
            $this->fail('bad_line expected');
        } catch (\DomainException $e) {
            $this->assertSame('bad_line', $e->getMessage());
        }

        $c->forceFill(['claim_amount' => 1000, 'claim_currency' => 'EUR'])->save();
        $svc->requestApproval($c->fresh(), $h, ['대표' => $ceo->id]);
        $c->refresh();
        $this->assertSame(Claim::PENDING_CEO, $c->status);
        $this->assertSame(1, $c->revision);
        $this->assertSame($ceo->id, $c->approver_user_id);
        $this->assertNotNull($c->request_notified_at);

        // 알림톡 ① — 버튼 1개, URL 은 APP_URL + /a/claim/{id} 접두(등록본과 같아야 K108 이 안 난다), 본문에 자리표시자 없음
        $log = AlimtalkLog::where('template_code', 'board_claim_approval_request')->firstOrFail();
        $this->assertSame('sent', $log->status);
        $this->assertStringNotContainsString('#{', $log->message);
        $this->assertStringContainsString('EUR 1,000', $log->message);
        Http::assertSent(function ($req) use ($c) {
            if ($req->url() !== self::BIZM) {
                return false;
            }
            $item = $req->data()[0];

            return isset($item['button1']) && $item['button1']['type'] === 'WL'
                && str_starts_with($item['button1']['url_mobile'], rtrim(config('app.url'), '/').'/a/claim/'.$c->id)
                && $item['button1']['name'] === '승인/반려 바로가기';
        });
        $this->assertDatabaseHas('board_audit_logs', ['action' => 'claim', 'field' => 'claim_request']);

        // 요청 중엔 재요청 불가 · 10분 연타 방지
        $this->assertFalse($c->canRequestApproval());
        $this->assertFalse($c->canResend());
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertTrue($c->fresh()->canResend());
    }

    // ── 대표 링크 ──

    /** 사이드바 뱃지 — ERP 로 보낸 건은 종결을 안 눌러도 세지 않는다(2026-11-20 Jin). 다시 결재 요청해 판이 올라가면 다시 센다. */
    public function test_sidebar_badge_drops_claims_already_sent_to_erp(): void
    {
        $this->fakeErp();
        $c = $this->intake($this->mk('영업A'));
        $this->assertSame(1, Claim::needsHandler()->count());

        $c->forceFill(['status' => Claim::APPROVED, 'erp_sent_at' => now(), 'erp_sent_revision' => $c->revision])->saveQuietly();
        $this->assertSame(0, Claim::needsHandler()->count());

        $c->forceFill(['revision' => $c->revision + 1, 'status' => Claim::PENDING_CEO])->saveQuietly();
        $this->assertSame(1, Claim::needsHandler()->count());

        $c->forceFill(['status' => Claim::CLOSED])->saveQuietly();
        $this->assertSame(0, Claim::needsHandler()->count());
    }

    private function pending(): array
    {
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['phone' => '010-3333-4444']);
        $h = $this->handler();
        $h->forceFill(['phone' => '010-5555-6666'])->save();
        $ceo = $this->ceo();
        $c = $this->intake($sales);
        app(ClaimService::class)->requestApproval($c, $h, ['대표' => $ceo->id]);

        return [$c->fresh(), $sales, $h, $ceo];
    }

    private function decideUrl(Claim $c, User $ceo, ?int $rev = null): string
    {
        return URL::temporarySignedRoute('claim.approve.decide', now()->addMinutes(60), ['claim' => $c->id, 'u' => $ceo->id, 'rev' => $rev ?? $c->revision]);
    }

    public function test_ceo_link_shows_and_decides_once(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        Setting::updateOrCreate(['key' => 'alimtalk_enabled'], ['value' => '1', 'type' => 'boolean']);
        Setting::updateOrCreate(['key' => 'alimtalk_userid'], ['value' => 'uid', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_profile'], ['value' => '@p', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_tmpl_board_claim_decision'], ['value' => 'TMPL_DEC', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_toggle_board_claim_decision'], ['value' => '1', 'type' => 'boolean']);

        $link = $c->approvalLinkFor($ceo);
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/a/claim/'.$c->id, $link);
        $this->get($link)->assertOk()->assertSee('CLAIM REPORT')->assertSee('12가3456')->assertSee(__('claims.approve'));
        $this->get(route('claim.approve.show', ['claim' => $c->id, 'u' => $ceo->id, 'rev' => 1]))->assertForbidden();   // 서명 없음

        // GET 은 상태를 안 바꾼다
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);

        // 반려 — 사유 없으면 422(상태 불변)
        $this->post($this->decideUrl($c, $ceo), ['action' => 'reject', 'reason' => ''])->assertStatus(422);
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);

        // 최종 승인인데 확정 금액 없음 = 422(상태 불변)
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'reason' => '진행'])->assertStatus(422);
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);

        // 승인(확정 금액)
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'reason' => '진행', 'confirmed_amount' => '800'])->assertOk()->assertSee(__('claims.ceo_done_approved'));
        $c->refresh();
        $this->assertSame(Claim::APPROVED, $c->status);
        $this->assertSame('approved', $c->decision);
        $this->assertEquals(800, $c->confirmed_amount);
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_confirmed_amount']);
        $this->assertNotNull($c->decided_at);
        $this->assertDatabaseHas('board_audit_logs', ['action' => 'claim', 'field' => 'claim_decision', 'user_id' => $ceo->id]);

        // 알림톡 ② — 담당자 + 영업 2명, 결과/사유 치환
        $logs = AlimtalkLog::where('template_code', 'board_claim_decision')->get();
        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing(['01033334444', '01055556666'], $logs->pluck('phone')->all());
        $this->assertStringContainsString('■ 결과: 승인', $logs[0]->message);
        $this->assertStringContainsString('■ 사유: 진행', $logs[0]->message);
        $this->assertStringNotContainsString('#{', $logs[0]->message);

        // 두 번째 클릭 = 410, 링크 재진입 = 결과만
        $this->post($this->decideUrl($c, $ceo), ['action' => 'reject', 'reason' => 'x'])->assertStatus(410);
        $this->get($link)->assertOk()->assertSee(__('claims.ceo_already', ['result' => __('claims.status.approved'), 'at' => $c->decided_at->timezone(config('app.timezone'))->format('Y-m-d H:i')]));
        $this->assertSame(Claim::APPROVED, $c->fresh()->status);
    }

    // ── 자체승인(2026-11-19) ──

    public function test_self_approve_from_drawer_with_proof_finalizes_and_audits(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->actingAs($h);
        $t = Volt::test('claims.index')->assertSee(__('claims.self_btn'))->call('openSelfFor', $c->id)->assertSet('detailId', $c->id)->assertSet('selfModal', true);

        // 캡처 없이 = 모달에 사유, 상태 불변
        $t->set('selfAmount', '700')->call('selfApprove')->assertSet('selfError', __('claims.self_err_proof'));
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);

        // 금액 없이 = 막힘
        $t->set('selfProof', UploadedFile::fake()->image('reply.png'))->set('selfAmount', '')->call('selfApprove')->assertSet('selfError', __('claims.self_err_amount'));
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);

        // 이미지가 아니면 막힘
        $t->set('selfProof', UploadedFile::fake()->create('reply.pdf', 10, 'application/pdf'))->set('selfAmount', '700')->call('selfApprove')->assertHasErrors('selfProof');
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);

        $t->set('selfProof', UploadedFile::fake()->image('reply.png'))->set('selfMemo', '카톡 답장')->call('selfApprove')
            ->assertHasNoErrors()->assertSet('selfModal', false)->assertSee(__('claims.self_badge'))->assertSee(__('claims.self_proof_view'));

        $c->refresh();
        $this->assertSame(Claim::APPROVED, $c->status);
        $this->assertSame('approved', $c->decision);
        $this->assertEquals(700, $c->confirmed_amount);
        $this->assertNotNull($c->self_approved_at);
        $this->assertSame($h->id, (int) $c->approver_user_id);
        $this->assertStringContainsString('카톡 답장', $c->decision_reason);
        $step = $c->lineSteps()->first();
        $this->assertSame('approved', $step->status);
        $this->assertTrue($step->byProxy());
        $proof = $c->files()->where('kind', 'self_proof')->firstOrFail();
        Storage::disk('public')->assertExists($proof->s3_path);
        $this->assertDatabaseHas('board_audit_logs', ['action' => 'claim', 'field' => 'claim_self_approve', 'user_id' => $h->id]);
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_confirmed_amount', 'user_id' => $h->id]);

        // 캡처는 바이어 증빙이 아니다 — 결재 링크 보고서에 안 나온다. 결재자의 옛 링크는 이미 끝난 건.
        $this->post($this->decideUrl($c, $ceo), ['action' => 'reject', 'reason' => 'x'])->assertStatus(410);
        $this->assertTrue($c->canSendToErp());

        // 재요청하면 자체승인 표시는 지워진다
        app(ClaimService::class)->requestApproval($c, $h, ['대표' => $ceo->id]);
        $this->assertNull($c->fresh()->self_approved_at);
    }

    public function test_self_approve_refused_when_not_pending_or_already_decided(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $svc = app(ClaimService::class);
        $stale = $c->replicate()->forceFill(['id' => $c->id]);   // 결재 전 화면에 떠 있던 사본
        $stale->exists = true;
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'reason' => '', 'confirmed_amount' => '800'])->assertOk();

        try {
            $svc->selfApprove($stale, $h, UploadedFile::fake()->image('r.png'), '100');
            $this->fail('should refuse');
        } catch (\DomainException $e) {
            $this->assertSame('not_pending', $e->getMessage());
        }
        $c->refresh();
        $this->assertEquals(800, $c->confirmed_amount);
        $this->assertNull($c->self_approved_at);
        $this->assertSame(0, $c->files()->where('kind', 'self_proof')->count());
    }

    public function test_reject_then_rerequest_invalidates_old_link(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->post($this->decideUrl($c, $ceo), ['action' => 'reject', 'reason' => '증빙 부족'])->assertOk();
        $c->refresh();
        $this->assertSame(Claim::REJECTED, $c->status);
        $this->assertSame('증빙 부족', $c->decision_reason);

        // 담당자 수정 뒤 재요청 → 회차 2, 옛 회차 링크는 410
        $this->assertTrue($c->canRequestApproval());
        app(ClaimService::class)->requestApproval($c, $h, ['대표' => $ceo->id]);
        $c->refresh();
        $this->assertSame(2, $c->revision);
        $this->assertSame(Claim::PENDING_CEO, $c->status);
        $this->assertNull($c->decision);
        $this->post($this->decideUrl($c, $ceo, 1), ['action' => 'approve'])->assertStatus(410);
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);
        $this->post($this->decideUrl($c, $ceo, 2), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $this->assertSame(Claim::APPROVED, $c->fresh()->status);
    }

    public function test_approved_can_be_reapproved_or_closed_and_closed_is_final(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $c->refresh();

        // 합의액 변경 → 재승인(회차 2)
        $this->assertTrue($c->canRequestApproval());
        app(ClaimService::class)->requestApproval($c, $h, ['대표' => $ceo->id]);
        $this->assertSame(2, $c->fresh()->revision);
        $this->post($this->decideUrl($c->fresh(), $ceo, 2), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();

        app(ClaimService::class)->close($c->fresh(), $h);
        $c->refresh();
        $this->assertSame(Claim::CLOSED, $c->status);
        $this->assertFalse($c->canRequestApproval());
        $this->expectException(\DomainException::class);
        $c->status = Claim::PENDING_CEO;
        $c->save();
    }

    // ── 결재트리(2026-11-11 Jin) ──

    /** 부장 → 상무 → 대표 차례로 — 중간 승인은 다음 칸으로(요청 알림톡이 다음 사람에게), 대표 승인 = 최종. 차례 아닌 사람 링크 = 410. */
    public function test_approval_line_runs_in_order_and_notifies_each_turn(): void
    {
        $this->fakeErp();
        foreach (['alimtalk_enabled' => '1', 'alimtalk_toggle_board_claim_approval_request' => '1'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v, 'type' => 'boolean']);
        }
        foreach (['alimtalk_userid' => 'uid', 'alimtalk_profile' => '@p', 'alimtalk_tmpl_board_claim_approval_request' => 'T'] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v, 'type' => 'string']);
        }
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $bujang = $this->mk('임부장', 'manager', 'admin', ['approval_title' => '부장', 'phone' => '010-7777-0001']);
        $sangmu = $this->mk('오상무', 'manager', 'admin', ['approval_title' => '상무', 'phone' => '010-7777-0002']);
        $ceo = $this->ceo('010-7777-0003');
        $c = $this->intake($sales);
        app(ClaimService::class)->requestApproval($c, $h, ['부장' => $bujang->id, '상무' => $sangmu->id, '대표' => $ceo->id]);
        $c->refresh();
        $this->assertSame(1, $c->current_step);
        $this->assertSame($bujang->id, $c->approver_user_id);
        $this->assertSame(['01077770001'], AlimtalkLog::where('template_code', 'board_claim_approval_request')->pluck('phone')->all());

        // 대표 링크로 지금(부장 차례) 결정 시도 = 410, 상태 불변
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve'])->assertStatus(410);
        $this->get($c->approvalLinkFor($ceo))->assertOk()->assertSee(__('claims.link_not_your_turn', ['title' => '부장', 'name' => '임부장']));

        // 부장 승인 → 상무 차례(최종 아님 · 결과 알림 없음)
        $this->post($this->decideUrl($c, $bujang), ['action' => 'approve', 'reason' => '확인', 'confirmed_amount' => '500'])->assertOk()
            ->assertSee(__('claims.passed_to_next', ['title' => '상무', 'name' => '오상무']));
        $c->refresh();
        $this->assertSame(Claim::PENDING_CEO, $c->status);
        $this->assertSame(2, $c->current_step);
        $this->assertSame($sangmu->id, $c->approver_user_id);
        $this->assertSame(0, AlimtalkLog::where('template_code', 'board_claim_decision')->count());
        $this->assertContains('01077770002', AlimtalkLog::where('template_code', 'board_claim_approval_request')->pluck('phone')->all());
        // 같은 부장 링크 다시 = 410(이미 지나간 차례)
        $this->post($this->decideUrl($c, $bujang), ['action' => 'approve'])->assertStatus(410);

        $this->post($this->decideUrl($c, $sangmu), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $this->post($this->decideUrl($c->fresh(), $ceo), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $c->refresh();
        $this->assertSame(Claim::APPROVED, $c->status);
        $this->assertSame($ceo->id, $c->approver_user_id);
        $this->assertSame(['approved', 'approved', 'approved'], $c->lineSteps()->pluck('status')->all());
        $this->assertSame(3, BoardAuditLog::where('field', 'claim_decision')->count());
    }

    /** 확정 금액 칸은 최종 결정자(마지막 칸·super)에게만 — 중간 결재자 화면엔 없다. 재요청하면 비워진다. */
    public function test_confirmed_amount_only_for_final_turn_and_reset_on_rerequest(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $bujang = $this->mk('임부장', 'manager', 'admin', ['approval_title' => '부장']);
        $ceo = $this->ceo();
        $c = $this->intake($sales);
        $c->forceFill(['cs_proposed_amount' => 700])->save();
        app(ClaimService::class)->requestApproval($c, $h, ['부장' => $bujang->id, '대표' => $ceo->id]);
        $c->refresh();
        $this->assertFalse($c->isFinalTurnFor($bujang));
        $this->get($c->approvalLinkFor($bujang))->assertOk()->assertDontSee('name="confirmed_amount"', false);
        $this->post($this->decideUrl($c, $bujang), ['action' => 'approve'])->assertOk();   // 중간 = 금액 없이 통과
        $c->refresh();
        $this->assertTrue($c->isFinalTurnFor($ceo));
        $this->get($c->approvalLinkFor($ceo))->assertOk()->assertSee('name="confirmed_amount"', false)->assertSee('value="700"', false);   // 기본값 = CS 제시
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '650'])->assertOk();
        $this->assertEquals(650, $c->fresh()->confirmed_amount);

        app(ClaimService::class)->requestApproval($c->fresh(), $h, ['대표' => $ceo->id]);   // 재승인
        $this->assertNull($c->fresh()->confirmed_amount);
    }

    /** [ERP 로 보내기] — 최종 승인 뒤 확정 금액 하나만, 회차당 1회. 반려는 declined·0. ERP 422 는 사유 저장. */
    public function test_send_to_erp_mirrors_confirmed_amount_once_per_revision(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->assertFalse($c->canSendToErp());   // 결재 중엔 못 보냄
        $c->forceFill(['claim_amount' => 2000, 'refundable_amount' => 1000, 'cs_proposed_amount' => 900, 'compensation_type' => 'credit'])->saveQuietly();
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '850'])->assertOk();
        $c->refresh();
        $this->assertTrue($c->canSendToErp());

        $this->actingAs($h);
        Volt::test('claims.index')->call('openDetail', $c->id)->call('openErpModal')->assertSet('erpModal', true)
            ->assertSee(__('claims.erp_modal_buyer_id', ['id' => 7]))->assertSee('EUR 850')
            ->call('sendToErp')->assertSet('erpModal', false)->assertSet('notice', __('claims.erp_sent_ok'));
        $c->refresh();
        $this->assertSame(41, (int) $c->erp_claim_id);
        $this->assertSame(1, (int) $c->erp_sent_revision);
        $this->assertFalse($c->canSendToErp());   // 같은 회차 재전송 없음
        Http::assertSent(function ($req) use ($c) {
            if (! str_contains($req->url(), '/api/internal/board/claims')) {
                return false;
            }
            $d = $req->data();

            return $d['board_claim_id'] === $c->id && $d['confirmed_amount'] == 850 && $d['result'] === 'accepted' && $d['compensation_type'] === 'credit'
                && ! array_key_exists('claim_amount', $d) && ! array_key_exists('refundable_amount', $d) && ! array_key_exists('cs_proposed_amount', $d)
                && $d['buyer_claim_count'] === 1 && $d['revision'] === 1;
        });
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_erp_send', 'user_id' => $h->id]);
    }

    public function test_send_to_erp_declined_and_422_reason(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->post($this->decideUrl($c, $ceo), ['action' => 'reject', 'reason' => '귀책 없음'])->assertOk();
        $c->refresh();
        $this->claimMirror = ['status' => 422, 'body' => ['message' => 'ERP 에서 이 차의 바이어를 먼저 정해 주세요']];
        $r = app(ClaimService::class)->sendToErp($c, $h);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('바이어를 먼저 정해', (string) $c->fresh()->erp_send_error);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/claims') && $req->data()['result'] === 'declined' && $req->data()['confirmed_amount'] == 0);
        $this->assertTrue($c->fresh()->canSendToErp());   // 실패 = 다시 보낼 수 있다
    }

    /** 대표는 필수 아님 — 상무에서 끝나면 상무가 최종. 반려 = 그 자리에서 종료 → 재요청은 1단계부터. */
    public function test_line_without_ceo_ends_at_last_step_and_reject_restarts(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $bujang = $this->mk('임부장', 'manager', 'admin', ['approval_title' => '부장']);
        $sangmu = $this->mk('오상무', 'manager', 'admin', ['approval_title' => '상무']);
        $c = $this->intake($sales);
        app(ClaimService::class)->requestApproval($c, $h, ['부장' => $bujang->id, '상무' => $sangmu->id]);
        $c->refresh();
        $this->post($this->decideUrl($c, $bujang), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $this->post($this->decideUrl($c->fresh(), $sangmu), ['action' => 'reject', 'reason' => '증빙 부족'])->assertOk();
        $c->refresh();
        $this->assertSame(Claim::REJECTED, $c->status);
        $this->assertSame('증빙 부족', $c->decision_reason);

        app(ClaimService::class)->requestApproval($c, $h, ['부장' => $bujang->id, '상무' => $sangmu->id]);
        $c->refresh();
        $this->assertSame(2, $c->revision);
        $this->assertSame(1, $c->current_step);   // 이미 승인했던 부장부터 다시
        $this->assertSame($bujang->id, $c->approver_user_id);
        $this->post($this->decideUrl($c, $bujang), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $this->post($this->decideUrl($c->fresh(), $sangmu), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $this->assertSame(Claim::APPROVED, $c->fresh()->status);   // 상무 = 최종
    }

    /** super = 어느 단계든 결정, 승인하면 남은 칸과 무관하게 즉시 최종(대행 표시). */
    public function test_super_can_decide_any_step_and_approval_is_final(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $bujang = $this->mk('임부장', 'manager', 'admin', ['approval_title' => '부장']);
        $ceo = $this->ceo();
        $super = $this->mk('시스템관리자', 'manager', 'super');
        $c = $this->intake($sales);
        app(ClaimService::class)->requestApproval($c, $h, ['부장' => $bujang->id, '대표' => $ceo->id]);
        $c->refresh();
        $this->assertTrue($c->canDecide($super, 1));
        $this->get($c->approvalLinkFor($super))->assertOk()->assertSee(__('claims.proxy_banner'));
        $this->post($this->decideUrl($c, $super), ['action' => 'approve', 'confirmed_amount' => '500'])->assertOk();
        $c->refresh();
        $this->assertSame(Claim::APPROVED, $c->status);
        $step = $c->lineSteps()->first();
        $this->assertSame($super->id, $step->acted_by_user_id);
        $this->assertTrue($step->byProxy());
        $this->assertStringContainsString(__('claims.proxy_note'), (string) $step->note);
        $this->assertSame('pending', $c->lineSteps()->last()->status);   // 대표 칸은 손대지 않은 채 최종
    }

    /** [결재 요청] = 모달 — 열면 기본 결재선, 비우고 보내면 모달에 사유(닫히지 않음), 고르고 보내면 결재 중 + 모달 닫힘. */
    public function test_request_modal_flow_from_drawer(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $ceo = $this->ceo();
        $c = $this->intake($sales);
        $this->actingAs($h);
        $t = Volt::test('claims.index')->call('openDetail', $c->id)->call('openLineModal')
            ->assertSet('lineModal', true)->assertSet('line.대표', (string) $ceo->id)
            ->set('line.대표', '')->call('requestApproval')
            ->assertSet('lineModal', true)->assertSet('lineError', __('claims.err_no_line'));
        $this->assertSame(Claim::REVIEWING, $c->fresh()->status);   // 칸 저장은 됐고 요청은 안 됨
        $t->set('line.대표', (string) $ceo->id)->call('requestApproval')->assertSet('lineModal', false);
        $this->assertSame(Claim::PENDING_CEO, $c->fresh()->status);
        $this->assertSame($ceo->id, $c->fresh()->approver_user_id);
    }

    public function test_handler_drawer_saves_report_fields_with_audit_and_masks_bank(): void
    {
        [$c, $sales, $h, $ceo] = [null, null, null, null];
        $this->fakeErp();
        $sales = $this->mk('김영업');
        $h = $this->handler();
        $c = $this->intake($sales);
        $this->actingAs($h);
        Volt::test('claims.index')->call('openDetail', $c->id)
            ->set('form.claim_amount', '1500')->set('form.refundable_amount', '750')->set('form.cs_proposed_amount', '600')->set('form.claim_currency', 'EUR')
            ->set('form.result', '부품비 50% 환급')->set('form.compensation_type', 'credit')->set('form.bank_iban', 'AL35202111090000000001234567')
            ->call('save')->assertHasNoErrors()->assertSet('notice', __('claims.saved'));
        $c->refresh();
        $this->assertSame(Claim::REVIEWING, $c->status);
        $this->assertSame('EUR', $c->claim_currency);
        $this->assertEquals(50.0, $c->refundRate());
        $this->assertEquals(40.0, $c->csRate());
        $this->assertSame('EUR 600', $c->amountDisplay('cs_proposed_amount'));
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_cs_proposed_amount']);
        $this->assertSame('AL35202111090000000001234567', $c->bank_iban);
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_bank_iban', 'new_value' => '#'.$c->id.' ***']);
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_claim_amount']);
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_status', 'old_value' => 'received']);
        $this->assertDatabaseMissing('board_audit_logs', ['new_value' => '#'.$c->id.' AL35202111090000000001234567']);
    }

    public function test_bell_counts_new_claim_for_handler_and_decision_for_salesman(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->actingAs($h);
        $h->forceFill(['portal_seen_at' => now()->subHour()])->save();
        // 승인 요청 중(pending_ceo)은 「새 접수」가 아니다 → 0. 접수 직후 상태로 되돌려 센다.
        $c->forceFill(['status' => Claim::RECEIVED])->saveQuietly();
        $bell = Volt::test('notify.bell')->call('refresh');
        $this->assertSame(1, $bell->get('unread'));

        $c->forceFill(['status' => Claim::PENDING_CEO])->saveQuietly();
        $this->post($this->decideUrl($c->fresh(), $ceo), ['action' => 'reject', 'reason' => '사유'])->assertOk();
        $this->actingAs($sales);
        $sales->forceFill(['portal_seen_at' => now()->subHour()])->save();
        $bell = Volt::test('notify.bell')->call('refresh');
        $this->assertSame(1, $bell->get('unread'));
        $bell->call('openPanel');
        $this->assertSame('rejected', $bell->get('claims')[0]['kind']);
    }

    /** ssancar INSPECTED 링크 — 공백·모델명 섞인 번호에서 번호판 부분만, 미설정이면 null(2026-11-09 ssancar 실측·Jin 결정). */
    public function test_ssancar_inspected_url_uses_plate_part_without_spaces(): void
    {
        config(['services.ssancar_media.base_url' => 'https://www.ssancar.com/page/api_car_media.php']);
        $this->assertSame('https://www.ssancar.com/bbs/board.php?bo_table=inspected&no='.rawurlencode('16부5626'), Claim::ssancarInspectedUrl('i30 16부 5626'));
        $this->assertSame('https://www.ssancar.com/bbs/board.php?bo_table=inspected&no='.rawurlencode('123가4567'), Claim::ssancarInspectedUrl('123가 4567'));
        config(['services.ssancar_media.base_url' => '']);
        $this->assertNull(Claim::ssancarInspectedUrl('12가3456'));
    }

    /** 로컬 클레임 씬용 가짜 판매 행(BOARD_PORTAL_FAKE_SALES)은 local 이 아니면 무시된다(테스트 환경 = testing). */
    /** 클레임 알림톡 2종은 기본 OFF — 마스터·tmplId 가 있어도 개별 토글을 안 켜면 skipped(2026-11-11 Jin). 기존 2종은 기본 ON 유지. */
    public function test_claim_alimtalk_toggles_default_off(): void
    {
        Setting::updateOrCreate(['key' => 'alimtalk_enabled'], ['value' => '1', 'type' => 'boolean']);
        Setting::updateOrCreate(['key' => 'alimtalk_userid'], ['value' => 'uid', 'type' => 'string']);
        Setting::updateOrCreate(['key' => 'alimtalk_profile'], ['value' => '@p', 'type' => 'string']);
        foreach (['board_claim_approval_request', 'board_claim_decision', 'board_forward_ready'] as $code) {
            Setting::updateOrCreate(['key' => "alimtalk_tmpl_{$code}"], ['value' => 'T', 'type' => 'string']);
        }
        $cfg = AlimtalkConfig::active();
        $this->assertFalse($cfg->canSend('board_claim_approval_request'));
        $this->assertFalse($cfg->canSend('board_claim_decision'));
        $this->assertTrue($cfg->canSend('board_forward_ready'));
    }

    public function test_fake_sales_fixture_is_ignored_outside_local_env(): void
    {
        $this->fakeErp();
        config(['board.portal_fake_sales' => 'database/dev/claim-demo-sales.json']);
        $rows = (array) data_get(app(CarErpReadService::class)->sales('hwang@car-erp.com')['data'], 'data', []);
        $this->assertFalse(collect($rows)->contains('vehicle_number', '13라2053'));
    }

    public function test_portal_sales_row_shows_claim_chip_and_intake_button(): void
    {
        $this->fakeErp();
        $sales = $this->mk('김영업', 'sales', 'user', ['car_erp_salesman_email' => 'kim@ce.test']);
        $this->actingAs($sales);
        $t = Volt::test('portal.index')->call('setTab', 'sales')->set('vehicleSearch', '12가 3456');
        $t->assertSee(__('claims.intake_btn'));
        $this->intake($sales);
        Volt::test('portal.index')->call('setTab', 'sales')->set('vehicleSearch', 'VIN55')->assertSee(__('claims.status.received'))->assertDontSee('34나5678');
    }

    // ── 알림톡 추가 수신자(2026-11-23, 「알림톡 안내」) ──

    private function decisionPhones(): array
    {
        return AlimtalkLog::where('template_code', 'board_claim_decision')->orderBy('id')->pluck('phone')->all();
    }

    public function test_without_recipient_setting_decision_goes_to_handler_and_sales_only_and_erp_send_is_silent(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->mk('구경꾼', 'manager', 'manager', ['phone' => '010-7777-0000']);
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '850'])->assertOk();
        $this->assertEqualsCanonicalizing(['01055556666', '01033334444'], $this->decisionPhones());

        $r = app(ClaimService::class)->sendToErp($c->fresh(), $h);
        $this->assertTrue($r['ok']);
        $this->assertCount(2, $this->decisionPhones());   // ERP 전송 알림은 체크한 사람이 없으면 0통
        $this->assertDatabaseMissing('board_audit_logs', ['field' => 'claim_notice_extra']);
    }

    public function test_checked_people_get_decision_and_erp_sent_notice_only_on_success(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $extra = $this->mk('박부장', 'manager', 'manager', ['phone' => '010-7777-0000']);
        $noPhone = $this->mk('번호없음', 'manager', 'manager');
        $gone = $this->mk('퇴사자', 'sales', 'user', ['phone' => '010-8888-0000', 'is_active' => false]);
        // 결재 결과 = 박부장 + 결재선 전원(대표) + 담당자 본인(자동 수신과 겹침 → 한 통만) + 번호 없는 사람·비활성(빠짐)
        Setting::updateOrCreate(['key' => 'alimtalk_roles_board_claim_decision'], ['type' => 'string',
            'value' => "ctx_handler,ctx_sales,user:{$extra->id},approval_line,user:{$h->id},user:{$noPhone->id},user:{$gone->id}"]);
        Setting::updateOrCreate(['key' => 'alimtalk_roles_board_claim_erp_sent'], ['type' => 'string', 'value' => 'manager']);   // 업무관리자 역할째

        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '850'])->assertOk();
        $this->assertEqualsCanonicalizing(['01055556666', '01033334444', '01077770000', '01011112222'], $this->decisionPhones());
        $this->assertDatabaseHas('board_audit_logs', ['field' => 'claim_notice_extra', 'user_id' => null]);

        // ERP 가 거절하면 아무에게도 안 간다
        $this->claimMirror = ['status' => 422, 'body' => ['message' => '바이어 없음']];
        $this->assertFalse(app(ClaimService::class)->sendToErp($c->fresh(), $h)['ok']);
        $this->assertCount(4, $this->decisionPhones());

        // 성공하면 체크한 역할(업무관리자 중 번호 있는 사람)에게만 결재 결과를 한 번 더
        $this->claimMirror = null;
        $this->assertTrue(app(ClaimService::class)->sendToErp($c->fresh(), $h)['ok']);
        $phones = $this->decisionPhones();
        $this->assertCount(5, $phones);
        $this->assertSame('01077770000', end($phones));
    }

    public function test_unchecking_a_party_row_stops_only_that_alimtalk(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        // 결재 결과 = 담당자만(접수 영업 줄 끔) · ERP 전송 완료 = 접수 영업만
        Setting::updateOrCreate(['key' => 'alimtalk_roles_board_claim_decision'], ['type' => 'string', 'value' => 'ctx_handler']);
        Setting::updateOrCreate(['key' => 'alimtalk_roles_board_claim_erp_sent'], ['type' => 'string', 'value' => 'ctx_sales']);

        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '850'])->assertOk();
        $this->assertSame(['01055556666'], $this->decisionPhones());

        $this->assertTrue(app(ClaimService::class)->sendToErp($c->fresh(), $h)['ok']);
        $this->assertSame(['01055556666', '01033334444'], $this->decisionPhones());

        // 전부 끄고 저장한 상태(none) = 아무도 안 받는다 — 기본값으로 되돌아가지 않는다
        Setting::updateOrCreate(['key' => 'alimtalk_roles_board_claim_decision'], ['type' => 'string', 'value' => 'none']);
        $this->assertSame([], AlimtalkRecipients::selected('board_claim_decision'));
    }

    /** ERP 전송 완료 알림은 「결과」·「사유」 칸에 금액·원인·처리 내용을 채운다 — 본문 1,000자 한도 안에서. */
    public function test_erp_sent_notice_carries_amount_cause_and_handling(): void
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $c->forceFill(['claim_amount' => 1950, 'claim_currency' => 'EUR', 'compensation_type' => 'refund',
            'content' => "미션 문제\n터보 연결", 'result' => str_repeat('가', 600), 'result_reason' => null])->saveQuietly();
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '400'])->assertOk();

        $v = app(ClaimService::class)->detailVars($c->fresh());
        $this->assertSame('승인 · 확정 EUR 400 (청구 EUR 1,950 · REFUND)', $v['결과']);
        $this->assertStringContainsString('■ 클레임 내용: 미션 문제 터보 연결', $v['사유']);
        $this->assertStringContainsString('■ 처리안: '.str_repeat('가', 229).'…', $v['사유']);
        $this->assertStringNotContainsString('처리 사유', $v['사유']);   // 빈 칸은 줄째 뺀다
        $this->assertLessThanOrEqual(1000, mb_strlen(AlimtalkTemplates::render('board_claim_decision', $v)));
    }

    // ── 묶어서 ERP 로 보내기(2026-11-24 Jin) ──

    /** 승인된 클레임 1건 + 같은 바이어의 다른 차 승인 클레임(복제) 1건. */
    private function approvedPair(): array
    {
        [$c, $sales, $h, $ceo] = $this->pending();
        $this->post($this->decideUrl($c, $ceo), ['action' => 'approve', 'confirmed_amount' => '850'])->assertOk();
        $c->refresh();
        $c2 = $c->replicate();
        $c2->forceFill(['car_erp_vehicle_id' => 56, 'vehicle_number' => '34나5678', 'vin' => 'VIN56', 'confirmed_amount' => 400])->saveQuietly();

        return [$c, $c2->fresh(), $sales, $h];
    }

    public function test_bundle_sends_items_with_total_and_links_already_sent_claim(): void
    {
        [$c, $c2, $sales, $h] = $this->approvedPair();
        app(ClaimService::class)->sendToErp($c, $h);   // 1건은 이미 단건으로 보냄
        $sentAt = $c->fresh()->erp_sent_at;
        $this->claimMirror = ['status' => 201, 'body' => ['board_bundle_id' => 'x', 'items' => [['board_claim_id' => $c->id, 'erp_claim_id' => 41], ['board_claim_id' => $c2->id, 'erp_claim_id' => 42]]]];

        $this->actingAs($h);
        Volt::test('claims.index')->call('togglePick', $c->id)->call('togglePick', $c2->id)->assertSet('pick', [$c->id, $c2->id])
            ->call('openBundleModal')->assertSet('bundleModal', true)->assertSee('EUR 1,250.00')->assertSee(__('claims.bundle.state_linked'))
            ->call('sendBundle')->assertSet('pick', [])->assertSet('bundleModal', false);

        $c->refresh();
        $c2->refresh();
        $this->assertNotNull($c->erp_bundle_id);
        $this->assertSame($c->erp_bundle_id, $c2->erp_bundle_id);
        $this->assertSame(42, (int) $c2->erp_claim_id);
        $this->assertNotNull($c2->erp_sent_at);
        $this->assertTrue($sentAt->equalTo($c->erp_sent_at));   // 연결 = 보낸 시각 그대로
        $this->assertFalse($c->canBundle());
        $this->assertSame(Claim::CLOSED, $c2->status);   // 묶음으로 보내도 자동 종결
        Http::assertSent(function ($req) use ($c) {
            if (! str_ends_with(parse_url($req->url(), PHP_URL_PATH), '/claims/bundle')) {
                return false;
            }
            $d = $req->data();

            return $d['buyer_id'] === 7 && $d['currency'] === 'EUR' && $d['total'] == 1250 && count($d['items']) === 2
                && $d['items'][0]['board_claim_id'] === $c->id && $d['items'][1]['confirmed_amount'] == 400
                && $d['items'][1]['salesman_email'] !== '' && str_contains($d['board_bundle_id'], '-B');
        });
        $this->assertSame(2, BoardAuditLog::where('field', 'claim_erp_bundle')->count());
    }

    public function test_bundle_refused_by_erp_changes_nothing(): void
    {
        [$c, $c2, $sales, $h] = $this->approvedPair();
        $this->claimMirror = ['status' => 409, 'body' => ['message' => '다른 묶음에 이미 든 건이 있습니다']];
        $r = app(ClaimService::class)->sendBundle([$c->id, $c2->id], $h);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('다른 묶음', $r['message']);
        $this->assertNull($c->fresh()->erp_bundle_id);
        $this->assertNull($c2->fresh()->erp_sent_at);
    }

    public function test_bundle_only_same_buyer_and_approved(): void
    {
        [$c, $c2, $sales, $h] = $this->approvedPair();
        $c2->forceFill(['car_erp_buyer_id' => 99, 'buyer_name' => 'Other'])->saveQuietly();
        $this->assertSame('err_buyer', $this->bundleErr([$c->id, $c2->id], $h));
        $this->actingAs($h);
        Volt::test('claims.index')->call('togglePick', $c->id)->call('togglePick', $c2->id)
            ->assertSet('pick', [$c->id])->assertSet('bundleWarn', __('claims.bundle.other_buyer', ['buyer' => 'Arif']))   // 선택은 그대로 + 노란 경고
            ->call('openBundleModal')->assertSet('bundleModal', false)->assertSet('bundleWarn', __('claims.bundle.err_min'))->assertSee('data-bundle-warn', false);

        $c2->forceFill(['car_erp_buyer_id' => 7, 'decision' => Claim::REJECTED, 'status' => Claim::REJECTED])->saveQuietly();
        $this->assertSame('err_not_ready', $this->bundleErr([$c->id, $c2->id], $h));
        $this->assertSame('err_min', $this->bundleErr([$c->id], $h));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/claims/bundle'));
    }

    private function bundleErr(array $ids, User $h): ?string
    {
        $r = app(ClaimService::class)->sendBundle($ids, $h);
        foreach (['err_min', 'err_not_ready', 'err_buyer', 'err_currency'] as $k) {
            if ($r['message'] === __('claims.bundle.'.$k)) {
                return $k;
            }
        }

        return $r['message'];
    }

    public function test_claim_sent_to_erp_cannot_be_sent_for_approval_again(): void
    {
        [$c, $c2, $sales, $h] = $this->approvedPair();
        $this->assertTrue($c->canRequestApproval());   // 보내기 전엔 재승인 가능(종전)
        app(ClaimService::class)->sendToErp($c, $h);
        $c->refresh();
        $this->assertFalse($c->canRequestApproval());
        $this->assertSame(Claim::CLOSED, $c->status);   // ERP 로 보내면 자동 종결(2026-11-24)
        $this->expectException(\DomainException::class);
        app(ClaimService::class)->requestApproval($c, $h, ['대표' => $c->approver_user_id ?? $h->id]);
    }
}
