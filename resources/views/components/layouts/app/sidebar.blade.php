<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-gray-50">
@php
    $user = auth()->user();
    $permLabel = $user->isSuper() ? __('nav.perm.super') : ($user->isTopManager() ? __('nav.perm.admin') : ($user->isWorkManager() ? __('nav.perm.manager') : $user->roleLabel()));
    $workGuideUrl = config('board.work_guide_url') ?: '';

    // 브랜드 텍스트 — 기능설정(sidebar_brand)과 동일 출처. 로그인 화면과 한 곳에서 같이 변경.
    $sidebarBrand = trim((string) \App\Models\Setting::get('sidebar_brand', 'HeymanBoard')) ?: 'HeymanBoard';
    $sidebarBrandInitial = mb_strtoupper(mb_substr($sidebarBrand, 0, 1));

    // i18n Phase 0 — 영어 활성 시에만 상단바 언어 전환 노출
    $localeEnEnabled = (bool) \App\Models\Setting::get('locale_en_enabled', false);

    // 승격 대기 뱃지 (영업=본인 담당 / 관리·super=전체)
    $pendingPromo = 0;
    if ($user->hasFullAccess() || $user->isSales() || $user->isManager()) {
        $pq = \App\Models\PromotionRequest::where('status', 'pending');
        if (! $user->canSeeAll()) {
            $pq->where('assigned_email', $user->respondAgentEmail());
        }
        $pendingPromo = $pq->count();
    }

    // 전달 대기 뱃지 — 검차완료(inspected) 차 수. SalesmanScope 가 영업은 본인 것만 자동집계.
    $pendingForward = 0;
    if ($user->hasFullAccess() || $user->isSales() || $user->isManager()) {
        $pendingForward = \App\Models\PurchaseListing::where('status', 'inspected')->count();
    }

    // 알림톡 실패(미확인) — 시스템관리자만
    $alimtalkAttention = $user->isSuper() ? \App\Models\AlimtalkLog::needsAttention()->count() : 0;

    // 업무일지 결재 — 지금 내 차례인 기안 수(결재 직급 있는 사람만 쿼리).
    // 오늘 할 일 배지(2026-11-24) — 판정은 TodayList 한 곳. 화면 이동마다 다시 세지 않게 사용자별 30초.
    $todayCount = ($user->hasFullAccess() || in_array($user->role, ['sales', 'manager'], true))
        ? \Illuminate\Support\Facades\Cache::remember('today-badge:'.$user->id, 30, fn () => \App\Support\TodayList::badgeCount($user)) : 0;
    $journalTurn = $user->isJournalApprover() ? app(\App\Services\WorkJournalService::class)->myTurnCount($user) : 0;

    $routeName = request()->route()?->getName();
    $breadcrumb = match ($routeName) {
        'dashboard' => __('nav.crumb.dashboard'),
        'today' => __('nav.crumb.today'),
        'listings' => __('nav.crumb.listings'),
        'forwarding' => __('nav.crumb.forwarding'),
        'verdicts' => __('nav.crumb.verdicts'),
        'portal' => __('nav.crumb.portal'),
        'inspection' => __('nav.crumb.inspection'),
        'auction' => __('nav.crumb.auction'),
        'manage' => __('nav.crumb.manage'),
        'users' => __('nav.crumb.users'),
        'audit' => __('nav.crumb.audit'),
        'settings.profile' => __('nav.crumb.settings_profile'),
        'settings.password' => __('nav.crumb.settings_password'),
        'settings.appearance' => __('nav.crumb.settings_appearance'),
        'admin.settings' => __('nav.crumb.admin_settings'),
        'admin.alimtalk-logs' => __('nav.crumb.alimtalk_logs'),
        'admin.alimtalk-catalog' => __('nav.crumb.alimtalk_catalog'),
        'work-journal' => __('nav.crumb.work_journal'),
        'work-journal.approvals' => __('nav.crumb.work_journal_approvals'),
        'claims' => __('nav.crumb.claims'),
        'transport.companies' => __('nav.crumb.transport_companies'),
        default => '',
    };

    $can = fn ($roles) => $user->hasFullAccess() || in_array($user->role, (array) $roles, true);   // super·업무관리자 = role 바이패스
    $menuGroups = [
        // 업무 흐름 순서대로 (등록 → 검차 → 전달 → 회신 → 구매확정 → 포털). 영업은 본인 역할 항목만 보여 순서 유지.
        ['key' => 'work', 'label' => __('nav.group.work'), 'items' => [
            ['label' => __('nav.menu.today'), 'href' => route('today'), 'icon' => 'clipboard', 'active' => request()->routeIs('today'), 'show' => $can(['sales', 'manager']), 'badge' => $todayCount ?: null],
            ['label' => __('nav.menu.listings'), 'href' => route('listings'), 'icon' => 'clipboard', 'active' => request()->routeIs('listings'), 'show' => $can(['sales', 'manager']), 'badge' => $pendingPromo ?: null],
            ['label' => __('nav.menu.inspection'), 'href' => route('inspection'), 'icon' => 'camera', 'active' => request()->routeIs('inspection'), 'show' => $can(['inspection', 'manager'])],
            ['label' => __('nav.menu.forwarding'), 'href' => route('forwarding'), 'icon' => 'paper-airplane', 'active' => request()->routeIs('forwarding'), 'show' => $can(['sales', 'manager']), 'badge' => $pendingForward ?: null],
            ['label' => __('nav.menu.verdicts'), 'href' => route('verdicts'), 'icon' => 'chat', 'active' => request()->routeIs('verdicts'), 'show' => $can(['sales', 'manager'])],
            ['label' => __('nav.menu.auction'), 'href' => route('auction'), 'icon' => 'banknotes', 'active' => request()->routeIs('auction'), 'show' => $can(['sales', 'auction', 'manager'])],
            ['label' => __('nav.menu.portal'), 'href' => route('portal'), 'icon' => 'wallet', 'active' => request()->routeIs('portal'), 'show' => $can(['sales', 'manager'])],
        ]],
        ['key' => 'claims', 'label' => __('nav.group.claims'), 'items' => [
            // 클레임(2026-11-10) — 기능설정 지정자만(super·업무관리자도 지정 없이는 안 보임, 첫 예외). 배지 = 종결 제외 건수.
            ['label' => __('nav.menu.claims'), 'href' => route('claims'), 'icon' => 'clipboard', 'active' => request()->routeIs('claims'), 'show' => $user->isClaimHandler(),
                'badge' => $user->isClaimHandler() ? (\App\Models\Claim::needsHandler()->count() ?: null) : null],
        ]],
        ['key' => 'journal', 'label' => __('nav.group.journal'), 'items' => [
            ['label' => __('nav.menu.work_journal'), 'href' => route('work-journal'), 'icon' => 'document', 'active' => request()->routeIs('work-journal'), 'show' => $user->isJournalWriter()],
            ['label' => __('nav.menu.work_journal_approvals'), 'href' => route('work-journal.approvals'), 'icon' => 'clipboard', 'active' => request()->routeIs('work-journal.approvals'), 'show' => $user->isJournalApprover() || $user->hasFullAccess(), 'badge' => $journalTurn ?: null],
        ]],
        ['key' => 'manage', 'label' => __('nav.group.manage'), 'items' => [
            ['label' => __('nav.menu.manage'), 'href' => route('manage'), 'icon' => 'shield', 'active' => request()->routeIs('manage'), 'show' => $can(['manager'])],
        ]],
        ['key' => 'system', 'label' => __('nav.group.system'), 'items' => [
            ['label' => __('nav.menu.users'), 'href' => route('users'), 'icon' => 'user-group', 'active' => request()->routeIs('users'), 'show' => $can(['manager'])],
            ['label' => __('nav.menu.transport_companies'), 'href' => route('transport.companies'), 'icon' => 'truck', 'active' => request()->routeIs('transport.companies'), 'show' => $can(['manager'])],
            ['label' => __('nav.menu.audit'), 'href' => route('audit'), 'icon' => 'document', 'active' => request()->routeIs('audit'), 'show' => $user->hasFullAccess()],
            ['label' => __('nav.menu.alimtalk_logs'), 'href' => route('admin.alimtalk-logs'), 'icon' => 'chat', 'active' => request()->routeIs('admin.alimtalk-logs'), 'show' => $user->isSuper(), 'badge' => $alimtalkAttention ?: null],
            ['label' => __('nav.menu.alimtalk_catalog'), 'href' => route('admin.alimtalk-catalog'), 'icon' => 'chat', 'active' => request()->routeIs('admin.alimtalk-catalog'), 'show' => $user->isSuper()],
            ['label' => __('nav.menu.settings'), 'href' => route('admin.settings'), 'icon' => 'cog', 'active' => request()->routeIs('admin.settings'), 'show' => $user->isSuper()],
        ]],
    ];

    $icons = [
        'truck' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17a2 2 0 11-4 0 2 2 0 014 0zm10 0a2 2 0 11-4 0 2 2 0 014 0zM13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10h10zm0-6h4l3 4v2h-7v-6z"/>',
        'clipboard' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>',
        'chat' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 01-4-.8L3 20l1.3-3.9A7.96 7.96 0 013 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>',
        'wallet' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M21 12V7H5a2 2 0 010-4h14v4M3 5v14a2 2 0 002 2h16v-5M18 12a2 2 0 000 4h4v-4h-4z"/>',
        'camera' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"/>',
        'banknotes' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 8h18v8H3V8zm9 4a2 2 0 11-4 0 2 2 0 014 0zm-9 0h.01M21 12h.01"/>',
        'paper-airplane' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M6 12L3.27 4.36a.6.6 0 01.83-.73l16.5 7.82a.6.6 0 010 1.08l-16.5 7.82a.6.6 0 01-.83-.73L6 12zm0 0h7"/>',
        'shield' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>',
        'user-group' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/>',
        'document' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>',
        'cog' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>',
        'book' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/>',
        'logout' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>',
        'menu' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 6h16M4 12h16M4 18h16"/>',
    ];
