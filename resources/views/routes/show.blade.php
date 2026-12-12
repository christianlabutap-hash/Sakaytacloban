{{--
    One published route (GET /routes/{code}).

    Receives from PublicRouteController::show():
    - $route: the route record; $origin / $destination: resolved landmark names
    - $services: direction windows, each with schedule, effective dates and stops
    - $mapVariants: only variants with a stored path, shaped for Leaflet
    - $fare: the attached fare reference (null when none is published)
    - $nowLabel, $timezone, $dataLabel: clock and prototype notice
--}}
@extends('layouts.app')

@section('title', ($route['code'] ?? 'Route').' · '.($route['name'] ?? 'Route').' · SakayTacloban')
@section('description', 'Stops, operating windows, fare reference and map for route '.($route['code'] ?? '').' in Tacloban City.')
@section('body_class', 'landing routes-page routes-detail')

@push('styles')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
          integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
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
                <a href="{{ route('routes.index') }}">Routes</a>
                <a href="{{ route('planner') }}">Journey planner</a>
                <a class="btn btn-accent btn-small" href="{{ route('planner') }}">Find My Route</a>
            </nav>
        </div>
    </header>

    <main>
        <section class="route-hero route-hero--detail">
            <div class="container">
                <p class="route-breadcrumb">
                    <a href="{{ route('routes.index') }}">Route directory</a>
                    <span aria-hidden="true">/</span>
                    {{ $route['code'] }}
                </p>

                <div class="route-title-row">
                    <span class="route-code route-code--large">{{ $route['code'] }}</span>
                    <div>
                        <h1>{{ $route['name'] }}</h1>
                        <p class="route-title-meta">
                            <span class="badge route-badge route-badge--{{ $route['vehicle_type'] ?? 'jeepney' }}">
                                {{ ucfirst($route['vehicle_type'] ?? 'vehicle') }}
                            </span>
                            @if ($origin || $destination)
                                <span>{{ $origin ?? 'Unknown origin' }} → {{ $destination ?? 'Unknown destination' }}</span>
                            @endif
                            @if ($services !== [] && collect($services)->contains('available_now', true))
                                <span class="route-live">In service at {{ $nowLabel }}</span>
                            @endif
                        </p>
                    </div>
                </div>

                @if (! empty($route['description']))
                    <p class="route-hero__lead">{{ $route['description'] }}</p>
                @endif

                <div class="route-hero__actions">
                    <a class="btn btn-accent" href="{{ route('planner') }}">Plan a trip on this route</a>
                    <a class="btn btn-outline" href="{{ route('routes.index') }}">All routes</a>
                </div>
            </div>
        </section>

        <section class="route-body">
            <div class="container">
                <div class="sample-banner route-notice" role="note">
                    <strong>Prototype notice.</strong> {{ $dataLabel }}. Verify with TOMECO before relying on it.
                </div>

                <div class="route-detail-grid">
                    <div class="route-detail-main">
                        <section class="route-block" aria-labelledby="map-heading">
                            <h2 id="map-heading">Route map</h2>

                            @if ($mapVariants === [])
                                <p class="route-card__muted">
                                    No drawn road path is published for this route yet, so no map is shown.
                                    The stop order below still reflects the published variant.
                                </p>
                            @else
                                {{-- One direction is drawn at a time; data-variant is the hook
                                     read by public/js/route-directory-map.js. --}}
                                <div class="route-map-toolbar" role="group" aria-label="Choose a direction to map">
                                    @foreach ($mapVariants as $index => $mapVariant)
                                        <button type="button"
                                                class="route-map-toggle"
                                                data-variant="{{ $mapVariant['id'] }}"
                                                aria-pressed="{{ $index === 0 ? 'true' : 'false' }}">
                                            {{ $mapVariant['label'] }}
                                        </button>
                                    @endforeach
                                </div>

                                <div id="route-map" class="route-map"></div>
                                <p class="field-help">
                                    Path follows the stored road geometry. Outbound and return directions are drawn
                                    separately because one-way roads can change the way back.
                                </p>
                            @endif
                        </section>

                        <section class="route-block" aria-labelledby="services-heading">
                            <h2 id="services-heading">Directions and stops</h2>
                            <p class="route-block__lead">
                                Stop order is what the planner uses: you can ride from an earlier stop to a later
                                one on the same service window.
                            </p>

                            {{-- Each card is one direction window; the first opens by default
                                 so the stop order is visible without a click. --}}
                            @if ($services === [])
                                <p class="route-card__muted">No published direction is recorded for this route yet.</p>
                            @else
                                <div class="route-services">
                                    @foreach ($services as $index => $service)
                                        <details class="service-card" @if ($index === 0) open @endif>
                                            <summary>
                                                <span class="service-card__direction">{{ $service['direction_label'] }}</span>
                                                <span class="service-card__window">
                                                    {{ $service['schedule']['name'] ?? 'Service window' }} ·
                                                    {{ $service['days_label'] }} · {{ $service['time_label'] }}
                                                </span>
                                                @if ($service['available_now'])
                                                    <span class="route-live">In service now</span>
                                                @endif
                                                @if (! empty($service['rerouted']))
                                                    <span class="badge">Temporary reroute</span>
                                                @endif
                                            </summary>

                                            <div class="service-card__body">
                                                @if (! empty($service['rerouted']))
                                                    <p class="service-card__meta">
                                                        <span>
                                                            This direction is on a temporary reroute
                                                            @if (! empty($service['reroute_reason']))
                                                                ({{ $service['reroute_reason'] }})
                                                            @endif
                                                            . The original route returns when the reroute ends.
                                                        </span>
                                                    </p>
                                                @endif
                                                <p class="service-card__meta">
                                                    <span>{{ $service['days_label'] }}, {{ $service['time_label'] }}</span>
                                                    <span>Effective: {{ $service['effective_label'] }}</span>
                                                    @if (! empty($service['variant']['notes']))
                                                        <span>{{ $service['variant']['notes'] }}</span>
                                                    @endif
                                                </p>

                                                @if ($service['stops'] === [])
                                                    <p class="route-card__muted">No stops recorded for this service window.</p>
                                                @else
                                                    <ol class="stop-order" start="1">
                                                        @foreach ($service['stops'] as $stop)
                                                            <li>
                                                                <span class="stop-order__name">{{ $stop['name'] }}</span>
                                                                @if (! empty($stop['barangay']))
                                                                    <span class="stop-order__barangay">{{ $stop['barangay'] }}</span>
                                                                @endif
                                                            </li>
                                                        @endforeach
                                                    </ol>
                                                @endif
                                            </div>
                                        </details>
                                    @endforeach
                                </div>
                            @endif
                        </section>
                    </div>

                    <aside class="route-detail-side">
                        <section class="route-block route-facts" aria-labelledby="facts-heading">
                            <h2 id="facts-heading">Route facts</h2>
                            <dl>
                                <dt>Vehicle</dt>
                                <dd>{{ ucfirst($route['vehicle_type'] ?? 'vehicle') }}</dd>

                                @if (($route['route_type'] ?? null) === 'loop')
                                    <dt>Route type</dt>
                                    <dd>Continuous loop</dd>
                                @else
                                    <dt>From</dt>
                                    <dd>{{ $origin ?? 'Not recorded' }}</dd>

                                    <dt>To</dt>
                                    <dd>{{ $destination ?? 'Not recorded' }}</dd>
                                @endif

                                @if (! empty($route['signage']))
                                    <dt>Signboard</dt>
                                    <dd>{{ $route['signage'] }}</dd>
                                @endif

                                <dt>Status</dt>
                                <dd><span class="badge badge--{{ $route['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $route['status'] ?? 'draft') }}</span></dd>

                                <dt>Published services</dt>
                                <dd>{{ count($services) }} {{ Str::plural('direction window', count($services)) }}</dd>

                                @if (! empty($route['last_updated']))
                                    <dt>Last updated</dt>
                                    <dd>{{ $route['last_updated'] }}</dd>
                                @endif
                            </dl>
                        </section>

                        <section class="route-block route-fare" aria-labelledby="fare-heading">
                            <h2 id="fare-heading">Fare reference</h2>

                            @if ($fare === null)
                                <p class="route-card__muted">
                                    No fare reference is attached. The planner will say that fare information is
                                    unavailable instead of guessing an amount.
                                </p>
                            @else
                                <p class="route-fare__label">
                                    {{ $fare['label'] ?? 'Fare reference' }}
                                    @if (! ($fare['verified'] ?? false))
                                        <span class="badge badge--sample">Sample</span>
                                    @endif
                                </p>
                                <dl class="route-fare__numbers">
                                    <dt>Base fare</dt>
                                    <dd>{{ strtoupper($fare['currency'] ?? 'PHP') }} {{ number_format((float) ($fare['base_fare'] ?? 0), 2) }}</dd>
                                    <dt>Base distance</dt>
                                    <dd>{{ number_format((float) ($fare['base_km'] ?? 0), 1) }} km</dd>
                                    <dt>Per kilometre after</dt>
                                    <dd>{{ strtoupper($fare['currency'] ?? 'PHP') }} {{ number_format((float) ($fare['per_km'] ?? 0), 2) }} / {{ number_format((float) ($fare['increment_km'] ?? 1), 1) }} km</dd>
                                </dl>
                                <p class="route-fare__note">
                                    This is the stored reference, not a fare quote. The planner estimates the amount
                                    from the distance actually ridden and applies a discount only when it is verified.
                                </p>
                            @endif
                        </section>

                        <section class="route-block route-advice" aria-labelledby="advice-heading">
                            <h2 id="advice-heading">Before you ride</h2>
                            <ul class="check-list">
                                <li>Boarding and drop-off points are sample curbside spots.</li>
                                <li>Schedules are evaluated in {{ $timezone }} time.</li>
                                <li>Drafts and unverified routes never appear here.</li>
                                <li>Ask the driver or conductor to confirm the destination board.</li>
                            </ul>
                        </section>
                    </aside>
                </div>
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

    {{-- The map payload is embedded as JSON rather than built in JavaScript, so the
         browser only renders what the controller already validated and published. --}}
    @if ($mapVariants !== [])
        <script type="application/json" id="route-map-config">
            {!! json_encode([
                'center' => ['lat' => 11.2404, 'lng' => 125.0030],
                'zoom' => 13,
                'variants' => $mapVariants,
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
        </script>
    @endif
@endsection

@push('scripts')
    @if ($mapVariants !== [])
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
                integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
        <script src="{{ asset('js/map-theme.js') }}"></script>
        <script src="{{ asset('js/route-directory-map.js') }}"></script>
    @endif
@endpush
