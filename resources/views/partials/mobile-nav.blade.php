{{--
    Fixed bottom navigation for the commuter interface (<900px).

    Desktop keeps the page header; phones get four large targets: Home,
    Routes, Plan and a settings sheet. Settings are stored only in the browser.
--}}
@php
    $navHome = request()->routeIs('landing');
    $navRoutes = request()->routeIs('routes.*');
    $navPlan = request()->routeIs('planner');
@endphp

<nav class="mobile-nav" aria-label="Commuter navigation">
    <a class="mobile-nav__item {{ $navHome ? 'is-active' : '' }}" href="{{ route('landing') }}"
       @if ($navHome) aria-current="page" @endif>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
            <path d="M3 10.5 12 3l9 7.5" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M5 9.5V21h14V9.5" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M9.5 21v-6h5v6" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <span>Home</span>
    </a>

    <a class="mobile-nav__item {{ $navRoutes ? 'is-active' : '' }}" href="{{ route('routes.index') }}"
       @if ($navRoutes) aria-current="page" @endif>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
            <circle cx="6" cy="18" r="2.5"/>
            <circle cx="18" cy="6" r="2.5"/>
            <path d="M8.5 18h3.2a3 3 0 0 0 3-3V9a3 3 0 0 1 3-3h.3" stroke-linecap="round"/>
        </svg>
        <span>Routes</span>
    </a>

    <a class="mobile-nav__item {{ $navPlan ? 'is-active' : '' }}" href="{{ route('planner') }}"
       @if ($navPlan) aria-current="page" @endif>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
            <circle cx="12" cy="12" r="9"/>
            <path d="m15.5 8.5-2.2 5-5 2.2 2.2-5z" stroke-linejoin="round"/>
        </svg>
        <span>Plan</span>
    </a>

    <button class="mobile-nav__item" type="button" id="commuter-settings-open"
            aria-haspopup="dialog" aria-controls="commuter-settings">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
            <circle cx="12" cy="12" r="3"/>
            <path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-2.83 2.83-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1.03 1.56V21h-4v-.08A1.7 1.7 0 0 0 9 19.36a1.7 1.7 0 0 0-1.88.34l-.06.06-2.83-2.83.06-.06A1.7 1.7 0 0 0 4.63 15 1.7 1.7 0 0 0 3.08 14H3v-4h.08A1.7 1.7 0 0 0 4.64 9a1.7 1.7 0 0 0-.34-1.88l-.06-.06 2.83-2.83.06.06A1.7 1.7 0 0 0 9 4.63h.01A1.7 1.7 0 0 0 10 3.08V3h4v.08A1.7 1.7 0 0 0 15 4.64a1.7 1.7 0 0 0 1.88-.34l.06-.06 2.83 2.83-.06.06A1.7 1.7 0 0 0 19.37 9v.01A1.7 1.7 0 0 0 20.92 10H21v4h-.08A1.7 1.7 0 0 0 19.4 15Z" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <span>Settings</span>
    </button>
</nav>