@endphp

<div class="flex min-h-screen"
     x-data="{
        open: localStorage.getItem('sidebar-open') !== 'false',
        mobileOpen: false,
        isMobile: window.innerWidth < 768,
        // ⚠️ 이 x-data 는 큰따옴표 HTML 속성 안이다 — 주석에도 큰따옴표를 쓰면 속성이 거기서 끊겨
        //    Alpine 이 통째로 죽는다(사이드바가 아예 안 열림). 작은따옴표만 쓸 것.
        // 햄버거 한 번 탭에 이 핸들러가 두 번 실행되면 열렸다가 즉시 접히는 것처럼 보인다.
        // wire:navigate 로 화면을 오가면 이 레이아웃의 핸들러/인스턴스가 **누적**된다
        // (같은 파일 아래 비프음이 겪은 그 문제 — window.__boardBeepLast 로 해결했다).
        // 새로고침하면 멀쩡한 것이 그 특징이다: 인스턴스가 하나뿐이라서.
        //
        // ⚠️ 그래서 가드를 **컴포넌트 프로퍼티에 두면 안 된다** — 인스턴스가 둘이면 각자 자기
        //    lastToggle 을 가져 가드가 통째로 무효가 된다(2026-08-01 에 넣은 300ms 가드가 안 들었던 이유).
        //    시간을 늘리지 말고 window 에 둔다. 인스턴스가 몇 개든 하나를 본다.
        toggle() {
            const now = Date.now();
            if (window.__boardSidebarToggleAt && now - window.__boardSidebarToggleAt < 300) { return; }
            window.__boardSidebarToggleAt = now;

            if (this.isMobile) {
                this.mobileOpen = !this.mobileOpen;
                if (this.mobileOpen) { window.__boardSidebarOpenedAt = Date.now(); }
            }
            else { this.open = !this.open; localStorage.setItem('sidebar-open', this.open); }
        },
        // 여는 탭의 잔여 합성클릭(ghost click)이 백드롭/링크에 떨어져 즉시 닫히는 것 방지(안드 크롬).
        // 이것도 같은 이유로 window 기준이다 — 연 인스턴스와 닫는 인스턴스가 다를 수 있다.
        closeMobile() {
            if (this.isMobile && Date.now() - (window.__boardSidebarOpenedAt || 0) < 400) { return; }
            this.mobileOpen = false;
        }
     }"
     x-on:resize.window.debounce.200ms="isMobile = window.innerWidth < 768">

    <div x-show="isMobile && mobileOpen" x-transition.opacity @click="closeMobile()" class="sidebar-backdrop" style="display:none;"></div>

    <aside class="app-sidebar flex flex-col text-white shrink-0"
           :class="isMobile ? 'sidebar-mobile' : 'sticky top-0 h-screen'"
           :style="isMobile ? '' : ('width: ' + (open ? '220px' : '48px'))"
           x-show="!isMobile || mobileOpen"
           x-transition:enter="sidebar-enter-active" x-transition:enter-start="sidebar-enter-from" x-transition:enter-end="sidebar-enter-to"
           x-transition:leave="sidebar-enter-active" x-transition:leave-start="sidebar-enter-to" x-transition:leave-end="sidebar-enter-from">

        {{-- 로고 --}}
        <div class="flex h-12 items-center border-b border-white/5 px-2 shrink-0">
            <a href="{{ route('dashboard') }}" wire:navigate @click="if(isMobile) closeMobile()"
               class="flex w-full items-center gap-2 overflow-hidden" :class="(isMobile || open) ? 'px-1.5' : 'justify-center'">
                <span class="flex h-7 w-7 items-center justify-center rounded-md text-[11px] font-bold text-white shrink-0" style="background-color:var(--color-primary);">{{ $sidebarBrandInitial }}</span>
                <span x-show="isMobile || open" x-transition.opacity class="min-w-0 flex-1 truncate text-[13px] font-medium text-white">{{ $sidebarBrand }}</span>
            </a>
        </div>

        {{-- 사용자 --}}
        <div class="border-b border-white/5 px-3 py-3 shrink-0 overflow-hidden">
            <div x-show="isMobile || open" x-transition.opacity>
                <div class="truncate text-[13px] font-medium text-white">{{ $user->name }}</div>
                <div class="text-[11px]" style="color:var(--color-sidebar-text);">{{ $permLabel }}</div>
            </div>
            <div x-show="!isMobile && !open" class="flex justify-center">
                <div class="flex h-7 w-7 items-center justify-center rounded-full bg-white/10 text-[11px] font-medium text-white" :title="'{{ addslashes($user->name) }} · {{ $permLabel }}'">{{ $user->initials() }}</div>
            </div>
        </div>

        {{-- 메뉴 --}}
        <nav class="flex-1 space-y-3 overflow-y-auto py-3">
            @foreach ($menuGroups as $group)
                @php $visibleItems = array_values(array_filter($group['items'], fn ($it) => $it['show'])); @endphp
                @if (count($visibleItems))
                    <div x-data="{ grpOpen: localStorage.getItem('navgrp-{{ $group['key'] }}') !== 'false' }">
                        <button type="button" x-show="isMobile || open" x-transition.opacity
                                @click="grpOpen = !grpOpen; localStorage.setItem('navgrp-{{ $group['key'] }}', grpOpen)"
                                class="sidebar-section-label flex w-full items-center justify-between hover:text-white">
                            <span>{{ $group['label'] }}</span>
                            <svg class="h-3 w-3 shrink-0 transition-transform" :class="{ '-rotate-90': !grpOpen }" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
                        </button>
                        <div x-show="!(isMobile || open) || grpOpen" x-transition.opacity>
                            @foreach ($visibleItems as $item)
                                <a href="{{ $item['href'] }}" wire:navigate @click="if(isMobile) closeMobile()"
                                   :title="(isMobile || open) ? '' : '{{ $item['label'] }}'"
                                   class="sidebar-item {{ $item['active'] ? 'is-active' : '' }}" :class="{ 'sidebar-item-collapsed': !isMobile && !open }">
                                    <svg class="sidebar-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">{!! $icons[$item['icon']] !!}</svg>
                                    <span x-show="isMobile || open" class="flex-1 truncate">{{ $item['label'] }}</span>
                                    @if (! empty($item['badge']))
                                        <span x-show="isMobile || open" class="ml-auto rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] font-bold text-white">{{ $item['badge'] }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach
        </nav>

        {{-- 하단: 업무가이드 + 내 설정 + 로그아웃 --}}
        <div class="border-t border-white/5 py-2 shrink-0">
            {{-- 📖 2026-11-13 (Jin) — 앱 안 업무 가이드(/guides). 볼 수 있는 씬이 하나라도 올라오면 Notion 링크 대신 이쪽으로 간다.
                 씬이 아직 0장인 동안은 종전 Notion 링크 그대로(빈 목록으로 보내지 않는다). car-erp 사이드바와 같은 규칙. --}}
            @if (\App\Services\Guides\GuideCatalog::hasAny())
                <a href="{{ route('guides.index') }}" wire:navigate @click="if(isMobile) closeMobile()"
                   :title="(isMobile || open) ? '' : '{{ __('nav.action.work_guide') }}'" class="sidebar-item {{ request()->routeIs('guides.*') ? 'is-active' : '' }}" :class="{ 'sidebar-item-collapsed': !isMobile && !open }">
                    <svg class="sidebar-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">{!! $icons['book'] !!}</svg>
                    <span x-show="isMobile || open" class="flex-1 truncate">{{ __('nav.action.work_guide') }}</span>
                </a>
            @elseif ($workGuideUrl)
                <a href="{{ $workGuideUrl }}" target="_blank" rel="noopener noreferrer" @click="if(isMobile) closeMobile()"
                   :title="(isMobile || open) ? '' : '{{ __('nav.action.work_guide') }}'" class="sidebar-item" :class="{ 'sidebar-item-collapsed': !isMobile && !open }">
                    <svg class="sidebar-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">{!! $icons['book'] !!}</svg>
                    <span x-show="isMobile || open" class="flex-1 truncate">{{ __('nav.action.work_guide') }}</span>
                    <svg x-show="isMobile || open" class="ml-auto h-3 w-3 shrink-0 opacity-60" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5h5m0 0v5m0-5L10 14M9 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-3"/></svg>
                </a>
            @endif
            <a href="{{ route('settings.profile') }}" wire:navigate @click="if(isMobile) closeMobile()"
               :title="(isMobile || open) ? '' : '{{ __('nav.action.my_settings') }}'" class="sidebar-item {{ request()->routeIs('settings.profile') || request()->routeIs('settings.password') || request()->routeIs('settings.appearance') ? 'is-active' : '' }}" :class="{ 'sidebar-item-collapsed': !isMobile && !open }">
                <svg class="sidebar-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">{!! $icons['cog'] !!}</svg>
                <span x-show="isMobile || open" class="truncate">{{ __('nav.action.my_settings') }}</span>
            </a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" :title="(isMobile || open) ? '' : '{{ __('nav.action.logout') }}'"
                        class="sidebar-item w-[calc(100%-16px)] text-left" :class="{ 'sidebar-item-collapsed w-[calc(100%-12px)]': !isMobile && !open }">
                    <svg class="sidebar-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">{!! $icons['logout'] !!}</svg>
                    <span x-show="isMobile || open" class="truncate">{{ __('nav.action.logout') }}</span>
                </button>
            </form>
        </div>
    </aside>

    {{-- 메인 --}}
    <div class="flex min-w-0 flex-1 flex-col overflow-hidden">
        <header class="flex h-11 items-center border-b border-gray-200 bg-white px-3 shrink-0">
            <button type="button" @click="toggle()" class="flex h-8 w-8 items-center justify-center rounded text-gray-600 transition hover:bg-gray-100" aria-label="{{ __('nav.menu_toggle') }}">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">{!! $icons['menu'] !!}</svg>
            </button>
            <div class="ml-2 truncate text-[13px] text-gray-700">{{ $breadcrumb }}</div>

            <div class="ml-auto flex items-center gap-2">
            {{-- 로컬 전용 사용자 전환(2026-11-04 Jin) — 시스템관리자, 또는 시스템관리자가 전환해 들어온 상태에서만. 운영은 config 가 꺼져 안 보인다. --}}
            @if (config('board.dev_user_switch') && ($user->isSuper() || session('dev_switch_from')))
                <form method="POST" action="{{ route('dev.switch-user') }}" class="flex items-center gap-1">
                    @csrf
                    <span class="hidden text-[11px] font-semibold text-amber-600 sm:inline">{{ __('nav.dev_switch.label') }}</span>
                    <select name="user_id" class="input-filter py-0.5 text-[12px]" onchange="this.form.submit()">
                        @foreach (\App\Models\User::where('is_active', true)->orderByRaw("CASE permission WHEN 'super' THEN 0 WHEN 'admin' THEN 1 WHEN 'manager' THEN 2 ELSE 3 END")->orderBy('name')->get() as $su)
                            <option value="{{ $su->id }}" @selected($su->id === $user->id)>{{ $su->name }} · {{ $su->approval_title ?: ($su->isSuper() ? __('nav.perm.super') : ($su->isTopManager() ? __('nav.perm.admin') : ($su->isWorkManager() ? __('nav.perm.manager') : $su->roleLabel()))) }}</option>
                        @endforeach
                    </select>
                </form>
                @if (session('dev_switch_from'))
                    <form method="POST" action="{{ route('dev.switch-back') }}">
                        @csrf
                        <button type="submit" class="rounded-md bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800 hover:bg-amber-200">{{ __('nav.dev_switch.back') }}</button>
                    </form>
                @endif
            @endif
            {{-- 상단 종 — 내 §11 요청 결과(ERP 확인·거절)·진행 중. 포털을 쓰는 역할 + car-erp 연결이 있을 때만(없으면 조회할 것이 없다). --}}
            @if (($user->hasFullAccess() || $user->isSales() || $user->isManager()) && app(\App\Services\CarErpReadService::class)->configured())
                <livewire:notify.bell />
            @endif

            {{-- i18n Phase 0 — 언어 전환 (영어 활성 시만 노출) --}}
            @if ($localeEnEnabled)
                <form method="POST" action="{{ route('locale.update') }}" class="flex shrink-0 items-center gap-0.5 rounded-md bg-gray-100 p-0.5">
                    @csrf
                    @foreach (['ko', 'en'] as $loc)
                        <button type="submit" name="locale" value="{{ $loc }}"
                                @class([
                                    'whitespace-nowrap rounded px-2 py-0.5 text-[11px] font-medium transition',   // 좁은 화면에서 「한국어」가 한 글자씩 세로로 접혔다(2026-11-19)
                                    'text-white' => app()->getLocale() === $loc,
                                    'text-gray-500 hover:bg-gray-200' => app()->getLocale() !== $loc,
                                ])
                                @style(['background-color: var(--color-primary)' => app()->getLocale() === $loc])>
                            {{-- 폰에서는 KO / EN 으로 짧게(2026-11-20 Jin) — 상단바 자리가 모자란다. --}}
                            <span class="sm:hidden">{{ strtoupper($loc) }}</span><span class="hidden sm:inline">{{ __('nav.lang.'.$loc) }}</span>
                        </button>
                    @endforeach
                </form>
            @endif
            </div>
        </header>
        {{-- 👁️ 뷰어(읽기 전용) 계정 — 화면 위 띠(main 밖 — main 은 화면마다 grid 라 안에 넣으면 좁은 칸으로 세로로 선다) + 막힌 동작 안내(Jin 2026-12-03, ERP 미러). 저장 · 삭제 · 발송 · 결재는 서버가 막는다. --}}
        @if (auth()->user()?->isViewer())
            <div class="shrink-0 border-b border-amber-200 bg-amber-50 px-4 py-1.5 text-center text-xs font-medium text-amber-800" data-viewer-banner>
                {{ __('common.viewer_badge') }} — {{ __('common.viewer_read_only') }}
            </div>
            <div x-data="{ msg: '', t: null }"
                 x-on:viewer-blocked.window="msg = $event.detail.message ?? @js(__('common.viewer_read_only')); clearTimeout(t); t = setTimeout(() => msg = '', 3500)"
                 x-show="msg" x-cloak x-on:click="msg = ''"
                 class="fixed right-4 top-4 max-w-sm cursor-pointer rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm font-semibold text-red-800 shadow-lg" style="z-index: 9999"
                 x-text="msg"></div>
        @endif
        <main class="flex-1 overflow-auto bg-gray-50">
            {{ $slot }}
        </main>
    </div>
</div>

{{-- 전달 대기 인앱 알림 (영업·관리만) — 검차완료 새 도착 시 소리+토스트 --}}
@if ($user->hasFullAccess() || $user->isSales() || $user->isManager())
    <livewire:notify.poll />
    <script>
        (function () {
            let ctx;
            function ensure() { if (!ctx) { try { ctx = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) {} } return ctx; }
            // 브라우저 자동재생 정책: 첫 사용자 제스처에서 오디오 컨텍스트 활성화
            window.addEventListener('pointerdown', function once() {
                const c = ensure(); if (c && c.state === 'suspended') c.resume();
                window.removeEventListener('pointerdown', once);
            }, { once: true });
            window.__boardBeep = function () {
                // 중복 억제: wire:navigate 가 .window 리스너를 누적시켜 두 번 울리는 것 방지(정상 비프는 폴링당 ≤1회).
                const now = Date.now();
                if (window.__boardBeepLast && now - window.__boardBeepLast < 1000) return;
                window.__boardBeepLast = now;
                const c = ensure(); if (!c) return;
                if (c.state === 'suspended') c.resume();
                const o = c.createOscillator(), g = c.createGain();
                o.connect(g); g.connect(c.destination);
                o.type = 'sine'; o.frequency.value = 880;
                g.gain.setValueAtTime(0.0001, c.currentTime);
                g.gain.exponentialRampToValueAtTime(0.2, c.currentTime + 0.02);
                g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + 0.35);
                o.start(); o.stop(c.currentTime + 0.36);
            };
        })();
    </script>

    {{-- 웹푸시 — 상단 종 패널의 「휴대폰 알림」 토글이 이 객체를 부른다. VAPID 미설정이면 supported()=false 로 토글이 안 뜬다.
         구독은 **사용자 제스처(버튼)** 에서만 요청한다(브라우저 정책 + 묻지도 않고 권한창을 띄우면 거부당한다).
         아이폰은 홈 화면에 추가한(standalone) 앱에서만 PushManager 가 있다 → 사파리 탭에서는 unsupported 로 보인다. --}}
    <script>
        window.__boardPush = window.__boardPush || {
            vapid: @js((string) config('board.push.vapid_public')),
            supported() { return !!(this.vapid && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window); },
            key() {
                const b64 = (this.vapid + '='.repeat((4 - this.vapid.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/');
                const raw = atob(b64); const out = new Uint8Array(raw.length);
                for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
                return out;
            },
            async post(url, body) {
                const token = document.querySelector('meta[name=csrf-token]')?.content || '';
                const r = await fetch(url, { method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify(body) });
                if (!r.ok) throw new Error('push endpoint ' + r.status);
            },
            async status() {
                if (!this.supported()) return 'unsupported';
                if (Notification.permission === 'denied') return 'denied';
                const reg = await navigator.serviceWorker.getRegistration('/');
                const sub = reg && await reg.pushManager.getSubscription();
                return sub ? 'on' : 'off';
            },
            async enable() {
                try {
                    const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
                    const perm = await Notification.requestPermission();
                    if (perm !== 'granted') return perm === 'denied' ? 'denied' : 'off';
                    const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.key() });
                    await this.post(@js(route('push.subscribe')), sub.toJSON());
                    return 'on';
                } catch (e) { console.warn('push enable failed', e); return 'error'; }
            },
            async disable() {
                try {
                    const reg = await navigator.serviceWorker.getRegistration('/');
                    const sub = reg && await reg.pushManager.getSubscription();
                    if (sub) { await this.post(@js(route('push.unsubscribe')), { endpoint: sub.endpoint }); await sub.unsubscribe(); }
                    return 'off';
                } catch (e) { console.warn('push disable failed', e); return 'error'; }
            },
        };
    </script>
@endif

{{-- 사내 업무 도우미(챗봇) — 영업·관리·super + 서버설정·기능설정 둘 다 on 일 때만 --}}
@if ($user->canUseAssistant())
    <livewire:assistant.widget />
@endif

{{-- 사진 확대 라이트박스 (전역) — 어떤 화면이든 이미지 클릭 시 open-lightbox 이벤트로 전체화면 확대 --}}
<div x-data="{ open: false, src: '' }"
     @open-lightbox.window="src = $event.detail.src; open = true"
     @keydown.escape.window="open = false"
     x-show="open" style="display:none; z-index:9999"
     class="fixed inset-0 flex items-center justify-center bg-black/80 p-4"
     @click="open = false">
    <img :src="src" @click.stop class="max-h-full max-w-full rounded object-contain shadow-2xl" alt="">
    <button type="button" @click="open = false" class="absolute right-4 top-4 rounded-full bg-white/15 px-3 py-1 text-lg font-bold text-white hover:bg-white/30">✕</button>
</div>

@fluxScripts
{{-- 드로어 검증 에러로 스크롤(2026-10-29 Jin): 구매확정·저장 버튼은 드로어 맨 아래, 에러는 그 칸(위쪽)에 붙어 화면이 버튼에 멈춰 있었다.
     Livewire 요청이 끝난 뒤 열린 드로어(.fixed.inset-y-0.right-0 = 스크롤 컨테이너) 안의 첫 에러 문구가 시야 밖이면 그 자리로 부드럽게 스크롤한다.
     전 화면 공통(auction·listings·manage 드로어 구조가 같다). 에러가 이미 보이면 움직이지 않는다.
     ⚠️ 이 훅은 에러뿐 아니라 「빨간 클래스」를 본다 — 장식용 빨간 글씨는 label 로 쓰거나 이 셀렉터에 걸리지 않게 할 것. --}}
<script>
document.addEventListener('livewire:init', () => {
    if (window.__drawerErrorScroll) return;
    window.__drawerErrorScroll = true;
    // 🚫 **버튼 액션일 때만** 돈다(2026-11-12 Jin, 구매탭 실측): 통화 라디오·금액칸 같은 wire:model 동기화 요청에도 돌면
    //    항상 떠 있는 빨간 안내(「바이어를 선택해야 구매확정…」)로 끌려 내려간다 — 아직 다 적지도 않았는데.
    //    에러 스크롤의 뜻은 「확정/저장을 눌렀는데 왜 안 됐나」이므로 commit 의 호출 목록에 저장·확정 계열 메서드가 있을 때만.
    //    (통화 라디오 = pickQuoteCurrency, 사진 적용 = apply* 는 일부러 뺀다.) 드로어 저장·확정 계열 메서드 이름 — 새 드로어 버튼을 만들면 여기도.
    const ACTIONS = ['conclude', 'save', 'update', 'saveApplied', 'saveAmount', 'savePayee', 'submit', 'forward', 'forwardManual', 'accept', 'reject', 'requote', 'sendToErp', 'resend', 'requestApproval', 'requestBalance', 'resendToErp', 'assignBuyer'];
    Livewire.hook('commit', ({ commit, succeed }) => {
        const calls = Array.isArray(commit?.calls) ? commit.calls : [];
        if (!calls.some(c => ACTIONS.includes(c?.method))) return;
        succeed(() => {
            requestAnimationFrame(() => {
                const panel = document.querySelector('div.fixed.inset-y-0.right-0');
                if (!panel) return;
                // label 제외(2026-11-12): 클레임 드로어 「경과 사유」 칸 제목이 빨간 글씨(text-red-700)라 에러로 오인 → 드로어를 열 때마다(Livewire 요청) 그 칸으로 끌려 내려갔다.
                const err = panel.querySelector('p.text-red-600, .text-red-700:not(label), .border-red-200');
                if (!err) return;
                const r = err.getBoundingClientRect();
                if (r.top < 0 || r.bottom > window.innerHeight) {
                    err.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            });
        });
    });
});
</script>
</body>
</html>
