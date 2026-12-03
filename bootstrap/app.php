<?php

use App\Http\Middleware\BlockViewerRequests;
use App\Http\Middleware\EnsureFullAccess;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSuper;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',   // 연동 A — respond.io inbound webhook (/api/*, stateless·CSRF 제외)
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => EnsureRole::class,
            'super' => EnsureSuper::class,
            'full-access' => EnsureFullAccess::class,   // super 또는 업무관리자
        ]);

        // i18n Phase 0 — 모든 web 요청에서 사용자 언어 적용
        $middleware->web(append: [SetLocale::class]);
        // 👁️ 뷰어(읽기 전용) 계정 — 파일 올리기 · 엑셀 내려받기 · 알림 구독처럼 DB 에 닿기 전에 끝나는 요청을 먼저 막는다(Jin 2026-12-03).
        //    로그인 사용자가 풀린 뒤에 돌아야 하므로 web 그룹 끝(세션 시작 뒤)에 둔다.
        $middleware->web(append: [BlockViewerRequests::class]);

        // 클레임 대표 승인 링크(로그인 없음) — 서명 URL(60분)이 인가·위조 방지를 맡는다(ERP a/payout/* 미러).
        $middleware->validateCsrfTokens(except: ['a/claim/*', 'a/transport/*']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
