{{--
    Public landing page (GET /), rendered by LandingController.

    $heroAvailable/$heroPath: use the owner-supplied photo only when it exists,
    otherwise a CSS fallback. $routeCount and $landmarkCount are the headline
    numbers; $dataLabel is the prototype notice. Sections: hero, notice strip,
    about, how it works, route directory, fare, why, contact, footer.
--}}
@extends('layouts.app')

@section('title', 'SakayTacloban – Every Journey Through Tacloban, Made Clear.')
@section('description', 'Plan jeepney and multicab journeys around Tacloban City with clear routes, transfer points and fare estimates.')
@section('body_class', 'landing')

@push('styles')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
      integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<link rel="stylesheet" href="{{ asset('css/landing.css') }}">
@endpush

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
        integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="{{ asset('js/map-theme.js') }}"></script>
<script src="{{ asset('js/location.js') }}"></script>
<script src="{{ asset('js/geocode.js') }}"></script>
<script src="{{ asset('js/map.js') }}"></script>
<script src="{{ asset('js/landing-search.js') }}"></script>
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
            <a href="#how-it-works">How it works</a>
            <a href="{{ route('routes.index') }}">Routes</a>
            <a href="#fares">Fares</a>
            <a href="#contact">Contact</a>
            <a class="btn btn-accent btn-small" href="{{ route('planner') }}">Plan a journey</a>
        </nav>
    </div>
</header>

<section class="hero {{ $heroAvailable ? 'hero--photo' : 'hero--fallback' }}"
    @if ($heroAvailable) style="background-image: url('{{ asset($heroPath) }}');" @endif>
    <div class="hero__overlay" aria-hidden="true"></div>

    <div class="hero__content">
        <div class="hero__intro">
            <p class="eyebrow">Tacloban City commuter guide</p>
            <h1>Every Journey Through Tacloban, Made Clear.</h1>
            <p class="hero__lead">
                Discover where to ride, where to transfer, and how much your journey will cost.
                Your local guide to jeepney and multicab commuting.
            </p>
            <div class="hero__actions">
                <a class="btn btn-primary" href="{{ route('planner') }}">Start Your Journey</a>
                <a class="btn btn-outline" href="#how-it-works">Explore How It Works</a>
            </div>
            <p class="hero__meta">
                No account needed · Location is requested only when you choose to use it
            </p>
        </div>

        <form class="home-search" id="home-search" action="{{ route('planner') }}" method="get"
              data-planner="{{ route('planner') }}" novalidate>
            <div class="home-search__head">
                <h2>Where do you want to go?</h2>
                <p>Tap your start and destination on the map.</p>
            </div>

            <div class="home-pins" role="group" aria-label="Journey endpoints">
                <button type="button" class="home-pin-row home-pin-row--origin" id="home-origin-card" aria-pressed="false">
                    <span class="home-pin-row__dot" aria-hidden="true">A</span>
                    <span class="home-pin-row__body">
                        <span class="home-pin-row__label">Starting point</span>
                        <span class="home-pin-row__value" id="home-origin-value">Not set yet</span>
                        <span class="home-pin-row__detail" id="home-origin-detail"></span>
                    </span>
                    <span class="home-pin-row__hint" aria-hidden="true">Tap to change</span>
                </button>

                <button type="button" class="home-pin-row home-pin-row--destination" id="home-destination-card" aria-pressed="false">
                    <span class="home-pin-row__dot" aria-hidden="true">B</span>
                    <span class="home-pin-row__body">
                        <span class="home-pin-row__label">Destination</span>
                        <span class="home-pin-row__value" id="home-destination-value">Tap the map</span>
                        <span class="home-pin-row__detail" id="home-destination-detail"></span>
                    </span>
                    <span class="home-pin-row__hint" aria-hidden="true">Tap to change</span>
                </button>
            </div>

            <div class="home-map-wrap">
                <div id="home-map" class="home-map" aria-label="Map for choosing your starting point and destination"></div>
                <p class="home-map__hint" id="home-map-hint">Tap the map to set your starting point.</p>
            </div>

            <div class="home-search__tools">
                <button type="button" class="home-tool" id="home-swap">
                    Swap ends
                </button>
                <button type="button" class="home-tool" id="home-reset">
                    Start over
                </button>
            </div>

            <div class="home-search__actions">
                <button class="btn btn-ghost home-search__location" type="button" id="home-location">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <circle cx="12" cy="12" r="3"/>
                        <path d="M12 2v3m0 14v3M2 12h3m14 0h3" stroke-linecap="round"/>
                        <circle cx="12" cy="12" r="8"/>
                    </svg>
                    Use current location
                </button>
                <button class="btn btn-primary" type="submit" id="home-plan">
                    Find My Route
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <path d="M5 12h14m0 0-5-5m5 5-5 5" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
            </div>

            <p class="home-search__error" id="home-search-error" role="alert" hidden></p>

            @if ($popularLandmarks !== [])
                <div class="home-search__popular">
                    <span>Popular:</span>
                    @foreach ($popularLandmarks as $landmark)
                        <button type="button" data-destination-id="{{ $landmark['id'] }}">{{ $landmark['name'] }}</button>
                    @endforeach
                </div>
            @endif
        </form>
    </div>

    @unless ($heroAvailable)
    <p class="hero__image-note">
        Hero photograph pending. Place your Tacloban photo at
        <code>public/images/tacloban-hero.jpg</code> and it will appear here automatically.
    </p>
    @endunless
