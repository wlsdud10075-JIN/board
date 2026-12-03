<?php

namespace App\Providers;

use App\Exceptions\ViewerReadOnlyException;
use App\Listeners\RecordScheduledTaskRun;
use App\Services\Assistant\OllamaClient;
use App\Services\BizmAlimtalkService;
use App\Support\ViewerGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 알림톡 발송기 = Setting 기반 config(::active())로만 생성 가능(AlimtalkConfig 는 스칼라 생성자라
        // 오토와이어 불가). 컨테이너 주입(커맨드 handle·Notifier 생성자)이 이 팩토리를 쓰게 바인딩.
        $this->app->bind(
            BizmAlimtalkService::class,
            fn () => BizmAlimtalkService::active(),
        );

        // 챗봇 Ollama 클라이언트도 스칼라 생성자(baseUrl·timeout)라 오토와이어 불가.
        // 테스트는 이 바인딩을 fake 로 덮어써 HTTP 를 발생시키지 않는다.
        $this->app->bind(
            OllamaClient::class,
            fn () => OllamaClient::fromConfig(),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 운영은 nginx TLS 종료(https 서빙) + APP_URL=http → 생성 scheme 불일치로 서명 URL 검증 403.
        // production 에서 URL 생성을 https 로 강제(콘솔·웹 공통) → 바이어 공개 페이지(signed) 정상 + 불필요한 http→https 301 제거.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // 연동 A — /api/* (respond.io webhook) 의 기본 api 미들웨어 그룹이 쓰는 'api' 리미터.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // 예약 작업 실행 기록 — 관제센터 「루틴」 칸(ops summary routines[], 2026-11-16 Jin). 기록 실패는 스케줄러를 깨지 않는다.
        Event::listen(ScheduledTaskStarting::class, [RecordScheduledTaskRun::class, 'onStarting']);
        Event::listen(ScheduledTaskFinished::class, [RecordScheduledTaskRun::class, 'onFinished']);
        Event::listen(ScheduledTaskFailed::class, [RecordScheduledTaskRun::class, 'onFailed']);

        // 👁️ 뷰어(읽기 전용) 계정 — DB 에 쓰기 직전에 막는다 (Jin 2026-12-03, car-erp 미러). 연결이 새로 만들어질 때마다 붙이고
        //    이미 만들어진 연결에도 한 번(재연결 · 테스트에서 연결 객체가 바뀐다).
        Event::listen(ConnectionEstablished::class, fn ($e) => ViewerGuard::attach($e->connection));
        foreach (app('db')->getConnections() as $connection) {
            ViewerGuard::attach($connection);
        }
        // 뷰어가 「바꾸는 동작」을 누르면 **실행 전에** 멈춘다 — 이름으로 거르므로 빠질 수 있다 → 뒤에 DB · 서비스 입구 가드가 받친다.
        \Livewire\on('call', function ($component, $method, $params, $context, $returnEarly) {
            if (ViewerGuard::active() && ViewerGuard::isMutatingCall((string) $method)) {
                $component->dispatch('viewer-blocked', message: __('common.viewer_read_only'));
                $returnEarly(null);
            }
        });
        // Livewire 요청에서 막히면 오류 창 대신 안내(화면은 그대로 남는다).
        \Livewire\on('exception', function ($component, $e, $stopPropagation) {
            if ($e instanceof ViewerReadOnlyException) {
                $stopPropagation();
                $component->dispatch('viewer-blocked', message: $e->getMessage());
            }
        });
        // 메일은 어디서 보내든 뷰어 요청이면 보내지 않는다.
        Event::listen(MessageSending::class, fn () => ViewerGuard::active() ? false : null);
    }
}
