<?php

namespace App\Services;

use App\Models\IntegrationEvent;
use App\Support\ViewerGuard;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * 영업 포털 — car-erp 읽기 API(HMAC GET) + 선적요청 client.
 *
 * 권위 계약 = car-erp `docs/integration/board-portal-api.md`. board 는 표시만(재무로직 재현 금지=drift).
 * 안전밸브: base_url/read_hmac_secret 미설정이면 모든 호출 no-op → 화면은 "조회 불가" 표시(0/완납 금지).
 *
 * 반환 = degrade 봉투: ['ok'=>bool, 'status'=>int, 'data'=>?array, 'reason'=>?string].
 *   ok=false(not_configured/http_error/exception) → 화면 "조회 불가". ok=true 라도 개별 필드 null 은
 *   그대로 보존(예: 미수금 KRW null = "환율 미입력", 절대 0/완납으로 coerce 금지).
 */
class CarErpReadService
{
    /**
     * §11 신호 type — car-erp 와의 **계약 문자열**이라 여기 한 곳에만 둔다(오타 하나면 422).
     *
     * 매입은 계약금·잔금이 **별개 type** 이다. 하위구분(subtype)으로는 안 된다 —
     * ERP 멱등키가 `(vehicle_id, type)` 이고 구 `purchase_payment` 는 "매입 미지급 0" 이면 소멸이라,
     * 계약금을 지급해도 잔금이 남아 안 닫히고 → 잔금 요청이 `already_open` 으로 **조용히 버려진다**.
     * 경위·ERP 요청사항 = `meetings/handoff-carerp-payment-request-split.md`.
     */
    public const REQ_PURCHASE_DEPOSIT = 'purchase_deposit';

    public const REQ_PURCHASE_BALANCE = 'purchase_balance';

    /**
     * 대표 계약금 — **시각 규칙을 타지 않고 대표에게만** 가는 계약금 요청(2026-09-17 Jin).
     * 담당자가 자리를 비우면(휴가·외근) 평시 시각 규칙상 담당자 1~2명에게만 알림톡이 가고,
     * 그걸 누가 봤는지 사람이 계속 확인해 줘야 했다. 그 확인을 없애려고 **수신자가 고정된 별도 신호**를 둔다.
     *
     * ⚠️ 기존 `purchase_deposit` 과 **별개 type** 이다(같은 이유 — ERP 멱등키 `(vehicle_id, type)`).
     *    같은 차에 일반 계약금 open + 대표 계약금 open 이 **동시에 성립**한다. 의도된 것이고,
     *    board 가 칩을 보고 서로 막지 않는다(상태 재계산 금지 §11-4 항목 4).
     * ⚠️ **시각 판정은 board 가 하지 않는다** — "지금이 근무시간 밖" 같은 힌트를 실어 보내지 않는다.
     *    라우팅(대표 고정)·뱃지(「대표계약금」)는 전부 ERP 가 type 하나로 분기한다.
     */
    public const REQ_PURCHASE_DEPOSIT_CEO = 'purchase_deposit_ceo';

    public const REQ_SALE_CONFIRM = 'sale_payment_confirm';

    /** 구 단일 입금요청 — 신규 생성은 안 하지만 **기존 open 행의 칩은 계속 그려야 한다**(요청 이력이 사라지면 재요청을 부른다). */
    public const REQ_PURCHASE_LEGACY = 'purchase_payment';

    /** 금액을 싣는 type(= 매입 3종). 판매대금확인은 금액 없음. */
    public const PURCHASE_REQUEST_TYPES = [self::REQ_PURCHASE_DEPOSIT, self::REQ_PURCHASE_BALANCE, self::REQ_PURCHASE_DEPOSIT_CEO];

    /** 계약 prefix(canonical PATH 에 그대로 들어감). */
    private const PREFIX = '/api/internal/board';

    /**
     * 서류 화이트리스트 — board 측에서도 강제(car-erp 403 에만 의존 X). 말소서류 등 = PII.
     * 선적 4종 + 판매계약서(sales_contract) + 프로포마 인보이스(**타입명이 `invoice`** — `proforma_invoice` 아님).
     *
     * ⚠️ car-erp 의 board 화이트리스트(InternalDocumentController::BOARD_ALLOWED_TYPES)에도 있어야 실제 200.
     *    2026-07-31 car-erp 가 sales_contract·invoice 를 개방(master `4d3959e`, 3사 배포). 그 전까지 이 목록에
     *    sales_contract 가 있어도 car-erp 는 403 이었다 — **여기 있다고 되는 게 아니라 양쪽에 다 있어야 한다.**
     * ⚠️ sales_contract·invoice 는 car-erp HOMOGENEOUS_TYPES = 1바이어·단일통화만 함께 발급(혼합이면 422).
     *    매핑이 바이어블록·환율을 primary 로만 채워서, 막지 않으면 조용히 틀린 서류가 나간다.
     */
    public const ALLOWED_DOC_TYPES = [
        'roro_invoice_packing', 'roro_contract', 'container_invoice_packing', 'container_contract',
        'sales_contract', 'invoice',
    ];

    /**
     * §12 운항 축 — car-erp `Vehicle::SAILING_PHASES` 와 **같은 값**. 판정은 ERP `scopeSailing` 단일출처다.
     * board 가 선적일·ETA 로 자체 판정하면 "ERP 엔 운항중인데 board 엔 아님"이 생긴다(§12-5 흡수 금지).
     */
    public const SAILING_PHASES = ['in_transit', 'arrived'];

    private ?string $base;

    private ?string $secret;

    public function __construct()
    {
        $this->base = config('services.car_erp.base_url');
        $this->secret = config('services.car_erp.read_hmac_secret');
    }

    public function configured(): bool
    {
        return ! empty($this->base) && ! empty($this->secret);
    }

    // ── 공개 읽기 메서드 (전부 salesman_email 스코프, 쿼리=서명 포함) ──

    public function finance(string $email): array
    {
        return $this->get('/finance', ['salesman_email' => $email]);
    }

    public function receivables(string $email): array
    {
        return $this->get('/receivables', ['salesman_email' => $email]);
    }

    public function purchases(string $email): array
    {
        return $this->get('/purchases', ['salesman_email' => $email]);
    }

