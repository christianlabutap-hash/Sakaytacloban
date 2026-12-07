{{--
    Route map editor (GET /admin/routes/{route}/editor).

    Receives $route, $variants, $selected, $geometry, $coordinates,
    $geometries, $landmarks, $stopLandmarks, $boardingPoints,
    $dropoffPoints, $duplicateSource, $routeSchedules, $variantStatuses,
    $canPublish, $snapping and $timezone. Personnel pick a direction, draw or
    snap its path, order its stops and place points; public/js/admin-route-editor.js
    drives the Leaflet canvas and submits hidden fields to the controller.
--}}
@extends('layouts.admin')

@php
    $selectedStops = $selected['stops'] ?? [];
    $selectedSchedule = $selected ? collect($routeSchedules)->firstWhere('id', $selected['schedule_id']) : null;
    $directionLabels = ['outbound' => 'Outbound', 'return' => 'Return'];
    $landmarkNames = [];
    foreach ($landmarks as $landmark) {
        $landmarkNames[$landmark['id']] = $landmark['name'];
    }
@endphp

@section('title', 'Map editor · '.$route['code'])
@section('heading', 'Map editor · '.$route['code'].' '.$route['name'])
@section('subheading', 'Draw the roads this '.$route['vehicle_type'].' service actually uses, direction by direction.')

@section('actions')
    <a class="btn btn-ghost btn-small" href="{{ route('admin.map.index', ['vehicle' => $route['vehicle_type'] ?? 'all']) }}">All mapped routes</a>
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.edit', $route['id']) }}">Route details</a>
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.export', $route['id']) }}">Export GeoJSON</a>
@endsection

@push('styles')
    <link rel="stylesheet" href="https://unpkg.com/@geoman-io/leaflet-geoman-free@2.17.0/dist/leaflet-geoman.css">
@endpush

