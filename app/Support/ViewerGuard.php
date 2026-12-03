<?php

namespace App\Support;

use App\Exceptions\ViewerReadOnlyException;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;

/**
 * 👁️ 뷰어(읽기 전용) 계정의 쓰기를 **한 곳에서** 막는다 (Jin 2026-12-03, car-erp `ViewerGuard` 미러).
 *
 * 뷰어 = 최고관리자와 같은 메뉴 · 같은 범위를 보되 저장 · 삭제 · 발송 · 결재를 못 하는 계정(`users.is_viewer`, 싼카 사외이사).
 * 화면마다 버튼을 숨기는 것으로는 빠지는 곳이 생긴다(화면 20여 개 · 동작 수백 개) — 그래서 DB 에 쓰기 직전
 * (`Connection::beforeExecuting`)에 막는다. Eloquent · raw 쿼리 · bulk update · Job 큐 적재(jobs 표)가 전부 이 문을 지난다.
 *
 * ⚠️ DB 밖으로 나가는 것(ERP 쓰기 · 알림톡 · 엔카 조회 · 메일)은 **DB 쓰기보다 먼저** 일어난다 — 그 서비스 입구에서
 *    `ViewerGuard::deny()` 를 따로 부른다. 새 외부 연동을 만들면 같이 넣는다.
 */
class ViewerGuard
{
    /**
     * 뷰어도 쓸 수 있는 표 — 로그인 유지와 「무엇을 했나」 기록뿐.
     * board 는 열람 기록도 `board_audit_logs` 에 남긴다(포털 서류 받기 · 챗봇 질문). `ViewerAccountTest` 가 뷰어로 전 화면을 연다.
     */
    public const ALLOWED_TABLES = ['sessions', 'cache', 'cache_locks', 'board_audit_logs'];

    /** `users` 는 **본인 행**의 로그인 흔적 · 비밀번호 · 언어 · 종 열람 시각만. 그 밖의 칸이 섞이면 막는다. */
    public const ALLOWED_USER_COLUMNS = ['remember_token', 'updated_at', 'password', 'locale', 'portal_seen_at'];

    /**
     * Livewire 메서드 이름이 「바꾸는 동작」인가 — 뷰어면 실행 전에 멈춘다(안내만 뜨고 화면은 그대로).
     * 보기 · 열기 · 닫기 · 검색 · 정렬 · 필터 · 탭 · 서류 받기(download…)는 지나간다. `update…` 는 넣지 않는다(본인 비밀번호 변경 =
     * `updatePassword` — 프로필 이름·이메일 변경은 DB 가드가 막는다). 이름으로 거르는 것이라 빠질 수 있다 → DB · 서비스 입구 가드가 받친다.
     */
    public const MUTATING_PREFIXES = [
        'save', 'store', 'delete', 'destroy', 'remove', 'send', 'resend', 'apply', 'approve', 'reject', 'submit', 'upload', 'import',
        'create', 'confirm', 'convert', 'transfer', 'fetch', 'execute', 'issue', 'finalize', 'acknowledge', 'decide', 'merge',
        'request', 'requote', 'reschedule', 'retry', 'restore', 'revert', 'assign', 'unassign', 'sync', 'resync', 'generate', 'mark',
        'conclude', 'dismiss', 'undismiss', 'extract', 'forward', 'accept', 'recall', 'cancel', 'add', 'attach', 'copy', 'promote',
        'self', 'register',
    ];

    public static function attach(Connection $connection): void
    {
        $connection->beforeExecuting(function (string $sql, array $bindings = []) {
            self::check($sql, $bindings);
        });
    }

    /** 지금 로그인한 사람이 뷰어인가. 로그인 사용자가 아직 풀리지 않았으면 false(여기서 사용자를 조회하지 않는다 — 조회가 다시 이 훅을 부른다). */
    public static function active(): bool
    {
        if (! Auth::hasUser()) {
            return false;
        }
        $user = Auth::user();

        return $user instanceof User && $user->isViewer();
    }

    /** DB 밖으로 나가는 동작의 입구에서 부른다 — 뷰어면 403. */
    public static function deny(): void
    {
        if (self::active()) {
            throw new ViewerReadOnlyException;
        }
    }

    public static function isMutatingCall(string $method): bool
    {
        foreach (self::MUTATING_PREFIXES as $prefix) {
            // 접두어 뒤가 대문자거나 끝일 때만(예: save · saveAmount — `added…` · `selfie` 같은 우연한 일치는 제외).
            if (preg_match('/^'.$prefix.'(?:[A-Z_]|$)/', $method)) {
                return true;
            }
        }

        return false;
    }

    public static function check(string $sql, array $bindings = []): void
    {
        // 읽기는 바로 통과 — 동사부터 본다(이 훅은 모든 쿼리에서 불린다).
        if (! preg_match('/^\s*(insert|update|delete|replace|truncate|alter|drop|create)\b/i', $sql, $verb)) {
            return;
        }
        if (! self::active()) {
            return;
        }
        $table = preg_match('/^\s*(?:insert\s+(?:or\s+\w+\s+)?(?:ignore\s+)?into|replace\s+into|update|delete\s+from)\s+[`"\[]?(\w+)/i', $sql, $m)
            ? strtolower($m[1]) : '';

        if (in_array($table, self::ALLOWED_TABLES, true)) {
            return;
        }
        if ($table === 'users' && strtolower($verb[1]) === 'update' && self::onlyTouchesOwnLoginColumns($sql, $bindings)) {
            return;
        }

        throw new ViewerReadOnlyException;
    }

    /** `update users set a = ?, b = ? where id = ?` — a · b 가 전부 허용 칸이고, 대상이 **본인 한 행**인가. */
    private static function onlyTouchesOwnLoginColumns(string $sql, array $bindings): bool
    {
        if (! preg_match('/\bset\b(.+?)\bwhere\s+[`"\[]?id[`"\]]?\s*=\s*\?\s*$/is', $sql, $m)) {
            return false;
        }
        preg_match_all('/[`"\[]?(\w+)[`"\]]?\s*=/', $m[1], $cols);
        $cols = array_map('strtolower', $cols[1]);
        $id = end($bindings);

        return $cols !== [] && array_diff($cols, self::ALLOWED_USER_COLUMNS) === [] && (int) $id === (int) Auth::id();
    }
}
