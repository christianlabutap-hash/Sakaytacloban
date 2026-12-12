{{--
    Map-based route creation (GET /admin/routes/create).

    The administrator chooses a vehicle type, draws one continuous loop along
    the roads, previews it and saves. The route code is generated on save;
    there is no origin/destination, description or manual code field.
--}}
@extends('layouts.admin')

@section('title', 'Draw a new route')
@section('heading', 'Draw a new route')
@section('subheading', 'Select a vehicle type, draw the complete loop along the roads, preview it, then save.')

@section('actions')
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">Cancel</a>
@endsection

@section('content')
    <div class="editor-layout route-builder-layout">
        <aside class="editor-panel">
            <h2 style="font-size: 1rem; margin-top: 0;">Route setup</h2>

            <form method="POST" action="{{ route('admin.routes.store') }}" id="route-create-form">
                @csrf
                <input type="hidden" name="coordinates" id="route-coordinates" value="">

                <div class="field">
                    <label for="vehicle_type">Vehicle type</label>
                    <select id="vehicle_type" name="vehicle_type" required>
                        <option value="jeepney" @selected(old('vehicle_type', 'jeepney') === 'jeepney')>Jeepney ({{ $nextCodes['jeepney'] }})</option>
                        <option value="multicab" @selected(old('vehicle_type') === 'multicab')>Multicab ({{ $nextCodes['multicab'] }})</option>
                    </select>
                    <p class="field-help">The route code is automatic and separate for each vehicle type.</p>
                </div>

                <div class="field">
                    <label for="name">Route name <span class="record-meta">(optional)</span></label>
                    <input type="text" id="name" name="name" maxlength="150" value="{{ old('name') }}"
                           placeholder="e.g. Downtown – Marasbaras loop">
                </div>

                <div class="field">
                    <label for="fare_reference">Fare reference</label>
                    <select id="fare_reference" name="fare_reference">
                        <option value="">No fare reference</option>
                        @foreach ($fares as $fare)
                            <option value="{{ $fare['id'] }}" @selected(old('fare_reference') === $fare['id'])>
                                {{ $fare['label'] ?? $fare['id'] }} · {{ ucfirst($fare['vehicle_type'] ?? '') }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="signage">Signage (optional)</label>
                    <input type="text" id="signage" name="signage" maxlength="150" value="{{ old('signage') }}"
                           placeholder="Destination board text, if verified">
                </div>

                <div class="field">
                    <label for="status">Initial status</label>
                    <select id="status" name="status">
                        <option value="draft" @selected(old('status', 'draft') === 'draft')>Draft</option>
                        <option value="for_review" @selected(old('status') === 'for_review')>For review</option>
                    </select>
                    <p class="field-help">A publisher verifies and publishes the route before commuters see it.</p>
                </div>

                <h2 style="font-size: 1rem; margin-top: 1rem;">Draw the loop</h2>
                <div class="builder-tools">
                    <button type="button" class="btn btn-primary btn-small" id="builder-start">Start drawing</button>
                    <button type="button" class="btn btn-ghost btn-small" id="builder-undo" disabled>Undo point</button>
                    <button type="button" class="btn btn-ghost btn-small" id="builder-close" disabled>Close loop</button>
                    <button type="button" class="btn btn-ghost btn-small" id="builder-clear" disabled>Clear</button>
                    <button type="button" class="btn btn-ghost btn-small" id="builder-fit" disabled>Zoom to route</button>
                </div>

                @if ($snapping['available'])
                    <button type="button" class="btn btn-ghost btn-small btn-block" id="builder-snap" style="margin-top: .5rem;">
                        Follow roads (snap drawn points)
                    </button>
                    <p class="field-help">{{ $snapping['message'] }}</p>
                @else
                    <p class="record-meta" style="margin-top: .6rem;">
                        Click closely along each road bend. Optional OSRM road snapping can be enabled by configuring
                        <code>OSRM_BASE_URL</code>; manual drawing always works.
                    </p>
                @endif

                <div class="editor-status" id="builder-status" role="status" aria-live="polite">
                    Click <strong>Start drawing</strong>, then click along the roads. Finish where the route loops back near its start.
                </div>

                <div class="route-preview-summary" id="builder-summary">
                    <div><span>Points</span><strong id="builder-point-count">0</strong></div>
                    <div><span>Length</span><strong id="builder-length">0 m</strong></div>
                    <div><span>Loop</span><strong id="builder-loop">Not closed</strong></div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary" id="builder-save">Preview &amp; save route</button>
                    <a class="btn btn-ghost" href="{{ route('admin.routes.index') }}">Cancel</a>
                </div>
            </form>
        </aside>

        <div class="editor-map-wrap route-builder-map">
            <div id="builder-map"></div>
            <div class="map-legend map-legend--floating" aria-label="Map legend">
                <span><i class="legend-line legend-line--new"></i> New loop</span>
                <span><i class="legend-arrow"></i> Direction of travel</span>
                <span><i class="legend-dot"></i> Start / end</span>
            </div>
        </div>
    </div>

    <script type="application/json" id="route-builder-config">
        {!! json_encode([
            'snapUrl' => route('admin.snapping.match'),
            'csrf' => csrf_token(),
            'snappingEnabled' => $snapping['available'],
            'mapCenter' => ['lat' => 11.2404, 'lng' => 125.0030],
            'loopCloseMetres' => 300,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-route-builder.js') }}"></script>
@endpush