</section>

<script type="application/json" id="home-search-data">
    {!! json_encode(collect($landmarks)->map(fn (array $landmark) => [
        'id' => $landmark['id'] ?? null,
        'name' => $landmark['name'] ?? null,
        'lat' => $landmark['lat'] ?? null,
        'lng' => $landmark['lng'] ?? null,
    ])->values(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
</script>

<section class="notice-strip" role="note">
    <div class="container">
        <strong>Prototype data notice.</strong>
        {{ $dataLabel }}. Sample routes, schedules and fares exist to test the system and are not
        official transportation information. {{ $routeCount }} published and {{ $landmarkCount }} landmarks are loaded.
    </div>
</section>

{{-- About: asymmetrical editorial --}}
<section class="section section--editorial" id="about">
    <div class="container editorial">
        <div class="editorial__lead">
            <p class="eyebrow">About SakayTacloban</p>
            <h2>Clear answers for everyday commuters</h2>
            <p>
                SakayTacloban is a transportation information system for Tacloban City. It helps
                commuters identify the correct jeepney or multicab, find where to board, understand
                when a transfer is needed, and estimate the fare before riding.
            </p>
        </div>
        <div class="editorial__body">
            <p>
                The map layer shows the roads used by each vehicle service. The base map supplies the
                road network; the transport layer supplies the actual route paths, boarding points and
                transfer points maintained by authorized TOMECO personnel.
            </p>
            <p>
                Every journey is matched against published, in-service route variants for the current
                Philippine date and time, so a route that only operates in the morning is not offered
                in the evening.
            </p>
            <ul class="stat-list">
                <li>
                    <strong>Direct or one transfer</strong>
                    <span>Journeys stay realistic: A → B, or A → B → C only when a real transfer point is served by both routes.</span>
                </li>
                <li>
                    <strong>Time-aware routes</strong>
                    <span>Morning, afternoon, evening, weekday, weekend and special schedules are evaluated separately.</span>
                </li>
                <li>
                    <strong>Verified information only</strong>
                    <span>Drafts and routes awaiting verification are never presented to commuters as confirmed.</span>
                </li>
                <li>
                    <strong>No commuter accounts</strong>
                    <span>No registration, no login, and no saved search or location history.</span>
                </li>
            </ul>
        </div>
    </div>
</section>

{{-- How commuting works --}}
<section class="section section--tint" id="how-it-works">
    <div class="container">
        <div class="section-head">
            <p class="eyebrow">How it works</p>
            <h2>Four steps from here to there</h2>
        </div>
        <ol class="steps">
            <li>
                <span class="step-number">1</span>
                <div>
                    <h3>Set your starting point</h3>
                    <p>Tap the map where you are, or use your current location. The browser asks for GPS permission only after you press that button.</p>
                </div>
            </li>
            <li>
                <span class="step-number">2</span>
                <div>
                    <h3>Choose your destination</h3>
                    <p>Tap anywhere on the map — a saved landmark, terminal or an ordinary street corner all work.</p>
                </div>
            </li>
            <li>
                <span class="step-number">3</span>
                <div>
                    <h3>Review the journey</h3>
                    <p>See the vehicle type, route code, boarding point, drop-off point, transfers and estimated fare for the current time.</p>
                </div>
            </li>
            <li>
                <span class="step-number">4</span>
                <div>
                    <h3>Follow the map</h3>
                    <p>Each leg is drawn on the map with distinct styles for jeepneys, multicabs, walking paths and transfer points.</p>
                </div>
            </li>
        </ol>
    </div>
</section>

{{-- Journey patterns --}}
<section class="section section--dark" id="journeys">
    <div class="container">
        <div class="section-head section-head--light">
            <p class="eyebrow">Journey patterns</p>
            <h2>Direct journey versus transfer journey</h2>
            <p class="section-lead">
                Illustrative example only. These diagrams show how the planner presents results; they
                do not represent an actual Tacloban route.
            </p>
        </div>

        <div class="journey-compare">
            <article class="journey-panel">
                <span class="tag">Direct · A → B</span>
                <svg viewBox="0 0 320 120" role="img" aria-label="Illustrative direct journey from A to B with one vehicle">
                    <line x1="40" y1="60" x2="280" y2="60" stroke="#269DD6" stroke-width="6" stroke-linecap="round" stroke-dasharray="1 14" />
                    <circle cx="40" cy="60" r="16" fill="#243B8B" stroke="#ffffff" stroke-width="3" />
                    <text x="40" y="66" text-anchor="middle" font-size="16" font-weight="700" fill="#ffffff">A</text>
                    <circle cx="280" cy="60" r="16" fill="#243B8B" stroke="#ffffff" stroke-width="3" />
                    <text x="280" y="66" text-anchor="middle" font-size="16" font-weight="700" fill="#ffffff">B</text>
                    <text x="160" y="40" text-anchor="middle" font-size="13" fill="#F5F3ED">One vehicle</text>
                </svg>
                <p>One vehicle, one fare, two map markers. No transfer point is shown because none is needed.</p>
            </article>

            <article class="journey-panel">
                <span class="tag tag--alt">Transfer · A → B → C</span>
                <svg viewBox="0 0 320 120" role="img" aria-label="Illustrative two-ride journey from A through transfer point B to C">
                    <line x1="40" y1="60" x2="160" y2="60" stroke="#269DD6" stroke-width="6" stroke-linecap="round" stroke-dasharray="1 14" />
                    <line x1="160" y1="60" x2="280" y2="60" stroke="#4A90D9" stroke-width="6" stroke-linecap="round" stroke-dasharray="1 14" />
                    <circle cx="40" cy="60" r="16" fill="#243B8B" stroke="#ffffff" stroke-width="3" />
                    <text x="40" y="66" text-anchor="middle" font-size="16" font-weight="700" fill="#ffffff">A</text>
                    <rect x="145" y="45" width="30" height="30" rx="8" fill="#E3A64E" />
                    <text x="160" y="65" text-anchor="middle" font-size="15" font-weight="700" fill="#243B8B">B</text>
                    <circle cx="280" cy="60" r="16" fill="#243B8B" stroke="#ffffff" stroke-width="3" />
                    <text x="280" y="66" text-anchor="middle" font-size="16" font-weight="700" fill="#ffffff">C</text>
                    <text x="100" y="40" text-anchor="middle" font-size="13" fill="#F5F3ED">Vehicle 1</text>
                    <text x="225" y="40" text-anchor="middle" font-size="13" fill="#F5F3ED">Vehicle 2</text>
                </svg>
                <p>Two vehicles and two fares. The middle marker is the transfer point where the first vehicle is left and the second is boarded.</p>
            </article>
        </div>
    </div>
</section>

{{-- Route directory band --}}
<section class="section" id="routes">
    <div class="container route-info-band">
        <div>
            <p class="eyebrow">Route information</p>
            <h2>Browse the published route directory</h2>
            <p>
                Check a jeepney or multicab by code, corridor or stop before you travel. Each entry
                shows its directions, operating windows, stops and the fare reference used by the planner.
            </p>
        </div>
        <div class="route-info-band__action">
            <span class="route-info-band__count">{{ $routeCount }}</span>
            <span class="route-info-band__caption">published {{ $routeCount === 1 ? 'route' : 'routes' }}</span>
            <a class="btn btn-primary" href="{{ route('routes.index') }}">Open route directory</a>
        </div>
    </div>
</section>

{{-- Fare --}}
<section class="section section--tint" id="fares">
    <div class="container grid-two">
        <div>
            <p class="eyebrow">Fare information</p>
            <h2>Estimated, transparent, and labelled</h2>
            <p>
                Fares are computed from verified fare references stored for each vehicle service. A
                distance-based estimate is added for the segment actually ridden, and a two-vehicle
                journey shows both segment fares plus the total.
            </p>
            <ul class="check-list">
                <li>Regular, student, senior citizen and PWD categories are available.</li>
                <li>A discount is applied only when a verified discount rule exists for that category.</li>
                <li>When fare information is unavailable, the system says so instead of guessing.</li>
                <li>Sample or unverified amounts are always marked as such.</li>
            </ul>
            <a class="btn btn-primary" href="{{ route('planner') }}">Open the journey planner</a>
        </div>
        <aside class="fare-sample" aria-label="Fare display example">
            <p class="fare-sample__label">Illustrative fare panel</p>
            <div class="fare-row">
                <span>Jeepney · route code</span>
                <strong>Segment 1</strong>
            </div>
            <div class="fare-row">
                <span>Multicab · route code</span>
                <strong>Segment 2</strong>
            </div>
            <div class="fare-row fare-row--total">
                <span>Total estimated fare</span>
                <strong>Sum of both</strong>
            </div>
            <p class="fare-sample__note">
                Actual amounts come from stored fare references and are labelled as verified or sample.
                This panel is a layout example, not a fare quote.
            </p>
        </aside>
    </div>
</section>

{{-- Features --}}
<section class="section" id="features">
    <div class="container">
        <div class="section-head">
            <p class="eyebrow">System features</p>
            <h2>Everything needed for the ride, nothing extra</h2>
        </div>
        <div class="feature-grid feature-grid--asym">
            <article class="feature-card feature-card--accent">
                <h3>Actual road paths</h3>
                <p>Route geometry is stored as GeoJSON LineStrings drawn along the roads each vehicle uses — not straight lines between distant points.</p>
            </article>
            <article class="feature-card">
                <h3>Boarding and drop-off</h3>
                <p>Each leg names the boarding area, the drop-off area and the number of stops to ride before getting off.</p>
            </article>
            <article class="feature-card">
                <h3>Transfer points</h3>
                <p>A transfer appears only when two published routes genuinely meet at a recorded transfer point in the correct direction.</p>
            </article>
            <article class="feature-card">
                <h3>Fare estimates</h3>
                <p>Fares come from stored fare references per vehicle segment. Unverified fare data is labelled, never presented as official.</p>
            </article>
            <article class="feature-card">
                <h3>Outbound and return</h3>
                <p>Return trips are mapped independently because one-way roads and loading zones often change the path back.</p>
            </article>
            <article class="feature-card">
                <h3>TOMECO route editor</h3>
                <p>Authorized personnel draw and edit route paths on the map, attach schedules, publish, and keep a change history.</p>
            </article>
        </div>
    </div>
</section>

{{-- Contact --}}
<section class="section section--tint" id="contact">
    <div class="container grid-two">
        <div>
            <p class="eyebrow">Contact</p>
            <h2>Route corrections and data concerns</h2>
            <p>
                Route accuracy depends on verified information. If a route, boarding point, transfer
                point, schedule or fare in this system is wrong, report it to the city transportation
                office so TOMECO personnel can correct and republish it.
            </p>
            <p class="muted">
                This prototype does not process commuter accounts or store personal travel history.
            </p>
        </div>
        <address class="contact-card">
            <h3>TOMECO route data desk</h3>
            <p>Tacloban City Transportation Management Office</p>
            <p>Tacloban City, Leyte, Philippines</p>
            <p class="muted">Replace these placeholder contact details with the official TOMECO contact information before launch.</p>
            <a class="btn btn-outline" href="{{ route('planner') }}">Find my route</a>
        </address>
    </div>
</section>

<footer class="site-footer">
    <div class="container site-footer__inner">
        <div>
            <strong>SakayTacloban</strong>
            <p>Commute with Clarity.</p>
        </div>
        <nav aria-label="Footer navigation">
            <a href="#about">About</a>
            <a href="#features">Features</a>
            <a href="{{ route('routes.index') }}">Routes</a>
            <a href="#how-it-works">How It Works</a>
            <a href="#contact">Contact</a>
            <a href="{{ route('admin.login') }}">TOMECO personnel</a>
        </nav>
    </div>
    <div class="container site-footer__note">
        Transportation information must be verified with TOMECO, LTFRB Regional Office VIII, the
        Tacloban City government and authorized operators. This build uses sample data.
    </div>
</footer>
@endsection