{{--
    Commuter journey planner (GET /plan), rendered by PlannerController.

    Receives $landmarks, $categories, $dataLabel, $allowTimeOverride and the
    current $currentTime/$currentTimeLabel/$timezone. The map is the primary
    input: public/js/app.js drops an origin/destination pin wherever the
    commuter taps, labels it from a nearby saved landmark or reverse geocoding,
    then posts coordinates to /api/journeys. No result is rendered server-side.
--}}
@extends('layouts.app')

@section('title', 'Journey planner · SakayTacloban')
@section('description', 'Tap a starting point and destination on the map to see jeepney and multicab journeys, transfer points and fare estimates across Tacloban City.')
@section('body_class', 'planner-page')

@push('styles')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
          integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="{{ asset('css/planner.css') }}">
@endpush

@section('content')
    <header class="planner-header">
        <h1 class="visually-hidden">Journey planner</h1>
        <a class="brand brand--compact" href="{{ route('landing') }}">
            <span class="brand-mark" aria-hidden="true">S</span>
            <span class="brand-text">
                <strong>SakayTacloban</strong>
                <small>Commute with Clarity.</small>
            </span>
        </a>
        <div class="planner-header__meta">
            <span id="planner-clock" title="Philippine local time">
                {{ $currentTimeLabel }} · {{ $timezone }}
            </span>
            <a class="btn btn-ghost btn-small" href="{{ route('routes.index') }}">Browse routes</a>
            <a class="btn btn-ghost btn-small" href="{{ route('landing') }}">Back to home</a>
        </div>
    </header>

    <main class="planner-shell">
        <section class="planner-panel is-collapsed" id="planner-panel" aria-label="Journey planning">
            <button class="planner-sheet-handle" type="button" id="planner-sheet-toggle"
                    aria-expanded="false" aria-controls="planner-panel">
                <span class="planner-sheet-handle__bar" aria-hidden="true"></span>
                <span>Journey search &amp; results</span>
                <span class="planner-sheet-handle__chevron" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
            </button>

            <div class="sample-banner" role="note">
                <strong>Prototype notice.</strong> {{ $dataLabel }}
            </div>

            <form id="journey-form" class="journey-form" novalidate>
                <p class="journey-lead">
                    Tap anywhere on the map to set your destination. Use the green card to move
                    your starting point.
                </p>

                <div class="journey-ends" role="group" aria-label="Journey endpoints">
                    <button type="button" class="end-card end-card--origin" id="origin-card" aria-pressed="false">
                        <span class="end-card__dot" aria-hidden="true">A</span>
                        <span class="end-card__body">
                            <span class="end-card__label">Starting point</span>
                            <span class="end-card__value" id="origin-value">Not set yet</span>
                            <span class="end-card__detail" id="origin-detail"></span>
                        </span>
                        <span class="end-card__hint" aria-hidden="true">Tap to change</span>
                    </button>

                    <button type="button" class="end-card end-card--destination" id="destination-card" aria-pressed="false">
                        <span class="end-card__dot" aria-hidden="true">B</span>
                        <span class="end-card__body">
                            <span class="end-card__label">Destination</span>
                            <span class="end-card__value" id="destination-value">Tap the map to choose</span>
                            <span class="end-card__detail" id="destination-detail"></span>
                        </span>
                        <span class="end-card__hint" aria-hidden="true">Tap to change</span>
                    </button>
                </div>

                <div class="journey-ends__tools">
                    <button type="button" class="btn btn-outline btn-small" id="use-location">
                        Use my location
                    </button>
                    <button type="button" class="btn btn-ghost btn-small" id="swap-endpoints"
                            aria-label="Swap starting point and destination" title="Swap starting point and destination">
                        Swap
                    </button>
                    <button type="button" class="btn btn-ghost btn-small" id="reset-trip">
                        Start over
                    </button>
                </div>

                <p class="field-help" id="endpoint-help">
                    Any point works, not just saved landmarks. The planner finds the jeepney or
                    multicab routes that pass your points, including transfers when one route
                    cannot make the whole trip. Every walking part of a journey is kept to
                    500 m or less.
                </p>

                <div class="field-row">
                    <div class="field">
                        <label for="category">Passenger category</label>
                        <select id="category" name="category">
                            @foreach ($categories as $category)
                                <option value="{{ $category['value'] }}">{{ $category['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                @if ($allowTimeOverride)
                    <details class="time-override">
                        <summary>Testing: preview another date and time</summary>
                        <div class="field">
                            <label for="at">Evaluate schedules at</label>
                            <input type="datetime-local" id="at" name="at" value="{{ $currentTime }}">
                            <p class="field-help">
                                Local development aid. Time is always evaluated in {{ $timezone }}.
                                Disable with SAKAY_ALLOW_TIME_OVERRIDE=false.
                            </p>
                        </div>
                    </details>
                @endif

                <button type="submit" class="btn btn-primary btn-block" id="plan-button">
                    Show me the way
                </button>
            </form>

            <div id="planner-status" class="planner-status" role="status" aria-live="polite">
                Tap the map to set your starting point, then tap again for your destination.
            </div>

            <div id="planner-notices" class="planner-notices" role="status" aria-live="polite"></div>

            <div class="results-toolbar" id="journey-sort" hidden>
                <span>Compare</span>
                <div class="results-toolbar__chips" role="group" aria-label="Sort journeys">
                    <button type="button" data-sort="recommended" class="is-active">Recommended</button>
                    <button type="button" data-sort="fare">Lowest fare</button>
                    <button type="button" data-sort="transfers">Fewest transfers</button>
                </div>
            </div>

            <div id="journey-results" class="journey-results" aria-live="polite"></div>
            <div id="journey-detail"></div>
        </section>

        <section class="planner-map-wrap" aria-label="Journey map">
            <div id="journey-map" class="planner-map"></div>
            <p class="map-overlay map-overlay--hint">
                Tap anywhere to set your destination. Drag the green or red pin to fine-tune it.
            </p>
            <div class="map-overlay map-overlay--controls">
                <button type="button" class="map-button" id="map-recenter" title="Recenter on Tacloban City"
                        aria-label="Recenter map on Tacloban City">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <circle cx="12" cy="12" r="7"/>
                        <circle cx="12" cy="12" r="2.5"/>
                        <path d="M12 2v3m0 14v3M2 12h3m14 0h3" stroke-linecap="round"/>
                    </svg>
                </button>
                <button type="button" class="map-button" id="map-fit" title="Fit the shown journey"
                        aria-label="Fit the shown journey on the map">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <path d="M9 4H5a1 1 0 0 0-1 1v4m11-5h4a1 1 0 0 1 1 1v4M9 20H5a1 1 0 0 1-1-1v-4m11 5h4a1 1 0 0 0 1-1v-4" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <button type="button" class="map-button" id="map-clear" title="Clear the map and start over"
                        aria-label="Clear the map and start over">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <path d="m6 6 12 12M18 6 6 18" stroke-linecap="round"/>
                    </svg>
                </button>
            </div>
            <details class="map-overlay map-overlay--legend" id="map-legend" open>
                <summary>Map legend</summary>
                <ul>
                    <li><span class="swatch swatch--route"></span> First route</li>
                    <li><span class="swatch swatch--route-second"></span> Next route</li>
                    <li><span class="swatch swatch--route-third"></span> Further route</li>
                    <li><span class="swatch swatch--alt"></span> Other options</li>
                    <li><span class="swatch swatch--walk"></span> Walking segment</li>
                    <li><span class="swatch swatch--transfer"></span> Transfer point</li>
                    <li><span class="swatch swatch--marker">A</span> Starting point</li>
                    <li><span class="swatch swatch--marker swatch--marker--dest">B</span> Destination</li>
                    <li><span class="swatch swatch--landmark"></span> Saved landmark</li>
                    <li><span class="swatch swatch--signage">J01</span> Route signage</li>
                </ul>
                <fieldset class="legend-toggles">
                    <legend>Show layers</legend>
                    <label><input type="checkbox" data-layer="routes" checked> Routes</label>
                    <label><input type="checkbox" data-layer="landmarks" checked> Landmarks</label>
                    <label><input type="checkbox" data-layer="stops" checked> Stops</label>
                    <label><input type="checkbox" data-layer="walking" checked> Walking</label>
                </fieldset>
            </details>
        </section>
    </main>

    <script type="application/json" id="planner-config">
        {!! json_encode([
            'landmarks' => $landmarks,
            'network' => $network,
            'dataLabel' => $dataLabel,
            'allowTimeOverride' => $allowTimeOverride,
            'currentTime' => $currentTime,
            'timezone' => $timezone,
            'journeysUrl' => route('api.journeys'),
            'csrf' => csrf_token(),
            'mapCenter' => ['lat' => 11.2404, 'lng' => 125.0030],
            'mapZoom' => 14,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endsection

@push('scripts')
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
            integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
    <script src="{{ asset('js/map-theme.js') }}"></script>
    <script src="{{ asset('js/location.js') }}"></script>
    <script src="{{ asset('js/geocode.js') }}"></script>
    <script src="{{ asset('js/map.js') }}"></script>
    <script src="{{ asset('js/fare-display.js') }}"></script>
    <script src="{{ asset('js/journey-instructions.js') }}"></script>
    <script src="{{ asset('js/route-results.js') }}"></script>
    <script src="{{ asset('js/app.js') }}"></script>
    <script>
        (function () {
            var legend = document.getElementById('map-legend');

            if (legend && window.matchMedia('(max-width: 720px)').matches) {
                legend.removeAttribute('open');
            }
        })();
    </script>
@endpush