    /**
     * 재고 4분류 — 포털 「매입내역」(무필터·무페이징 전량조회) 대체. car-erp `erp/inventory` 미러.
     *
     * ⚠️ **`awaiting_payment` 이 [입금요청] 대상이다.** `inStock()` 이 출고일뿐 아니라 **매입 완납까지**
     *    보기 때문에(`purchaseUnpaidRawExpr() <= 0`), 미지급이 남은 차는 재고 3분류 어디에도 없다.
     *    즉 재고만 미러하면 입금요청 버튼을 달 곳이 사라진다(2026-08-09 car-erp 지적, 실측 확인).
     *
     * `shipped_out` 만 영원히 누적되므로 limit/offset 으로 끊어 받는다. 나머지 3분류는 유한(영업당 20~50대).
     * 검색은 ERP 로 넘긴다 — 최근 N건만 받아놓고 board 에서 거르면 옛날 차를 영영 못 찾는다.
     */
    /**
     * 연동 B 감사용 — ERP 차량 존재 확인(car-erp §4-3, 2026-09-28). `salesman_email` 없음(스코프 없음).
     * 응답 `{exists:[…], missing:[…]}`, 소프트 삭제 = missing. **한 번에 500개 초과면 422** → 호출측이 나눠 보낸다.
     * ids 는 쉼표 결합 문자열(`sales()` 의 `exclude_status` 와 같은 형태 — HMAC canonical 을 그대로 탄다).
     *
     * @param  list<int>  $ids
     */
    public function vehiclesExist(array $ids): array
    {
        return $this->get('/vehicles/exists', ['ids' => implode(',', $ids)]);
    }

    public function inventory(string $email, string $category, string $search = '', ?int $limit = null, int $offset = 0): array
    {
        $query = ['salesman_email' => $email, 'category' => $category];
        if ($search !== '') {
            $query['search'] = $search;
        }
        if ($limit !== null) {
            $query['limit'] = $limit;
            $query['offset'] = $offset;
        }

        return $this->get('/inventory', $query);
    }

    /**
     * §12 운항 상태 — 필터를 받는 건 **`/sales` 뿐이다.** `/inventory` 는 필드만 실어 보내고
     * `sailing` 쿼리는 안 읽는다(car-erp `InternalPortalController::inventory` 실측 2026-08-09).
     * 거기에 파라미터를 얹으면 서버가 조용히 무시해 "운항중만 보기인데 전부 보이는" 화면이 된다.
     *
     * @param  list<string>  $excludeStatus  제외할 진행상태(예: ['거래완료']). **서버에서** whereNotIn 으로 거른다
     *                                       — 받아놓고 화면에서 감추면 트래픽이 그대로라 의미가 없다.
     * @param  string  $sailing  ''|in_transit|arrived. 진행상태와 **직교**하는 축이라 excludeStatus 와 동시에 걸린다.
     *                           ⚠️ 영문 키만 — 쿼리는 HMAC canonical 대상이라 한글 라벨을 실으면 인코딩 차이로 서명이 깨진다.
     */
    public function sales(string $email, array $excludeStatus = [], string $sailing = ''): array
    {
        $query = ['salesman_email' => $email];
        if ($excludeStatus !== []) {
            $query['exclude_status'] = implode(',', $excludeStatus);
        }
        if (in_array($sailing, self::SAILING_PHASES, true)) {
            $query['sailing'] = $sailing;
        }

        return $this->withFakeRows($this->get('/sales', $query), $email, 'sales', $excludeStatus);
    }

    /**
     * 로컬 클레임 씬 확인용 가짜 행 덧붙이기(config board.portal_fake_sales, 2026-11-11) — local 환경 + 파일 salesman_email 일치일 때만.
     * 운영·테스트는 그대로 ERP. 같은 vehicle_id/buyer_id 가 ERP 에 이미 있으면 덧붙이지 않는다.
     */
    private function withFakeRows(array $env, string $email, string $key, array $excludeStatus = []): array
    {
        if (! app()->environment('local') || ! ($fake = config('board.portal_fake_sales')) || ! ($env['ok'] ?? false)) {
            return $env;
        }
        $path = base_path($fake);
        $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($json) || ($json['salesman_email'] ?? '') !== $email) {
            return $env;
        }
        $rows = (array) data_get($env['data'], 'data', []);
        $idKey = $key === 'sales' ? 'vehicle_id' : 'buyer_id';
        $have = array_map(fn ($r) => (int) data_get($r, $idKey), $rows);
        foreach ((array) ($json[$key] ?? []) as $r) {
            if (in_array((int) ($r[$idKey] ?? 0), $have, true) || in_array((string) ($r['progress_status'] ?? ''), $excludeStatus, true)) {
                continue;
            }
            $rows[] = $r;
        }
        $env['data']['data'] = $rows;