@section('content')
    <div class="editor-layout">
        <aside class="editor-panel">
            <h2 style="font-size: 1rem;">Directions</h2>

            @if ($selected !== null)
                <form method="POST"
                      action="{{ route('admin.routes.variants.duplicate', ['route' => $route['id'], 'variant' => $selected['id']]) }}"
                      style="margin-bottom: .8rem;"
                      onsubmit="return confirm('Create the opposite direction from this path? The path and stop order will be reversed. Check one-way roads after saving.');">
                    @csrf
                    <input type="hidden" name="reverse" value="1">
                    <input type="hidden" name="direction" value="{{ ($selected['direction'] ?? 'outbound') === 'outbound' ? 'return' : 'outbound' }}">
                    <input type="hidden" name="schedule_id" value="{{ $selected['schedule_id'] ?? '' }}">
                    <input type="hidden" name="status" value="draft">
                    <input type="hidden" name="copy_stops" value="1">
                    <button type="submit" class="btn btn-ghost btn-small btn-block">
                        Create reverse direction
                    </button>
                    <p class="field-help" style="margin: .3rem 0 0;">
                        Same schedule window automatically. Check any one-way road or one-way
                        loading area before publishing.
                    </p>
                </form>
            @endif

            @if ($variants === [])
                <p class="record-meta" style="margin-top: 0;">
                    This route has no direction yet. Add the outbound or return direction below, then draw its path.
                </p>
            @else
                <ul class="variant-list">
                    @foreach ($variants as $variant)
                        <li>
                            <a href="{{ route('admin.routes.editor', ['route' => $route['id'], 'variant' => $variant['id']]) }}"
                               class="{{ $variant['id'] === ($selected['id'] ?? null) ? 'is-active' : '' }}">
                                <span>
                                    {{ $directionLabels[$variant['direction'] ?? ''] ?? ucfirst($variant['direction'] ?? '') }}
                                    <small style="display: block; opacity: .7;">{{ $variant['status'] ?? 'draft' }}</small>
                                </span>
                                <small>{{ $variant['id'] }}</small>
                            </a>
                            <a class="variant-duplicate"
                               href="{{ route('admin.routes.editor', ['route' => $route['id'], 'variant' => $variant['id'], 'duplicate' => $variant['id']]) }}"
                               title="Create a new direction starting from this path">Duplicate</a>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($duplicateSource)
                <section class="duplicate-panel" aria-label="Duplicate direction">
                    <div class="panel-head">
                        <h2 style="font-size: .95rem; margin: 0;">Duplicate a direction</h2>
                        <a href="{{ route('admin.routes.editor', ['route' => $route['id'], 'variant' => $duplicateSource['id']]) }}">Cancel</a>
                    </div>

                    <p class="record-meta" style="margin: .35rem 0 .7rem;">
                        Copies the stored path and stop order from <code>{{ $duplicateSource['id'] }}</code>
                        into a new, independent direction. The path is not reversed automatically and the
                        copy starts as {{ $duplicateSource['direction'] === 'outbound' ? 'return' : 'outbound' }} by default.
                    </p>

                    <form method="POST"
                          action="{{ route('admin.routes.variants.duplicate', ['route' => $route['id'], 'variant' => $duplicateSource['id']]) }}">
                        @csrf

                        <div class="field">
                            <label for="duplicate_direction">New direction</label>
                            <select id="duplicate_direction" name="direction" required>
                                @foreach ($directionLabels as $value => $label)
                                    <option value="{{ $value }}"
                                        @selected($value === (($duplicateSource['direction'] ?? 'outbound') === 'outbound' ? 'return' : 'outbound'))>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label for="duplicate_schedule">Schedule window</label>
                            <select id="duplicate_schedule" name="schedule_id" required>
                                @foreach ($routeSchedules as $schedule)
                                    <option value="{{ $schedule['id'] }}"
                                        @selected($schedule['id'] === ($duplicateSource['schedule_id'] ?? null))>
                                        {{ $schedule['name'] }} ({{ $schedule['start_time'] }}–{{ $schedule['end_time'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label>Copy options</label>
                            <input type="hidden" name="copy_stops" value="0">
                            <label class="checkbox-list" style="display: flex; align-items: center; gap: .4rem;">
                                <input type="checkbox" name="copy_stops" value="1" checked>
                                Copy the stop order too
                            </label>
                            <input type="hidden" name="reverse" value="0">
                            <label class="checkbox-list" style="display: flex; align-items: center; gap: .4rem; margin-top: .4rem;">
                                <input type="checkbox" name="reverse" value="1">
                                Reverse the path and stop order for the opposite direction
                            </label>
                        </div>

                        <div class="field">
                            <label for="duplicate_status">New status</label>
                            <select id="duplicate_status" name="status">
                                @foreach ($variantStatuses as $status)
                                    <option value="{{ $status }}" @selected($status === 'draft')>
                                        {{ ucfirst(str_replace('_', ' ', $status)) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label for="duplicate_notes">Notes</label>
                            <input type="text" id="duplicate_notes" name="notes" maxlength="300"
                                   value="Copied from {{ $duplicateSource['id'] }}">
                        </div>

                        <button type="submit" class="btn btn-primary btn-small">Create duplicate direction</button>
                    </form>
                </section>
            @endif

            <details class="collapsible" style="margin-top: .8rem;">
                <summary>Add a direction</summary>

                @if ($routeSchedules === [])
                    <p class="record-meta" style="margin-top: 0;">
                        A direction must belong to an operating schedule. This route has none yet.
                        <a href="{{ route('admin.schedules.index') }}">Create a schedule window</a> first.
                    </p>
                @else
                    <form method="POST" action="{{ route('admin.routes.variants.store', $route['id']) }}">
                        @csrf

                        <div class="field">
                            <label for="new_direction">Direction</label>
                            <select id="new_direction" name="direction" required>
                                @foreach ($directionLabels as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label for="new_schedule">Schedule window</label>
                            <select id="new_schedule" name="schedule_id" required>
                                @foreach ($routeSchedules as $schedule)
                                    <option value="{{ $schedule['id'] }}">
                                        {{ $schedule['name'] }} ({{ $schedule['start_time'] }}–{{ $schedule['end_time'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label for="new_status">Initial status</label>
                            <select id="new_status" name="status">
                                @foreach ($variantStatuses as $status)
                                    <option value="{{ $status }}" @selected($status === 'draft')>
                                        {{ ucfirst(str_replace('_', ' ', $status)) }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="field-help">
                                @unless ($canPublish)
                                    Your role can save drafts and send them for review; a publisher must verify them.
                                @endunless
                                A direction without a drawn path is never offered to commuters.
                            </p>
                        </div>

                        <div class="field">
                            <label for="new_notes">Notes (optional)</label>
                            <input type="text" id="new_notes" name="notes" maxlength="300" placeholder="e.g. Morning service via Real Street">
                        </div>

                        <button type="submit" class="btn btn-primary btn-small">Add direction</button>
                    </form>
                @endif
            </details>

            @if ($selected === null)
                <div class="editor-status" role="status">
                    Add a direction to begin. Each direction keeps its own path, stops and schedule.
                </div>
            @else
                <p class="coordinate-count">
                    Current path: <strong id="coordinate-count">{{ count($coordinates) }}</strong> points
                    @if ($geometry)
                        · <code>{{ $geometry['id'] }}</code>
                    @endif
                </p>

                <p class="record-meta" style="margin-top: 0;">
                    {{ $directionLabels[$selected['direction'] ?? ''] ?? ucfirst($selected['direction'] ?? '') }}
                    · {{ $selectedSchedule['name'] ?? 'no schedule' }}
                    · status <strong>{{ $selected['status'] ?? 'draft' }}</strong>
                </p>

                <h2 style="font-size: 1rem; margin-top: 1rem;">Map layers</h2>
                <label class="checkbox-list" style="display: flex; gap: .45rem; align-items: center; margin-bottom: .55rem;">
                    <input type="checkbox" id="show-landmarks" checked>
                    Show all landmarks (click a dot to add or remove it as a stop)
                </label>

                <h2 style="font-size: 1rem; margin-top: 1rem;">Drawing tools</h2>
                <div style="display: grid; gap: .4rem;">
                    <button type="button" class="btn btn-primary btn-small" id="start-drawing">Draw path by clicking roads</button>
                    <button type="button" class="btn btn-ghost btn-small" id="finish-drawing" disabled>Finish drawing</button>
                    <button type="button" class="btn btn-ghost btn-small" id="edit-path">Drag points to adjust</button>
                    <button type="button" class="btn btn-ghost btn-small" id="undo-point">Undo last point</button>
                    <button type="button" class="btn btn-ghost btn-small" id="reset-path">Clear path</button>
                    <button type="button" class="btn btn-ghost btn-small" id="fit-path">Zoom to path</button>
                </div>

                <h2 style="font-size: 1rem; margin-top: 1.1rem;">Road snapping</h2>
                <p style="font-size: .8rem; color: var(--muted); margin-top: 0;">
                    {{ $snapping['message'] }}
                </p>

                @if ($snapping['available'])
                    <label class="checkbox-list" style="margin-bottom: .5rem;">
                        <span style="display: flex; gap: .4rem; align-items: center;">
                            <input type="checkbox" id="snapping-toggle">
                            Enable snapped suggestion
                        </span>
                    </label>
                    <button type="button" class="btn btn-ghost btn-small" id="request-snap">Suggest snapped path</button>
                    <div id="snap-actions" style="display: none; gap: .4rem; margin-top: .5rem;">
                        <button type="button" class="btn btn-primary btn-small" id="accept-snap">Accept suggestion</button>
                        <button type="button" class="btn btn-ghost btn-small" id="reject-snap">Reject</button>
                    </div>
                @else
                    <p class="record-meta">
                        Manual drawing remains fully available. Configure <code>OSRM_BASE_URL</code> to enable
                        optional snapping.
                    </p>
                @endif

                <div class="editor-status" id="editor-status" role="status" aria-live="polite">
                    Loaded {{ count($coordinates) }} stored points. Manual drawing is ready.
                </div>

                <h2 style="font-size: 1rem; margin-top: 1.1rem;">Stop order</h2>
                <p class="record-meta" style="margin-top: 0;">
                    Drag stops into the order the vehicle travels, or use the arrow buttons.
                    The planner only allows travel from an earlier stop to a later one.
                </p>

                <p class="record-meta" id="stop-order-empty" style="display: none;">
                    No stops selected yet. Add at least two below.
                </p>

                <ul class="stop-order-editor" id="stop-order-list" aria-label="Ordered stops"></ul>

                <div class="stop-picker">
                    <label class="visually-hidden" for="stop-picker">Add a stop</label>
                    <select id="stop-picker">
                        @foreach ($landmarks as $landmark)
                            <option value="{{ $landmark['id'] }}">{{ $landmark['name'] }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="btn btn-ghost btn-small" id="add-stop">Add stop</button>
                </div>

                <p class="field-help">
                    The order is saved with the direction and drives boarding and drop-off instructions.
                </p>

                <h2 style="font-size: 1rem; margin-top: 1.1rem;">Boarding and drop-off points</h2>
                <p class="record-meta" style="margin-top: 0;">
                    Place a point by clicking the map at the exact waiting or unloading spot.
                    Points attach to a landmark this direction already serves.
                </p>

                @if ($stopLandmarks === [])
                    <p class="record-meta">
                        Check the stops above and save the path first. A point must belong to a stop of this direction.
                    </p>
                @else
                    <div style="display: flex; gap: .4rem; flex-wrap: wrap;">
                        <button type="button" class="btn btn-ghost btn-small" id="place-boarding">Place boarding point</button>
                        <button type="button" class="btn btn-ghost btn-small" id="place-dropoff">Place drop-off point</button>
                    </div>

                    <form method="POST" action="{{ route('admin.routes.points.store', $route['id']) }}" id="point-form"
                          style="display: none; margin-top: .7rem; border: 1px dashed var(--line); border-radius: 9px; padding: .7rem;">
                        @csrf
                        <input type="hidden" name="point_type" id="point-type">
                        <input type="hidden" name="direction" value="{{ $selected['direction'] }}">
                        <input type="hidden" name="lat" id="point-lat">
                        <input type="hidden" name="lng" id="point-lng">

                        <p class="record-meta" id="point-coordinates" style="margin-top: 0;"></p>

                        <div class="field">
                            <label for="point-landmark">Served landmark</label>
                            <select id="point-landmark" name="landmark_id" required>
                                @foreach ($stopLandmarks as $stopLandmark)
                                    <option value="{{ $stopLandmark['id'] }}">{{ $stopLandmark['name'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="field">
                            <label for="point-name">Point name</label>
                            <input type="text" id="point-name" name="name" maxlength="150" required
                                   placeholder="e.g. Curbside waiting shed">
                        </div>

                        <div class="field">
                            <label for="point-description">Description</label>
                            <textarea id="point-description" name="description" maxlength="500"
                                      placeholder="Landmark clue, side of the road, nearby stall"></textarea>
                        </div>

                        <div style="display: flex; gap: .4rem;">
                            <button type="submit" class="btn btn-primary btn-small">Save point</button>
                            <button type="button" class="btn btn-ghost btn-small" id="point-cancel">Cancel</button>
                        </div>
                    </form>

                    @if ($boardingPoints === [] && $dropoffPoints === [])
                        <p class="record-meta" style="margin-top: .7rem;">No points recorded for this direction yet.</p>
                    @else
                        <ul class="record-list" style="margin-top: .7rem;">
                            @foreach ([['items' => $boardingPoints, 'type' => 'boarding', 'label' => 'Boarding'], ['items' => $dropoffPoints, 'type' => 'dropoff', 'label' => 'Drop-off']] as $group)
                                @foreach ($group['items'] as $point)
                                    <li>
                                        <span>
                                            {{ $group['label'] }} · {{ $point['name'] }}
                                            <span class="record-meta">
                                                · {{ $landmarkNames[$point['landmark_id'] ?? ''] ?? ($point['landmark_id'] ?? '') }}
                                                @if (! empty($point['lat']))
                                                    · placed on map
                                                @endif
                                            </span>
                                        </span>
                                        <form method="POST"
                                              action="{{ route('admin.routes.points.destroy', ['route' => $route['id'], 'type' => $group['type'], 'point' => $point['id']]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-ghost btn-small">Remove</button>
                                        </form>
                                    </li>
                                @endforeach
                            @endforeach
                        </ul>
                    @endif
                @endif

                <form method="POST" action="{{ route('admin.routes.geometry', $route['id']) }}" id="geometry-form" style="margin-top: 1rem;">
                    @csrf
                    <input type="hidden" name="variant_id" value="{{ $selected['id'] }}">
                    <input type="hidden" name="direction" value="{{ $selected['direction'] }}">
                    <input type="hidden" name="coordinates" id="coordinates-input" value="">
                    <input type="hidden" name="stops_submitted" value="1">
                    <div id="stops-inputs"></div>

                    <div class="field">
                        <label for="geometry_id">Save path as</label>
                        <select id="geometry_id" name="geometry_id">
                            <option value="">New geometry record</option>
                            @foreach ($geometries as $geometryOption)
                                @if (($geometryOption['route_code'] ?? null) === ($route['code'] ?? null))
                                    <option value="{{ $geometryOption['id'] }}"
                                        @selected(($selected['geometry_id'] ?? null) === $geometryOption['id'])>
                                        Update {{ $geometryOption['id'] }}
                                    </option>
                                @endif
                            @endforeach
                        </select>
                        <p class="field-help">Choose the current record to replace its stored path.</p>
                    </div>

                    <div class="field">
                        <label for="variant_status">Variant status</label>
                        <select id="variant_status" name="status">
                            @foreach ($variantStatuses as $status)
                                <option value="{{ $status }}" @selected(($selected['status'] ?? 'draft') === $status)>
                                    {{ ucfirst(str_replace('_', ' ', $status)) }}
                                </option>
                            @endforeach
                        </select>
                        <p class="field-help">
                            @unless ($canPublish)
                                Your role can save drafts and send them for review. A publisher verifies and publishes.
                            @else
                                Publishing a variant still requires a published route and an active schedule before commuters see it.
                            @endunless
                        </p>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block">Save draft path</button>
                </form>

                <p class="record-meta" style="margin-top: .7rem;">
                    Saved paths are drafts until the variant and its route are verified and published.
                </p>
            @endif
        </aside>

        @if ($selected !== null)
            <div class="editor-map-wrap">
                <div id="editor-map"></div>
            </div>
        @else
            <section class="panel" style="margin: 0;">
                <h2>Start by adding a direction</h2>
                <p class="muted">
                    A {{ $route['vehicle_type'] }} route needs an outbound direction and usually a separate
                    return direction, because one-way roads and loading zones differ. Add one on the left, then
                    draw the path along the actual roads.
                </p>
                <ol class="check-list" style="margin-bottom: 0;">
                    <li>Add the outbound direction for an operating schedule.</li>
                    <li>Click along the roads the vehicle travels and save the draft path.</li>
                    <li>Select the landmarks served, in travel order.</li>
                    <li>Add the return direction and map it separately.</li>
                </ol>
            </section>
        @endif
    </div>

    @if ($selected !== null)
        <script type="application/json" id="editor-config">
            {!! json_encode([
                'routeId' => $route['id'],
                'routeCode' => $route['code'],
                'variantId' => $selected['id'],
                'initialCoordinates' => $coordinates,
                'snapUrl' => route('admin.snapping.match'),
                'csrf' => csrf_token(),
                'snappingEnabled' => $snapping['available'],
                'mapCenter' => ['lat' => 11.2404, 'lng' => 125.0030],
                'direction' => $selected['direction'],
                'initialStops' => array_values($selectedStops),
                'allLandmarks' => array_values(array_map(fn (array $landmark) => [
                    'id' => $landmark['id'],
                    'name' => $landmark['name'],
                    'barangay' => $landmark['barangay'] ?? '',
                    'lat' => (float) ($landmark['lat'] ?? 0),
                    'lng' => (float) ($landmark['lng'] ?? 0),
                ], $landmarks)),
                'stopLandmarks' => array_values(array_map(fn (array $landmark) => [
                    'id' => $landmark['id'],
                    'name' => $landmark['name'],
                    'lat' => (float) $landmark['lat'],
                    'lng' => (float) $landmark['lng'],
                ], $stopLandmarks)),
                'existingPoints' => array_values(array_merge(
                    array_map(fn (array $point) => $point + ['point_type' => 'boarding'], $boardingPoints),
                    array_map(fn (array $point) => $point + ['point_type' => 'dropoff'], $dropoffPoints)
                )),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
        </script>
    @endif
@endsection

@if ($selected !== null)
    @push('scripts')
        <script src="https://unpkg.com/@geoman-io/leaflet-geoman-free@2.17.0/dist/leaflet-geoman.js"></script>
        <script src="{{ asset('js/admin-route-editor.js') }}"></script>
    @endpush
@endif
