<?php

namespace App\Http\Middleware;

use App\Exceptions\ViewerReadOnlyException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 👁️ 뷰어(읽기 전용) 계정 — 요청 단계에서 먼저 막는 것들 (Jin 2026-12-03, car-erp 미러).
 *
 * DB 쓰기는 `ViewerGuard` 가 막지만, **DB 에 닿기 전에 끝나는 일**은 여기서 막아야 한다:
 *   - 파일 올리기(Livewire 임시 업로드) — 저장소에 파일이 먼저 생긴다
 *   - 엑셀 내려받기 — Jin «화면 보기와 서류 열람은 허용, 엑셀 내려받기는 막기»
 *   - 휴대폰 알림 켜기(push/subscribe) — 뷰어는 알림을 받지 않는다
 *   - 결재 링크(a/claim · a/transport decide) — 뷰어는 결재하지 않는다
 * 화면 조작(Livewire update) · 로그아웃 · 언어 바꾸기는 지나간다. 포털 서류 받기는 Livewire 안의 동작이라 지나가고 감사 행이 남는다.
 */
class BlockViewerRequests
{
    /** 뷰어도 보낼 수 있는 GET 아닌 요청 — 라우트 이름. */
    private const ALLOWED_POST = ['default-livewire.update', 'livewire.update', 'logout', 'locale.update'];

    /** 내려받기(GET) — 라우트 이름. 새 내보내기를 만들면 여기에 넣는다. */
    public const BLOCKED_DOWNLOADS = ['work-journal.excel'];

    public function handle(Request $request, Closure $next): Response
    {
        // 여기서 로그인 사용자를 **직접 푼다** — 풀어 두면 뒤의 DB 가드 · Livewire 호출 훅(`ViewerGuard::active()` = 이미 풀린 사용자만 본다)도 같은 사용자를 본다.
        if (! $request->user()?->isViewer()) {
            return $next($request);
        }
        $name = (string) $request->route()?->getName();
        if (! $request->isMethodSafe()) {
            if (in_array($name, self::ALLOWED_POST, true)) {
                return $next($request);
            }
            throw new ViewerReadOnlyException;
        }
        if (in_array($name, self::BLOCKED_DOWNLOADS, true)) {
            throw new ViewerReadOnlyException;
        }

        return $next($request);
    }
}