        return $env;
    }

    public function settlements(string $email): array
    {
        return $this->get('/settlements', ['salesman_email' => $email]);
    }

    /**
     * GET /payout-batches — **승인된 월배치 미러**(car-erp board-portal-api.md §13). 요약 탭 월 펼침의 단일 소스.
     *
     * 응답 = `data[]`(배치: month·decided_at·settlements[]·adjustments[]·net_payout) + `unbatched_paid[]`.
     *
     * ⚠️ **`unbatched_paid` 가 예외가 아니다.** 배치는 2026-07 에 생긴 개념이라 그 전 정산은 속할 배치가 없다
     *    — car-erp 실측(2026-08-31) ssancarerp = paid 3,815건 **전부** 배치 밖(승인 배치 0건),
     *    heymanerp = 65% 가 배치 밖. 배치만 그리면 ssancarboard 화면이 통째로 빈다.
     *    그 달 수령액 = **Σ net_payout(그 달 배치) + Σ unbatched_paid(paid_at 이 그 달)**.
     * ⚠️ `/settlements` 와 **같이 부르지 말 것** — 이 prefix 는 분당 120 요청을 **모든 엔드포인트가 나눠 쓰는**
     *    공유 버킷이다(car-erp AppServiceProvider, 문서의 300,1 은 오기였음). 요약 탭은 이미 3개를 부른다.
     */
    public function payoutBatches(string $email): array
    {
        // 로컬 화면 확인용 가짜 응답(config board.portal_fake_payout_batches, 2026-11-09) — local 환경에서만. 운영·테스트는 그대로 ERP.
        if (app()->environment('local') && ($fake = config('board.portal_fake_payout_batches'))) {
            $path = base_path($fake);
            if (is_file($path) && is_array($json = json_decode((string) file_get_contents($path), true))) {
                return ['ok' => true, 'status' => 200, 'data' => $json, 'reason' => 'fake'];
            }
        }

        return $this->get('/payout-batches', ['salesman_email' => $email]);
    }

    /**
     * GET /shippable — 새로 묶을 차 후보. 2026-08-12 확대: **미완납 차도 온다**(`sale_price>0` + 반입지·B/L 없음).
     *
     * ⚠️ **출고일(`warehouse_out_date`)이 찍힌 차도 후보에 있다** — 출고일과 반입지는 독립된 축이라
     *    한쪽만 찍힌 차가 흔하다(heymanerp 실측). "출고 전만 온다" 전제로 화면을 짜면 어긋난다.
     * ⚠️ 행의 `unpaid_krw` 는 **null 이 올 수 있다** = 환율 미입력이라 완납 판정 불가.
     *    **0 으로 바꿔 그리지 말 것**(가짜 완납). 그 경우 `fully_paid` 도 false 다.
     */
    public function shippable(string $email): array
    {
        return $this->get('/shippable', ['salesman_email' => $email]);
    }

    /** 바이어별 집계 — {buyer_id, buyer, vehicle_count, sales_by_currency{통화:합}, payout_total_krw, payout_paid_krw}. payout 내림차순. */
    public function byBuyer(string $email): array
    {
        return $this->withFakeRows($this->get('/by-buyer', ['salesman_email' => $email]), $email, 'by_buyer');
    }

    /**
     * 바이어 신용도만(2026-11-11 Jin 「그 바이어의 신용도만 가져와」) — `GET /buyers/{id}/credit` → `{buyer_id, credit_score, credit_grade, credit_available}`.
     * **연락처 없음 · 영업 매칭 없음**(바이어 id 만, 없는/지워진 id = 404). ERP 감사 `board_buyer_credit_read`. 클레임 스냅샷 전용 — 영업 화면에 그리지 않는다.
     * `salesman_email` 은 스코프가 아니라 ERP 접근 기록의 요청자 표시용.
     */
    public function buyerCredit(string $email, int $buyerId): array
    {
        return $this->get('/buyers/'.$buyerId.'/credit', ['salesman_email' => $email]);
    }

    /**
     * 클레임용 바이어 요약(2026-11-27 Jin) — `GET /buyers/{id}/summary` → **바이어 전체 기준**(전 영업) 구매 대수·통화별 판매/미수/입금률·
     * 미수 차량 수·환율 미입력 수 + `vehicle`(클레임 차량의 입금 상태). 신용도와 같이 **영업 매칭 없음**(이메일은 접근 기록용), 연락처·정산 없음.
     * 클레임 스냅샷 전용 — 담당자 드로어에만 그린다(영업 화면 ❌). ERP 미배포면 404 → 호출부가 「연동 대기」.
     * 로컬 미리 보기 = config board.fake_buyer_summary(JSON 파일, **local 전용**).
     */
    public function buyerSummary(string $email, int $buyerId, ?int $vehicleId = null): array
    {
        if (app()->environment('local') && ($fake = config('board.fake_buyer_summary')) && is_file(base_path($fake))) {
            $data = json_decode((string) file_get_contents(base_path($fake)), true);

            return ['ok' => is_array($data), 'status' => 200, 'data' => ['data' => ['buyer_id' => $buyerId] + (array) $data], 'reason' => null];
        }

        return $this->get('/buyers/'.$buyerId.'/summary', ['salesman_email' => $email] + ($vehicleId ? ['vehicle_id' => $vehicleId] : []));
    }

    /**
     * 바이어 1명(서류 생성용, 2026-10-29 ②) — `{id, name, country, address, phone}`. §3 「연락처·주소 PII 금지」의 **문서 생성용 예외**(권위 §4 `GET /buyers/{id}`,
     * car-erp dev `cc4023e5`). 비면 null(「-」 ❌), 비활성 바이어도 읽힘, 남의 바이어·없는 id = 404, ERP 가 접근 기록 1행. **board 저장 0 — 생성 시점에만 읽는다.**
     */
    public function buyer(string $email, int $buyerId, bool $all = false): array
    {
        return $this->get('/buyers/'.$buyerId, $this->buyerScopeQuery($email, $all));
    }

    /**
     * 차량 1대 메타(서류 생성용, 2026-10-29 ②) — **새 엔드포인트 없음**(Jin 「원래 있지 않았나?」): 차량 행을 내보내는 읽기 API 전부에 2026-08-10 부터
     * `vin`·`brand`·`model_type` 가 실린다(car-erp `Vehicle::portalMeta`). 인보이스 차는 판매된 차라 `GET /sales` 한 번 → `vehicle_id` 로 고른다(호출 1개).
     * 반환 = 같은 봉투 모양 `{ok, status, data: 행|null}` — 행이 없으면(아직 판매가 없는 차·남의 차) status 404 → 호출측은 빈 칸 폴백(인보이스 B18/C18).
     */
    public function vehicleMeta(string $email, int $vehicleId): array
    {
        $r = $this->sales($email);
        if (! ($r['ok'] ?? false)) {
            return $r;
        }
        foreach ((array) data_get($r['data'], 'data', []) as $row) {
            if ((int) data_get($row, 'vehicle_id', 0) === $vehicleId) {
                return ['ok' => true, 'status' => 200, 'data' => $row, 'reason' => null];
            }
        }

        return ['ok' => false, 'status' => 404, 'data' => null, 'reason' => 'not_in_sales'];
    }

    /**
     * ERP 보관 위치 읽기(탁송, 2026-11-12 — ERP 요청 ③, 권위 = car-erp board-portal-api.md). ERP 가 아직 없으면 404 → 호출측은 「연동 대기」.
     *
     * @return array{ok:bool, status:int, data:mixed, reason:?string}
     */
    public function getStockLocation(string $email, int $vehicleId): array
    {
        return $this->get('/vehicles/'.$vehicleId.'/stock-location', ['salesman_email' => $email]);
    }

    /** ERP 보관 위치 쓰기(탁송 — ERP 요청 ①, 덮어쓰기·ERP 감사). 값 검증은 ERP(`stockLocations()`), board 는 config 목록만 본다. */
    public function setStockLocation(string $email, int $vehicleId, string $location, ?string $note = null): array
    {
        return $this->post('/vehicles/'.$vehicleId.'/stock-location', ['salesman_email' => $email], array_filter([
            'salesman_email' => $email,
            'stock_location' => $location,
            'stock_location_note' => $note,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * 송금인 전용 엔드포인트(2026-10-29 ②, 권위 = `board-portal-api.md` §14, car-erp dev `ec19b348`) — **덮어쓰기 + ERP 감사**. 응답 `{vehicle_id, updated[], had_previous}`,
     * 같은 값이면 `updated: []`. `remitter_id` 빈 문자열은 무시(비우기는 ERP 화면). 남의 차·없는 차 = **403**, 이름 없음·길이 초과 = 422.
     * purchase-sync 동봉분은 **빈 칸만**(규칙이 다르다 — SKILLS §12).
     */
    public function setRemitter(string $email, int $vehicleId, string $name, ?string $id): array
    {
        return $this->post('/vehicles/'.$vehicleId.'/remitter', ['salesman_email' => $email], array_filter([
            'salesman_email' => $email,
            'remitter_name' => $name,
            'remitter_id' => $id,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * 적립금 이력(2026-10-29 ③, 권위 = car-erp `board-portal-api.md` §4) — `{buyer_id, balances[{currency,balance,balance_krw}], history[{id,type,amount,currency,date,vehicle_number}]}`.
     * `note` 는 ERP 가 내리지 않는다(자유 입력에 내부 사정이 섞인다). 본인 바이어가 아니면 **404**(IDOR = ERP). `scope=all` 은 이 엔드포인트엔 없다.
     * 통화별 잔액은 `/by-buyer` 행 `savings_balances[]` 로 같이 온다 — 이력은 펼칠 때만 부른다(분당 120 공유 버킷).
     */
    public function buyerSavings(string $email, int $buyerId, int $limit = 20): array
    {
        return $this->get('/buyers/'.$buyerId.'/savings', ['salesman_email' => $email, 'limit' => $limit]);
    }

    /**
     * 환율 — car-erp 전신환 매입률(네이버 "송금 받으실 때") 원본 그대로. ⚠️반올림 안 됨(board와 어긋남 방지).
     * 스코프 없음(전역값). data = {rates:{USD,JPY,EUR,GBP,CNY}, fetched_at, source}. JPY는 100엔 기준.
     * 권위 = car-erp board-portal-api.md §4-1.
     */
    public function rates(?string $closingDate = null): array
    {
        // closing_date(2026-11-27) = 그날(주말·공휴일이면 직전 영업일)의 마감환율 블록을 달라는 뜻. 옛 ERP 는 인자를 무시한다.
        return $this->get('/rates', $closingDate ? ['closing_date' => $closingDate] : []);
    }

    /**
     * v3 — 바이어 드롭다운(경매/구매). 본인 스코프(car-erp 결정: IDOR 격리).
     * `{count, data:[{id, name, country, purchase_locked, purchase_lock{locked,mode,basis{kind,current,limit},reference{…}}}]}`
     *
     * **매입 등록 락(§4-0, 2026-08-10)** — car-erp 의 매입 락 4겹은 전부 차량관리 화면 `save()` 안이라
     * 연동 B(`purchase-sync`)는 **어느 락도 안 거친다**. 수신 시점 거부도 안 된다(board 는 이미 낙찰=지출 후에
     * 보내므로, 거부하면 회사 소유 차가 ERP 에 없는 상태가 될 뿐). **막을 수 있는 유일한 지점 = 바이어를 고르는 상류.**
     *
     * 🚫 판정 조건을 board 에 옮겨 적지 말 것 — `purchase_locked` 를 **그대로 신뢰**한다.
     *    갈리면 영업은 board 에서 "가능"을 보고 돈을 쓴 뒤 ERP 에서 막힌다.
     * 🚫 `basis` 와 `reference` 를 나란히 렌더하지 말 것 — ratio 모드에서 분모·분자가 달라
     *    "여력 0원인데 등록 가능"·"락인데 여력 1천만"이 **둘 다 정상**이다. 근거는 `basis` 하나뿐.
     */
    public function buyers(string $email, bool $all = false): array
    {
        return $this->get('/buyers', $this->buyerScopeQuery($email, $all));
    }

    /**
     * 시스템관리자 전체 바이어(2026-10-28 Jin) — `scope=all` + **그 사람의 ERP 로그인 이메일**. 판정은 ERP 가 한다
     * (그 이메일이 활성 super 일 때만 전 활성 바이어, 아니면 종전 403). board 의 role 만 믿고 열지 않는 이유 =
     * HMAC 호출 하나로 전 바이어가 열리면 §2 「서명 + 매핑 이중」 IDOR 근거가 빠진다. 호출 측 가드 = `/auction` `buyerScope()`.
     */
    private function buyerScopeQuery(string $email, bool $all, array $extra = []): array
    {
        $q = ['salesman_email' => $email] + $extra;
        if ($all) {
            $q['scope'] = 'all';
        }

        return $q;
    }

    /** v3 — 선택 바이어 하위 컨사이니 드롭다운. {count,data:[{id,name}]}. */
    public function consignees(string $email, int $buyerId, bool $all = false): array
    {
        return $this->get('/consignees', $this->buyerScopeQuery($email, $all, ['buyer_id' => $buyerId]));
    }

    /**
     * ③ 선적요청 (v1 단발) — DEPRECATED: v2 syncShippingRequests 로 교체 예정.
     * board 미가동이라 병존 없이 제거 대상(UI rework 시 삭제).
     */
    public function shippingRequest(string $email, array $payload): array
    {
        $payload['salesman_email'] = $email;

        return $this->post('/shipping-request', ['salesman_email' => $email], $payload);
    }

    // ── §5 v2 선적·B/L 묶음 (영속 묶음 + 선언형 sync + B/L요청 + 변경요청) ──

    /**
     * GET /bundles — 영업 본인 묶음 전체(전 상태, 안 사라짐) + 묶음별 재무집계.
     * 묶음: batch_id·buyer·consignee·shipping_method·bl_type·status·bl_status·vehicles[]
     *       + unpaid_total_krw·fx_missing_count·fully_paid·unpaid_ratio·sales_by_currency·change_requested.
     * ⚠️ 값 그대로 표시 — 0/완납 coerce·재계산 금지(§5-4).
     */
    public function bundles(string $email): array
    {
        return $this->get('/bundles', ['salesman_email' => $email]);
    }

    /**
     * GET /forwarding-companies — 포워딩사 명부(활성만, `{id,name}`). **스코프 없음 = HMAC 만**.
     * 담당자·연락처는 안 온다. 실패하면 board 는 드롭다운을 통째로 숨긴다(degrade — 있는 척 금지).
     */
    public function forwardingCompanies(): array
    {
        return $this->get('/forwarding-companies', []);
    }

    /**
     * POST /shipping-requests/sync — 선언형 재동기화. body = 영업의 "지금 원하는 묶음 전체(desired)".
     * ⚠️ 반드시 전체 묶음 전송 — 일부만 보내면 빠진 requested 차가 자동취소됨(§5-2).
     * 응답 {created,updated,cancelled,skipped,locked}.
     *
     * 2026-08-12 추가:
     *  - `forwarding_company_id` — 활성 명부에 없으면 **422**(부분 적용 없음). 드롭다운 값이라도 서버가 재검증한다.
     *    ERP 는 **값이 실제로 바뀌었을 때만** 차량에 반영한다 → "보냈는데 차량 값 그대로"가 **정상**이다
     *    (관리가 ERP 에서 고친 걸 board 재전송이 되돌리지 않는다).
     *  - `transport_fee_usd_total` — **CONTAINER 에서만** 받는다. RORO 로 보내면 서버가 조용히 버린다(에러 아님).
     *    ERP 가 1/N 로 쪼개 `vehicles.transport_fee_usd` 에 넣되 **이미 값이 있는 차는 건너뛴다**
     *    ⇒ 합계가 총액과 안 맞을 수 있다(의도된 결과). 🚫 화면에서 "총액이 그대로 기록된다"고 안내하지 말 것.
     *
     * @param  list<array{buyer_id:int,consignee_id:?int,shipping_method:string,bl_type:?string,vehicle_ids:list<int>,forwarding_company_id?:?int,transport_fee_usd_total?:?int}>  $bundles
     */
    public function syncShippingRequests(string $email, array $bundles): array
    {
        return $this->post('/shipping-requests/sync', ['salesman_email' => $email], [
            'salesman_email' => $email,
            'bundles' => $bundles,
        ]);
    }

    /**
     * POST /bundles/{batch}/bl-request — 기존 묶음의 B/L요청(같은 묶음 상태전이). bl_type=original|surrender.
     * → bl_type 확정 + bl_status='requested' + 관리 알람.
     */
    public function blRequest(string $email, string $batchId, string $blType): array
    {
        return $this->post('/bundles/'.$batchId.'/bl-request', ['salesman_email' => $email], [
            'salesman_email' => $email,
            'bl_type' => $blType,
        ]);
    }

    /**
     * POST /bundles/{batch}/bl-request — 기존 묶음의 B/L요청 무름(오발송 취소). bl_status requested→none.
     * 이미 issued 면 car-erp 409 {ok:false, reason:"already_issued"} → 봉투 status=409 로 board 가 분기.
     */
    public function blCancel(string $email, string $batchId): array
    {
        return $this->post('/bundles/'.$batchId.'/bl-cancel', ['salesman_email' => $email], [
            'salesman_email' => $email,
        ]);
    }

    /**
     * §11 요청·확인 신호 — 카톡으로 하던 "해주세요" 두 마디를 옮긴 것.
     *   purchase_deposit      = "이 차 계약금 N원 보내주세요"   (차량 1대 단위)
     *   purchase_balance      = "이 차 잔금 N원 보내주세요"     (차량 1대 단위)
     *   purchase_deposit_ceo  = "이 차 계약금 N원 보내주세요 — 대표에게, 시각 규칙 무시" (차량 1대 단위)
     *   sale_payment_confirm  = "이 바이어 차 N대 확인해주세요" (바이어 1 + 차량 N = 한 묶음, buyer_id 필수)
     *
     * 💰 **금액은 매입 2종에만 싣는다**(2026-08-11 Jin — §11-2 개정). 받는 사람이 얼마를 보낼지 알아야 한다.
     *    ERP 는 이 값을 **표시 전용**으로만 보관한다 — 🚫 회계 컬럼(final_payments·purchase_balance_payments)
     *    반영은 여전히 금지(§11-5 흡수금지 유효). 자동기입은 은행 API 연동 이후의 일이다.
     *    판매대금확인(sale_payment_confirm)에는 **금액을 싣지 않는다**(Jin 확정 — 분리는 입금요청만).
     *
     * 응답 201 = {batch_id, created[], skipped[]}.
     *  ⚠️ `batch_id` 는 **sale_payment_confirm 에서만** 채워진다(매입 2종은 null — 차량마다 별개 묶음).
     *  ⚠️ `skipped[]` 는 항목마다 키가 다르다 — forbidden 은 `vehicle_id`, already_open 은 `vehicle_number`.
     *    (둘 다 §11-3 문서와 어긋난 실제 구현. 권위는 구현 — car-erp `BoardRequestController::store`.)
     *
     *  💡 `resend=true`(2026-10-27, Jin) — 열려 있는 같은 (vehicle_id, type) 요청에 **같은 내용을 다시 알린다**.
     *    ERP 가 행을 새로 만들지 않고 `resent_count +1` + 알림톡 재발송(본문 「재전송 N회」). 상한(ERP `resend_limit`,
     *    현재 5) 에 닿으면 `skipped(reason: resend_limit)`. 매입 3종 전용 — 판매대금확인에 실리면 ERP 가 무시한다.
     *    🚫 board 가 칩을 보고 플래그를 **스스로 켜지 않는다** — 「재전송」 라벨 버튼을 누른 손에서만 온다
     *       (stale 화면에서 「계약금」을 눌렀는데 confirm 없이 재전송이 나가면 안 된다. 그 경우는 종전대로 already_open).
     *
     * @param  list<int>  $vehicleIds
     */
    public function sendBoardRequest(string $email, string $type, array $vehicleIds, ?int $buyerId = null, ?string $note = null, ?int $amountKrw = null, bool $resend = false): array
    {
        $payload = [
            'salesman_email' => $email,
            'type' => $type,
            'vehicle_ids' => array_values($vehicleIds),
        ];
        if ($buyerId !== null) {
            $payload['buyer_id'] = $buyerId;
        }
        if ($note !== null && $note !== '') {
            $payload['note'] = $note;
        }
        // 금액은 매입 2종 전용 — 판매대금확인에 실리면 ERP 가 버린다(그리고 보낼 이유도 없다).
        if ($amountKrw !== null && in_array($type, self::PURCHASE_REQUEST_TYPES, true)) {
            $payload['amount_krw'] = $amountKrw;
        }
        if ($resend && in_array($type, self::PURCHASE_REQUEST_TYPES, true)) {
            $payload['resend'] = true;
        }

        return $this->post('/requests', ['salesman_email' => $email], $payload);
    }

    /**
     * 일반재고 인원당 상한(2억) 사전 조회 — 재고매입(바이어 미정) 구매확정 전에 묻는다(2026-11-20 Jin, ERP §18).
     * 담당자 매칭·금액 기준은 purchase-sync 와 같다(car_erp_salesman_id 우선, incoming = 매입가 원). 실제 차단은 ERP 수신(409)이 한다.
     * ok=false = 못 봤다(호출측은 막지 않는다 — ERP 수신이 최종 판정). applies=false = 담당자를 못 찾음(한도 미적용).
     *
     * @return array{ok: bool, applies: bool, blocked: bool, cap: ?int, used: ?int, count: ?int, incoming: ?int, remaining: ?int, salesman_name: ?string}
     */
    public function generalStockCap(string $email, ?int $salesmanId, int $incoming): array
    {
        $r = $this->get('/general-stock-cap', array_filter([
            'salesman_email' => $email, 'car_erp_salesman_id' => $salesmanId, 'incoming' => max(0, $incoming),
        ], fn ($v) => $v !== null));

        return self::normalizeStockCap((array) ($r['data'] ?? []), (bool) ($r['ok'] ?? false));
    }

    /** ERP `general_stock_cap` 모양(사전 조회 응답·purchase-sync 409 본문 공통)을 화면용으로. */
    public static function normalizeStockCap(array $d, bool $ok = true): array
    {
        $int = fn ($k) => is_numeric(data_get($d, $k)) ? (int) data_get($d, $k) : null;

        return [
            'ok' => $ok,
            'applies' => $ok && (bool) data_get($d, 'applies', false),
            'blocked' => $ok && (bool) data_get($d, 'blocked', false),
            'cap' => $int('cap'), 'used' => $int('used'), 'count' => $int('count'),
            'incoming' => $int('incoming'), 'remaining' => $int('remaining'),
            'salesman_name' => is_string(data_get($d, 'salesman_name')) ? data_get($d, 'salesman_name') : null,
        ];
    }

    /**
     * 매입 락 승인(2026-11-19 Jin 확정, 정본 = car-erp `docs/design/board-purchase-lock-approval.md`) — 그 바이어의 「남은 등록 대수」와 최근 요청 1건.
     * 규격 = car-erp `docs/integration/board-portal-api.md` §17(2026-11-19 확정). 화면은 여기서 정규화한 모양만 본다.
     * `latest.status` = pending | approved | rejected | exhausted(다 씀) | expired(7일 지남). 통과 판정은 `remaining >= 1` 하나.
     *
     * @return array{ok: bool, remaining: int, approved: ?int, expires_at: ?string, latest: ?array{status: string, requested_count: ?int, approved_count: ?int, note: ?string, requested_at: ?string, decided_at: ?string}}
     *                                                                                                                                                                                                                      ok=false = 못 봤다(호출측은 「승인 없음」으로 다룬다)
     */
    public function purchaseLockStatus(string $email, int $buyerId): array
    {
        $r = $this->get('/purchase-lock-requests', ['salesman_email' => $email, 'buyer_id' => $buyerId]);
        $d = (array) ($r['data'] ?? []);
        $allow = data_get($d, 'allowance');
        $latest = data_get($d, 'latest');

        return [
            'ok' => (bool) ($r['ok'] ?? false),
            'remaining' => ($r['ok'] ?? false) ? max(0, (int) data_get($allow, 'remaining', 0)) : 0,
            'approved' => is_numeric(data_get($allow, 'approved_count')) ? (int) data_get($allow, 'approved_count') : null,
            'expires_at' => data_get($allow, 'expires_at'),
            'latest' => is_array($latest) ? [
                'id' => is_numeric(data_get($latest, 'id')) ? (int) data_get($latest, 'id') : null,
                'status' => (string) data_get($latest, 'status', ''),
                'requested_count' => is_numeric(data_get($latest, 'requested_count')) ? (int) data_get($latest, 'requested_count') : null,
                'approved_count' => is_numeric(data_get($latest, 'approved_count')) ? (int) data_get($latest, 'approved_count') : null,
                'note' => data_get($latest, 'decision_note'),           // ERP 승인·거절 메모(2026-11-24 Jin — 승인 때 쓴 것도 보여 준다)
                'reason' => data_get($latest, 'reason'),                 // 요청 사유(영업이 적은 것)
                'requested_by_name' => data_get($latest, 'requested_by_name'),
                'decided_by_name' => data_get($latest, 'decided_by_name'),
                'requested_at' => data_get($latest, 'requested_at'),
                'decided_at' => data_get($latest, 'decided_at'),
            ] : null,
        ];
    }

    /**
     * 매입 락 승인 결과 목록(§17-3) — `since` 이후 결정된(승인·거절) 건, 그 영업의 바이어 범위. 종·웹푸시용.
     * 응답 `{data: [{id, status, buyer_id, buyer_name, requested_count, approved_count, decision_note, decided_at, decided_by_name, …}]}`.
     */
    public function purchaseLockDecided(string $email, string $since): array
    {
        return $this->get('/purchase-lock-requests', ['salesman_email' => $email, 'since' => $since]);
    }

    /**
     * 매입 락 승인 요청(§17-1) — 「이 바이어로 N대 더 등록」 + 사유. 금액은 싣지 않는다(승인 대상 아님, Jin).
     * 409 `already_pending`(그 바이어에 대기 건) · 409 `not_locked`(지금 락 아님) · 404(그 영업의 바이어 아님) · 422.
     */
    public function requestPurchaseLock(string $email, array $payload): array
    {
        $payload['salesman_email'] = $email;

        return $this->post('/purchase-lock-requests', ['salesman_email' => $email], $payload);
    }

    /**
     * 재고매입(바이어 미정) 차에 바이어 + 판매 금액 지정(§19, 2026-11-24 Jin — 함께 보낸다·락 규칙은 구매확정과 같게).
     * `salesman_email` = 등록 영업(그 영업 차만, 아니면 403) · `requested_by_email` = 실제 누른 사람(ERP 감사 행위자).
     * 200 `{vehicle_id, buyer_id, consignee_id, sale_date, updated[], purchase_lock:{locked, consumed, remaining}}`
     * 422 `{error}` already_has_buyer·purchase_locked·purchase_cancelled·settlement_locked·ledger_closed·invalid_buyer·invalid_consignee·missing_exchange_rate
     * 락·승인 대수 판정은 ERP 가 한다(board 는 /buyers 로 미리 보여 주기만). 🚫 purchase-sync 재전송에 buyer_id 를 싣지 않는다(그 길엔 락이 없다).
     */
    public function assignBuyer(string $email, int $vehicleId, array $payload): array
    {
        $payload['salesman_email'] = $email;

        return $this->post('/vehicles/'.$vehicleId.'/assign-buyer', ['salesman_email' => $email], $payload);
    }

    /**
     * 대기 중인 매입 락 승인 요청 취소(§17-1b, 2026-11-19 Jin — 대수를 잘못 적었을 때 board 에서 거둔다). 대기(pending) 건만.
     * 200 `{id, status: "cancelled"}`(바로 다시 요청 가능) · 409 `already_decided`(이미 승인·거절 — 승인된 대수는 못 거둔다) · 404.
     */
    public function cancelPurchaseLock(string $email, int $requestId, ?string $byName = null): array
    {
        return $this->post('/purchase-lock-requests/'.$requestId.'/cancel', ['salesman_email' => $email],
            array_filter(['salesman_email' => $email, 'cancelled_by_name' => $byName !== null ? mb_substr($byName, 0, 50) : null], fn ($v) => $v !== null));
    }

    /**
     * 확정 클레임 → ERP 바이어 「클레임」 탭 미러(2026-11-11 Jin, board 정본 plan-claims §25 · 받는 쪽 권위 = car-erp `board-portal-api.md` claims 행).
     * `POST /claims` — 멱등키 = (인스턴스, board_claim_id), 같은 키 재전송은 revision 이 클 때만 갱신. 응답 `{erp_claim_id, status}`.
     * 바이어를 못 정하면 422 「ERP 에서 이 차의 바이어를 먼저 정해 주세요」. ERP 는 적립금·미수·정산에 손대지 않는다(기록만).
     */
    public function sendClaim(string $email, array $payload): array
    {
        return $this->post('/claims', ['salesman_email' => $email], $payload);
    }

    /** POST /claims/bundle(§20, 2026-11-24) — 같은 바이어 클레임 N건을 한 번에. 전부 받거나 전부 거절. 서명 이메일 = 누른 담당자(ERP 는 범위 검사에 안 씀). */
    public function sendClaimBundle(string $email, array $payload): array
    {
        return $this->post('/claims/bundle', ['salesman_email' => $email], $payload);
    }

    /**
     * GET /requests — 상태 폴링(칩 갱신). 응답 = {count, requests[{batch_id,type,status,buyer_name,requested_at,vehicles[]}]}.
     * 묶음 status = open | partial | done | cancelled (ERP 집계값). **board 가 재계산·완료 coerce 금지**(§11-4 항목 4).
     */
    public function boardRequests(string $email, string $status = 'open', ?string $since = null): array
    {
        $query = ['salesman_email' => $email, 'status' => $status];
        // `since=`(ISO8601, updated_at 기준) — 상단 종 폴링(30초)이 영업의 전체 이력을 매번 끌어오지 않게(2026-10-12 ERP 요청).
        //   ERP 가 아직 안 받으면 무시하고 전량을 준다(HMAC canonical 은 보낸 쿼리 그대로라 서명은 깨지지 않는다).
        if ($since !== null && $since !== '') {
            $query['since'] = $since;
        }

        return $this->get('/requests', $query);
    }

    /**
     * POST /shipping-requests/change-request — in_progress(관리 착수) 차의 명시적 변경/취소 요청.
     * 자동적용 안 함 — 관리가 화면에서 수락/거절(§5-2). omission 으로 취소 추론 금지.
     */
    public function changeRequest(string $email, int $vehicleId, string $note): array
    {
        return $this->post('/shipping-requests/change-request', ['salesman_email' => $email], [
            'salesman_email' => $email,
            'vehicle_id' => $vehicleId,
            'note' => $note,
        ]);
    }

    /**
     * §10 판매계약서 전자서명 세션 발급 (POST). car-erp 가 서명 URL 을 반환 → board 는 그대로 바이어에게 전달만.
     * body = {salesman_email, vehicle_ids, recipient_email?}. recipient_email 미전송 시 car-erp 가 바이어 contact_email 기본.
     * 응답 data = {signed_url, contract_no, buyer{id,name}, currency, vehicle_count, status, expires_at}.
     * 미설정/401/422/5xx → ok=false degrade("발급 불가"). ⚠️ 409 없음(재발급은 항상 성공 — 겹치는 pending revoke 후 새 세션).
     * vehicle_ids = 한 계약 묶음 전체(all-or-nothing) — 전부 동일 바이어·단일 통화·export 아니면 car-erp 422.
     * 권위 = car-erp board-portal-api.md §10-1.
     *
     * @param  list<int>  $vehicleIds
     */
    public function requestSigningSession(string $email, array $vehicleIds, ?string $recipientEmail = null): array
    {
        $payload = [
            'salesman_email' => $email,
            'vehicle_ids' => array_values(array_map('intval', $vehicleIds)),
        ];
        if ($recipientEmail !== null && $recipientEmail !== '') {
            $payload['recipient_email'] = $recipientEmail;
        }

        return $this->post('/signing-requests', ['salesman_email' => $email], $payload);
    }

    /**
     * §10-2 서명 상태 조회 (GET) — 그 묶음 차량 set 의 현 세션 상태(signed 우선, revoked 제외). 본인 차만(403).
     * vehicle_ids = 콤마구분(document() 의 ids 패턴 동일 — http_build_query 로 urlencode 서명, 검증됨).
     * data = {status: none|pending|viewed|signed, contract_no?, vehicle_count?, sent_at?, viewed_at?, signed_at?}.
     * PII·서명본 파일 미포함(상태 메타만). 미설정/401/403/5xx → ok=false degrade(칩 미표시). 권위 = §10-2.
     *
     * @param  list<int>  $vehicleIds
     */
    public function signingStatus(string $email, array $vehicleIds): array
    {
        return $this->get('/signing-requests', [
            'salesman_email' => $email,
            'vehicle_ids' => implode(',', array_values(array_map('intval', $vehicleIds))),
        ]);
    }

    /**
     * ①② 서류 프록시 — xlsx 바이트 스트림. 4종 화이트리스트 board 측 강제.
     *
     * @return array{ok:bool, status:int, body:?string, content_type:?string, reason:?string}
     */
    public function document(string $type, array $ids, string $email): array
    {
        if (! in_array($type, self::ALLOWED_DOC_TYPES, true)) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'content_type' => null, 'reason' => 'type_not_allowed'];
        }

        $query = ['ids' => implode(',', $ids), 'salesman_email' => $email];
        $path = self::PREFIX.'/documents/'.$type;

        if (! $this->configured()) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'content_type' => null, 'reason' => 'not_configured'];
        }

        [$headers] = $this->sign('GET', $path, $query, '');

        try {
            // acceptJson: 오류(403/422 등) 시 car-erp 가 웹 리다이렉트 대신 JSON 상태코드를 반환하게(성공 xlsx 스트림은 무영향).
            $res = Http::timeout(60)->withHeaders($headers)->acceptJson()->get($this->base.$path, $query);
        } catch (\Throwable) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'content_type' => null, 'reason' => 'exception'];
        }

        if ($res->failed()) {
            // ⚠️ 실패 본문을 버리면 안 된다 — car-erp 는 422 에 **왜 안 되는지 + 어느 차량인지**를 담아 준다
            //    (`No buyer: 12가3456` / `No sale price: …` / `Mixed buyers` / `Mixed currencies`).
            //    예전엔 null 로 지워서 board 가 전부 "동일 바이어" 로 뭉뚱그려 안내했다(원인을 잘못 짚게 만듦).
            return [
                'ok' => false, 'status' => $res->status(), 'body' => null, 'content_type' => null,
                'reason' => 'http_error', 'message' => $this->failureMessage($res),
                // ERP 가 준 기계용 사유 코드(`{error: "already_pending"}` 등) — 화면이 사람 말로 바꿔 쓴다.
                'error' => is_string($res->json('error')) ? $res->json('error') : null,
            ];
        }

        return ['ok' => true, 'status' => $res->status(), 'body' => $res->body(), 'content_type' => $res->header('Content-Type'), 'reason' => null];
    }

    /**
     * 실패 응답에서 **사람이 읽을 사유**만 꺼낸다(300자).
     * acceptJson 이라 car-erp 는 `abort(422,'No buyer: X')` 를 `{"message":"No buyer: X"}` 로,
     * 서명 컨트롤러는 `{"error":"unprocessable","message":"바이어가 지정된 차량만 …"}` 로 보낸다.
     * 봉투째 화면에 내보내면 `({"message":"…"})` 가 그대로 뜬다(2026-10-12 점검에서 발견) → `message` 키만.
     * JSON 이 아니거나 message 가 없으면 본문 원문(사유를 버리지 않는다).
     */
    private function failureMessage(Response $res): string
    {
        $json = $res->json();
        $msg = is_array($json) && is_string($json['message'] ?? null) && $json['message'] !== ''
            ? $json['message']
            : (string) $res->body();

        return Str::limit($msg, 300, '');
    }

    // ── 내부 ──

    private function get(string $endpoint, array $query): array
    {
        return $this->send('GET', self::PREFIX.$endpoint, $query, null);
    }

    private function post(string $endpoint, array $query, array $payload): array
    {
        $r = $this->send('POST', self::PREFIX.$endpoint, $query, $payload);
        $this->logWrite($endpoint, $payload, $r);

        return $r;
    }

    /**
     * ERP 로 **쓰는** 호출 기록(2026-11-04 Jin 「요청한 것도 기록에 남아야지」) — 포털 요청(계약금·매입잔금·대표계약금·판매대금확인)·선적요청·
     * B/L 요청/취소·변경요청·서명요청이 board 어디에도 안 남았다. 읽기(GET)는 남기지 않는다(조회는 기록 대상 아님 · 분당 수십 건).
     * 🔒 송금인(`/remitter`)은 호출부가 매물·마스킹과 함께 남긴다(`listings` `logRemitterSend`) — 여기서 또 남기면 문서번호가 원문으로 샌다.
     * 응답의 `signed_url`(바이어 서명 링크 — 아는 사람은 서명 화면을 연다)은 *** 로.
     */
    private function logWrite(string $endpoint, array $payload, array $r): void
    {
        if (str_contains($endpoint, '/remitter')) {
            return;
        }
        $type = match (true) {
            $endpoint === '/requests' => 'board_request',
            $endpoint === '/claims' => 'claim_mirror',
            $endpoint === '/claims/bundle' => 'claim_bundle',   // 클레임 묶음(§20, 2026-11-24)
            str_ends_with($endpoint, '/assign-buyer') => 'assign_buyer',   // 재고매입 차 바이어 지정(§19, 2026-11-24)
            str_ends_with($endpoint, '/stock-location') => 'stock_location',   // 탁송 도착 위치 → ERP 보관 위치(2026-11-12)
            $endpoint === '/shipping-requests/sync' => 'shipping_sync',
            $endpoint === '/shipping-request' => 'shipping_request',
            $endpoint === '/shipping-requests/change-request' => 'change_request',
            $endpoint === '/signing-requests' => 'signing_request',
            str_ends_with($endpoint, '/bl-request') => 'bl_request',
            str_ends_with($endpoint, '/bl-cancel') => 'bl_cancel',
            default => 'erp_write',
        };
        $body = $r['data'] ?? null;
        if (is_array($body) && isset($body['signed_url'])) {
            $body['signed_url'] = '***';
        }
        try {
            IntegrationEvent::create([
                'direction' => 'outbound', 'target' => 'car_erp', 'event_type' => $type,
                'purchase_listing_id' => null,   // 포털은 ERP 차량 기준 — 차는 payload vehicle_ids(감사 행에 차량번호)
                'request_payload' => $payload + ['endpoint' => $endpoint],
                'response_status' => ($r['status'] ?? 0) ?: null,
                'response_body' => $body === null ? null : mb_substr((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 2000),
                'error' => ($r['ok'] ?? false) ? null : mb_substr((string) ($r['message'] ?? $r['reason'] ?? 'HTTP '.($r['status'] ?? 0)), 0, 500),
            ]);
        } catch (\Throwable $e) {
            report($e);   // 기록 실패가 요청 자체를 실패로 만들지 않는다
        }
    }

    private function send(string $method, string $path, array $query, ?array $payload): array
    {
        // 👁️ 뷰어(읽기 전용) — ERP 로 쓰는 호출(GET 아닌 것)은 입구에서 막는다(ERP 는 board DB 가드 밖이다). 조회(GET)는 지나간다.
        if (strtoupper($method) !== 'GET') {
            ViewerGuard::deny();
        }
        if (! $this->configured()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'reason' => 'not_configured'];
        }

        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        [$headers] = $this->sign($method, $path, $query, $body);

        try {
            // acceptJson: 검증/오류 시 car-erp 가 웹 302 리다이렉트 대신 JSON(422 등)을 반환하게.
            // (Accept 없으면 ValidationException 이 back()302 → 클라가 GET 으로 따라가 HTML 200 → ok=true/데이터 null 로 조용히 삼켜짐)
            $req = Http::timeout(20)->withHeaders($headers)->acceptJson();
            $res = $method === 'GET'
                ? $req->get($this->base.$path, $query)
                : $req->withBody($body, 'application/json')->post($this->base.$path.'?'.http_build_query($query));
        } catch (\Throwable) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'reason' => 'exception'];
        }

        if ($res->failed()) {
            // 실패 본문을 살린다 — car-erp 422 는 **사유 + 어느 차량인지**를 담아 준다
            //   (`No buyer: 12가3456` · `No sale price: …` · `Mixed buyers` · `buyer_mismatch` …).
            //   버리면 화면이 전부 "동일 바이어" 로 뭉뚱그려져 영업이 엉뚱한 곳을 고친다.
            return [
                'ok' => false, 'status' => $res->status(), 'data' => null,
                'reason' => 'http_error', 'message' => $this->failureMessage($res),
                // ERP 가 준 기계용 사유 코드(`{error: "already_pending"}` 등) — 화면이 사람 말로 바꿔 쓴다.
                'error' => is_string($res->json('error')) ? $res->json('error') : null,
            ];
        }

        return ['ok' => true, 'status' => $res->status(), 'data' => $res->json(), 'reason' => null];
    }

    /**
     * 서명 헤더 생성. canonical = METHOD\nPATH?SORTED_QUERY\nX-Timestamp\nBODY (계약 §1, 바이트 일치).
     *
     * @return array{0:array<string,string>, 1:string} [헤더, canonical] — canonical 은 테스트 핀고정용.
     */
    public function sign(string $method, string $path, array $query, string $body): array
    {
        $ts = (string) time();
        $nonce = (string) Str::uuid();
        $canonical = $this->canonical($method, $path, $query, $ts, $body);
        $sig = hash_hmac('sha256', $canonical, (string) $this->secret);

        return [[
            'X-Board-Signature' => 'sha256='.$sig,
            'X-Timestamp' => $ts,
            'X-Nonce' => $nonce,
        ], $canonical];
    }

    /**
     * canonical 문자열 — car-erp `VerifyBoardReadHmac` 구현과 바이트 일치.
     * ksort 후 **http_build_query**(urlencode) — 스펙 §1 텍스트의 "k=v&"는 모호, 실검증은 http_build_query.
     */
    public function canonical(string $method, string $path, array $query, string $timestamp, string $body): string
    {
        ksort($query);

        return $method."\n".$path.'?'.http_build_query($query)."\n".$timestamp."\n".$body;
    }
}
