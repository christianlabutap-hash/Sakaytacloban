{{--
    Commuter journey planner (GET /plan), rendered by PlannerController.

    Receives $landmarks, $categories, $dataLabel, $allowTimeOverride and the
    current $currentTime/$currentTimeLabel/$timezone. The form is wired by
    public/js/app.js: it resolves typed names to landmark ids, optionally sends
    map pins, posts to /api/journeys, then fills the results list, detail panel
    and Leaflet map. No result is rendered server-side.
--}}
@extends('layouts.app')

@section('title', 'Journey planner · SakayTacloban')
@section('description', 'Choose a starting point and destination to see jeepney and multicab journeys, transfer points and fare estimates across Tacloban City.')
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
                <span class="planner-sheet-handle__chevron" aria-hidden="true">⌄</span>
            </button>

            <div class="sample-banner" role="note">
                <strong>Prototype notice.</strong> {{ $dataLabel }}
            </div>

            <form id="journey-form" class="journey-form" novalidate>
                <div class="journey-endpoints" role="group" aria-label="Journey endpoints">
                    <div class="journey-endpoint journey-endpoint--origin">
                        <span class="journey-endpoint__marker" aria-hidden="true">A</span>
                        <div class="field">
                            <label for="origin-input">Starting point</label>
                    <div class="input-with-action">
                        <input type="search" id="origin-input" name="origin_input" list="landmark-options"
                               placeholder="Search a landmark, terminal or barangay" autocomplete="off"
                               aria-describedby="origin-help">
                        <button type="button" class="btn btn-outline btn-small" id="use-location">
                            Use my location
                        </button>
                    </div>
                    <input type="hidden" id="origin-id" name="origin_id">
                    <input type="hidden" id="origin-lat" name="origin_lat">
                    <input type="hidden" id="origin-lng" name="origin_lng">
                    <p class="field-help" id="origin-help">
                        GPS permission is requested only when you press “Use my location”.
                        Or pin any spot along the road; the planner will point you to the nearest loading point
                        where vehicles pick up passengers.
                    </p>
                    <button type="button" class="btn btn-ghost btn-small" id="pin-location">
                        Pin a spot on the map
                    </button>
                        </div>
                    </div>

                <button class="swap-endpoints" type="button" id="swap-endpoints"
                        aria-label="Swap starting point and destination" title="Swap starting point and destination">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <path d="M7 4v14m0 0-3-3m3 3 3-3M17 20V6m0 0-3 3m3-3 3 3" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <span>Swap</span>
                </button>

                <div class="journey-endpoint journey-endpoint--destination">
                    <span class="journey-endpoint__marker journey-endpoint__marker--dest" aria-hidden="true">B</span>
                    <div class="field">
                        <label for="destination-input">Destination</label>
                    <input type="search" id="destination-input" name="destination_input" list="landmark-options"
                           placeholder="Where are you going?" autocomplete="off" aria-describedby="destination-help">
                    <input type="hidden" id="destination-id" name="destination_id">
                    <input type="hidden" id="destination-lat" name="destination_lat">
                    <input type="hidden" id="destination-lng" name="destination_lng">
                    <p class="field-help" id="destination-help">
                        Pick a landmark, or pin where you are going; the planner drops you at the nearest unloading point
                        and says how far to walk.
                    </p>
                    <button type="button" class="btn btn-ghost btn-small" id="pin-destination">
                        Pin my destination on the map
                    </button>
                    </div>
                </div>
                </div>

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
                Choose a starting point and destination to plan a journey.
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
            <div class="map-overlay map-overlay--controls">
                <button type="button" class="map-button" id="map-recenter" title="Recenter on Tacloban City">⌖</button>
                <button type="button" class="map-button" id="map-fit" title="Fit the shown journey">⤢</button>
                <button type="button" class="map-button" id="map-clear" title="Clear map">✕</button>
            </div>
            <details class="map-overlay map-overlay--legend" id="map-legend" open>
                <summary>Map legend</summary>
                <ul>
                    <li><span class="swatch swatch--route"></span> Route line</li>
                    <li><span class="swatch swatch--walk"></span> Walking segment</li>
                    <li><span class="swatch swatch--transfer"></span> Transfer point</li>
                    <li><span class="swatch swatch--marker">A</span> Origin</li>
                    <li><span class="swatch swatch--marker swatch--marker--dest">B</span> Destination</li>
                    <li><span class="swatch swatch--loading"></span> Loading / unloading point</li>
                </ul>
                <fieldset class="legend-toggles">
                    <legend>Show layers</legend>
                    <label><input type="checkbox" data-layer="routes" checked> Routes</label>
                    <label><input type="checkbox" data-layer="stops" checked> Stops</label>
                    <label><input type="checkbox" data-layer="walking" checked> Walking</label>
                </fieldset>
            </details>
        </section>
    </main>

    <datalist id="landmark-options"></datalist>

    <script type="application/json" id="planner-config">
        {!! json_encode([
            'landmarks' => $landmarks,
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
    <script src="{{ asset('js/map.js') }}"></script>
    <script src="{{ asset('js/fare-display.js') }}"></script>
    <script src="{{ asset('js/journey-instructions.js') }}"></script>
    <script src="{{ asset('js/destination-search.js') }}"></script>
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
