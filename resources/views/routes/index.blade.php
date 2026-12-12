{{--
    Route directory (GET /routes).

    Receives from PublicRouteController::index():
    - $cards: published routes enriched with origin/destination, stops, windows
      and an in_service_now flag
    - $search, $vehicle: current filters, kept in the form so results survive
    - $nowLabel, $timezone: the clock used for the in-service label
    - $dataLabel: the prototype/sample-data notice
--}}
@extends('layouts.app')

@section('title', 'Route directory · SakayTacloban')
@section('description', 'Browse published jeepney and multicab routes in Tacloban City, with their stops, operating hours and fare references.')
@section('body_class', 'landing routes-page')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}">
    <link rel="stylesheet" href="{{ asset('css/routes.css') }}">
@endpush

@section('content')
    <header class="site-header" id="top">
        <div class="site-header__inner">
            <a class="brand" href="{{ route('landing') }}">
                <span class="brand-mark" aria-hidden="true">S</span>
                <span class="brand-text">
                    <strong>SakayTacloban</strong>
                    <small>Commute with Clarity.</small>
                </span>
            </a>

            <nav class="site-nav" aria-label="Main navigation">
                <a href="{{ route('landing') }}">Home</a>
                <a href="{{ route('routes.index') }}" aria-current="page">Routes</a>
                <a href="{{ route('planner') }}">Journey planner</a>
                <a class="btn btn-accent btn-small" href="{{ route('planner') }}">Find My Route</a>
            </nav>
        </div>
    </header>

    <main>
        <section class="route-hero">
            <div class="container">
                <p class="eyebrow">Route directory</p>
                <h1>Every published route, side by side</h1>
                <p class="route-hero__lead">
                    Look up a jeepney or multicab by route code, corridor or stop. Each entry lists the
                    directions, operating windows, stop order and the fare reference the planner uses.
                </p>
                <p class="route-hero__clock">
                    In-service status is evaluated for {{ $nowLabel }} · {{ $timezone }}
                </p>
            </div>
        </section>

        <section class="route-body">
            <div class="container">
                <div class="sample-banner route-notice" role="note">
                    <strong>Prototype notice.</strong> {{ $dataLabel }}.
                </div>

                {{-- Filters submit as GET so a filtered list can be bookmarked or shared. --}}
                <form class="route-filters" method="GET" action="{{ route('routes.index') }}" role="search">
                    <div class="field">
                        <label for="q">Search routes</label>
                        <input type="search" id="q" name="q" value="{{ $search }}"
                               placeholder="Route code, corridor or stop, e.g. J01, airport, City Hall">
                    </div>
                    <div class="field">
                        <label for="vehicle">Vehicle</label>
                        <select id="vehicle" name="vehicle">
                            <option value="" @selected($vehicle === '')>All vehicles</option>
                            <option value="jeepney" @selected($vehicle === 'jeepney')>Jeepneys</option>
                            <option value="multicab" @selected($vehicle === 'multicab')>Multicabs</option>
                        </select>
                    </div>
                    <div class="route-filters__actions">
                        <button type="submit" class="btn btn-primary">Show routes</button>
                        @if ($search !== '' || $vehicle !== '')
                            <a class="btn btn-ghost" href="{{ route('routes.index') }}">Clear</a>
                        @endif
                    </div>
                </form>

                <p class="route-count" role="status">
                    {{ count($cards) }} {{ Str::plural('route', count($cards)) }} shown
                    @if ($search !== '')
                        for “{{ $search }}”
                    @endif
                </p>

                @if ($cards === [])
                    <div class="route-empty">
                        <h2>No published route matches that search</h2>
                        <p>
                            Only published and verified routes are listed. Try a route code such as
                            <code>J01</code>, a landmark, or clear the filters. If a route is missing,
                            TOMECO may still be verifying it.
                        </p>
                        <a class="btn btn-primary" href="{{ route('planner') }}">Plan a journey instead</a>
                    </div>
                @else
                    {{-- One card per published route; the detail link opens the map page. --}}
                    <div class="route-grid">
                        @foreach ($cards as $card)
                            @php($route = $card['route'])
                            <article class="route-card">
                                <header class="route-card__head">
                                    <span class="route-code">{{ $route['code'] }}</span>
                                    <span class="badge route-badge route-badge--{{ $route['vehicle_type'] ?? 'jeepney' }}">
                                        {{ ucfirst($route['vehicle_type'] ?? 'vehicle') }}
                                    </span>
                                    @if ($card['in_service_now'])
                                        <span class="route-live">In service now</span>
                                    @endif
                                </header>

                                <h2 class="route-card__title">
                                    <a href="{{ route('routes.show', $route['code']) }}">{{ $route['name'] }}</a>
                                </h2>

                                @if ($card['origin'] || $card['destination'])
                                    <p class="route-card__ends">
                                        {{ $card['origin'] ?? 'Unknown origin' }}
                                        <span aria-hidden="true">→</span>
                                        {{ $card['destination'] ?? 'Unknown destination' }}
                                    </p>
                                @endif

                                @if ($card['windows'] !== [])
                                    <ul class="route-windows">
                                        @foreach ($card['windows'] as $window)
                                            <li>
                                                <strong>{{ $window['days'] }}</strong>
                                                <span>{{ $window['time'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @else
                                    <p class="route-card__muted">No published operating window recorded.</p>
                                @endif

                                @if ($card['stops'] !== [])
                                    <p class="route-card__stops">
                                        <span class="route-card__label">Stops</span>
                                        {{ implode(' · ', array_slice($card['stops'], 0, 6)) }}@if (count($card['stops']) > 6)…@endif
                                    </p>
                                @endif

                                <a class="route-card__link" href="{{ route('routes.show', $route['code']) }}">
                                    Route details and map
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                                        <path d="M5 12h14m0 0-5-5m5 5-5 5" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </a>
                            </article>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="container site-footer__inner">
            <div>
                <strong>SakayTacloban</strong>
                <p>Commute with Clarity.</p>
            </div>
            <nav aria-label="Footer navigation">
                <a href="{{ route('landing') }}">Home</a>
                <a href="{{ route('routes.index') }}">Routes</a>
                <a href="{{ route('planner') }}">Journey planner</a>
                <a href="{{ route('admin.login') }}">TOMECO personnel</a>
            </nav>
        </div>
        <div class="container site-footer__note">
            Transportation information must be verified with TOMECO, LTFRB Regional Office VIII, the
            Tacloban City government and authorized operators. This build uses sample data.
        </div>
    </footer>
@endsection
