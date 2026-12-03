<?php

use App\Models\User;
use App\Services\CarErpReadService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * 영업 포털 — car-erp 읽기 미러(④재무) + 선적요청(③) + 서류(①②). 권위 = car-erp board-portal-api.md.
 * 전부 본인 스코프(salesman_email = Auth car_erp_salesman_email ?: email, 요청 파라미터 금지).
 * degrade: 미설정/401/5xx/403 → "조회 불가"(0원/완납 coerce 금지). 미수금 null = "환율 미입력" 보존.
 * 응답 키 = car-erp InternalPortalController/ShippingRequestController 와 정합(2026-06-18 확인).
 */
new #[Layout('components.layouts.app')] class extends Component {
    public string $tab = 'finance';

    public ?int $viewUserId = null;   // super 전용 — 다른 사용자 포털 열람 대상(본인=null). 비-super 는 무시(본인 격리 유지).

    public array $result = ['ok' => false, 'reason' => 'init', 'data' => null, 'status' => 0];

    // ③ v2 선적·B/L 묶음 (영속 묶음 + 선언형 sync). 권위 = car-erp board-portal-api.md §5.
    public string $shipSubtab = 'bundles';     // bundles(내 선적묶음·모니터) | plan(선적 계획·편집)

    public array $bundles = [];                // GET /bundles — 영속 묶음(표시전용, 재계산 금지)

    public array $shippablePool = [];          // GET /shippable — 새로 묶을 차 후보

    public array $desired = [];                // 선적 계획 편집상태: list of [key,buyer_id,buyer_name,consignee_id,consignees[],shipping_method,bl_type,vehicle_ids[]]

    public ?array $syncResult = null;          // 동기화 응답 {created,updated,cancelled,skipped,locked}

    public ?string $shipNote = null;           // 선적/서류 경고·오류 — 작은 안내
    /** 적립금 탭 — 펼친 바이어의 이력 봉투(buyer_id ⇒ 서비스 응답 그대로). 탭을 바꾸면 비운다(2026-10-29 ③). */
    public array $savingsHistory = [];

    public array $changeNote = [];             // [vehicle_id => note] 변경요청 메모 입력

    // §10 전자서명 — [batchId(또는 ids) => {signed_url,contract_no,buyer,expires_at,status}]. ERP 가 발급, board 는 URL 전달만.
    public array $signResults = [];

    // §10-2 서명 상태 폴링(칩 색) — [batchId(또는 ids) => {status,contract_no,signed_at}]. 진입/새로고침 기준(실시간 push 없음).
    public array $signStatus = [];

    // 서명 상태를 묻는 묶음 단계 = 서명 버튼이 그려지는 단계. done 은 버튼도 폴링도 없음(호출 수 상한, 2026-10-12).
    private const SIGN_POLL_STATUSES = ['requested', 'in_progress'];

    // 미수금 정렬/필터
    public string $recvSort = 'unpaid_krw';   // 기본 = 미수금 많은 순

    public string $recvDir = 'desc';

    public bool $hidePaid = true;             // 0원(완납) 숨김

    // ── 재고 4분류 (구 「매입내역」 대체) ──
    // 매입내역은 purchase_price>0 전량조회라 단조증가했다. ERP `erp/inventory` 분류를 미러해 집합을 유한하게 만든다.
    // ⚠️ 지급대기(awaiting_payment)가 [입금요청] 대상 — inStock() 이 매입 완납까지 보기 때문에
    //    미지급이 남은 차는 재고 3분류 어디에도 없다. 이 탭이 없으면 버튼 달 곳이 사라진다.
    public string $invCategory = 'awaiting_payment';

    public string $invSearch = '';

    public array $invRows = [];

    public int $invTotal = 0;

    /** 출고완료·거래완료만 누적된다 → 끊어 받는다(INV_PAGED). 나머지 3분류는 유한(영업당 20~50대)이라 전량. */
    public const INV_PAGE = 30;

    public int $invLimit = self::INV_PAGE;

    // ── 판매내역 ──
    /** 거래완료 숨김 — **서버로 보내서** 거른다(받아놓고 감추면 트래픽이 그대로다). */
    public bool $hideDoneSales = true;

    /** 바이어가 많아지면 특정 바이어까지 스크롤해야 한다 → 이름 부분일치로 좁힌다. */
    public string $buyerSearch = '';

    /** 클레임 탭 검색(바이어 · 차량번호 · 차대번호 한 칸, 2026-12-03 Jin) — board 표만 거르므로 ERP 재호출 없음. */
    public string $claimSearch = '';

    /** 판매내역 차량번호/차대번호 검색(2026-11-10 클레임 접수 진입점) — 거래완료는 기본 숨김이라 **검색 중엔 서버 제외를 풀고** 전량에서 찾는다. */
    public string $vehicleSearch = '';

    /**
     * §12 운항 필터 — ''|in_transit|arrived. **ERP 쿼리 파라미터**(진행상태와 직교라 hideDoneSales 와 동시에 걸린다).
     * ⚠️ `/sales` 만 이 필터를 읽는다. 재고(`/inventory`)는 필드만 오고 필터는 없다 — 거기 얹으면 조용히 무시된다.
     */
    public string $salesSailing = '';

    public array $monthly = [];               // 요약 탭 월별 집계(판매 건수·정산 실지급·매입)

    /** 요약 탭 월 펼침 — [YYYY-MM => batches(승인 월배치)·rows(배치 밖 지급)·total]. collectPayouts 가 채운다. */
    public array $monthlySettle = [];

    /** 요약 탭 「진행 중 정산」 — 아직 안 받은 것(confirmed/pending). paid 는 여기 없다(월별이 그린다). */
    public array $inProgress = [];

    public array $salesDetail = [];           // 판매내역 펼침용 per-vehicle (바이어별 차량 리스트)

    private const TABS = ['finance', 'receivables', 'inventory', 'sales', 'settlements', 'shipping', 'savings', 'claims'];

    /** 적립금 종류 → lang 키. 모르는 값은 원문(ERP 가 종류를 늘려도 조용히 사라지지 않게). */
    public const SAVINGS_TYPES = ['EARNED', 'USED', 'REFUND', 'ADJUSTMENT', 'CANCELLED'];

    /** 재고 4분류 — ERP `erp/inventory` 와 **같은 이름·같은 정의**. board 가 새로 만들지 않는다. */
    private const INV_CATEGORIES = ['awaiting_payment', 'general', 'pre_ship', 'shipped_out', 'completed'];

    /**
     * 거래완료(completed) 분리(2026-10-20 Jin B안) — 출고완료가 거래완료 252/256대(heymanerp)로 덮여 움직이는 차가 묻혔다.
     * 정의는 ERP 가 갖는다: completed = 거래완료 AND 운항중 아님 / shipped_out = 출고일 있음 AND completed 아님
     * (= 거래완료여도 **배 위면 출고완료에 남는다**). 둘 다 누적·ERP 가 잘라 주는 목록이라 board 에서 거르면 [더 보기]가 어긋난다.
     * ⚠️ ERP 가 completed 를 모르면 422 → 탭이 degrade 배너로 뜬다. 배포 순서 = ERP 먼저.
     */
    public const INV_PAGED = ['shipped_out', 'completed'];

    /**
     * 월별 집계 — 날짜 있는 리스트(판매/정산/매입)에서 YYYY-MM 별 집계.
     * 판매는 통화 혼재라 건수만(합산 무의미). 정산 실지급·매입가는 원화 합산.
     * 미수금은 날짜 없어 제외. (car-erp 정산 바이어 추가 시 buyer 차원 확장 가능.)
     */
    private function buildMonthly(string $email, bool $withSettlement = true): array
    {
        $svc = $this->svc();
        $m = [];
        // $dateKeys = 문자열 1개 또는 폴백 배열(앞에서부터 처음 채워진 값 사용).
        $bump = function (array $env, string|array $dateKeys, ?string $amtKey, string $cnt, ?string $sum) use (&$m) {
            if (! ($env['ok'] ?? false)) {
                return;
            }
            foreach ((array) data_get($env['data'], 'data', []) as $r) {
                $d = null;
                foreach ((array) $dateKeys as $dk) {
                    if ($d = data_get($r, $dk)) {
                        break;
                    }
                }
                if (! $d) {
                    continue;
                }
                $key = substr((string) $d, 0, 7);   // YYYY-MM
                $m[$key][$cnt] = ($m[$key][$cnt] ?? 0) + 1;
                if ($amtKey && $sum) {
                    $m[$key][$sum] = ($m[$key][$sum] ?? 0) + (float) (data_get($r, $amtKey) ?? 0);
                }
            }
        };
        $bump($svc->sales($email), 'sale_date', null, 'sales_cnt', null);
        if ($withSettlement) {
            $this->collectPayouts($svc->payoutBatches($email), $m);
        } else {
            $this->monthlySettle = [];   // 정산 숨김 — ERP 월배치를 부르지도, 상세를 남기지도 않는다
        }
        $bump($svc->purchases($email), 'purchase_date', 'purchase_price', 'purch_cnt', 'purch_sum');
        krsort($m);   // 최근 월 먼저

        return $m;
    }

    /**
     * 진행 중 정산 — **아직 안 받은 것**(ERP 정산처리 탭의 본인 몫 미러). 월별 표(= 받은 것)와 짝을 이룬다.
     *
     * 소스 = `GET /settlements`(상태 필터가 없어 pending·confirmed·paid 를 전부 준다).
     * 여기서는 **`paid` 를 버린다** — 지급된 건 월배치 미러(`collectPayouts`)가 이미 그린다.
     * 안 버리면 같은 돈이 「진행 중」과 「월별」에 두 번 뜬다.
     *
     * - `pending`  = 거래완료로 정산이 생겼지만 관리가 **확정 전** → 금액이 아직 움직인다(비용 9개·환율).
     * - `confirmed`= 금액 확정, 다음 월배치를 기다리는 중.
     * 🚨 둘을 한 덩어리로 합치지 말 것. pending 금액을 "받을 돈"으로 읽으면 확정에서 줄었을 때 분쟁이 된다
     *    — 화면도 라벨을 「예상」으로 두고 두 상태를 갈라 그린다.
     * ⚠️ pending 은 confirmed_at·paid_at 이 둘 다 없다 = **월 축이 없다.** 그래서 월별 표에 못 걸고
     *    별도 섹션이어야 한다(Jin 구상과 같은 구조).
     */
    private function collectInProgress(string $email): void
    {
        $this->inProgress = [];
        $env = $this->svc()->settlements($email);
        if (! ($env['ok'] ?? false)) {
            return;
        }
        // 표시 순서(곧 받을 것부터). ⚠️ 이 목록은 **화이트리스트가 아니다** — 여기 없는 상태도 담는다.
        //    ERP KPI 「정산 대기」는 pending·calculating·confirmed 를 센다(InternalPortalController::finance).
        //    board 가 아는 상태만 담으면 그 차가 화면에서 안 맞고, 무엇보다 **진행 중인 정산이 조용히 사라진다**.
        $order = ['confirmed', 'calculating', 'pending'];
        $rows = $sum = [];
        foreach ((array) data_get($env['data'], 'data', []) as $r) {
            $st = (string) (data_get($r, 'status') ?? '');
            if ($st === '' || $st === 'paid') {
                continue;   // paid = 받은 것(월배치 미러가 그린다). 여기 담으면 같은 돈이 두 번 뜬다.
            }
            $rows[$st][] = $r;
            $sum[$st] = ($sum[$st] ?? 0.0) + (float) (data_get($r, 'actual_payout') ?? 0);
        }
        if ($rows === []) {
            return;
        }
        // 아는 상태를 정해진 순서로 앞에, 모르는 상태는 뒤에(라벨이 없으면 화면이 원문을 그대로 찍는다).
        uksort($rows, function (string $a, string $b) use ($order) {
            $ia = array_search($a, $order, true);
            $ib = array_search($b, $order, true);

            return [$ia === false, $ia === false ? $a : $ia] <=> [$ib === false, $ib === false ? $b : $ib];
        });
        foreach ($rows as $st => $list) {
            usort($list, fn ($x, $y) => (string) (data_get($y, 'confirmed_at') ?? '') <=> (string) (data_get($x, 'confirmed_at') ?? ''));
            $rows[$st] = $list;
        }
        $this->inProgress = ['rows' => $rows, 'sum' => $sum, 'total' => array_sum($sum)];
    }

    /**
     * 정산 = **승인된 ERP 월배치 미러**(`GET /payout-batches`, car-erp board-portal-api.md §13).
     * 합계뿐 아니라 배치·행 자체를 월별로 남긴다(`$monthlySettle` = 월 펼침 상세).
     *
     * 월 = **받은 달**. 배치는 `decided_at`(승인=지급 시점, 없으면 귀속월 1일), 배치 밖은 `paid_at`.
     * 두 갈래가 사실 같은 축이다 — ERP `execute()` 가 배치 승인 시점에 멤버 `paid_at = now()` 를 찍는다.
     * 배치의 귀속월(`month`)은 **펼침 안 라벨로만** 쓴다(「2026-07월분 배치」).
     *
     * 🚨 **배치 밖 지급(`unbatched_paid`)이 예외가 아니다.** 배치는 2026-07 에 생긴 개념이라 그 전 정산은
     *    속할 배치가 없고 **영원히 배치 밖**이다. car-erp 실측(2026-08-31) ssancarerp = paid 전량(3,815건)이
     *    배치 밖·승인 배치 0건. 그래서 그 달 수령액 = **Σ net_payout + Σ unbatched_paid** 이고,
     *    화면에서도 배치 밖을 각주가 아니라 **기본 형태**로 그린다(그러지 않으면 ssancarboard 는 전부가 각주다).
     *
     * ⚠️ `net_payout` 은 **그대로 쓴다**(ERP `recomputeTotal()` 과 일치 검증됨) — settlement_total+adjustment_total
     *    로 다시 계산하지 않는다. 월 합계만 ERP 값을 **합산**한다(재계산 아님).
     */
    private function collectPayouts(array $env, array &$m): void
    {
        $this->monthlySettle = [];
        if (! ($env['ok'] ?? false)) {
            return;
        }
        $bumpMonth = function (string $key, float $amt, int $cnt) use (&$m) {
            $m[$key]['settle_cnt'] = ($m[$key]['settle_cnt'] ?? 0) + $cnt;
            $m[$key]['settle_sum'] = ($m[$key]['settle_sum'] ?? 0) + $amt;
            $this->monthlySettle[$key]['total'] = ($this->monthlySettle[$key]['total'] ?? 0) + $amt;
        };

        foreach ((array) data_get($env['data'], 'data', []) as $b) {
            // decided_at 이 없으면(이론상) 귀속월로 떨어뜨린다 — 월 없는 배치를 버리면 돈이 사라진다.
            $d = data_get($b, 'decided_at') ?: (data_get($b, 'month').'-01');
            $key = substr((string) $d, 0, 7);
            $bumpMonth($key, (float) (data_get($b, 'net_payout') ?? 0), count((array) data_get($b, 'settlements', [])));
            $this->monthlySettle[$key]['batches'][] = $b;

            // ⏸ 지급보류 · ➕ 지급추가(ERP payout_holds 미러, Jin 2026-11-09 — 「요약 월 행 뱃지 + 눌러서 줄 목록」만).
            // ERP 가 보낸 합(`held_total`·`extra_total`, cancelled 제외)을 **그대로** 쓴다 — 줄을 다시 더하지 않고, settle_sum 에서
            // 빼거나 더하지도 않는다(실송금 계산 없음 = Jin (가)). 키가 없으면(옛 ERP) 아무것도 남기지 않아 뱃지가 안 뜬다.
            // ➕ 는 **보류가 흡수하지 않은 추가만**(`extra_outside_total`, Jin 2026-11-09 「보류 1,321만과 추가 300만이 따로 서면 중복으로 보인다」).
            // 보류 한도 = 지급합계 + 추가 라서 보류가 지급합계를 넘은 만큼(`held_extra_part`)은 추가를 흡수한 것 → ⏸ 안에 「지급 X + 추가 Y」로.
            // 키가 없으면(구 ERP) 종전처럼 `extra_total`.
            $extraTotalKey = array_key_exists('extra_outside_total', (array) $b) ? 'extra_outside_total' : 'extra_total';
            foreach (['hold' => ['holds', 'held_total'], 'extra' => ['extras', $extraTotalKey]] as $kind => [$linesKey, $totalKey]) {
                $lines = (array) data_get($b, $linesKey, []);
                if ($lines === [] && ! data_get($b, $totalKey)) {
                    continue;
                }
                $m[$key][$kind.'_sum'] = ($m[$key][$kind.'_sum'] ?? 0) + (float) (data_get($b, $totalKey) ?? 0);
                foreach ($lines as $l) {
                    $m[$key][$kind.'_lines'][] = $l;
                }
            }
            if ((float) (data_get($b, 'held_extra_part') ?? 0) != 0.0) {
                $m[$key]['hold_payout_part'] = ($m[$key]['hold_payout_part'] ?? 0) + (float) (data_get($b, 'held_payout_part') ?? 0);
                $m[$key]['hold_extra_part'] = ($m[$key]['hold_extra_part'] ?? 0) + (float) data_get($b, 'held_extra_part');
            }
        }

        foreach ((array) data_get($env['data'], 'unbatched_paid', []) as $r) {
            if (! ($d = data_get($r, 'paid_at'))) {
                continue;
            }
            $key = substr((string) $d, 0, 7);
            $bumpMonth($key, (float) (data_get($r, 'actual_payout') ?? 0), 1);
            $this->monthlySettle[$key]['rows'][] = $r;
        }
    }

    /** 미수금 컬럼 정렬 토글. */
    public function sortRecv(string $key): void
    {
        if ($this->recvSort === $key) {
            $this->recvDir = $this->recvDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->recvSort = $key;
            $this->recvDir = in_array($key, ['unpaid_krw', 'exchange_rate'], true) ? 'desc' : 'asc';
        }
    }

    public function mount(): void
    {
        if (Auth::user()->isSales()) {
            $this->share_manager_ids = Auth::user()->managingUsers()->pluck('users.id')->map(fn ($v) => (int) $v)->all();
        }
        $this->load();
    }

    /**
     * 서버 재조회가 필요한 입력만 여기서 다시 부른다.
     * 재고 검색·거래완료 숨김은 **ERP 쿼리 파라미터**라 화면 필터링과 달리 재요청이 있어야 반영된다.
     * (바이어 검색은 by-buyer 응답을 화면에서 좁히는 것뿐이라 재조회 없음.)
     */
    public function updated(string $prop): void
    {
        if ($prop === 'invSearch') {
            $this->invLimit = self::INV_PAGE;
            $this->load();
        }
        if ($prop === 'hideDoneSales' || $prop === 'vehicleSearch') {
            $this->load();
        }
    }

    /** 판매내역 행에서 [클레임 접수] — 드로어(claims.intake)에 ERP 행 스냅샷 + 명의 영업(지금 보고 있는 사용자)을 넘긴다. */
    public function openClaimIntake(array $row): void
    {
        if ($this->proxyWriteBlocked()) {
            return;
        }
        $this->dispatch('open-claim-intake', row: $row, salesmanId: ($this->viewingUser() ?? Auth::user())->id);
    }

    /** 이 포털 사용자(명의 영업)의 열린 클레임 — ERP vehicle_id → 상태 라벨(판매내역 행 칩). */
    #[Computed]
    public function claimChips(): array
    {
        $uid = ($this->viewingUser() ?? Auth::user())->id;

        return \App\Models\Claim::where('salesman_user_id', $uid)->where('status', '!=', \App\Models\Claim::CLOSED)
            ->get(['car_erp_vehicle_id', 'status'])->mapWithKeys(fn ($c) => [(int) $c->car_erp_vehicle_id => $c->statusLabel()])->all();
    }

    /**
     * 포털 「클레임」 탭(2026-12-03 Jin «클레임 받았던 바이어들만 얼마를 받았는지») — 이 포털 주인(접수 명의 영업 `salesman_user_id`)의
     * 클레임을 바이어별로 묶는다. 받은 금액 = **최종 승인된 확정 금액**(`decision=approved` 의 `confirmed_amount`, 클레임 통화별 합) —
     * 반려·진행 중은 0 으로 세지 않고 건수만. 클레임이 없는 바이어는 안 나온다. board 클레임 표만 본다(ERP 호출 없음).
     *
     * @return list<array{buyer:string, claims:\Illuminate\Support\Collection, received:array<string,float>, in_progress:int, rejected:int}>
     */
    public function claimBuyers(): array
    {
        $uid = ($this->viewingUser() ?? Auth::user())->id;
        $claims = \App\Models\Claim::where('salesman_user_id', $uid)->latest('id')->get();
        // 검색 — 바이어 이름 · 차량번호(공백 무시) · 차대번호 부분일치. 바이어가 맞으면 그 바이어 건 전부, 차가 맞으면 그 건만.
        $q = preg_replace('/\s+/u', '', mb_strtolower(trim($this->claimSearch)));
        if ($q !== '') {
            $claims = $claims->filter(fn ($c) => str_contains(preg_replace('/\s+/u', '', mb_strtolower((string) $c->buyer_name)), $q)
                || str_contains(mb_strtolower(preg_replace('/\s+/u', '', (string) $c->vehicle_number)), $q)
                || str_contains(mb_strtolower((string) $c->vin), $q));
        }

        return $claims->groupBy(fn ($c) => $c->car_erp_buyer_id ? 'id:'.$c->car_erp_buyer_id : 'name:'.mb_strtolower(trim((string) $c->buyer_name)))
            ->map(function ($group) {
                $received = [];
                foreach ($group as $c) {
                    if ($c->decision === \App\Models\Claim::APPROVED && $c->confirmed_amount !== null) {
                        $cur = $c->claim_currency ?: ($c->sale_currency ?: '');
                        $received[$cur] = ($received[$cur] ?? 0) + (float) $c->confirmed_amount;
                    }
                }

                return [
                    'buyer' => (string) ($group->first()->buyer_name ?: ''),
                    'claims' => $group,
                    'received' => $received,
                    'in_progress' => $group->filter(fn ($c) => $c->decision === null && $c->status !== \App\Models\Claim::CLOSED)->count(),
                    'rejected' => $group->where('decision', \App\Models\Claim::REJECTED)->count(),
                ];
            })->values()->all();
    }

    public function setTab(string $tab): void
    {
        if (! in_array($tab, self::TABS, true)) {
            return;
        }
        if ($tab === 'settlements' && $this->settlementHidden()) {
            return;   // 정산 숨김 열람 — 탭 버튼도 없지만 호출이 와도 무시
        }
        $this->tab = $tab;
        $this->syncResult = null;
        $this->shipNote = null;
        $this->savingsHistory = [];
        $this->load();
    }

    public function reload(): void
    {
        $this->load();
        // 버튼 글자가 「갱신 중…」→「갱신됨 ✓」→「갱신」으로 돌아가게(Jin 2026-10-14 — 눌린 건지 반영된 건지 보이게, 공간은 안 쓰기).
        $this->dispatch('portal-reloaded');
    }

    private function svc(): CarErpReadService
    {
        return app(CarErpReadService::class);
    }

    /**
     * car-erp 영업 매칭 이메일 — 오버라이드 우선, 없으면 로그인.
     * super 가 다른 사용자를 열람 중이면 그 사용자 기준(서버 isSuper 게이트). 비-super 는 항상 본인.
     */
    /**
     * 포털에서 ERP 로 보낸 요청 = 감사 행 1개(2026-11-04 Jin 「요청한 것도 기록에 남아야지」 · board 모든 행위는 감사 행).
     * 누가(로그인 사용자) · 누구 명의로(대리실행이면 그 영업 — `as`) · 어느 차(ERP id → board 에 있는 차는 차량번호) · 무엇을 · 결과.
     * 차 1대이고 board 매물이 있으면 그 매물에 붙인다(감사 화면 차량 칸). 보낸 원문·ERP 응답은 전송 표(`CarErpReadService::logWrite`).
     */
    private function logErpWrite(string $action, array $detail, array $vehicleIds, array $res, array $extra = []): void
    {
        $vehicleIds = array_values(array_unique(array_map('intval', $vehicleIds)));
        $listings = $vehicleIds === [] ? collect() : \App\Models\PurchaseListing::withoutGlobalScopes()->whereNull('deleted_at')
            ->whereIn('car_erp_vehicle_id', $vehicleIds)->get(['id', 'vehicle_number', 'car_erp_vehicle_id']);
        $ok = (bool) ($res['ok'] ?? false);
        try {
            \App\Models\BoardAuditLog::create([
                'user_id' => Auth::id(),
                'purchase_listing_id' => count($vehicleIds) === 1 ? $listings->first()?->id : null,
                'action' => $action, 'field' => $action, 'old_value' => null,
                'new_value' => json_encode(array_filter([
                    'as' => $this->isViewingOther() ? $this->salesmanEmail() : null,
                    'erp_vehicle_ids' => $vehicleIds ?: null,
                    'vehicles' => $listings->pluck('vehicle_number')->all() ?: null,
                ], fn ($v) => $v !== null) + $detail + ['result' => $ok ? 'ok' : 'failed', 'status' => $res['status'] ?? null]
                    + array_filter($extra, fn ($v) => $v !== null && $v !== []), JSON_UNESCAPED_UNICODE),
                'ip_address' => \App\Models\BoardAuditLog::currentIp(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function salesmanEmail(): string
    {
        $u = $this->viewingUser() ?? Auth::user();

        return $u->car_erp_salesman_email ?: $u->email;
    }

    /**
     * 남의 포털을 **볼** 수 있나 — super + 업무관리자(2026-10-23 Jin). 비-해당은 빈 목록.
     * ⚠️ **대신 실행(쓰기)은 super 만**(2026-10-14 Jin 결정 1 그대로) — `proxyWriteBlocked()` 가 막는다.
     */
    /**
     * 내 포털을 공유할 관리(role=manager) id 목록 — **영업 본인이 포털에서 찍는다**(2026-11-02 Jin 「ERP 처럼 영업이 본인 정보를 공유할 사람을 찍게」,
     * 영업은 /users 를 못 보므로 여기). 저장 = `manager_salesman` pivot(car-erp 이름 그대로). 찍힌 관리는 이 영업의 매입예정·포털을 보고(정산 빼고)
     * 요청·선적요청을 대신 보낸다. 업무관리자·super 는 지정 없이 전체를 보므로 후보에서 뺀다(permission=user 인 관리만).
     *
     * @var list<int>
     */
    public array $share_manager_ids = [];

    /** 공유 후보 = 활성 관리(role=manager, permission=user). */
    #[Computed]
    public function managerCandidates()
    {
        return User::where('role', 'manager')->where('permission', 'user')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']);
    }

    /** 영업만 — 후보 밖 id 는 버리고 sync. 바뀌면 감사 행(Jin 「모든 건 로그」). */
    public function saveSharing(): void
    {
        $u = Auth::user();
        if (! $u->isSales()) {
            return;
        }
        $allowed = $this->managerCandidates->pluck('id')->map(fn ($v) => (int) $v)->all();
        $after = collect($this->share_manager_ids)->map(fn ($v) => (int) $v)->filter(fn ($id) => in_array($id, $allowed, true))->unique()->sort()->values()->all();
        $before = $u->managingUsers()->pluck('users.id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        if ($after !== $before) {
            $u->managingUsers()->sync($after);
            \App\Models\BoardAuditLog::create([
                'user_id' => $u->id, 'purchase_listing_id' => null, 'action' => 'user_shared_managers', 'field' => 'user_shared_managers',
                'old_value' => json_encode(['user' => $u->name, 'ids' => $before], JSON_UNESCAPED_UNICODE),
                'new_value' => json_encode(['user' => $u->name, 'ids' => $after,
                    'names' => User::whereIn('id', $after)->orderBy('name')->pluck('name')->all()], JSON_UNESCAPED_UNICODE),
            ]);
        }
        $this->share_manager_ids = $after;
        $this->dispatch('sharing-updated');
    }

    #[Computed]
    public function portalUsers()
    {
        $me = Auth::user();
        if ($me->seesAllPortals()) {
            return User::whereIn('role', ['sales', 'manager'])
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'email', 'car_erp_salesman_email']);
        }
        // 관리(role) — `/users` 에서 지정받은 담당 영업만(2026-11-02 Jin, car-erp manager_salesman 미러). 활성·영업 role 은 읽을 때 걸러 해제 없이도 안전.
        if ($me->isManager()) {
            return $me->managedSalesmanUsers()
                ->where('role', 'sales')->where('is_active', true)
                ->orderBy('name')
                ->get(['users.id', 'users.name', 'users.role', 'users.email', 'users.car_erp_salesman_email']);
        }

        return collect();
    }

    /** 현재 열람 중인 사용자 — 열람 권한자가 지정했고 목록에 있는 유효 대상일 때만. 그 외 null=본인. */
    private function viewingUser(): ?User
    {
        if ($this->viewUserId === null || ! Auth::user()->canViewOthersPortal()) {
            return null;
        }

        return $this->portalUsers->firstWhere('id', $this->viewUserId);
    }

    /**
     * 정산 관련 전부 숨김(2026-11-02 Jin) — 담당 영업을 지정받은 **관리(role)** 가 남의 포털을 볼 때. super·업무관리자는 종전대로 정산 포함.
     * 🚨 화면만 가리지 않는다 — public 프로퍼티는 스냅샷으로 브라우저에 내려가므로 `load()` 가 서버에서 정산 호출을 건너뛰고 응답 키를 걷어낸다.
     */
    public function settlementHidden(): bool
    {
        return $this->isViewingOther() && ! Auth::user()->seesAllPortals();
    }

    /** 정산·지급·마진 키를 재귀로 제거(ERP `/finance`·by-buyer 행의 settlement_pending_count·payout_*·margin_rate 등 — 이름 패턴 거부가 열거보다 안전). */
    private function stripSettlement(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        $out = [];
        foreach ($v as $k => $x) {
            if (is_string($k) && preg_match('/settle|payout|margin/i', $k)) {
                continue;
            }
            $out[$k] = $this->stripSettlement($x);
        }

        return $out;
    }

    /** 화면에 표시할 열람 대상 이름(본인 또는 super 가 선택한 사용자). */
    public function viewingName(): string
    {
        return ($this->viewingUser() ?? Auth::user())->name;
    }

    /** 다른 사용자를 열람 중인가(super·업무관리자). */
    public function isViewingOther(): bool
    {
        return $this->viewingUser() !== null;
    }

    /**
     * 업무관리자가 남의 포털을 보는 중이면 **쓰기 전부 차단**(조회 전용) — 요청은 그 영업 명의로 ERP·알림톡까지 나간다.
     * super 는 대신 실행 허용(2026-08-18 §14-10). **담당 관리(영업이 공유한 관리)도 대신 실행**(2026-11-02 Jin — 「계약금·매입잔금·대표계약금
     * 이런 것도 보낼 수 있고」, ERP 관리와 같은 맥락) — 정산만 숨긴다. 쓰기 진입점마다 이걸 먼저 본다.
     */
    public function proxyWriteBlocked(): bool
    {
        return $this->isViewingOther() && ! Auth::user()->isSuper() && ! $this->actingAsTeamManager();
    }

    /** 담당 관리로서 공유받은 영업을 보는 중인가(viewingUser 가 non-null 이면 이미 지정 목록 안의 영업이다). */
    public function actingAsTeamManager(): bool
    {
        $me = Auth::user();

        return $this->isViewingOther() && $me->isManager() && ! $me->hasFullAccess();
    }

    /** super — 열람 대상 변경(이름 클릭). null=본인. 비-super 는 무시(본인 격리). 목록 밖 id 도 무시. */
    public function viewUser(?int $id): void
    {
        if (! Auth::user()->canViewOthersPortal()) {
            return;
        }
        $this->viewUserId = ($id !== null && $this->portalUsers->contains('id', $id)) ? $id : null;
        if ($this->tab === 'settlements' && $this->settlementHidden()) {
            $this->tab = 'finance';   // 정산내역 탭을 보던 중 지정 영업으로 바꾸면 요약으로
        }
        // 대상이 바뀌면 선적 편집상태(이전 사용자 차량 id)를 초기화.
        $this->reset(['bundles', 'shippablePool', 'desired', 'syncResult', 'shipNote', 'changeNote', 'signResults', 'signStatus', 'reqPick', 'reqResult', 'reqNote', 'reqAmount']);
        unset($this->boardRequests, $this->chipMap);
        $this->load();
    }

    private function load(): void
    {
        $email = $this->salesmanEmail();
        $svc = $this->svc();
        $this->result = match ($this->tab) {
            'receivables' => $svc->receivables($email),
            'inventory' => $this->loadInventory($email, $svc),
            // 판매·정산 = 바이어별 집계(통화별 판매합 / 정산 payout). 같은 by-buyer 엔드포인트.
            'sales', 'settlements' => $svc->byBuyer($email),
            // 적립금(2026-10-29 ③) = 같은 by-buyer 행의 `savings_balances[]`(ERP 가 동봉). 이력은 펼칠 때 1건씩(toggleSavings).
            'savings' => $svc->byBuyer($email),
            // 클레임(2026-12-03 Jin) = board 클레임 표만 본다(ERP 호출 없음) — 목록은 화면이 claimBuyers() 로 그린다.
            'claims' => ['ok' => true, 'status' => 200, 'data' => null, 'reason' => null],
            'shipping' => $this->loadShipping($email, $svc),
            default => $svc->finance($email),
        };
        // 판매내역 = by-buyer(헤더) + per-vehicle 상세(펼침용 차량 리스트).
        $this->salesDetail = [];
        if ($this->tab === 'sales') {
            // 거래완료 제외·운항 필터 모두 **서버측**이다(인덱스 컬럼 / ERP scopeSailing) — 받아놓고 감추면 트래픽이 그대로다.
            // 차량 검색 중엔 거래완료 제외를 푼다 — 클레임은 거래완료 차에서 온다(2026-11-10).
            $s = $svc->sales($email, ($this->hideDoneSales && trim($this->vehicleSearch) === '') ? ['거래완료'] : [], $this->salesSailing);
            $this->salesDetail = ($s['ok'] ?? false) ? (array) data_get($s['data'], 'data', []) : [];
        }
        // 정산 숨김 열람(관리 → 지정 영업) — 응답에 섞인 정산·지급·마진 키를 서버에서 걷어낸다(스냅샷 누출 방지). 정산내역 탭은 setTab 이 막는다.
        $hide = $this->settlementHidden();
        if ($hide) {
            $this->result['data'] = $this->stripSettlement($this->result['data'] ?? null);
            $this->salesDetail = $this->stripSettlement($this->salesDetail);
        }
        // 요약 탭 = 합계 + 월별(판매/정산/매입). 다른 탭은 월별 불필요.
        $this->monthly = $this->tab === 'finance' ? $this->buildMonthly($email, withSettlement: ! $hide) : [];
        if ($this->tab === 'finance' && ! $hide) {
            $this->collectInProgress($email);   // 아직 안 받은 정산(월별 표와 짝) — 요약 탭에서만.
        } else {
            $this->monthlySettle = [];   // 다른 탭에서 stale 상세가 남지 않게(펼침은 요약 탭 전용).
            $this->inProgress = [];
        }
    }

    /**
     * 재고 로딩 — 카테고리 하나만 받는다(탭 전환 = 재조회). 반환 = degrade 봉투.
     * shipped_out 만 limit/offset(누적되는 유일한 분류) — 나머지는 전량.
     *
     * 정렬(2026-09-22 Jin): 출고 전 3분류는 ERP 가 `purchase_date` **오름차순**으로 준다
     * (car-erp `InternalPortalController::inventory` 실측) → 방금 등록한 차가 맨 아래로 밀린다.
     * 전량이 오므로 화면에서 최신 우선으로 뒤집는다(옛 「매입내역」 이 하던 그대로 — 4분류 교체 때 빠졌다).
     * ⚠️ 출고완료는 건드리지 않는다 — ERP 가 출고일 역순으로 **잘라서** 주는 페이지라, 여기서 다른 축으로
     *    재정렬하면 [더 보기]가 집합은 출고일로 키우고 표시는 매입일로 하는 어긋난 목록이 된다.
     */
    private function loadInventory(string $email, CarErpReadService $svc): array
    {
        $paged = in_array($this->invCategory, self::INV_PAGED, true);
        $env = $svc->inventory($email, $this->invCategory, $this->invSearch, $paged ? $this->invLimit : null);

        $rows = ($env['ok'] ?? false) ? (array) data_get($env['data'], 'data', []) : [];
        $this->invRows = $paged ? $rows : $this->latestFirst($rows, 'purchase_date');
        $this->invTotal = (int) data_get($env['data'], 'total', count($this->invRows));

        return $env;
    }

    public function setInvCategory(string $c): void
    {
        if (! in_array($c, self::INV_CATEGORIES, true)) {
            return;
        }
        $this->invCategory = $c;
        $this->invLimit = self::INV_PAGE;   // 분류를 바꾸면 [더 보기] 깊이는 초기화
        $this->load();
    }

    /** 출고완료 [더 보기] — offset 이 아니라 limit 을 키운다(중복·누락 없이 한 번에 다시 받음). */
    public function invMore(): void
    {
        $this->invLimit += self::INV_PAGE;
        $this->load();
    }

    public function hasMoreInventory(): bool
    {
        return in_array($this->invCategory, self::INV_PAGED, true) && count($this->invRows) < $this->invTotal;
    }

    /** §12 운항 필터 토글 — wire:model 이 아니라 메서드다(updated() 가 안 잡아 재조회가 조용히 빠진다). */
    public function setSalesSailing(string $phase): void
    {
        if ($phase !== '' && ! in_array($phase, CarErpReadService::SAILING_PHASES, true)) {
            return;
        }
        $this->salesSailing = $phase;
        $this->load();
    }

    /**
     * ERP 가 §12 운항 필드를 보내는가 — **행에 키가 있는지**로 본다. 값 null 은 "배 안 탐"이라 정상이고,
     * 키 자체가 없으면 car-erp §12 배포 전이다(2026-08-09 현재 운영이 그 상태). 그때 필터 pill 을 띄우면
     * ERP 가 파라미터를 무시하므로 "운항중만 보기인데 전부 보이는" 거짓 화면이 된다.
     *
     * ⚠️ 필터가 걸린 동안은 무조건 true — 0건이 나와도 되돌릴 버튼이 남아 있어야 한다.
     *
     * @param  array<int, mixed>  $rows
     */
    public function sailingSupported(array $rows): bool
    {
        if ($this->salesSailing !== '') {
            return true;
        }
        foreach ($rows as $r) {
            if (is_array($r) && array_key_exists('sailing', $r)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 선적 로딩 — /bundles(영속 묶음) + /shippable(새 차) → 편집상태(desired) 시드.
     * desired = requested(미착수) 묶음 + 새 묶음(batch_id null). in_progress/done/issued 는 안 담는다(잠금).
     * ⚠️ **requested 묶음은 payload 유지용으로만 담는다**(2026-10-14 Jin — 「ERP 에서 묶었으면 선적묶음에서 보여야지, 계획에서
     *    선택돼 있으면 누가 쓰나」). 계획 화면엔 **새 묶음만** 그리고, requested 묶음은 화면·편집 모두 불가(`/sync` 가 선언형이라
     *    payload 에서 빼면 ERP 가 자동 취소하므로 **그대로 실어 보내야** 한다). 취소·변경요청은 「내 선적묶음」에서.
     * 반환 = /bundles degrade 봉투.
     */
    private function loadShipping(string $email, CarErpReadService $svc): array
    {
        $env = $svc->bundles($email);
        $this->bundles = ($env['ok'] ?? false) ? (array) data_get($env['data'], 'data', []) : [];

        // §10-2 각 묶음 전자서명 상태 폴링(칩) — 진입/새로고침 기준. degrade(미설정/403/5xx)면 그 묶음은 칩 없음("요청"만).
        // ⚠️ **서명 블록이 그려지는 묶음(requested·in_progress)만** 묻는다(2026-10-12 Jin). /bundles 는 전 상태를 주고
        //    묶음은 영원히 쌓인다 — 운영 실측 heymanerp 영업 1명 묶음 44개 = 탭 한 번에 46 호출(직렬·timeout 20s).
        //    throttle 은 분당 120·영업 이메일 공유 버킷이라 1분에 2~3번 열면 429 → 칩·묶음 목록이 로그 없이 "조회 불가".
        //    done 묶음엔 서명 블록 자체를 안 그리므로(상태 모르는 「요청」 버튼 = 미서명 링크 무효화 사고) 폴링도 안 한다.
        $this->signStatus = [];
        foreach ($this->bundles as $b) {
            if (! in_array($b['ship_status'] ?? $b['status'] ?? '', self::SIGN_POLL_STATUSES, true)) {
                continue;
            }
            $vids = collect(data_get($b, 'vehicles', []))->pluck('vehicle_id')->map(fn ($i) => (int) $i)->filter()->values()->all();
            if ($vids === []) {
                continue;
            }
            $this->pollSignStatus($svc, $email, $vids, ($b['batch_id'] ?? null) ?: implode('-', $vids));
        }

        $shipEnv = $svc->shippable($email);
        $this->shippablePool = ($shipEnv['ok'] ?? false) ? (array) data_get($shipEnv['data'], 'data', []) : [];

        // car-erp /bundles 선적단계 키 = ship_status (status 폴백). requested 만 편집(desired) 대상.
        $this->desired = collect($this->bundles)
            ->filter(fn ($b) => ($b['ship_status'] ?? $b['status'] ?? '') === 'requested')
            ->map(fn ($b) => [
                'key' => 'b:'.($b['batch_id'] ?? uniqid()),
                'batch_id' => $b['batch_id'] ?? null,
                // buyer/consignee 는 객체{id,name} 기대. car-erp 가 이름 문자열이면 id=null → 아래 sync 가드가 차단.
                'buyer_id' => data_get($b, 'buyer.id'),
                'buyer_name' => is_array($b['buyer'] ?? null) ? data_get($b, 'buyer.name') : ($b['buyer'] ?? null),
                'consignee_id' => data_get($b, 'consignee.id'),
                'consignees' => (array) data_get($b, 'consignees', []),
                'shipping_method' => $b['shipping_method'] ?? 'RORO',
                'bl_type' => $b['bl_type'] ?? null,
                // 포워딩사·운임비도 buyer 와 같은 객체/스칼라로 되돌아온다(2026-08-12) — 다시 열었을 때 값이 살아야 한다.
                'forwarding_company_id' => data_get($b, 'forwarding_company.id'),
                'transport_fee_usd_total' => data_get($b, 'transport_fee_usd_total'),
                'vehicle_ids' => collect(data_get($b, 'vehicles', []))->pluck('vehicle_id')->map(fn ($i) => (int) $i)->values()->all(),
            ])->values()->all();

        // 바이어별 펼침 UI 용 — pool 차가 있는 바이어마다 **새 묶음**(batch_id null) 1개 시드(차 안 담으면 sync 에서 제외).
        // ⚠️ requested 묶음이 있는 바이어도 시드한다(2026-10-14) — 요청된 묶음은 계획 화면에 안 그리므로 새 차를 담을 그릇이 따로 있어야 한다.
        //    (종전엔 requested 묶음이 있으면 건너뛰어 그 묶음에 차를 추가하게 했다 — 그 경로는 폐지.)
        $seeded = [];
        foreach (collect($this->shippablePool)->groupBy(fn ($v) => (int) data_get($v, 'buyer.id')) as $bid => $cars) {
            $bid = (int) $bid;
            if ($bid === 0 || in_array($bid, $seeded, true)) {
                continue;
            }
            $first = $cars->first();
            $this->desired[] = [
                'key' => 'n:'.$bid,
                'batch_id' => null,
                'buyer_id' => $bid,
                'buyer_name' => data_get($first, 'buyer.name'),
                'consignee_id' => null,
                'consignees' => (array) data_get($first, 'consignees', []),
                'shipping_method' => 'RORO',
                'bl_type' => null,
                'forwarding_company_id' => null,
                'transport_fee_usd_total' => null,
                'vehicle_ids' => [],
            ];
            $seeded[] = $bid;
        }

        return $env;
    }

    public function setShipSubtab(string $sub): void
    {
        $this->shipSubtab = in_array($sub, ['bundles', 'plan'], true) ? $sub : 'bundles';
        $this->syncResult = null;
        $this->shipNote = null;
    }

    /**
     * §10-2 서명 상태 한 묶음 조회 → `signStatus[$key]`. none/degrade 면 칩 없음(키 미설정 = "요청" 버튼).
     * 키 = batch_id(영속 묶음) 또는 차량 id 를 `-` 로 이은 것(계획 그룹, `_sales-docs` 의 `$signKey` 와 같은 식).
     */
    private function pollSignStatus(CarErpReadService $svc, string $email, array $vids, string $key): void
    {
        $sres = $svc->signingStatus($email, $vids);
        $status = ($sres['ok'] ?? false) ? data_get($sres, 'data.status') : null;
        if ($status && $status !== 'none') {
            $this->signStatus[$key] = [
                'status' => $status,
                'contract_no' => data_get($sres, 'data.contract_no'),
                'signed_at' => data_get($sres, 'data.signed_at'),
            ];
        }
    }

    /**
     * 계획 그룹(sync 전, batch_id 없음)의 차량 set 이 바뀌면 그 set 으로 서명 상태를 다시 묻는다(2026-10-12 Jin).
     * 계획 그룹은 /bundles 에 없어 진입 폴링이 못 보고, 새로고침하면 그룹 자체가 사라져 "다시 담는" 순간이 유일한
     * 조회 시점이다. 안 물으면 이미 링크를 보낸 차에도 「요청」 버튼(재발급 경고 없음)이 떠서, 다시 누르면 ERP
     * 단일활성 규칙으로 **바이어가 들고 있는 미서명 링크가 조용히 무효화**된다. ERP 상태 조회는 원래 차량 id 기준이라
     * 묶음 없이도 된다(§10-2). requested 묶음(batch_id 있음)은 진입 폴링이 담당 — 여기선 건드리지 않는다.
     */
    private function pollPlanSignStatus(int $i): void
    {
        $bd = $this->desired[$i] ?? null;
        if (! $bd || ! empty($bd['batch_id'])) {
            return;
        }
        $vids = array_values(array_map('intval', $bd['vehicle_ids']));
        if ($vids === []) {
            return;
        }
        $this->pollSignStatus($this->svc(), $this->salesmanEmail(), $vids, implode('-', $vids));
    }

    /** 차 한 대를 어느 묶음에도 안 든 상태로(=pool) 만들기 위해 **새 묶음**에서 제거. requested 묶음은 불변(아래 참조). */
    private function detach(int $vehicleId): void
    {
        foreach ($this->desired as $i => $bd) {
            if (! empty($bd['batch_id'])) {
                continue;   // 🚨 requested 묶음에서 차를 빼면 다음 선적요청에서 ERP 가 그 차를 자동 취소한다 — 화면에 없어도 호출은 올 수 있다
            }
            $before = count($bd['vehicle_ids']);
            $this->desired[$i]['vehicle_ids'] = array_values(array_filter($bd['vehicle_ids'], fn ($v) => (int) $v !== $vehicleId));
            if (count($this->desired[$i]['vehicle_ids']) !== $before) {
                $this->pollPlanSignStatus($i);   // set 이 줄어든 계획 그룹도 새 set 으로 다시 본다
            }
        }
    }

    /** 차를 특정 묶음으로 이동/배정(다른 묶음에서 빼고 그 묶음에 추가). 빈 묶음이면 그 차의 바이어 채택. */
    public function assignVehicle(string $key, int $vehicleId): void
    {
        $this->detach($vehicleId);
        foreach ($this->desired as $i => $bd) {
            if ($bd['key'] === $key && empty($bd['batch_id'])) {   // 새 묶음에만 담는다(requested 묶음 추가는 ERP 변경요청으로)
                $this->desired[$i]['vehicle_ids'][] = $vehicleId;
                $this->pollPlanSignStatus($i);
                // 바이어 미정 묶음이면 배정 차의 바이어/컨사이니 후보로 채택(묶음=1바이어).
                if (empty($this->desired[$i]['buyer_id'])) {
                    foreach ($this->shippablePool as $car) {
                        if ((int) data_get($car, 'vehicle_id') === $vehicleId) {
                            $this->desired[$i]['buyer_id'] = data_get($car, 'buyer.id');
                            $this->desired[$i]['buyer_name'] = data_get($car, 'buyer.name');
                            $this->desired[$i]['consignees'] = (array) data_get($car, 'consignees', []);
                            break;
                        }
                    }
                }

                return;
            }
        }
    }

    /** 차를 묶음에서 빼기 → pool 로(미배정). */
    public function unassignVehicle(int $vehicleId): void
    {
        $this->detach($vehicleId);
    }

    /** 바이어에게 선적(묶음) 한 건 추가. 이름·컨사이니는 shippable/기존 묶음에서 자동 도출. */
    public function addBundle(?int $buyerId = null): void
    {
        $buyerName = null;
        $consignees = [];
        if ($buyerId) {
            foreach ($this->shippablePool as $car) {
                if ((int) data_get($car, 'buyer.id') === $buyerId) {
                    $buyerName = data_get($car, 'buyer.name');
                    $consignees = (array) data_get($car, 'consignees', []);
                    break;
                }
            }
            if ($buyerName === null) {   // shippable 에 없으면 기존 묶음에서
                foreach ($this->desired as $bd) {
                    if ((int) ($bd['buyer_id'] ?? 0) === $buyerId) {
                        $buyerName = $bd['buyer_name'];
                        $consignees = (array) $bd['consignees'];
                        break;
                    }
                }
            }
        }
        $this->desired[] = [
            'key' => 'n:'.uniqid(),
            'batch_id' => null,
            'buyer_id' => $buyerId,
            'buyer_name' => $buyerName,
            'consignee_id' => null,
            'consignees' => $consignees,
            'shipping_method' => 'RORO',
            'bl_type' => null,
            'forwarding_company_id' => null,
            'transport_fee_usd_total' => null,
            'vehicle_ids' => [],
        ];
    }

    public function removeBundle(string $key): void
    {
        // requested 묶음은 여기서 못 지운다(= payload 에서 빠져 전체 자동 취소). 취소는 「내 선적묶음」 cancelBundle 로.
        $this->desired = array_values(array_filter($this->desired, fn ($b) => $b['key'] !== $key || ! empty($b['batch_id'])));
    }

    public function setBundleField(string $key, string $field, $value): void
    {
        if (! in_array($field, ['consignee_id', 'shipping_method', 'bl_type', 'forwarding_company_id', 'transport_fee_usd_total'], true)) {
            return;
        }
        // 운임비는 화면 입력(콤마 허용)이라 숫자만 남긴다. 0·빈값 = 미입력(null).
        if ($field === 'transport_fee_usd_total') {
            $digits = preg_replace('/[^0-9]/', '', (string) $value);
            $value = ($digits !== '' && (int) $digits > 0) ? (int) $digits : null;
        }
        foreach ($this->desired as $i => $bd) {
            if ($bd['key'] === $key && empty($bd['batch_id'])) {   // requested 묶음 속성은 ERP 가 관리(변경요청)
                $this->desired[$i][$field] = $value ?: null;

                return;
            }
        }
    }

    /**
     * 포워딩사 명부(활성) — 선적 탭에서만 필요. 실패하면 빈 배열 → 드롭다운을 **통째로 숨긴다**.
     * 못 고르는 걸 빈 목록으로 보여주면 "포워딩사가 하나도 없다"로 읽힌다.
     */
    #[Computed]
    public function forwardingCompanies(): array
    {
        if (! $this->svc()->configured()) {
            return [];
        }
        $env = $this->svc()->forwardingCompanies();

        return ($env['ok'] ?? false) ? (array) data_get($env['data'], 'data', []) : [];
    }

    /**
     * 동기화 — 영업의 desired 묶음 **전체** 전송(선언형). car-erp 가 현재 open 행과 diff.
     * ⚠️ 전체 전송이라 빠진 requested 차는 car-erp 에서 자동취소(스펙 §5-2). 그래서 desired 를 통째로 보냄.
     */
    public function syncBundles(): void
    {
        if ($this->proxyWriteBlocked()) {
            $this->shipNote = __('portal.flash_proxy_readonly');

            return;
        }
        // 안전 가드 — /bundles 조회가 degrade 면 desired 가 비어 전체 desired=빈 전송이 됨
        // → car-erp 가 모든 requested 를 자동취소(스펙 §5-2). 로딩 실패 시 절대 sync 금지.
        if (! ($this->result['ok'] ?? false)) {
            $this->shipNote = __('portal.flash_sync_blocked_degraded');

            return;
        }
        // ⚠️ 안전가드 — 기존 묶음(batch_id 보유)인데 buyer_id 가 없으면(car-erp /bundles 가 buyer_id 미제공)
        // 그 묶음을 sync payload 에 못 담아 → 전체전송 시 누락 → car-erp 가 통째 자동취소(footgun).
        // 이 경우 sync 자체를 차단(데이터 보호). car-erp /bundles 가 buyer:{id} 줄 때까지.
        $incomplete = collect($this->desired)->contains(fn ($b) => ! empty($b['batch_id']) && empty($b['buyer_id']));
        if ($incomplete) {
            $this->shipNote = __('portal.flash_sync_incomplete_buyer');

            return;
        }

        // 차 1대 이상 + 바이어 지정된 묶음만 전송(빈 묶음·바이어 미정 제외).
        $payload = collect($this->desired)
            ->filter(fn ($b) => ! empty($b['buyer_id']) && ! empty($b['vehicle_ids']))
            ->map(function ($b) {
                $method = in_array($b['shipping_method'] ?? '', ['RORO', 'CONTAINER'], true) ? $b['shipping_method'] : 'RORO';
                $fee = $b['transport_fee_usd_total'] ?? null;

                return [
                    'buyer_id' => (int) $b['buyer_id'],
                    'consignee_id' => $b['consignee_id'] ? (int) $b['consignee_id'] : null,
                    'shipping_method' => $method,
                    'bl_type' => in_array($b['bl_type'] ?? '', ['original', 'surrender'], true) ? $b['bl_type'] : null,
                    'forwarding_company_id' => $b['forwarding_company_id'] ? (int) $b['forwarding_company_id'] : null,
                    // 운임비는 **CONTAINER 에서만** 유효하다. RORO 로 보내면 ERP 가 조용히 버리므로,
                    // 방식을 되돌렸다가 다시 바꾸는 경우를 위해 값은 desired 에 남겨두되 전송에서만 뺀다.
                    'transport_fee_usd_total' => ($method === 'CONTAINER' && $fee) ? (int) $fee : null,
                    'vehicle_ids' => array_values(array_map('intval', $b['vehicle_ids'])),
                ];
            })->values()->all();

        $res = $this->svc()->syncShippingRequests($this->salesmanEmail(), $payload);
        $this->logErpWrite('erp_shipping_sync', ['bundles' => $payload], collect($payload)->pluck('vehicle_ids')->flatten()->all(), $res);
        if (! ($res['ok'] ?? false)) {
            $this->shipNote = __('portal.flash_ship_failed');

            return;
        }
        $this->shipNote = null;
        // 운임비 환산 안 된 차(2026-10-29 ①, ERP `freight_skipped{vehicle_id: no_rate|ledger_closed}`) — 차량번호로 바꿔 배너에 보인다(ERP 응답 전 묶음·pool 에서 번호 매핑).
        $vno = [];
        foreach ((array) $this->shippablePool as $vv) {
            $vno[(int) data_get($vv, 'vehicle_id')] = data_get($vv, 'vehicle_number');
        }
        foreach ((array) $this->bundles as $bb) {
            foreach ((array) data_get($bb, 'vehicles', []) as $vv) {
                $vno[(int) data_get($vv, 'vehicle_id')] = data_get($vv, 'vehicle_number');
            }
        }
        $freightSkipped = [];
        foreach ((array) ($res['data']['freight_skipped'] ?? []) as $vid => $why) {
            $freightSkipped[] = ['vehicle_number' => $vno[(int) $vid] ?? '#'.$vid, 'reason' => (string) $why];
        }
        $this->syncResult = [
            'created' => count($res['data']['created'] ?? []),
            'updated' => count($res['data']['updated'] ?? []),
            'cancelled' => count($res['data']['cancelled'] ?? []),
            'locked' => count($res['data']['locked'] ?? []),
            'freight_skipped' => $freightSkipped,
        ];
        $this->load();
    }

    /** 미착수(requested) 선적 취소 — 그 묶음을 desired 에서 빼고 전체 재동기화 → car-erp 자동취소. */
    public function cancelBundle(string $batchId): void
    {
        if ($batchId === '') {
            return;
        }
        // 문자열 캐스트 비교(batch_id 타입 안전).
        $this->desired = array_values(array_filter($this->desired, fn ($b) => (string) ($b['batch_id'] ?? '') !== $batchId));
        $this->syncBundles();   // isViewingOther·degrade·불완전응답 가드는 syncBundles 가 처리
    }

    /** 기존 묶음 B/L요청 — bl_type 확정(original/surrender) → car-erp 관리 알람. */
    public function requestBl(string $batchId, string $blType): void
    {
        if (! in_array($blType, ['original', 'surrender'], true) || $batchId === '') {
            return;
        }
        if ($this->proxyWriteBlocked()) {
            $this->shipNote = __('portal.flash_proxy_readonly');

            return;
        }
        $res = $this->svc()->blRequest($this->salesmanEmail(), $batchId, $blType);
        $this->logErpWrite('erp_bl_request', ['batch_id' => $batchId, 'bl_type' => $blType], [], $res);
        $this->shipNote = ($res['ok'] ?? false) ? __('portal.flash_bl_requested') : __('portal.flash_ship_failed');
        $this->load();
    }

    /** B/L요청 무름(오발송 취소) — bl_status requested→none. 이미 issued(409)면 무름 불가 안내. */
    public function cancelBl(string $batchId): void
    {
        if ($batchId === '') {
            return;
        }
        if ($this->proxyWriteBlocked()) {
            $this->shipNote = __('portal.flash_proxy_readonly');

            return;
        }
        $res = $this->svc()->blCancel($this->salesmanEmail(), $batchId);
        $this->logErpWrite('erp_bl_cancel', ['batch_id' => $batchId], [], $res);
        if (($res['status'] ?? 0) === 409) {
            $this->shipNote = __('portal.flash_bl_already_issued');   // 관리 발급완료 — 무름 불가
        } elseif ($res['ok'] ?? false) {
            $this->shipNote = __('portal.flash_bl_cancelled');
        } else {
            $this->shipNote = __('portal.flash_ship_failed');
        }
        $this->load();
    }

    /** in_progress(관리 착수) 차 변경/취소 요청 — 관리가 수락거절(자동적용 X). */
    public function requestChange(int $vehicleId): void
    {
        if ($this->proxyWriteBlocked()) {
            $this->shipNote = __('portal.flash_proxy_readonly');

            return;
        }
        $note = trim((string) ($this->changeNote[$vehicleId] ?? ''));
        if ($note === '') {
            $this->shipNote = __('portal.flash_change_note_required');

            return;
        }
        $res = $this->svc()->changeRequest($this->salesmanEmail(), $vehicleId, $note);
        $this->logErpWrite('erp_change_request', ['note' => $note], [$vehicleId], $res);
        $this->shipNote = ($res['ok'] ?? false) ? __('portal.flash_change_requested') : __('portal.flash_ship_failed');
        $this->changeNote[$vehicleId] = '';
        $this->load();
    }

    // ─────────── §11 요청·확인 신호 (카톡 대체) ───────────
    // 매입은 [계약금]/[잔금] 2종 + 금액(받는 사람이 얼마를 보낼지 알아야 한다 — 2026-08-11 Jin).
    // 금액은 ERP 에서 **표시 전용**이다. 🚫 회계 반영은 여전히 금지(§11-5) — 자동기입은 은행 API 이후.
    // 닫는 건 ERP 몫: 계약금=수동확인 / 잔금=매입 미지급 0 이면 자동소멸 / 판매대금확인=재무가 차량별 확인.

    /** 판매대금확인 선택 — buyer_id => [vehicle_id, ...]. 바이어 블록 안에서만 고르므로 바이어 혼합이 불가능. */
    public array $reqPick = [];

    /**
     * 매입 요청 금액 — **vehicle_id => 입력값**. ⚠️ 한 칸(키 0)으로 두면 A 행에 친 금액이 B 행에도 뜬다.
     * 화면 입력이라 문자열(콤마 허용)로 받고, 전송 직전에 숫자만 남긴다.
     */
    public array $reqAmount = [];

    /** 마지막 전송 결과(created/skipped) + 안내문. 성공한 척 금지(§11-4 항목 5). */
    public ?array $reqResult = null;

    /** 판매대금확인 메모 — 바이어별(buyer_id => 메모). 한 칸이면 A 에 쓴 게 B 칸에도 보인다. */
    public array $reqNote = [];

    /**
     * 칩 조회 자체가 실패했나. 실패인데 칩만 안 그리면 화면이 "아무것도 요청 안 한 상태" 와
     * 똑같이 읽힌다 — 영업이 다시 눌러 already_open 만 받는다. 버튼과 같은 원칙(사라지지 말고 사유를 말한다).
     */
    public function requestChipUnavailable(): bool
    {
        return ! ($this->boardRequests['ok'] ?? false);
    }

    /** GET /requests 봉투 — 칩 표시용. ERP 집계값 그대로 쓴다(재계산·완료 coerce 금지). */
    #[Computed]
    public function boardRequests(): array
    {
        return $this->svc()->boardRequests($this->salesmanEmail(), 'all');
    }

    /**
     * 차량번호 → 그 차의 신호 상태. 없으면 null.
     * 반환 = ['type'=>..., 'status'=>open|done|cancelled, 'batch'=>묶음상태, 'done'=>n, 'total'=>n].
     * 묶음 진행도(3/5)는 판매대금확인에서만 의미가 있다(입금요청은 1대=1묶음).
     */
    public function requestChip(string $vehicleNumber, string $type): ?array
    {
        return $this->chipMap[$type][$vehicleNumber] ?? null;
    }

    /**
     * "type|차량번호 → 칩" 표를 렌더당 한 번만 만든다.
     * 행마다 전체 신호 목록을 다시 훑으면 행×묶음×차량이라, 신호가 쌓일수록 조용히 느려진다.
     */
    #[Computed]
    public function chipMap(): array
    {
        $env = $this->boardRequests;
        if (! ($env['ok'] ?? false)) {
            return [];
        }

        $map = [];
        $seenAt = [];
        foreach ((array) data_get($env['data'], 'requests', []) as $batch) {
            $type = (string) data_get($batch, 'type');
            $lines = (array) data_get($batch, 'vehicles', []);
            $done = collect($lines)->where('status', 'done')->count();
            $requestedAt = (string) data_get($batch, 'requested_at');
            foreach ($lines as $line) {
                $no = (string) data_get($line, 'vehicle_number');
                if ($no === '') {
                    continue;
                }
                // 같은 차·같은 type 묶음이 여럿이면(거절 → 재요청, 확인됨 → 재요청) **가장 늦게 요청한 묶음**이 칩이다.
                // ⚠️ ERP 는 최신 id 먼저 내려준다(`orderByDesc('id')`) — 덮어쓰기만 하면 가장 오래된 묶음이 이겨
                //    heymanboard 34루7841 이 재요청 「확인됨」 대신 옛 「거절」을 보였다(2026-10-20). 순서에 기대지 말고 시각으로 고른다.
                //    requested_at 이 없으면(구 ERP) 먼저 온 것(=최신)을 유지한다.
                if (isset($map[$type][$no]) && ($requestedAt === '' || $requestedAt <= ($seenAt[$type][$no] ?? ''))) {
                    continue;
                }
                $seenAt[$type][$no] = $requestedAt;
                $map[$type][$no] = [
                    'type' => $type,
                    'status' => (string) data_get($line, 'status'),
                    'batch' => (string) data_get($batch, 'status'),
                    'done' => $done,
                    'total' => count($lines),
                    // 보낸 금액 — 전송 후 입력칸은 비므로 여기 말고는 "얼마 요청했지?" 를 볼 곳이 없다.
                    // ERP 가 안 주면 null → 칩에 안 그린다(있는 척 금지). 라인·묶음 어느 쪽에 실려도 받는다.
                    'amount' => data_get($line, 'amount_krw') ?? data_get($batch, 'amount_krw'),
                    // 거절 씬(2026-10-12) — ERP 사용자가 쓴 사유 원문. 없는 ERP(구버전)면 null 로 남는다.
                    'reason' => data_get($line, 'reject_reason') ?? data_get($batch, 'reject_reason'),
                    // 재전송(2026-10-27) — 회차는 ERP 가 센다. 상한(`resend_limit`)도 ERP 값 — board 는 분모·비활성 판정에만 쓰고
                    //   숫자 5 를 들고 있지 않는다(ERP 가 바꾸면 라벨만 옛 값으로 남는 사고). 둘 다 없는 ERP(구버전)면 null.
                    'resent_count' => (int) (data_get($line, 'resent_count') ?? data_get($batch, 'resent_count') ?? 0),
                    'resend_limit' => is_numeric(data_get($batch, 'resend_limit')) ? (int) data_get($batch, 'resend_limit') : null,
                ];
            }
        }

        return $map;
    }

    /** 전송 가능 여부 — 타인 열람·미설정은 서버에서 먼저 막는다. 통과 시 null. */
    private function requestBlocked(): ?string
    {
        if (! $this->svc()->configured()) {
            return __('portal.req_blocked_unconfigured');
        }
        if ($this->proxyWriteBlocked()) {
            return __('portal.flash_proxy_readonly');
        }

        return null;
    }

    /**
     * 매입 요청 버튼 2종 = [계약금]/[잔금]. 차량 1대 + 금액.
     *
     * ⚠️ 금액 **자동계산 금지** — 잔금 = 매입가 − 계약금 으로 채우지 말 것.
     *    계약금은 board 가 알 수 없고(ERP 회계에 안 쓰기로 했다), 틀린 금액이 그대로 송금된다.
     *    Jin 2026-08-11: "그건 우리가 알 수 없으니 그것도 기입할 수 있어야". §14-5 와 같은 원칙.
     */
    public function sendPurchaseRequest(string $type, int $vehicleId, bool $resend = false): void
    {
        if (! in_array($type, CarErpReadService::PURCHASE_REQUEST_TYPES, true)) {
            return;   // 조작된 호출 — 조용히 무시(공개 Livewire 액션)
        }
        if ($msg = $this->requestBlocked()) {
            $this->reqResult = ['error' => $msg];

            return;
        }

        $amount = $this->normalizeAmount($this->reqAmount[$vehicleId] ?? null);

        // 재전송(2026-10-27 Jin) — 「:type 재전송」 버튼에서만 true 로 온다. 서버가 칩을 보고 스스로 켜지 않는다
        //   (stale 화면에서 「계약금」을 누른 사람에게 confirm 없이 재전송이 나가면 안 된다 — 그 경우 ERP already_open 이 맞다).
        //   금액칸이 비어 있으면 **열려 있는 요청의 금액 그대로**(「같은 내용을 한 번 더」). 잔금의 미지급 전액 프리필보다 먼저다.
        //   상한은 ERP 가 판정한다(skipped resend_limit). 여기선 ERP 가 준 limit 이 있을 때만 미리 막는다(왕복 절약).
        if ($resend) {
            $chip = $this->openChipFor($vehicleId, $type);
            if ($chip !== null) {
                if ($chip['resend_limit'] !== null && $chip['resent_count'] >= $chip['resend_limit']) {
                    $this->reqResult = ['error' => __('portal.req_resend_limit_reached', ['limit' => $chip['resend_limit']])];

                    return;
                }
                if ($amount === null && is_numeric($chip['amount'] ?? null) && (float) $chip['amount'] > 0) {
                    $amount = (int) round((float) $chip['amount']);
                }
            }
        }

        // 매입잔금만 — 금액칸이 비어 있으면 **ERP 미지급 전액**(매도비 포함)으로 보낸다(2026-10-12 Jin).
        //   board 가 숫자를 만드는 게 아니라 ERP `/inventory` 가 준 `purchase_unpaid`(확정 지급분을 뺀 원장값)를 옮기는 것.
        //   화면은 누르기 전에 확인창으로 그 숫자를 보여 준다(`_request-purchase-action`). 계약금·대표계약금은 그대로 필수 입력.
        if ($amount === null && $type === CarErpReadService::REQ_PURCHASE_BALANCE) {
            $amount = $this->remainingUnpaidFor($vehicleId);
            if ($amount === null) {
                $this->reqResult = ['error' => __('portal.req_balance_fill_unavailable')];

                return;
            }
        }
        if ($amount === null) {
            $this->reqResult = ['error' => __('portal.req_amount_required')];

            return;
        }

        if ($this->applyRequest($type, [$vehicleId], null, $amount, $resend)) {
            unset($this->reqAmount[$vehicleId]);
        }
    }

    /** 그 차·그 type 의 **열려 있는** 칩. 차량번호는 현재 재고 탭 행에서 찾는다(클라이언트 값 불신). 없으면 null. */
    private function openChipFor(int $vehicleId, string $type): ?array
    {
        foreach ($this->invRows as $row) {
            if ((int) data_get($row, 'vehicle_id') !== $vehicleId) {
                continue;
            }
            $vno = (string) (data_get($row, 'vehicle_number') ?: '');
            $chip = $vno !== '' ? $this->requestChip($vno, $type) : null;

            return $chip && ($chip['status'] ?? '') === 'open' ? $chip : null;
        }

        return null;
    }

    /**
     * 그 차의 ERP 미지급(`purchase_unpaid`) — 현재 재고 탭에 실린 행에서만 읽는다(클라이언트 값을 믿지 않는다).
     * 없거나 0 이하면 null = 전액 요청 불가(사람이 금액을 적어야 한다).
     */
    private function remainingUnpaidFor(int $vehicleId): ?int
    {
        foreach ($this->invRows as $row) {
            if ((int) data_get($row, 'vehicle_id') !== $vehicleId) {
                continue;
            }
            $unpaid = data_get($row, 'purchase_unpaid');

            return is_numeric($unpaid) && (float) $unpaid > 0 ? (int) round((float) $unpaid) : null;
        }

        return null;
    }

    /** 화면 입력(콤마·공백 허용) → KRW 정수. 비었거나 0 이하면 null(= 전송 거부). */
    private function normalizeAmount(mixed $raw): ?int
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $raw);
        if ($digits === '' || $digits === null) {
            return null;
        }

        return ((int) $digits) > 0 ? (int) $digits : null;
    }

    /** 판매 탭 — 바이어 블록 안에서 차량 체크/해제. */
    public function toggleReqVehicle(int $buyerId, int $vehicleId): void
    {
        $picked = $this->reqPick[$buyerId] ?? [];
        $picked = in_array($vehicleId, $picked, true)
            ? array_values(array_diff($picked, [$vehicleId]))
            : [...$picked, $vehicleId];

        if ($picked === []) {
            unset($this->reqPick[$buyerId]);
        } else {
            $this->reqPick[$buyerId] = $picked;
        }
    }

    /** [판매대금확인] — 바이어 1 + 차량 N. "이 바이어 차 N대 대금 넣었으니 확인해주세요". */
    public function sendSaleConfirm(int $buyerId): void
    {
        if ($msg = $this->requestBlocked()) {
            $this->reqResult = ['error' => $msg];

            return;
        }
        $ids = $this->reqPick[$buyerId] ?? [];
        if ($ids === []) {
            $this->reqResult = ['error' => __('portal.req_pick_required')];

            return;
        }
        if ($this->applyRequest('sale_payment_confirm', $ids, $buyerId)) {
            unset($this->reqPick[$buyerId]);
        }
    }

    /**
     * 전송 단일 지점 — 결과를 화면에 그대로 편다.
     * skipped 는 **실패가 아니다**(대개 already_open = 이미 보낸 것). created 와 함께 보여준다.
     */
    private function applyRequest(string $type, array $vehicleIds, ?int $buyerId, ?int $amountKrw = null, bool $resend = false): bool
    {
        $note = trim((string) ($this->reqNote[$buyerId ?? 0] ?? ''));
        $res = $this->svc()->sendBoardRequest(
            $this->salesmanEmail(), $type, $vehicleIds, $buyerId, $note ?: null, $amountKrw, $resend
        );
        $this->logErpWrite('erp_board_request', array_filter(['type' => $type, 'buyer_id' => $buyerId, 'amount_krw' => $amountKrw, 'resend' => $resend ?: null, 'note' => $note ?: null],
            fn ($v) => $v !== null), $vehicleIds, $res, ['created' => data_get($res, 'data.created'), 'skipped' => data_get($res, 'data.skipped')]);

        if (! ($res['ok'] ?? false)) {
            // 422 는 car-erp 가 이유를 준다(buyer_mismatch·buyer_required) — 원문을 살려 원인을 짚게.
            $this->reqResult = ['error' => __('portal.req_send_failed', ['status' => $res['status'] ?? 0])];

            return false;
        }

        $this->reqResult = [
            'created' => (array) data_get($res['data'], 'created', []),
            'skipped' => (array) data_get($res['data'], 'skipped', []),
            // 재전송분 = created 의 부분집합(ERP 가 종전 호환으로 created 에도 담는다). 결과 줄에 「재전송」 표기용.
            'resent' => (array) data_get($res['data'], 'resent', []),
        ];
        unset($this->reqNote[$buyerId ?? 0]);
        unset($this->boardRequests, $this->chipMap);   // 칩 즉시 갱신

        return true;
    }

    public function dismissReqResult(): void
    {
        $this->reqResult = null;
    }

    /**
     * 차량 목록을 최신 우선으로. ERP 읽기 API 는 정렬 없이(=id 순) 주기 때문에
     * 방금 넘어온 차가 목록 맨 아래로 밀린다 — 화면에서 뒤집는다.
     *
     * 날짜가 비어 있는 행은 밀어내지 않고 맨 뒤로 보낸다(빈 값이 최신처럼 올라오면 더 헷갈린다).
     * 같은 날짜는 vehicle_id 역순으로 가른다.
     */
    public function latestFirst(iterable $rows, string $dateKey): array
    {
        return collect($rows)
            ->sortByDesc(fn ($r) => sprintf('%s|%012d', data_get($r, $dateKey) ?: '0000-00-00', (int) data_get($r, 'vehicle_id')))
            ->values()->all();
    }

    /**
     * 422 사유를 car-erp 응답 **원문으로** 갈라 안내한다(2026-08-18 ERP 가드 추가).
     *
     * ERP 는 `No buyer: 12가3456` 처럼 **어느 차량인지까지** 준다 — 그걸 버리고 "동일 바이어"로
     * 뭉뚱그리면 영업이 엉뚱한 곳을 고친다(sales_contract 403 을 "동일 바이어"로 안내하던 사고와 같은 형태).
     * 🚫 board 가 사유를 **추측해 버튼을 비활성화하지 않는다** — 판정은 ERP 단일 출처, board 는 분기만.
     */
    private function docBlockedReason(string $message): string
    {
        $detail = trim(strip_tags($message));

        return match (true) {
            str_contains($message, 'No buyer') => __('portal.flash_docs_no_buyer', ['detail' => $detail]),
            str_contains($message, 'No sale price') => __('portal.flash_docs_no_sale_price', ['detail' => $detail]),
            str_contains(strtolower($message), 'mixed') => __('portal.flash_docs_homogeneous_required'),   // Mixed buyers / Mixed currencies
            // 그 외(`Too many vehicles` 등) = ERP 사유를 **원문 그대로**(2026-10-12 Jin). 모르는 사유를 「동일 바이어」로 바꿔 말하면
            // 영업이 엉뚱한 곳을 고친다. 사유 언어는 ERP 로케일(한글)이라 board 영어 사용자에게도 한글로 보인다 — Jin 인지.
            default => __('portal.flash_docs_declined', ['detail' => $detail]),
        };
    }

    /** ①② 서류 — 묶음 차량의 선적서류(method별 4종 중 2종). xlsx 스트림 다운로드. */
    public function downloadDocs(array $vehicleIds, string $method, string $kind)
    {
        $ids = array_values(array_map('intval', $vehicleIds));
        if ($ids === []) {
            $this->shipNote = __('portal.flash_select_vehicle_docs');

            return null;
        }
        // 판매계약서(sales_contract)·프로포마 인보이스(invoice)는 method 접두사 없는 **리터럴 타입** —
        // roro_/container_ 를 붙이면 car-erp 화이트리스트에 없는 이름이 되어 403. 선적서류만 접두를 붙인다.
        $type = in_array($kind, ['sales_contract', 'invoice'], true)
            ? $kind
            : (strtolower($method) === 'container' ? 'container' : 'roro').'_'.$kind;   // roro_contract / container_invoice_packing ...

        $res = $this->svc()->document($type, $ids, $this->salesmanEmail());
        // 서류 받기 기록(Jin 2026-12-03 — 뷰어 「서류 열람은 허용, 기록은 남긴다」, board 는 모든 행위를 남긴다). 파일 내용은 안 남긴다.
        $this->logErpWrite('erp_document_download', ['type' => $type], $ids, ['ok' => $res['ok'] ?? false, 'status' => $res['status'] ?? null]);
        if (! ($res['ok'] ?? false)) {
            // 실패 이유를 car-erp 응답 코드 그대로 구분한다(§10 서명요청과 같은 방식).
            // ⚠️ 예전엔 sales_contract 실패를 전부 "동일 바이어" 로 안내했는데, 실제로는 403(car-erp
            //    BOARD_ALLOWED_TYPES 미등록)이 오고 있어 원인을 잘못 짚게 만들었다.
            $this->shipNote = match ((int) ($res['status'] ?? 0)) {
                403 => __('portal.flash_docs_not_allowed'),
                422 => $this->docBlockedReason((string) ($res['message'] ?? '')),
                default => __('portal.flash_docs_failed'),
            };

            return null;
        }

        $body = $res['body'];
        $name = $type.'_'.implode('-', $ids).'.xlsx';

        return response()->streamDownload(fn () => print ($body), $name, [
            'Content-Type' => $res['content_type'] ?: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * §10 전자서명 요청 — ERP 가 서명 세션 발급 → signed_url 반환. board 는 그 URL 을 화면에 노출,
     * 영업이 자기 바이어 채널(카톡/SNS/이메일)로 직접 전달. board 는 서명 페이지 호스팅·전달대행 안 함.
     * 제약(동일 바이어·단일 통화·export)은 판매계약서 발급과 동일 → 422 시 같은 안내 재사용.
     */
    public function requestSignature(array $vehicleIds, ?string $batchId = null)
    {
        // super 의 타인 포털 대리실행 허용(2026-08-18 §14-10) — 배너 「OO님 명의」가 유일한 안전장치. 업무관리자는 조회 전용.
        if ($this->proxyWriteBlocked()) {
            $this->shipNote = __('portal.flash_proxy_readonly');

            return;
        }
        $ids = array_values(array_map('intval', $vehicleIds));
        if ($ids === []) {
            $this->shipNote = __('portal.flash_select_vehicle_docs');

            return;
        }

        $res = $this->svc()->requestSigningSession($this->salesmanEmail(), $ids);
        $this->logErpWrite('erp_signing_request', [], $ids, $res);
        if (! ($res['ok'] ?? false) || empty(data_get($res, 'data.signed_url'))) {
            // 422 = 바이어 미지정·판매가 0·혼합 바이어/통화·수출채널 아님·30대 초과. 사유는 **ERP 문구 그대로** 보인다(2026-10-12 Jin).
            // ⚠️ 서류 422(`No buyer: …` 영문 abort)와 달리 서명 422 는 ERP lang 문구(한글)다 — 2026-10-12 까지 `docBlockedReason()`
            //    의 영문 매칭을 태워서 **모든 사유가 「동일 바이어·단일 통화」로 오안내**됐다. 패턴 매칭으로 되돌리지 말 것.
            // ⚠️ 서명본은 ERP 에서 하드삭제 가드라 한 번 만들어지면 되돌릴 수 없다 — 사유를 정확히 짚어야 한다.
            $detail = trim(strip_tags((string) ($res['message'] ?? '')));
            $this->shipNote = ($res['status'] ?? 0) === 422 && $detail !== ''
                ? __('portal.flash_sign_declined', ['detail' => $detail])
                : __('portal.flash_sign_failed');

            return;
        }

        $key = $batchId ?: implode('-', $ids);
        $this->signResults[$key] = [
            'signed_url' => data_get($res, 'data.signed_url'),
            'contract_no' => data_get($res, 'data.contract_no'),
            'buyer' => data_get($res, 'data.buyer.name'),
            'expires_at' => data_get($res, 'data.expires_at'),
            'status' => data_get($res, 'data.status'),
        ];
        // 발급 성공 = 그 자리에서 「서명 대기」로 심는다(2026-10-12 Jin). 다음 폴링 전까지 버튼이 「✍️ 요청」으로 남으면
        // URL 패널 옆에서 한 번 더 누르는 순간 방금 만든 링크가 revoke 된다(재요청 버튼은 경고 confirm 을 탄다).
        $this->signStatus[$key] = [
            'status' => data_get($res, 'data.status') ?: 'pending',
            'contract_no' => data_get($res, 'data.contract_no'),
            'signed_at' => null,
        ];
        $this->shipNote = null;
    }

    /** 한글 축약 금액 (요약 탭 전용): 704369898 → "7억 436만원". */
    public function abbrevKrw(int|float|null $won): string
    {
        if ($won === null) {
            return '—';
        }
        $won = (int) $won;
        $abs = abs($won);
        if ($abs >= 100000000) {
            $eok = intdiv($won, 100000000);
            $man = intdiv(abs($won) % 100000000, 10000);

            return $man ? $eok.__('portal.abbr_eok').' '.number_format($man).__('portal.abbr_man') : $eok.__('portal.abbr_eok').__('portal.abbr_won');
        }
        if ($abs >= 10000) {
            return number_format(intdiv($won, 10000)).__('portal.abbr_man');
        }

        return number_format($won).__('portal.abbr_won');
    }

    /**
     * 적립금 이력 펼치기/접기 — 펼칠 때만 ERP 를 부른다(바이어당 1회, 「갱신」이면 다시). 실패 봉투도 그대로 담아 「조회 불가」로 그린다.
     * 본인 바이어가 아니면 ERP 가 404 — super 대리조회는 `salesmanEmail()` 이 대상 사용자 이메일을 쓰므로 그 사람 바이어로 조회된다.
     */
    public function toggleSavings(int $buyerId): void
    {
        if (array_key_exists($buyerId, $this->savingsHistory)) {
            unset($this->savingsHistory[$buyerId]);

            return;
        }
        $this->savingsHistory[$buyerId] = $this->svc()->buyerSavings($this->salesmanEmail(), $buyerId, 20);
    }

    /** 적립금 종류 라벨 — 아는 값은 lang, 모르는 값은 원문. */
    public function savingsTypeLabel(?string $type): string
    {
        $t = (string) $type;

        return in_array($t, self::SAVINGS_TYPES, true) ? __('portal.savings_type.'.$t) : ($t !== '' ? $t : '—');
    }

    public function degradeMessage(): string
    {
        return match ($this->result['status'] ?? 0) {
            403 => __('portal.degrade_403'),
            default => match ($this->result['reason'] ?? '') {
                'not_configured' => __('portal.degrade_not_configured'),
                default => __('portal.degrade_default'),
            },
        };
    }
}; ?>

<div class="p-3 md:p-6">
    <div class="mb-4">
        <h1 class="text-xl font-bold text-gray-800">{{ __('portal.title') }}</h1>
        @if ($this->isViewingOther())
            <p class="mt-0.5 text-xs text-gray-500">👁️ {!! __(auth()->user()->isSuper() ? 'portal.viewing_other' : ($this->actingAsTeamManager() ? 'portal.viewing_other_manager' : 'portal.viewing_other_readonly'), ['name' => '<b class="text-[var(--color-primary-text)]">'.e($this->viewingName()).'</b>']) !!}</p>
        @else
            <p class="mt-0.5 text-xs text-gray-500">🔒 {{ __('portal.viewing_self', ['name' => auth()->user()->name]) }}</p>
        @endif
    </div>

    {{-- 내 포털 공유(영업만, 2026-11-02 Jin) — 체크한 관리가 내 매입예정·포털(정산 제외)을 보고 요청·선적요청을 대신 보낼 수 있다. 영업은 /users 가 없어 여기서 찍는다. --}}
    @if (auth()->user()->isSales())
        <div class="card-sm mb-3" style="background:#f8f9fb" x-data="{ open: {{ $share_manager_ids ? 'false' : 'true' }} }">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="min-w-0">
                    <span class="text-[12px] font-semibold text-gray-600">🤝 {{ __('portal.sharing.heading') }}</span>
                    <span class="ml-1 text-[11px] text-gray-500">{{ $share_manager_ids ? __('portal.sharing.current', ['names' => $this->managerCandidates->whereIn('id', $share_manager_ids)->pluck('name')->implode(' · ')]) : __('portal.sharing.none_selected') }}</span>
                </div>
                <button type="button" class="btn-outline btn-sm" @click="open = !open" x-text="open ? '{{ __('common.cancel') }}' : '{{ __('portal.sharing.edit') }}'"></button>
            </div>
            <div x-show="open" x-cloak class="mt-2">
                <p class="text-[11px] text-gray-500">{{ __('portal.sharing.subheading') }}</p>
                <div class="mt-2 grid gap-1 rounded-md border border-gray-200 bg-white p-2 sm:grid-cols-2">
                    @forelse ($this->managerCandidates as $mc)
                        <label class="flex items-center gap-2 text-[13px] text-gray-700">
                            <input type="checkbox" wire:model="share_manager_ids" value="{{ $mc->id }}"> {{ $mc->name }} <span class="truncate text-[11px] text-gray-400">{{ $mc->email }}</span>
                        </label>
                    @empty
                        <span class="text-[12px] text-gray-400">{{ __('portal.sharing.none') }}</span>
                    @endforelse
                </div>
                <div class="mt-2 flex items-center gap-3" x-data="{ saved: false }" x-on:sharing-updated.window="saved = true; open = false; setTimeout(() => saved = false, 2000)">
                    <button type="button" class="btn-primary btn-sm" wire:click="saveSharing" wire:loading.attr="disabled" wire:target="saveSharing">{{ __('portal.sharing.save') }}</button>
                    <span x-show="saved" x-cloak class="text-[12px] text-emerald-600">{{ __('portal.sharing.saved') }}</span>
                </div>
            </div>
        </div>
    @endif

    {{-- 사용자별 조회 (시스템관리자·업무관리자 — 2026-10-23 / 담당 영업 지정 관리 — 2026-11-02, 정산 제외) — 이름 클릭 시 그 사용자의 정보 표시. 대신 실행은 super 만. --}}
    @if (auth()->user()->canViewOthersPortal())
        <div class="card-sm mb-3" style="background:#f8f9fb">
            <div class="mb-1.5 flex flex-wrap items-center gap-x-2 gap-y-0.5">
                <span class="text-[12px] font-semibold text-gray-600">👁️ {{ __('portal.view_by_user') }}</span>
                <span class="text-[11px] text-gray-400">{{ auth()->user()->seesAllPortals() ? __('portal.view_by_user_hint') : __('portal.view_by_user_hint_manager') }}</span>
            </div>
            @if ($this->settlementHidden())
                <p class="mb-1.5 text-[11px] font-semibold text-amber-700">🔒 {{ __('portal.settlement_hidden_notice') }}</p>
            @endif
            <div class="flex flex-wrap gap-1">
                <button wire:click="viewUser(null)"
                    class="rounded-md border px-2.5 py-1 text-[12px] font-semibold {{ $viewUserId === null ? 'border-[var(--color-primary)] bg-[var(--color-primary)] text-white' : 'border-gray-300 bg-white text-gray-600' }}">{{ __('portal.view_self_btn') }}</button>
                @foreach ($this->portalUsers as $pu)
                    <button wire:click="viewUser({{ $pu->id }})"
                        class="rounded-md border px-2.5 py-1 text-[12px] font-semibold {{ $viewUserId === $pu->id ? 'border-[var(--color-primary)] bg-[var(--color-primary)] text-white' : 'border-gray-300 bg-white text-gray-600' }}">
                        {{ $pu->name }} <span class="text-[10px] font-normal opacity-70">{{ $pu->roleLabel() }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    {{-- 탭 --}}
    <div class="mb-3 flex flex-wrap gap-1">
        @php $tabLabels = ['finance' => __('portal.tab.finance'), 'receivables' => __('portal.tab.receivables'), 'inventory' => __('portal.tab.inventory'), 'sales' => __('portal.tab.sales'), 'settlements' => __('portal.tab.settlements'), 'shipping' => '🚢 '.__('portal.tab.shipping'), 'savings' => __('portal.tab.savings'), 'claims' => __('portal.tab.claims')]; if ($this->settlementHidden()) { unset($tabLabels['settlements']); } @endphp
        @foreach ($tabLabels as $key => $label)
            <button wire:click="setTab('{{ $key }}')"
                class="rounded-md border px-3 py-1.5 text-[13px] font-semibold {{ $tab === $key ? 'border-[var(--color-primary)] bg-[var(--color-primary)] text-white' : 'border-gray-300 bg-white text-gray-600' }}">{{ $label }}</button>
        @endforeach
        {{-- 갱신 버튼 — 글자만 바뀐다: 「↻ 갱신」 → (ERP 재호출 중, 비활성) 「⟳ 갱신 중…」 → 2초 「갱신됨 ✓」 → 「↻ 갱신」.
             시각 표시는 공간을 먹어 안 쓴다(Jin 2026-10-14). 요약 탭은 ERP 호출 5개라 2~5초 걸리고, 비활성화가 분당 120 공유 한도도 지킨다. --}}
        <button wire:click="reload" wire:loading.attr="disabled" wire:target="reload"
            x-data="{ done: false, t: null }"
            x-on:portal-reloaded.window="done = true; clearTimeout(t); t = setTimeout(() => done = false, 2000)"
            class="ml-auto rounded-md border border-gray-300 bg-white px-3 py-1.5 text-[13px] text-blue-600 disabled:opacity-60"
            title="{{ __('portal.reload_title') }}">
            <span wire:loading.remove wire:target="reload"><span x-show="!done">↻ {{ __('portal.reload') }}</span><span x-show="done" x-cloak class="text-emerald-600">{{ __('portal.reload_done') }}</span></span>
            <span wire:loading wire:target="reload" class="text-gray-500"><span class="inline-block animate-spin">⟳</span> {{ __('portal.reload_loading') }}</span>
        </button>
    </div>

    {{-- 동기화 결과 — 생성/갱신/취소/처리중 건수 (크게, 확실하게) --}}
    @if ($syncResult)
        <div wire:key="syncres-{{ $syncResult['created'] }}-{{ $syncResult['cancelled'] }}-{{ $syncResult['locked'] }}"
             x-data="{ show: true }" x-show="show" x-transition.scale.origin.top
             class="mb-4 flex items-center gap-4 rounded-xl border-2 border-green-400 bg-green-50 px-5 py-4 shadow-md">
            <div class="text-4xl">✅</div>
            <div class="flex-1">
                <div class="text-lg font-bold text-green-800">{{ __('portal.sync_done_title') }}</div>
                <div class="mt-0.5 flex flex-wrap gap-x-3 gap-y-0.5 text-[14px] text-green-700">
                    <span>{{ __('portal.sync_created', ['count' => $syncResult['created']]) }}</span>
                    <span>{{ __('portal.sync_updated', ['count' => $syncResult['updated']]) }}</span>
                    @if ($syncResult['cancelled']) <span class="text-amber-600">{{ __('portal.sync_cancelled', ['count' => $syncResult['cancelled']]) }}</span> @endif
                    @if ($syncResult['locked']) <span class="text-blue-600">{{ __('portal.sync_locked', ['count' => $syncResult['locked']]) }}</span> @endif
                </div>
                <div class="mt-1 text-[12px] text-green-600">📨 {{ __('portal.ship_done_alarm') }}</div>
                @if (! empty($syncResult['freight_skipped']))
                    {{-- 컨테이너 운임비 USD 1/N 을 판매통화로 못 바꾼 차(①) — 환율이 없는 차. ERP 에서 환율을 채우고 선적요청을 다시 누르면 들어간다. --}}
                    <div class="mt-1.5 text-[12px] font-semibold text-amber-700">⚠ {{ __('portal.sync_freight_skipped', ['count' => count($syncResult['freight_skipped'])]) }}
                        <span class="font-normal">{{ collect($syncResult['freight_skipped'])->map(fn ($f) => \App\Support\Plate::show($f['vehicle_number']).'('.(__('portal.freight_reason.'.$f['reason']) === 'portal.freight_reason.'.$f['reason'] ? $f['reason'] : __('portal.freight_reason.'.$f['reason'])).')')->implode(' · ') }}</span>
                    </div>
                @endif
            </div>
            <button @click="show = false" class="self-start text-green-400 hover:text-green-700" title="{{ __('common.close') }}">✕</button>
        </div>
    @endif
    @if ($shipNote)
        <div class="card-sm mb-3 border-amber-200 bg-amber-50 text-[13px] text-amber-700">⚠️ {{ $shipNote }}</div>
    @endif

    <div class="card">
        @if (! ($result['ok'] ?? false))
            <div class="card-sm border-amber-200 bg-amber-50 text-[13px] text-amber-800">
                ⚠️ <b>{{ __('portal.unavailable') }}</b> — {{ $this->degradeMessage() }}
            </div>

        @elseif ($tab === 'finance')
            @php $sum = is_array($result['data']) ? $result['data'] : []; @endphp
            <div class="grid gap-3 sm:grid-cols-4">
                <div class="card-sm"><div class="text-xs text-gray-500">{{ __('portal.kpi_unpaid_total') }}</div><div class="mt-1 text-lg font-bold text-gray-800" title="{{ isset($sum['unpaid_total_krw']) ? number_format((int) $sum['unpaid_total_krw']).__('common.won_currency') : '' }}">{{ isset($sum['unpaid_total_krw']) ? $this->abbrevKrw($sum['unpaid_total_krw']) : '—' }}</div></div>
                <div class="card-sm"><div class="text-xs text-gray-500">{{ __('portal.kpi_purchase_unpaid_total') }}</div><div class="mt-1 text-lg font-bold text-gray-800" title="{{ isset($sum['purchase_unpaid_total']) ? number_format((int) $sum['purchase_unpaid_total']).__('common.won_currency') : '' }}">{{ isset($sum['purchase_unpaid_total']) ? $this->abbrevKrw($sum['purchase_unpaid_total']) : '—' }}</div></div>
                @unless ($this->settlementHidden())<div class="card-sm"><div class="text-xs text-gray-500">{{ __('portal.kpi_settlement_pending') }}</div><div class="mt-1 text-lg font-bold text-gray-800">{{ isset($sum['settlement_pending_count']) ? __('portal.unit_count', ['count' => $sum['settlement_pending_count']]) : '—' }}</div></div>@endunless
                <div class="card-sm"><div class="text-xs text-gray-500">{{ __('portal.kpi_fx_missing') }}</div><div class="mt-1 text-lg font-bold {{ ($sum['fx_missing_count'] ?? 0) ? 'text-amber-600' : 'text-gray-800' }}">{{ isset($sum['fx_missing_count']) ? __('portal.unit_count', ['count' => $sum['fx_missing_count']]) : '—' }}</div></div>
            </div>

            @unless ($this->settlementHidden())@include('livewire.portal._settle-inprogress')@endunless

            {{-- 월별 (판매 건수·정산 수령·매입) — 날짜 있는 리스트서 집계. 판매액은 통화혼재라 건수만.
                 월 행 클릭 = 그 달 정산 상세 펼침 = **승인된 ERP 월배치 미러**(car-erp §13).
                 ⚠️ 배치 밖 지급(2026-07 배치 도입 전 정산)이 ssancarerp 는 100%다 — 그래서 배치 밖 행이
                    **기본 형태**이고, 배치는 그 위에 얹히는 묶음 블록이다. 반대로 그리면 한 박스는 전부가 각주가 된다. --}}
            <div class="mt-4" wire:key="monthly" x-data="{ open: true }">
                <button type="button" class="mb-2 flex items-center gap-2 font-bold text-gray-700" @click="open = !open">
                    <span class="w-3 text-gray-400" x-text="open ? '▼' : '▶'"></span> 📅 {{ __('portal.monthly_perf') }}
                </button>
                <div x-show="open" x-cloak>
                    <div class="hidden overflow-x-auto sm:block">
                        <table class="tbl">
                            <thead><tr><th>{{ __('portal.col_month') }}</th><th>{{ __('portal.col_sales_cnt') }}</th>@unless ($this->settlementHidden())<th>{{ __('portal.col_settle_sum') }}</th>@endunless<th>{{ __('portal.col_purch_cnt') }}</th><th>{{ __('portal.col_purch_sum') }}</th></tr></thead>
                            @forelse ($monthly as $month => $row)
                                @php $det = $monthlySettle[$month] ?? null; @endphp
                                <tbody wire:key="mrow-{{ $month }}" x-data="{ o: false }">
                                    <tr @class(['cursor-pointer hover:bg-gray-50' => (bool) $det]) @if ($det) x-on:click="o = !o" @endif>
                                        <td class="whitespace-nowrap font-semibold text-gray-700">
                                            @if ($det)<span class="mr-1 inline-block w-3 text-gray-400" x-text="o ? '▼' : '▶'"></span>@endif{{ $month }}
                                        </td>
                                        <td>{{ $row['sales_cnt'] ?? 0 }}</td>
                                        @unless ($this->settlementHidden())<td class="font-semibold text-gray-800">{{ number_format((float) ($row['settle_sum'] ?? 0)) }} @include('livewire.portal._settle-hold-badges', ['row' => $row])</td>@endunless
                                        <td>{{ $row['purch_cnt'] ?? 0 }}</td>
                                        <td>{{ number_format((float) ($row['purch_sum'] ?? 0)) }}</td>
                                    </tr>
                                    @if ($det)
                                        <tr x-show="o" x-cloak>
                                            <td colspan="5" class="bg-gray-50">
                                                @include('livewire.portal._settle-detail', ['det' => $det])
                                            </td>
                                        </tr>
                                    @endif
                                </tbody>
                            @empty
                                <tbody><tr><td colspan="5" class="py-6 text-center text-gray-400">{{ __('portal.monthly_empty') }}</td></tr></tbody>
                            @endforelse
                        </table>
                    </div>
                    <div class="space-y-2 sm:hidden">
                        @forelse ($monthly as $month => $row)
                            @php $det = $monthlySettle[$month] ?? null; @endphp
                            <div class="card-tight" wire:key="mcard-{{ $month }}" x-data="{ o: false }">
                                <div @class(['flex items-center justify-between gap-2', 'cursor-pointer' => (bool) $det]) @if ($det) x-on:click="o = !o" @endif>
                                    <span class="font-semibold text-gray-700">
                                        @if ($det)<span class="mr-1 inline-block w-3 text-gray-400" x-text="o ? '▼' : '▶'"></span>@endif{{ $month }}
                                    </span>
                                    @if ($det)<span class="shrink-0 text-[11px] text-gray-400">{{ __('portal.unit_count', ['count' => $row['settle_cnt'] ?? 0]) }}</span>@endif
                                </div>
                                <div class="mt-1 grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-gray-600">
                                    <div>{{ __('portal.m_sales') }} <b class="text-gray-800">{{ $row['sales_cnt'] ?? 0 }}</b>{{ __('portal.count_suffix') }}</div>
                                    <div>{{ __('portal.m_purchase') }} <b class="text-gray-800">{{ $row['purch_cnt'] ?? 0 }}</b>{{ __('portal.count_suffix') }}</div>
                                    @unless ($this->settlementHidden())<div @class(['col-span-2' => isset($row['hold_sum']) || isset($row['extra_sum'])])>{{ __('portal.m_settle') }} <b class="text-gray-800">{{ number_format((float) ($row['settle_sum'] ?? 0)) }}</b> @include('livewire.portal._settle-hold-badges', ['row' => $row])</div>@endunless
                                    <div>{{ __('portal.m_purch_price') }} <b class="text-gray-800">{{ number_format((float) ($row['purch_sum'] ?? 0)) }}</b></div>
                                </div>
                                @if ($det)
                                    <div x-show="o" x-cloak class="mt-2 border-t border-gray-200 pt-2">
                                        @include('livewire.portal._settle-detail', ['det' => $det])
                                    </div>
                                @endif
                            </div>
                        @empty
                            <div class="py-6 text-center text-gray-400">{{ __('portal.monthly_empty') }}</div>
                        @endforelse
                    </div>
                    <p class="mt-1 text-[11px] text-gray-400">💡 {{ __('portal.monthly_note') }}</p>
                </div>
            </div>

        @elseif ($tab === 'shipping')
            {{-- ③ v2 선적·B/L 묶음 — 내 묶음(모니터) + 선적 계획(편집/동기화). 권위 = car-erp board-portal-api.md §5 --}}
            @php
                $stBadge = ['requested' => 'bg-amber-500 text-white', 'in_progress' => 'bg-blue-600 text-white', 'done' => 'bg-gray-500 text-white', 'cancelled' => 'bg-gray-300 text-gray-600'];
                $stLabel = ['requested' => __('portal.ship_status_requested'), 'in_progress' => __('portal.ship_status_in_progress'), 'done' => __('portal.ship_status_done'), 'cancelled' => __('portal.ship_status_cancelled')];
                $blLabel = ['requested' => __('portal.bl_status_requested'), 'issued' => __('portal.bl_status_issued')];
                $blTypeLabel = ['original' => __('portal.bl_original'), 'surrender' => __('portal.bl_surrender')];
            @endphp

            {{-- 서브탭 --}}
            <div class="mb-4 inline-flex overflow-hidden rounded-lg border border-gray-300">
                @foreach (['bundles' => '📦 '.__('portal.ship_sub_bundles'), 'plan' => '🗂️ '.__('portal.ship_sub_plan')] as $sub => $label)
                    <button type="button" wire:click="setShipSubtab('{{ $sub }}')"
                        class="px-4 py-1.5 text-[13px] font-semibold {{ $shipSubtab === $sub ? 'bg-[var(--color-primary)] text-white' : 'bg-white text-gray-600' }}">{{ $label }}</button>
                @endforeach
            </div>

            @if ($shipSubtab === 'bundles')
                {{-- ── 내 선적묶음 (영속 뷰·모니터) — car-erp 값 그대로 표시(재계산·완납 coerce 금지 §5-4) ── --}}
                {{-- 상태별 접기/펼치기 그룹 — 표시 순서 고정(요청됨→진행중→완료→취소). car-erp 값 그대로(정렬가공·재계산 없음). --}}
                @php
                    $statusOrder = ['requested', 'in_progress', 'done', 'cancelled'];
                    $grouped = collect($bundles)->groupBy(fn ($b) => $b['ship_status'] ?? $b['status'] ?? 'requested');
                @endphp
                @if ($bundles !== [])
                    <div x-data="{ grpOpen: { requested: true, in_progress: true, done: false, cancelled: false } }">
                    @foreach ($statusOrder as $stKey)
                        @php $group = $grouped[$stKey] ?? collect(); @endphp
                        @if ($group->isNotEmpty())
                            <div class="mb-4" wire:key="ship-group-{{ $stKey }}">
                                <button type="button" @click="grpOpen['{{ $stKey }}'] = !grpOpen['{{ $stKey }}']"
                                    class="mb-2 flex w-full items-center gap-2 rounded-md bg-gray-50 px-3 py-2 text-left font-bold text-gray-700 hover:bg-gray-100">
                                    <span class="text-[11px] text-gray-400" x-text="grpOpen['{{ $stKey }}'] ? '▼' : '▶'"></span>
                                    <span class="rounded-full px-2.5 py-1 text-[11px] font-bold {{ $stBadge[$stKey] ?? 'bg-gray-300 text-gray-600' }}">{{ $stLabel[$stKey] ?? $stKey }}</span>
                                    <span class="text-[12px] font-semibold text-gray-400">{{ $group->count() }}</span>
                                </button>
                                <div x-show="grpOpen['{{ $stKey }}']" style="display:none">
                    @foreach ($group as $bd)
                    @php
                        $st = $bd['ship_status'] ?? $bd['status'] ?? 'requested';   // car-erp 키 = ship_status
                        $buyerName = is_array($bd['buyer'] ?? null) ? data_get($bd, 'buyer.name') : ($bd['buyer'] ?? null);
                        $blStatus = $bd['bl_status'] ?? 'none';
                        $blType = $bd['bl_type'] ?? null;
                        $method = $bd['shipping_method'] ?? null;
                        $bvehicles = (array) data_get($bd, 'vehicles', []);
                        $unpaidKrw = $bd['unpaid_total_krw'] ?? null;
                        $fxMissing = (int) ($bd['fx_missing_count'] ?? 0);
                        $fullyPaid = (bool) ($bd['fully_paid'] ?? false);
                        $ratio = $bd['unpaid_ratio'] ?? null;   // 0~1 또는 null
                        // 판매 통화 그대로의 미수(2026-10-29 Jin, ERP dev ffed97aa `unpaid_by_currency` {USD: 5000, …}) — 환율 없는 차도 포함. 키 없으면(옛 ERP) 원화 표시 폴백.
                        $byCur = $bd['unpaid_by_currency'] ?? null;
                        $fmtCur = fn (string $c, $v) => $c.' '.number_format((float) $v, in_array($c, ['KRW', 'JPY'], true) ? 0 : 2);
                        $busy = $st === 'in_progress';
                        $batchId = $bd['batch_id'] ?? null;
                        $vIds = collect($bvehicles)->pluck('vehicle_id')->map(fn ($i) => (int) $i)->all();
                    @endphp
                    <div class="card-sm mb-3" wire:key="bundle-{{ $batchId }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-2">
                                <span class="text-base">{{ $method === 'CONTAINER' ? '📦' : '🚢' }}</span>
                                <span class="truncate text-[14px] font-bold text-gray-800">{{ $buyerName ?: __('portal.buyer_unassigned') }}</span>
                                <span class="text-[12px] text-gray-400">{{ $method ?: __('portal.ship_method_undefined') }} · {{ __('portal.unit_vehicles', ['count' => count($bvehicles)]) }}</span>
                            </div>
                            <div class="flex shrink-0 items-center gap-1.5">
                                <span class="rounded-full px-2.5 py-1 text-[11px] font-bold {{ $stBadge[$st] ?? 'bg-gray-300 text-gray-600' }}">{{ $stLabel[$st] ?? $st }}</span>
                                @if ($blStatus !== 'none')
                                    <span class="rounded-full bg-indigo-100 px-2.5 py-1 text-[11px] font-bold text-indigo-700">B/L: {{ $blLabel[$blStatus] ?? $blStatus }}{{ $blType ? ' · '.($blTypeLabel[$blType] ?? $blType) : '' }}</span>
                                @endif
                            </div>
                        </div>

                        <div class="mt-2 flex flex-wrap gap-1.5">
                            @foreach ($bvehicles as $v)
                                <span class="rounded-md border border-gray-200 bg-gray-50 px-2 py-0.5 text-[12px] font-semibold text-gray-700">
                                    {{ \App\Support\Plate::show(data_get($v, 'vehicle_number')) }}@include('livewire.portal._vehicle-meta', ['row' => $v])
                                </span>
                            @endforeach
                        </div>

                        {{-- 미수 게이지 — car-erp 계산값 그대로(완납판정·0 coerce 금지) --}}
                        <div class="mt-2.5">
                            @if ($fxMissing > 0)
                                <div class="mb-1 text-[12px] font-semibold text-red-600">⚠ {{ __('portal.ship_fx_missing', ['count' => $fxMissing]) }}</div>
                            @endif
                            @if ($fullyPaid)
                                <span class="inline-block rounded-full bg-green-100 px-2.5 py-1 text-[12px] font-bold text-green-700">✅ {{ __('portal.ship_fully_paid') }}</span>
                            @else
                                <div class="flex items-center gap-2">
                                    <div class="h-2.5 flex-1 overflow-hidden rounded-full bg-gray-200">
                                        @php $fill = $ratio === null ? 0 : max(0, min(100, (float) $ratio * 100)); @endphp
                                        <div class="h-full rounded-full bg-amber-500" style="width: {{ $fill }}%"></div>
                                    </div>
                                    @if (is_array($byCur) && $byCur !== [])
                                        {{-- 미수 USD 5,000.00 · EUR 3,000.00 (40%) — ERP 선적요청 카드와 같은 형태, 원화 합계는 툴팁(2026-10-29 Jin) --}}
                                        <span class="shrink-0 text-[12px] font-semibold text-gray-600"
                                              title="{{ $unpaidKrw === null ? __('portal.fx_missing_short') : __('portal.ship_unpaid_krw_tip', ['krw' => number_format((float) $unpaidKrw)]) }}">
                                            {{ __('portal.ship_unpaid') }}: {{ collect($byCur)->map(fn ($v, $c) => $fmtCur((string) $c, $v))->implode(' · ') }}@if ($ratio !== null) <span class="font-normal text-gray-400">({{ round((float) $ratio * 100) }}%)</span>@endif
                                        </span>
                                    @else
                                        <span class="shrink-0 text-[12px] font-semibold text-gray-600">
                                            {{ __('portal.ship_unpaid') }}: {{ $unpaidKrw === null ? __('portal.fx_missing_short') : $this->abbrevKrw($unpaidKrw) }}
                                        </span>
                                    @endif
                                </div>
                            @endif
                        </div>

                        {{-- super 는 남의 포털에서도 취소·B/L·서류·서명이 전부 가능하다(Jin 2026-08-18).
                             예전엔 이 블록을 통째로 숨겨 버튼이 하나도 없었다. --}}
                            {{-- 미착수(요청됨) 선적 취소 — 관리 착수 전이면 영업이 바로 취소 가능 --}}
                            @if ($st === 'requested' && $batchId)
                                <div class="mt-2.5 border-t border-gray-200 pt-2">
                                    <button wire:click="cancelBundle('{{ $batchId }}')" wire:confirm="{{ __('portal.cancel_bundle_confirm') }}"
                                        class="rounded-md border border-red-300 px-2.5 py-1 text-[12px] font-semibold text-red-600 hover:bg-red-50">✕ {{ __('portal.cancel_bundle_btn') }}</button>
                                </div>
                            @endif
                            {{-- B/L요청 (같은 묶음 상태전이) — issued 전까지 --}}
                            @if ($batchId && $blStatus !== 'issued')
                                <div class="mt-2.5 flex flex-wrap items-center gap-2 border-t border-gray-200 pt-2 text-[12px]">
                                    <span class="text-gray-400">{{ __('portal.bl_request_label') }}</span>
                                    <button wire:click="requestBl('{{ $batchId }}','original')" wire:confirm="{{ __('portal.bl_confirm', ['type' => __('portal.bl_original')]) }}" class="btn-ghost btn-sm">{{ __('portal.bl_original') }}</button>
                                    <button wire:click="requestBl('{{ $batchId }}','surrender')" wire:confirm="{{ __('portal.bl_confirm', ['type' => __('portal.bl_surrender')]) }}" class="btn-ghost btn-sm">{{ __('portal.bl_surrender') }}</button>
                                    @if ($blStatus === 'requested')
                                        <span class="text-[11px] text-blue-600">({{ __('portal.bl_requested_already', ['type' => $blTypeLabel[$blType] ?? '—']) }})</span>
                                        <button wire:click="cancelBl('{{ $batchId }}')" wire:confirm="{{ __('portal.bl_cancel_confirm') }}"
                                            class="rounded-md border border-red-300 px-2 py-1 text-[11px] font-semibold text-red-600 hover:bg-red-50">↩ {{ __('portal.bl_cancel_btn') }}</button>
                                    @endif
                                </div>
                            @endif
                            {{-- 선적 4종 중 method별 2종 — **실제 선적 단계 서류라 묶음에만** 둔다. --}}
                            <div class="mt-2 flex flex-wrap items-center gap-2 text-[12px]">
                                {{-- 버튼 이름은 car-erp 차량화면(vehicle.shipdoc.*)과 **같은 이름**을 쓴다.
                                     board 에서 새로 짓지 말 것 — 이름이 갈리면 "ERP엔 그런 서류 없다" 가 된다. --}}
                                @php $docMethod = strtolower($method ?: 'RORO') === 'container' ? 'container' : 'roro'; @endphp
                                <span class="text-gray-400">{{ __('portal.docs_label', ['method' => $method ?: 'RORO']) }}</span>
                                <button wire:click="downloadDocs({{ json_encode($vIds) }}, '{{ $method ?: 'RORO' }}', 'contract')" class="btn-ghost btn-sm">📄 {{ __('portal.docs_'.$docMethod.'_contract') }}</button>
                                <button wire:click="downloadDocs({{ json_encode($vIds) }}, '{{ $method ?: 'RORO' }}', 'invoice_packing')" class="btn-ghost btn-sm">📄 {{ __('portal.docs_'.$docMethod.'_invoice_packing') }}</button>
                            </div>
                            {{-- 판매계약서·프로포마·서명은 선적 계획에도 있다(Jin 2026-08-18). 여기서도 지우지 않는 이유 =
                                 **요청된 묶음은 계획 화면에 안 뜬다**(2026-10-14 — 계획 = 새 묶음만, 요청된 건 전부 여기서 본다).
                                 묶음에서 빼면 그 차들의 계약서·서명을 뽑을 자리가 사라진다.
                                 단 **완료(done) 묶음엔 서명 버튼을 안 그린다**(2026-10-12 Jin) — 그 묶음은 상태 폴링을 끊었으므로
                                 상태 모르는 「요청」 버튼을 두면 눌렀을 때 미서명 링크가 조용히 무효화된다. 계약서·프로포마 받기는 그대로. --}}
                            @include('livewire.portal._sales-docs', ['vIds' => $vIds, 'method' => $method, 'batchId' => $batchId, 'allowSign' => $st !== 'done'])
                            {{-- 변경요청 (in_progress = 관리 착수 → 자동변경 불가, 명시 요청만) --}}
                            @if ($busy)
                                <div class="mt-2 border-t border-gray-200 pt-2">
                                    <p class="mb-1 text-[11px] text-gray-400">🔒 {{ __('portal.change_request_hint') }}</p>
                                    @foreach ($bvehicles as $v)
                                        @php $vid = (int) data_get($v, 'vehicle_id'); @endphp
                                        <div class="mt-1 flex items-center gap-2" wire:key="chg-{{ $vid }}">
                                            <span class="shrink-0 text-[12px] font-semibold text-gray-700">
                                                {{ \App\Support\Plate::show(data_get($v, 'vehicle_number')) }}@include('livewire.portal._vehicle-meta', ['row' => $v])
                                            </span>
                                            <input wire:model="changeNote.{{ $vid }}" class="input-base flex-1 text-[12px]" placeholder="{{ __('portal.change_request_ph') }}">
                                            <button wire:click="requestChange({{ $vid }})" class="btn-ghost btn-sm shrink-0">{{ __('portal.change_request_btn') }}</button>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                    </div>
                    @endforeach
                                </div>
                            </div>
                        @endif
                    @endforeach
                    </div>
                @else
                    <p class="py-8 text-center text-gray-400">{{ __('portal.bundles_empty') }}</p>
                @endif

            @else
                {{-- ── 선적 계획 (바이어별 펼침 + 체크박스) ── --}}
                {{-- super 는 남의 포털에서도 선적 계획을 짜고 보낼 수 있다(Jin 2026-08-18 — "시스템관리자는 다 되게").
                     예전엔 여기서 화면을 통째로 조회전용 문구로 대체해 계획 탭이 비어 보였다. --}}
                    <p class="mb-3 text-[13px] text-gray-500">{!! __('portal.plan_intro') !!}</p>
                    @php
                        // 포워딩사 명부 — 렌더당 1회. 조회 실패면 빈 배열 → 드롭다운 숨김(degrade).
                        $fwdCompanies = $this->forwardingCompanies;
                        // 차번호 맵 (shippable + 기존 묶음 차)
                        // 차번호 + 보조정보(차대번호·브랜드) — 행 자체를 담아둔다(번호만 담으면 partial 이 못 그린다).
                        $vnoMap = [];
                        $vrowMap = [];
                        foreach ($shippablePool as $vv) { $vnoMap[(int) data_get($vv, 'vehicle_id')] = data_get($vv, 'vehicle_number'); $vrowMap[(int) data_get($vv, 'vehicle_id')] = $vv; }
                        // 묶음 차량 행은 **덮어쓰지 않고 합친다** — /bundles 행엔 미수 필드가 없어 덮어쓰면 shippable 이 준 판정이 사라진다(2026-10-14).
                        foreach ($bundles as $bb) { foreach ((array) data_get($bb, 'vehicles', []) as $vv) { $vid = (int) data_get($vv, 'vehicle_id'); $vrowMap[$vid] = ($vrowMap[$vid] ?? []) + (array) $vv; $vnoMap[$vid] = data_get($vv, 'vehicle_number'); } }
                        // 계획 화면 = **새 묶음(batch_id null)만**(2026-10-14 Jin). requested 묶음은 「내 선적묶음」 서브탭 전용 —
                        //   desired 에는 남아 payload 로 그대로 나간다(선언형 sync 자동취소 방지). 화면에서만 뺀다.
                        $newBundles = collect($desired)->filter(fn ($b) => empty($b['batch_id']));
                        // 바이어 목록 = 새 묶음 바이어 ∪ shippable 바이어(requested 묶음만 있는 바이어는 빈 그룹이 되므로 제외)
                        $buyerNames = [];
                        foreach ($newBundles as $bd) { if ($bd['buyer_id']) { $buyerNames[(int) $bd['buyer_id']] = $bd['buyer_name']; } }
                        foreach ($shippablePool as $vv) { $bid = (int) data_get($vv, 'buyer.id'); if ($bid) { $buyerNames[$bid] = data_get($vv, 'buyer.name'); } }
                        // 바이어별 미배정(shippable) 차 + 바이어별 묶음
                        $assignedAll = collect($desired)->flatMap(fn ($b) => $b['vehicle_ids'])->map(fn ($i) => (int) $i)->all();
                        $poolByBuyer = collect($shippablePool)->reject(fn ($v) => in_array((int) data_get($v, 'vehicle_id'), $assignedAll, true))->groupBy(fn ($v) => (int) data_get($v, 'buyer.id'));
                        $bundlesByBuyer = $newBundles->groupBy(fn ($b) => (int) ($b['buyer_id'] ?? 0));
                        // 바이어 없는 후보는 묶을 그릇이 없어 화면에서 통째로 빠진다(묶음=바이어별).
                        // 후보가 미완납까지 넓어지면서 생길 수 있는 경우라, 조용히 사라지게 두지 않고 대수를 밝힌다.
                        $noBuyerCount = collect($shippablePool)->filter(fn ($v) => ! (int) data_get($v, 'buyer.id'))->count();
                    @endphp
                    @if ($noBuyerCount > 0)
                        <p class="mb-2 text-[12px] text-amber-700">⚠️ {{ __('portal.plan_no_buyer_cars', ['count' => $noBuyerCount]) }}</p>
                    @endif

                    {{-- 선적요청 버튼(syncBundles — 실무자에게 「동기화」는 생소해 2026-10-14 Jin 지시로 문구만 변경, 동작 동일) = 상단 고정바(스크롤해도 위에 붙어 항상 보임) --}}
                    <div class="sticky top-0 z-10 mb-3 rounded-lg border border-gray-200 bg-white px-3 py-2.5 shadow-md">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <button wire:click="syncBundles" wire:loading.attr="disabled" wire:target="syncBundles" class="btn-primary">🔄 {{ __('portal.plan_sync_btn') }}</button>
                            <span wire:loading wire:target="syncBundles" class="text-[12px] text-gray-400">…</span>
                            <span class="text-[11px] text-amber-600">⚠️ {{ __('portal.plan_sync_warn') }}</span>
                        </div>
                    </div>

                    @forelse ($buyerNames as $bid => $bname)
                        <div class="card-sm mb-2" style="background:#f8f9fb" wire:key="planbuyer-{{ $bid }}" x-data="{ open: false }">
                            <button type="button" class="flex w-full items-center gap-2 text-left" @click="open = !open">
                                <span class="w-3 text-gray-400" x-text="open ? '▼' : '▶'"></span>
                                <span class="text-[13px] font-bold text-gray-800">🤝 {{ $bname }}</span>
                            </button>
                            <div x-show="open" x-cloak class="mt-2 space-y-2">
                                @foreach (($bundlesByBuyer[$bid] ?? collect()) as $idx => $bd)
                                    @php
                                        $method = $bd['shipping_method'] ?? 'RORO'; $blType = $bd['bl_type'] ?? null;
                                        $inThis = collect($bd['vehicle_ids'])->map(fn ($i) => (int) $i)->all();
                                        $poolCars = ($poolByBuyer[$bid] ?? collect())->map(fn ($v) => (int) data_get($v, 'vehicle_id'))->all();
                                        $checkCars = array_values(array_unique(array_merge($inThis, $poolCars)));
                                        $multi = ($bundlesByBuyer[$bid] ?? collect())->count() > 1;
                                    @endphp
                                    <div class="rounded-md border border-gray-200 bg-white p-2.5" wire:key="planb-{{ $bd['key'] }}">
                                        <div class="mb-1.5 flex items-center justify-between gap-2">
                                            <span class="text-[12px] font-semibold text-gray-500">{{ $multi ? __('portal.plan_shipment_n', ['n' => $idx + 1]) : __('portal.plan_shipment') }}</span>
                                            <button wire:click="removeBundle('{{ $bd['key'] }}')" class="text-[11px] text-gray-400 hover:text-red-600" title="{{ __('portal.plan_remove_bundle') }}">✕</button>
                                        </div>
                                        {{-- 차량 체크박스 (이 묶음에 든 차 + 이 바이어 미배정 차) --}}
                                        <div class="flex flex-wrap gap-1.5">
                                            @forelse ($checkCars as $vid)
                                                @php $on = in_array($vid, $inThis, true); @endphp
                                                <label wire:key="chk-{{ $bd['key'] }}-{{ $vid }}"
                                                    wire:click="{{ $on ? 'unassignVehicle('.$vid.')' : "assignVehicle('".$bd['key']."', ".$vid.')' }}"
                                                    class="inline-flex cursor-pointer items-center gap-1.5 rounded-md border px-2 py-1 text-[12px] font-semibold {{ $on ? 'border-violet-400 bg-violet-100 text-gray-800' : 'border-gray-300 bg-white text-gray-600' }}">
                                                    <input type="checkbox" @checked($on) class="pointer-events-none">
                                                    {{ \App\Support\Plate::show($vnoMap[$vid] ?? null) ?? '#'.$vid }}
                                                    @isset($vrowMap[$vid])@include('livewire.portal._vehicle-meta', ['row' => $vrowMap[$vid], 'metaWrap' => 'span'])@endisset
                                                    @isset($vrowMap[$vid])@include('livewire.portal._unpaid-chip', ['row' => $vrowMap[$vid]])@endisset
                                                </label>
                                            @empty
                                                <span class="text-[11px] text-gray-400">{{ __('portal.plan_no_cars') }}</span>
                                            @endforelse
                                        </div>
                                        {{-- 컨사이니 · 포워딩사 (작게 나란히, Jin 2026-08-11) --}}
                                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                            <select wire:change="setBundleField('{{ $bd['key'] }}','consignee_id', $event.target.value)" class="input-base w-auto max-w-[9rem] py-0.5 text-[11px]">
                                                <option value="">{{ __('portal.consignee_select') }}</option>
                                                @foreach ((array) $bd['consignees'] as $c)
                                                    <option value="{{ data_get($c, 'id') }}" @selected((int) ($bd['consignee_id'] ?? 0) === (int) data_get($c, 'id'))>{{ data_get($c, 'name') }}</option>
                                                @endforeach
                                            </select>
                                            {{-- 명부 조회 실패면 드롭다운 자체를 숨긴다 — 빈 목록은 "포워딩사가 없다"로 읽힌다. --}}
                                            @if ($fwdCompanies !== [])
                                                <select wire:change="setBundleField('{{ $bd['key'] }}','forwarding_company_id', $event.target.value)" class="input-base w-auto max-w-[9rem] py-0.5 text-[11px]">
                                                    <option value="">{{ __('portal.forwarder_select') }}</option>
                                                    @foreach ($fwdCompanies as $fc)
                                                        <option value="{{ data_get($fc, 'id') }}" @selected((int) ($bd['forwarding_company_id'] ?? 0) === (int) data_get($fc, 'id'))>{{ data_get($fc, 'name') }}</option>
                                                    @endforeach
                                                </select>
                                            @endif
                                        </div>
                                        {{-- 방식 · B/L유형 · (컨테이너 한정) 운임비 --}}
                                        <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                            <div class="inline-flex overflow-hidden rounded-md border border-gray-300">
                                                @foreach (['RORO', 'CONTAINER'] as $m)
                                                    <button type="button" wire:click="setBundleField('{{ $bd['key'] }}','shipping_method','{{ $m }}')"
                                                        class="px-3 py-1 text-[12px] font-semibold {{ $method === $m ? 'bg-[var(--color-primary)] text-white' : 'bg-white text-gray-600' }}">{{ $m }}</button>
                                                @endforeach
                                            </div>
                                            <div class="inline-flex overflow-hidden rounded-md border border-gray-300">
                                                @foreach (['' => __('portal.bl_undecided'), 'original' => __('portal.bl_original'), 'surrender' => __('portal.bl_surrender')] as $bt => $btLabel)
                                                    <button type="button" wire:click="setBundleField('{{ $bd['key'] }}','bl_type','{{ $bt }}')"
                                                        class="px-2.5 py-1 text-[12px] font-semibold {{ ($blType ?? '') === $bt ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600' }}">{{ $btLabel }}</button>
                                                @endforeach
                                            </div>
                                            {{-- 운임비는 컨테이너에서만 총액으로 쓴다(Jin). RORO 로 보내면 ERP 가 조용히 버린다. --}}
                                            @php $planVIds = array_values(array_map('intval', $bd['vehicle_ids'])); @endphp
                                            @if ($method === 'CONTAINER')
                                                <span class="inline-flex items-center gap-1">
                                                    <input type="text" inputmode="numeric" autocomplete="off"
                                                        wire:key="fee-{{ $bd['key'] }}"
                                                        wire:change="setBundleField('{{ $bd['key'] }}','transport_fee_usd_total', $event.target.value)"
                                                        value="{{ $bd['transport_fee_usd_total'] ?? '' }}"
                                                        placeholder="{{ __('portal.plan_freight_ph') }}"
                                                        class="input-base w-24 py-0.5 text-right text-[11px]">
                                                    <span class="text-[10px] text-gray-400">{{ __('portal.plan_freight_note') }}</span>
                                                </span>
                                            @endif
                                        </div>
                                        {{-- 판매계약서·프로포마·전자서명 — 묶음까지 안 가고 여기서 바로(Jin 2026-08-18).
                                             차량 id 기반이라 sync 전에도 발급된다. 차를 담아야 대상이 생기므로 빈 묶음엔 안 그린다. --}}
                                        @if ($planVIds !== [])
                                            @include('livewire.portal._sales-docs', [
                                                'vIds' => $planVIds,
                                                'method' => $method,
                                                'batchId' => $bd['batch_id'] ?? null,
                                            ])
                                        @endif
                                    </div>
                                @endforeach
                                {{-- 같은 바이어 추가 선적(가끔 바이어당 여러 건) --}}
                                <button wire:click="addBundle({{ $bid }})"
                                    class="rounded-md border border-[var(--color-primary)] px-3 py-1 text-[12px] font-semibold text-[var(--color-primary)] hover:bg-violet-50">+ {{ __('portal.plan_add_shipment') }}</button>
                            </div>
                        </div>
                    @empty
                        <p class="py-8 text-center text-gray-400">{{ __('portal.plan_no_buyers') }}</p>
                    @endforelse
            @endif

        @elseif ($tab === 'receivables')
            {{-- 미수금 — 바이어별 접기 + 완납(0원) 숨김 + 컬럼 정렬 --}}
            @php
                $items = collect(data_get($result['data'], 'data', []));
                if ($hidePaid) {
                    $items = $items->reject(fn ($r) => ($v = data_get($r, 'unpaid_krw')) !== null && is_numeric($v) && (float) $v == 0.0);
                }
                $sortRows = function ($rows) {
                    $key = $this->recvSort;
                    $desc = $this->recvDir === 'desc';

                    return $rows->sort(function ($a, $b) use ($key, $desc) {
                        $x = data_get($a, $key);
                        $y = data_get($b, $key);
                        if ($x === null && $y === null) {
                            return 0;
                        }
                        if ($x === null) {
                            return 1;
                        }   // null 은 항상 뒤로
                        if ($y === null) {
                            return -1;
                        }
                        $cmp = is_numeric($x) && is_numeric($y) ? ((float) $x <=> (float) $y) : strcmp((string) $x, (string) $y);

                        return $desc ? -$cmp : $cmp;
                    })->values();
                };
                $byBuyer = $items->groupBy(fn ($r) => data_get($r, 'buyer') ?: __('portal.buyer_unassigned_paren'));
                // 바이어 비중 막대 분모 = 필터(완납숨김) 후 전체 미수 합계. fx_missing(null)은 0 기여. 0가드 아래.
                $grandUnpaid = $items->sum(fn ($r) => (float) (data_get($r, 'unpaid_krw') ?? 0));
                // 미수금 컬럼 = 네이티브 통화 표시(외화). currency 는 금액에 인라인이라 별도 컬럼 제거.
                // 바이어 헤더 합계도 네이티브 통화별 합(2026-10-14 Jin — 원화 합은 거래 통화와 달라 안 쓴다). KRW 는 비중 게이지 분모에만.
                $nativeOf = fn ($r) => (($rC = data_get($r, 'unpaid_ratio')) !== null && is_numeric($rC) && ($sT = data_get($r, 'sale_total')) !== null && is_numeric($sT)) ? (float) $rC * (float) $sT : null;
                $cols = ['vehicle_number' => __('portal.col_vehicle'), 'exchange_rate' => __('portal.col_exchange_rate'), 'unpaid_krw' => __('portal.col_unpaid_krw')];
            @endphp
            <label class="mb-2 flex items-center gap-2 text-[12px] text-gray-500">
                <input type="checkbox" wire:model.live="hidePaid"> {{ __('portal.hide_paid') }}
            </label>
            @forelse ($byBuyer as $buyer => $rows)
                <div class="card-sm mb-2" wire:key="recv-{{ $loop->index }}" x-data="{ open: false }">
                    @php
                        $sum = $rows->sum(fn ($r) => (float) (data_get($r, 'unpaid_krw') ?? 0));
                        // 전체 미수 대비 이 바이어 비중(share-of-total). grand=0(전원 완납·환율미입력)이면 0폭.
                        $share = $grandUnpaid > 0 ? max(0, min(100, $sum / $grandUnpaid * 100)) : 0;
                        // 환율 미입력(unpaid_krw null) 차량은 비중 게이지에 0 으로 들어간다 → 있으면 헤더에 플래그(ERP 「환율 미입력」 경고 그대로).
                        $fxMiss = $rows->filter(fn ($r) => data_get($r, 'unpaid_krw') === null)->count();
                        // 헤더 합계 = 바이어 통화별 네이티브 미수 합(미납률 × 총판매가). 바이어 통화가 섞이면 통화마다 한 덩이.
                        $nativeSums = $rows->filter(fn ($r) => $nativeOf($r) !== null)
                            ->groupBy(fn ($r) => (string) (data_get($r, 'currency') ?: '?'))
                            ->map(fn ($g) => $g->sum($nativeOf));
                        $nativeMiss = $rows->filter(fn ($r) => $nativeOf($r) === null)->count();   // 판매가 미입력 등 → 합계에서 빠진 차
                    @endphp
                    <button type="button" class="w-full text-left" @click="open = !open">
                        <div class="flex items-center gap-2 font-bold text-gray-800">
                            <span class="w-3 text-gray-400" x-text="open ? '▼' : '▶'"></span>
                            🧑 {{ $buyer }} <span class="text-xs font-normal text-gray-400">· {{ __('portal.unit_vehicles', ['count' => $rows->count()]) }}</span>
                            <span class="ml-auto flex items-center gap-1.5">
                                @if ($fxMiss > 0)
                                    <span class="text-[10px] font-semibold text-amber-600" title="{{ __('portal.fx_missing') }}">⚠ {{ __('portal.recv_fx_excluded', ['count' => $fxMiss]) }}</span>
                                @endif
                                @if ($nativeMiss > 0)
                                    <span class="text-[10px] font-semibold text-gray-400">{{ __('portal.recv_native_excluded', ['count' => $nativeMiss]) }}</span>
                                @endif
                                <span class="text-[13px] font-bold text-[var(--color-primary-text)]">{{ $nativeSums->isEmpty() ? '—' : $nativeSums->map(fn ($v, $c) => $c.' '.number_format($v, 0))->implode(' · ') }}</span>
                            </span>
                        </div>
                        {{-- 미수 비중 게이지 — 선적 탭 관용구 재사용(트랙+amber fill). 바이어 간 미수 규모 한눈 비교. --}}
                        <div class="mt-1.5 flex items-center gap-2 pl-5">
                            <div class="h-2.5 flex-1 overflow-hidden rounded-full bg-gray-200">
                                <div class="h-full rounded-full bg-amber-500" style="width: {{ $share }}%"></div>
                            </div>
                            <span class="shrink-0 text-[11px] font-semibold text-gray-500">{{ number_format($share, 1) }}%</span>
                        </div>
                    </button>
                    <div x-show="open" x-cloak class="mt-2">
                        <div class="hidden overflow-x-auto sm:block">
                            <table class="tbl">
                                <thead><tr>
                                    @foreach ($cols as $k => $label)
                                        <th><button type="button" wire:click="sortRecv('{{ $k }}')" class="flex items-center gap-1 font-semibold {{ $recvSort === $k ? 'text-[var(--color-primary-text)]' : '' }}">{{ $label }}<span class="text-[10px]">{{ $recvSort === $k ? ($recvDir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                                    @endforeach
                                </tr></thead>
                                <tbody>
                                    @foreach ($sortRows($rows) as $row)
                                        <tr>
                                            @foreach ($cols as $k => $label)
                                                @if ($k === 'unpaid_krw')
                                                    @php
                                                        // 네이티브 미수금 = 미납률 × 총판매가(외화). FX 미사용 → 환율 미입력이어도 산출. 헤더 합계도 같은 식(통화별).
                                                        $curr = data_get($row, 'currency');
                                                        $rC = data_get($row, 'unpaid_ratio');
                                                        $sTot = data_get($row, 'sale_total');
                                                        $native = ($rC !== null && is_numeric($rC) && $sTot !== null && is_numeric($sTot)) ? (float) $rC * (float) $sTot : null;
                                                    @endphp
                                                    <td class="whitespace-nowrap {{ $native === null ? 'text-gray-400' : 'text-gray-800' }}">
                                                        @if ($native === null)
                                                            —
                                                        @else
                                                            <div class="font-semibold">{{ $curr }} {{ number_format($native, 0) }}</div>
                                                            @php
                                                                $pct = max(0, min(100, (float) $rC * 100));
                                                                // ERP app.js ratioToColor 패리티 — 초록(120)→노랑(50)→빨강(0), hsl 65% 50%.
                                                                $hue = $pct <= 50 ? 120 - ($pct / 50) * 70 : 50 - (($pct - 50) / 50) * 50;
                                                            @endphp
                                                            <div class="mt-1 flex items-center gap-1.5">
                                                                <div class="h-1.5 w-24 overflow-hidden rounded-full bg-gray-200"><div class="h-full rounded-full" style="width: {{ $pct }}%; background: hsl({{ round($hue) }}, 65%, 50%)"></div></div>
                                                                <span class="text-[10px] text-gray-500">{{ __('portal.recv_unpaid_pct', ['pct' => number_format($pct, 0)]) }}</span>
                                                            </div>
                                                        @endif
                                                    </td>
                                                @else
                                                    @php $val = data_get($row, $k); @endphp
                                                    <td class="whitespace-nowrap {{ $val === null ? 'text-amber-600' : 'text-gray-700' }}">
                                                        {{ $val === null ? '—' : ($k === 'vehicle_number' ? \App\Support\Plate::show($val) : $val) }}
                                                        @if ($k === 'vehicle_number')@include('livewire.portal._vehicle-meta')@endif
                                                    </td>
                                                @endif
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="space-y-1.5 sm:hidden">
                            @foreach ($sortRows($rows) as $row)
                                @php
                                    $curr = data_get($row, 'currency');
                                    $rC = data_get($row, 'unpaid_ratio');
                                    $sTot = data_get($row, 'sale_total');
                                    // 네이티브 미수금 = 미납률 × 총판매가(외화). FX 미사용. 헤더 합계도 같은 식(통화별).
                                    $native = ($rC !== null && is_numeric($rC) && $sTot !== null && is_numeric($sTot)) ? (float) $rC * (float) $sTot : null;
                                @endphp
                                <div class="rounded-md border border-gray-100 bg-gray-50 px-2.5 py-2">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <div class="font-semibold text-gray-700">{{ \App\Support\Plate::show(data_get($row, 'vehicle_number')) ?: '—' }}</div>
                                            @include('livewire.portal._vehicle-meta')
                                            <div class="text-[11px] text-gray-400">{{ __('portal.fx_rate_label') }} {{ data_get($row, 'exchange_rate') ?? '—' }}</div>
                                        </div>
                                        <div class="shrink-0 text-right text-sm font-bold {{ $native === null ? 'text-gray-400' : 'text-gray-800' }}">
                                            {{ $native === null ? '—' : $curr.' '.number_format($native, 0) }}
                                        </div>
                                    </div>
                                    {{-- 차량 미납률 게이지 = ERP unpaid_ratio(통화 비의존). null=필드 미도착/판매가 미입력·fx_missing → 게이지 없음. --}}
                                    @php $ratio = data_get($row, 'unpaid_ratio'); @endphp
                                    @if ($ratio !== null && is_numeric($ratio))
                                        @php
                                            $pct = max(0, min(100, (float) $ratio * 100));
                                            $hue = $pct <= 50 ? 120 - ($pct / 50) * 70 : 50 - (($pct - 50) / 50) * 50;
                                        @endphp
                                        <div class="mt-1.5 flex items-center gap-1.5">
                                            <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-200"><div class="h-full rounded-full" style="width: {{ $pct }}%; background: hsl({{ round($hue) }}, 65%, 50%)"></div></div>
                                            <span class="text-[10px] text-gray-500">{{ __('portal.recv_unpaid_pct', ['pct' => number_format($pct, 0)]) }}</span>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @empty
                <p class="py-8 text-center text-gray-400">{{ __('portal.recv_empty') }}{{ $hidePaid ? __('portal.recv_empty_hidden') : '' }}</p>
            @endforelse

        @elseif ($tab === 'sales')
            {{-- 판매내역 — 바이어별 통화별 합(by-buyer) + 펼치면 그 바이어가 산 차량 리스트 --}}
            @php
                $buyers = data_get($result['data'], 'data', []);
                $detailByBuyer = collect($salesDetail)->groupBy(fn ($r) => data_get($r, 'buyer') ?: __('portal.buyer_unassigned_paren'));
                // 바이어가 많아지면 특정 바이어까지 스크롤해야 한다 → 이름 부분일치로 좁힌다(by-buyer 는 행 수가 적어 화면에서 처리).
                if (trim($buyerSearch) !== '') {
                    $needle = mb_strtolower(trim($buyerSearch));
                    $buyers = collect($buyers)->filter(fn ($b) => str_contains(mb_strtolower((string) data_get($b, 'buyer')), $needle))->values()->all();
                }
                // 차량번호(공백 무시)/차대번호 검색 — 행을 거르고, 맞는 행이 없는 바이어는 접는다(2026-11-10 클레임 접수 진입점).
                $vq = preg_replace('/\s+/u', '', mb_strtolower(trim($vehicleSearch)));
                if ($vq !== '') {
                    $detailByBuyer = $detailByBuyer->map(fn ($rows) => $rows->filter(fn ($r) => str_contains(mb_strtolower(preg_replace('/\s+/u', '', (string) data_get($r, 'vehicle_number'))), $vq)
                        || str_contains(mb_strtolower((string) data_get($r, 'vin')), $vq))->values())->filter(fn ($rows) => $rows->isNotEmpty());
                    $buyers = collect($buyers)->filter(fn ($b) => isset($detailByBuyer[data_get($b, 'buyer') ?: __('portal.buyer_unassigned_paren')]))->values()->all();
                }
                // 운항 필터가 걸리면 대부분의 바이어가 0대라 빈 블록만 늘어선다 → 그때만 접는다.
                // (거래완료 숨김의 기존 동작은 안 건드린다.)
                if ($salesSailing !== '') {
                    $buyers = collect($buyers)->filter(
                        fn ($b) => ($detailByBuyer[data_get($b, 'buyer') ?: __('portal.buyer_unassigned_paren')] ?? collect())->isNotEmpty()
                    )->values()->all();
                }
            @endphp
            @include('livewire.portal._request-result')
            <div class="mb-3 flex flex-wrap items-center gap-3">
                <input class="input-base w-auto max-w-[220px] text-[12px]" wire:model.live.debounce.300ms="buyerSearch"
                       placeholder="{{ __('portal.buyer_search_ph') }}">
                <input class="input-base w-auto max-w-[200px] text-[12px]" wire:model.live.debounce.400ms="vehicleSearch"
                       placeholder="{{ __('claims.vehicle_search_ph') }}" title="{{ __('claims.vehicle_search_hint') }}">
                {{-- 거래완료 제외는 ERP 쿼리 파라미터로 나간다(인덱스 컬럼) — 받아놓고 감추는 게 아니다. --}}
                <label class="flex cursor-pointer items-center gap-1.5 text-[12px] text-gray-600">
                    <input type="checkbox" wire:model.live="hideDoneSales"> {{ __('portal.hide_done_sales') }}
                </label>
                {{-- §12 운항 = 진행상태와 **직교**하는 축이라 거래완료 숨김과 동시에 걸린다.
                     ERP 가 필드를 안 보내는 동안(§12 배포 전)엔 통째로 숨긴다 — 무시되는 필터는 거짓말이다. --}}
                @if ($this->sailingSupported($salesDetail))
                    <div class="flex items-center gap-1">
                        <span class="text-[12px] text-gray-500">{{ __('portal.sailing_filter_label') }}</span>
                        @foreach (['' => 'sailing_all', 'in_transit' => 'sailing_in_transit', 'arrived' => 'sailing_arrived'] as $phase => $key)
                            <button type="button" wire:click="setSalesSailing('{{ $phase }}')"
                                class="rounded-md border px-2 py-1 text-[12px] font-semibold {{ $salesSailing === $phase ? 'border-[var(--color-primary)] bg-[var(--color-primary)] text-white' : 'border-gray-300 bg-white text-gray-600' }}">{{ __('portal.'.$key) }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            @if ($salesSailing !== '')
                <p class="mb-2 text-[11px] text-gray-400">{{ __('portal.sailing_totals_unfiltered') }}</p>
            @endif
            @if ($this->requestChipUnavailable())
                <p class="mb-2 text-[11px] text-amber-600">⚠️ {{ __('portal.req_chip_unavailable') }}</p>
            @endif
            @forelse ($buyers as $b)
                @php
                    $bName = data_get($b, 'buyer') ?: __('portal.buyer_unassigned_paren');
                    $rows = collect($this->latestFirst($detailByBuyer[$bName] ?? collect(), 'sale_date'));
                    $byCur = (array) data_get($b, 'sales_by_currency', []);
                    // §11 판매대금확인 — 바이어 블록 안에서만 고르므로 "서로 다른 바이어 한 묶음"이 구조적으로 불가능.
                    $bid = (int) data_get($b, 'buyer_id');
                    $picked = $bid ? ($reqPick[$bid] ?? []) : [];
                @endphp
                <div class="card-sm mb-2" wire:key="sales-{{ $loop->index }}" x-data="{ open: {{ $vq !== '' ? 'true' : 'false' }} }">
                    <button type="button" class="flex w-full items-center gap-2 text-left font-bold text-gray-800" @click="open = !open">
                        <span class="w-3 text-gray-400" x-text="open ? '▼' : '▶'"></span>
                        🧑 {{ $bName }} <span class="text-xs font-normal text-gray-400">· {{ __('portal.unit_vehicles', ['count' => data_get($b, 'vehicle_count', 0)]) }}</span>
                        <span class="ml-auto text-[13px]">@forelse ($byCur as $cur => $amt)<span class="ml-2 whitespace-nowrap"><b class="text-gray-500">{{ $cur }}</b> {{ number_format((float) $amt) }}</span>@empty<span class="text-gray-300">—</span>@endforelse</span>
                    </button>
                    <div x-show="open" x-cloak class="mt-2">
                        <div class="hidden overflow-x-auto sm:block">
                            <table class="tbl">
                                <thead><tr><th></th><th>{{ __('portal.col_vehicle') }}</th><th>{{ __('portal.col_progress') }}</th><th>{{ __('portal.col_currency') }}</th><th>{{ __('portal.col_sale_price') }}</th><th>{{ __('portal.col_sale_date') }}</th><th></th></tr></thead>
                                <tbody>
                                    @forelse ($rows as $row)
                                        @php
                                            $vid = (int) data_get($row, 'vehicle_id');
                                            $vno = (string) (data_get($row, 'vehicle_number') ?: '');
                                            $chip = $vno !== '' ? $this->requestChip($vno, 'sale_payment_confirm') : null;
                                        @endphp
                                        <tr>
                                            <td class="w-8">
                                                @if ($vid && $bid)
                                                    <input type="checkbox" @checked(in_array($vid, $picked, true))
                                                        wire:click="toggleReqVehicle({{ $bid }}, {{ $vid }})">
                                                @else
                                                    <span class="text-[11px] text-gray-300" title="{{ __('portal.req_blocked_no_vehicle_id') }}">—</span>
                                                @endif
                                            </td>
                                            <td class="font-semibold text-gray-700">
                                                {{ \App\Support\Plate::show(data_get($row, 'vehicle_number')) }}
                                                @include('livewire.portal._vehicle-meta')
                                            </td>
                                            <td class="whitespace-nowrap">
                                                @include('livewire.portal._progress-badge', ['status' => data_get($row, 'progress_status')])
                                                @include('livewire.portal._sailing-chip', ['sailingDetail' => true])
                                            </td>
                                            <td>{{ data_get($row, 'currency') ?: '—' }}</td>
                                            <td>{{ ($p = data_get($row, 'sale_price')) !== null && is_numeric($p) ? number_format((float) $p) : '—' }}</td>
                                            <td>{{ data_get($row, 'sale_date') ?: '—' }}</td>
                                            <td class="text-right">@include('livewire.portal._request-chip')
                                                @include('livewire.portal._claim-cell', ['row' => $row, 'bid' => $bid, 'vid' => $vid])</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="7" class="py-3 text-center text-gray-400">{{ __('portal.sales_detail_empty') }}</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="space-y-1.5 sm:hidden">
                            @forelse ($rows as $row)
                                @php
                                    $vid = (int) data_get($row, 'vehicle_id');
                                    $vno = (string) (data_get($row, 'vehicle_number') ?: '');
                                    $chip = $vno !== '' ? $this->requestChip($vno, 'sale_payment_confirm') : null;
                                @endphp
                                <div class="flex items-center justify-between gap-2 rounded-md border border-gray-100 bg-gray-50 px-2.5 py-2">
                                    <div class="flex min-w-0 items-center gap-2">
                                        @if ($vid && $bid)
                                            <input type="checkbox" class="shrink-0" @checked(in_array($vid, $picked, true))
                                                wire:click="toggleReqVehicle({{ $bid }}, {{ $vid }})">
                                        @endif
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="font-semibold text-gray-700">{{ \App\Support\Plate::show(data_get($row, 'vehicle_number')) }}</span>
                                                @include('livewire.portal._vehicle-meta', ['metaWrap' => 'span'])
                                                @include('livewire.portal._progress-badge', ['status' => data_get($row, 'progress_status')])
                                                {{-- 모바일은 호버 title 이 없다 → 선박·ETA 를 펼친다. --}}
                                                @include('livewire.portal._sailing-chip', ['sailingDetail' => true])
                                            </div>
                                            <div class="text-[11px] text-gray-400">{{ data_get($row, 'sale_date') ?: '—' }}</div>
                                        </div>
                                    </div>
                                    <div class="shrink-0 text-right text-sm font-semibold text-gray-800">
                                        {{ ($p = data_get($row, 'sale_price')) !== null && is_numeric($p) ? number_format((float) $p) : '—' }}
                                        <span class="text-[11px] font-normal text-gray-400">{{ data_get($row, 'currency') ?: '' }}</span>
                                        <div class="mt-0.5">@include('livewire.portal._request-chip')</div>
                                        <div class="mt-0.5">@include('livewire.portal._claim-cell', ['row' => $row, 'bid' => $bid, 'vid' => $vid])</div>
                                    </div>
                                </div>
                            @empty
                                <div class="py-3 text-center text-gray-400">{{ __('portal.sales_detail_empty') }}</div>
                            @endforelse
                        </div>

                        {{-- 판매대금확인 — 이 바이어 블록에서 고른 차량만. 🚫 금액칸 없음(§11-2). --}}
                        @if ($bid)
                            <div class="mt-2 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-2">
                                <input class="input-base w-auto flex-1 text-[12px]" wire:model="reqNote.{{ $bid }}" placeholder="{{ __('portal.req_note_ph') }}">
                                <button type="button" wire:click="sendSaleConfirm({{ $bid }})" @disabled($picked === [])
                                    wire:loading.attr="disabled" wire:target="sendSaleConfirm"
                                    class="btn-outline btn-sm shrink-0 {{ $picked === [] ? 'cursor-not-allowed opacity-40' : '' }}">
                                    {{ $picked === [] ? __('portal.req_sale_btn') : __('portal.req_sale_btn_n', ['count' => count($picked)]) }}
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
            @empty
                {{-- 검색 때문에 빈 것과 판매내역 자체가 없는 것을 구분한다(안 그러면 "판매가 하나도 없다"로 읽힌다). --}}
                <p class="py-8 text-center text-gray-400">{{ $vq !== '' ? __('claims.vehicle_search_empty') : (trim($buyerSearch) !== '' ? __('portal.buyer_search_empty') : __('portal.sales_empty')) }}</p>
            @endforelse

        @elseif ($tab === 'settlements')
            {{-- 정산내역 — 바이어별 정산 실지급 (by-buyer, payout 내림차순) --}}
            @php $buyers = data_get($result['data'], 'data', []); @endphp
            <div class="hidden overflow-x-auto sm:block">
                <table class="tbl">
                    <thead><tr><th>{{ __('portal.col_buyer') }}</th><th>{{ __('portal.col_vehicle_count') }}</th><th>{{ __('portal.col_payout_total') }}</th><th>{{ __('portal.col_payout_paid') }}</th></tr></thead>
                    <tbody>
                        @forelse ($buyers as $b)
                            <tr>
                                <td class="font-semibold text-gray-700">{{ data_get($b, 'buyer') ?: __('portal.buyer_unassigned_paren') }}</td>
                                <td class="whitespace-nowrap text-gray-500">{{ __('portal.unit_vehicles', ['count' => data_get($b, 'vehicle_count', 0)]) }}</td>
                                <td class="whitespace-nowrap font-semibold text-gray-800">{{ number_format((float) data_get($b, 'payout_total_krw', 0)) }}</td>
                                <td class="whitespace-nowrap text-gray-500">{{ number_format((float) data_get($b, 'payout_paid_krw', 0)) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-8 text-center text-gray-400">{{ __('portal.settle_empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="space-y-2 sm:hidden">
                @forelse ($buyers as $b)
                    <div class="card-tight">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-gray-700">{{ data_get($b, 'buyer') ?: __('portal.buyer_unassigned_paren') }}</span>
                            <span class="shrink-0 text-xs text-gray-400">{{ __('portal.unit_vehicles', ['count' => data_get($b, 'vehicle_count', 0)]) }}</span>
                        </div>
                        <div class="mt-1 grid grid-cols-2 gap-x-3 text-xs text-gray-600">
                            <div>{{ __('portal.lbl_payout_total') }} <b class="text-gray-800">{{ number_format((float) data_get($b, 'payout_total_krw', 0)) }}</b></div>
                            <div>{{ __('portal.lbl_payout_paid') }} <b class="text-gray-800">{{ number_format((float) data_get($b, 'payout_paid_krw', 0)) }}</b></div>
                        </div>
                    </div>
                @empty
                    <div class="py-8 text-center text-gray-400">{{ __('portal.settle_empty') }}</div>
                @endforelse
            </div>

        @elseif ($tab === 'savings')
            {{-- 적립금 — 본인 바이어별 통화별 잔액(ERP `savings_balances[]`, 통화별 최신 balance 스냅샷) + 펼치면 최근 이력 20건(2026-10-29 ③, Jin 2026-10-28).
                 적립금만(현금 디파짓은 범위 밖). note 는 ERP 가 안 내린다. 잔액 0·이력 0 인 바이어도 행을 그린다(없는 척 금지).
                 `savings_balances` 키 자체가 없으면(ERP 미배포) 숫자를 지어내지 않고 「ERP 가 아직 주지 않음」. --}}
            @php $buyers = (array) data_get($result['data'], 'data', []); @endphp
            <p class="mb-3 text-[11px] text-gray-400">{{ __('portal.savings_hint') }}</p>
            @forelse ($buyers as $b)
                @php
                    $bid = (int) data_get($b, 'buyer_id', 0);
                    $bal = data_get($b, 'savings_balances');
                    $open = array_key_exists($bid, $savingsHistory);
                    $hist = $open ? $savingsHistory[$bid] : null;
                @endphp
                <div class="card-tight mb-2" wire:key="sav-{{ $bid }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold text-gray-700">{{ data_get($b, 'buyer') ?: __('portal.buyer_unassigned_paren') }}</span>
                        <div class="flex flex-wrap items-center gap-1.5">
                            @if (! is_array($bal))
                                <span class="text-[11px] text-amber-600">{{ __('portal.savings_not_provided') }}</span>
                            @elseif ($bal === [])
                                <span class="text-[12px] text-gray-400">{{ __('portal.savings_none') }}</span>
                            @else
                                @foreach ($bal as $x)
                                    <span class="whitespace-nowrap rounded bg-emerald-50 px-2 py-0.5 text-[12px] font-semibold text-emerald-800">{{ data_get($x, 'currency') }} {{ number_format((float) data_get($x, 'balance', 0), 2) }}@if (is_numeric(data_get($x, 'balance_krw'))) <span class="font-normal text-emerald-600">(₩{{ number_format((float) data_get($x, 'balance_krw')) }})</span>@endif</span>
                                @endforeach
                            @endif
                            @if ($bid > 0)
                                <button type="button" wire:click="toggleSavings({{ $bid }})" wire:loading.attr="disabled" wire:target="toggleSavings({{ $bid }})"
                                        class="rounded-md border border-gray-300 bg-white px-2 py-0.5 text-[11px] text-blue-600">{{ $open ? __('portal.savings_hide') : __('portal.savings_show') }}</button>
                            @endif
                        </div>
                    </div>
                    @if ($open)
                        @if (! ($hist['ok'] ?? false))
                            <p class="mt-2 text-[12px] text-amber-700">⚠️ {{ __('portal.unavailable') }}@if (($hist['status'] ?? 0) === 404) — {{ __('portal.savings_404') }}@endif</p>
                        @else
                            @php $rows = (array) data_get($hist['data'], 'history', []); @endphp
                            @if ($rows === [])
                                <p class="mt-2 text-[12px] text-gray-400">{{ __('portal.savings_history_empty') }}</p>
                            @else
                                <div class="mt-2 overflow-x-auto">
                                    <table class="tbl tbl-center">
                                        <thead><tr><th>{{ __('portal.savings_col_date') }}</th><th>{{ __('portal.savings_col_type') }}</th><th>{{ __('portal.savings_col_amount') }}</th><th>{{ __('portal.col_vehicle') }}</th></tr></thead>
                                        <tbody>
                                            @foreach ($rows as $h)
                                                @php $amt = (float) data_get($h, 'amount', 0); @endphp
                                                <tr>
                                                    <td class="whitespace-nowrap text-gray-500">{{ data_get($h, 'date') ?: '—' }}</td>
                                                    <td class="whitespace-nowrap">{{ $this->savingsTypeLabel(data_get($h, 'type')) }}</td>
                                                    <td class="whitespace-nowrap font-semibold {{ $amt < 0 ? 'text-red-600' : 'text-gray-800' }}">{{ $amt > 0 ? '+' : '' }}{{ number_format($amt, 2) }} {{ data_get($h, 'currency') }}</td>
                                                    <td class="whitespace-nowrap text-gray-600">{{ \App\Support\Plate::show(data_get($h, 'vehicle_number')) ?? '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <p class="mt-1 text-[11px] text-gray-400">{{ __('portal.savings_history_note', ['count' => count($rows)]) }}</p>
                            @endif
                        @endif
                    @endif
                </div>
            @empty
                <div class="py-8 text-center text-gray-400">{{ __('portal.savings_no_buyers') }}</div>
            @endforelse

        @elseif ($tab === 'claims')
            {{-- 클레임(2026-12-03 Jin) — 클레임이 있었던 바이어만, 바이어별로 받은 금액(최종 승인 확정 금액, 통화별 합) + 건별 줄. board 클레임 표만 본다. --}}
            @php $clq = trim($claimSearch); @endphp
            <div class="mb-3 flex flex-wrap items-center gap-3">
                <input class="input-base w-auto max-w-[260px] text-[12px]" wire:model.live.debounce.300ms="claimSearch"
                       placeholder="{{ __('portal.claims_search_ph') }}">
            </div>
            <p class="mb-3 text-[11px] text-gray-400">{{ __('portal.claims_hint') }}</p>
            @forelse ($this->claimBuyers() as $g)
                {{-- 판매내역 탭처럼 바이어별로 접었다 폈다(기본 접힘, 검색 중엔 펼침). --}}
                <div class="card-sm mb-2" wire:key="clb-{{ $loop->index }}-{{ md5($clq) }}" x-data="{ open: {{ $clq !== '' ? 'true' : 'false' }} }">
                    <button type="button" class="flex w-full flex-wrap items-center gap-2 text-left font-bold text-gray-800" @click="open = !open">
                        <span class="w-3 text-gray-400" x-text="open ? '▼' : '▶'"></span>
                        🧑 {{ $g['buyer'] ?: __('portal.buyer_unassigned_paren') }} <span class="text-xs font-normal text-gray-400">· {{ __('portal.claims_count', ['count' => $g['claims']->count()]) }}</span>
                        @if ($g['in_progress'] > 0)<span class="badge badge-purple">{{ __('portal.claims_in_progress', ['count' => $g['in_progress']]) }}</span>@endif
                        @if ($g['rejected'] > 0)<span class="badge badge-gray">{{ __('portal.claims_rejected', ['count' => $g['rejected']]) }}</span>@endif
                        <span class="ml-auto flex flex-wrap items-center gap-1.5 text-[13px]">
                            <span class="text-[11px] font-normal text-gray-500">{{ __('portal.claims_received_total') }}</span>
                            @forelse ($g['received'] as $cur => $amt)
                                <span class="whitespace-nowrap rounded bg-red-50 px-2 py-0.5 text-[12px] font-semibold text-rose-800">{{ $cur }} {{ number_format($amt, fmod($amt, 1.0) === 0.0 ? 0 : 2) }}</span>
                            @empty
                                <span class="text-gray-300">—</span>
                            @endforelse
                        </span>
                    </button>
                    <div x-show="open" x-cloak class="mt-2 overflow-x-auto">
                        <table class="tbl tbl-center">
                            <thead><tr><th>{{ __('portal.claims_col_date') }}</th><th>{{ __('portal.col_vehicle') }}</th><th>{{ __('portal.claims_col_status') }}</th><th>{{ __('portal.claims_col_claimed') }}</th><th>{{ __('portal.claims_col_received') }}</th></tr></thead>
                            <tbody>
                                @foreach ($g['claims'] as $c)
                                    <tr>
                                        <td class="whitespace-nowrap text-gray-500">{{ $c->created_at?->format('Y-m-d') }}</td>
                                        <td class="whitespace-nowrap text-gray-700">{{ \App\Support\Plate::show($c->vehicle_number) ?? '—' }}</td>
                                        <td class="whitespace-nowrap"><span class="badge {{ $c->statusBadge() }}">{{ $c->statusLabel() }}</span></td>
                                        <td class="whitespace-nowrap text-gray-600">{{ $c->amountDisplay('claim_amount') }}</td>
                                        <td class="whitespace-nowrap font-semibold {{ $c->decision === \App\Models\Claim::APPROVED ? 'text-rose-700' : 'text-gray-400' }}">{{ $c->decision === \App\Models\Claim::APPROVED ? $c->amountDisplay('confirmed_amount') : ($c->decision === \App\Models\Claim::REJECTED ? __('portal.claims_none_paid') : '—') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @empty
                <div class="py-8 text-center text-gray-400">{{ $clq !== '' ? __('portal.claims_search_empty') : __('portal.claims_empty') }}</div>
            @endforelse

        @else
            {{-- 재고 4분류 — car-erp `erp/inventory` 미러(같은 이름·같은 정의). 구 「매입내역」(전량조회) 대체.
                 ⚠️ 지급대기가 [입금요청] 대상 — inStock() 이 매입 완납까지 보기 때문에
                    미지급이 남은 차는 재고 3분류 어디에도 없다. --}}
            @include('livewire.portal._request-result')
            @if ($this->requestChipUnavailable())
                <p class="mb-2 text-[11px] text-amber-600">⚠️ {{ __('portal.req_chip_unavailable') }}</p>
            @endif

            <div class="mb-2 flex flex-wrap items-center gap-1.5">
                @foreach (['awaiting_payment', 'general', 'pre_ship', 'shipped_out', 'completed'] as $c)
                    <button type="button" wire:click="setInvCategory('{{ $c }}')"
                        class="rounded-md border px-3 py-1.5 text-[13px] font-semibold {{ $invCategory === $c ? 'border-[var(--color-primary)] bg-[var(--color-primary)] text-white' : 'border-gray-300 bg-white text-gray-600' }}">{{ __('portal.inv_cat_'.$c) }}</button>
                @endforeach
                <input class="input-base ml-auto w-auto max-w-[220px] text-[12px]" wire:model.live.debounce.600ms="invSearch"
                       placeholder="{{ __('portal.inv_search_ph') }}">
            </div>
            <p class="mb-3 text-[11px] text-gray-400">{{ __('portal.inv_hint_'.$invCategory) }}</p>

            @php
                $shipped = in_array($invCategory, $this::INV_PAGED, true);
                $dateLabel = $shipped ? __('portal.col_warehouse_out') : __('portal.col_warehouse_in');
                $dateKey = $shipped ? 'warehouse_out_date' : 'warehouse_in_date';
            @endphp

            <div class="hidden overflow-x-auto sm:block">
                <table class="tbl">
                    <thead><tr>
                        <th class="whitespace-nowrap">{{ __('portal.col_purchase_date') }}</th>
                        <th>{{ __('portal.col_vehicle') }}</th><th>{{ __('portal.col_progress') }}</th>
                        <th>{{ __('portal.col_location') }}</th><th>{{ $dateLabel }}</th>
                        <th>{{ __('portal.col_buyer') }}</th><th>{{ __('portal.col_purchase_price') }}</th>
                        <th>{{ __('portal.col_purchase_unpaid') }}</th><th></th>
                    </tr></thead>
                    <tbody>
                        @forelse ($invRows as $row)
                            @php
                                $loc = data_get($row, 'stock_location');
                                $note = data_get($row, 'stock_location_note');
                                $unpaid = data_get($row, 'purchase_unpaid');
                            @endphp
                            <tr wire:key="inv-{{ data_get($row, 'vehicle_id') }}">
                                {{-- PC 폭 맞춤(2026-10-20 Jin): 칸마다 nowrap 을 걸면 칩 3개·VIN 메타·버튼 줄이 한 줄로 굳어 표가 화면을
                                     넘치고, 칩 없는 행은 그 폭만큼 비어 보인다. 원자값(차량번호·칩·날짜·금액)만 nowrap, 나머지는 접히게. --}}
                                {{-- 매입일(2026-11-05 Jin 「재고에도 등록일」 — ERP 응답에 차량 생성일은 없어 ERP 화면의 매입일 `purchase_date` 로, 정렬 기준과 같다) --}}
                                <td class="whitespace-nowrap text-gray-700">{{ data_get($row, 'purchase_date') ?: '—' }}</td>
                                <td class="font-semibold text-gray-700">
                                    <span class="whitespace-nowrap">{{ \App\Support\Plate::show(data_get($row, 'vehicle_number')) ?: '—' }}</span>
                                    @include('livewire.portal._vehicle-meta')
                                </td>
                                <td>
                                    @include('livewire.portal._progress-badge', ['status' => data_get($row, 'progress_status')])
                                    {{-- 재고에는 운항 필터가 없다(ERP 미제공) — 칩만. 출고 전 3분류는 대개 null 이라 안 보인다. --}}
                                    @include('livewire.portal._sailing-chip', ['sailingDetail' => true])
                                </td>
                                <td class="text-gray-700">{{ $loc ?: '—' }}@if ($note)<span class="ml-1 text-[11px] text-gray-400">{{ $note }}</span>@endif</td>
                                <td class="whitespace-nowrap text-gray-700">{{ data_get($row, $dateKey) ?: '—' }}</td>
                                <td class="text-gray-700">{{ data_get($row, 'buyer') ?: '—' }}</td>
                                <td class="whitespace-nowrap text-gray-700">{{ is_numeric($p = data_get($row, 'purchase_price')) ? number_format((float) $p) : '—' }}</td>
                                <td class="whitespace-nowrap {{ is_numeric($unpaid) && (float) $unpaid > 0 ? 'font-semibold text-red-600' : 'text-gray-400' }}">{{ is_numeric($unpaid) ? number_format((float) $unpaid) : '—' }}</td>
                                <td class="min-w-[15rem] text-right">@include('livewire.portal._request-purchase-action')</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="py-8 text-center text-gray-400">{{ __('portal.inv_empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="space-y-2 sm:hidden">
                @forelse ($invRows as $row)
                    @php
                        $loc = data_get($row, 'stock_location');
                        $unpaid = data_get($row, 'purchase_unpaid');
                    @endphp
                    <div class="card-tight" wire:key="invm-{{ data_get($row, 'vehicle_id') }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="min-w-0">
                                <span class="font-semibold text-gray-700">{{ \App\Support\Plate::show(data_get($row, 'vehicle_number')) ?: '—' }}</span>
                                @include('livewire.portal._vehicle-meta')
                            </span>
                            <span class="flex flex-wrap items-center gap-1.5">
                                @include('livewire.portal._progress-badge', ['status' => data_get($row, 'progress_status')])
                                @include('livewire.portal._sailing-chip', ['sailingDetail' => true])
                            </span>
                        </div>
                        <div class="mt-1 flex flex-wrap items-center gap-x-3 text-[11px] text-gray-500">
                            <span>{{ __('portal.col_purchase_date') }} <b class="text-gray-700">{{ data_get($row, 'purchase_date') ?: '—' }}</b></span>
                            <span>{{ __('portal.col_location') }} <b class="text-gray-700">{{ $loc ?: '—' }}</b></span>
                            <span>{{ $dateLabel }} <b class="text-gray-700">{{ data_get($row, $dateKey) ?: '—' }}</b></span>
                            @if (data_get($row, 'buyer'))<span>{{ __('portal.col_buyer') }} <b class="text-gray-700">{{ data_get($row, 'buyer') }}</b></span>@endif
                        </div>
                        <div class="mt-1 flex flex-wrap items-end justify-between gap-2">
                            <div class="min-w-0 text-xs text-gray-600">
                                {{ __('portal.col_purchase_unpaid') }}
                                <b class="{{ is_numeric($unpaid) && (float) $unpaid > 0 ? 'text-red-600' : 'text-gray-800' }}">{{ is_numeric($unpaid) ? number_format((float) $unpaid) : '—' }}</b>
                            </div>
                            @include('livewire.portal._request-purchase-action')
                        </div>
                    </div>
                @empty
                    <div class="py-8 text-center text-gray-400">{{ __('portal.inv_empty') }}</div>
                @endforelse
            </div>

            {{-- 출고완료만 누적된다 → 기본 30건, 나머지는 눌러서 받는다(탭 열었다고 전량 안 부름). --}}
            @if ($this->hasMoreInventory())
                <div class="mt-3 text-center">
                    <button type="button" wire:click="invMore" wire:loading.attr="disabled" wire:target="invMore"
                        class="btn-outline btn-sm">{{ __('portal.inv_more', ['shown' => count($invRows), 'total' => $invTotal]) }}</button>
                </div>
            @endif
        @endif
    </div>

    <p class="mt-2 text-[11px] text-gray-400">💡 {{ __('portal.footer_note') }}</p>

    {{-- 클레임 접수 드로어(2026-11-10) — 판매내역 행 [클레임 접수] 가 open-claim-intake 로 연다. 루트에 한 번만. --}}
    <livewire:claims.intake />
</div>
