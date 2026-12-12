{{--
    Map-based temporary reroutes (GET /admin/reroutes).

    1. Select an existing route.
    2. The stored original path is drawn on the map.
    3. Draw the alternative roads, preview both lines and save.
    4. Activate, deactivate or end the reroute; the original route is never
       overwritten, so ending it restores normal service immediately.
--}}
@extends('layouts.admin')

@section('title', 'Reroute management')
@section('heading', 'Reroute management')
@section('subheading', 'Select a route, draw the alternative road path and activate it. The original route is always preserved.')

@section('actions')
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">Route management</a>
@endsection

@section('content')
    <div class="editor-layout reroute-layout">
        <aside class="editor-panel">
            <h2 style="font-size: 1rem; margin-top: 0;">{{ $editing ? 'Edit reroute' : 'New reroute' }}</h2>

            <form method="POST"
                  action="{{ $editing ? route('admin.reroutes.update', $editing['id']) : route('admin.reroutes.store') }}"
                  id="reroute-form">
                @csrf
                @if ($editing)
                    @method('PUT')
                @endif

                <input type="hidden" name="coordinates" id="reroute-coordinates" value="">
                @foreach ($editing['stops'] ?? [] as $stopId)
                    <input type="hidden" name="stops[]" value="{{ $stopId }}">
                @endforeach

                <div class="field">
                    <label for="route_id">Existing route</label>
                    <select id="route_id" name="route_id" required>
                        <option value="">Select a route…</option>
                        @foreach ($routes as $route)
                            <option value="{{ $route['id'] }}"
                                @selected(($editing['route_ids'][0] ?? $selectedRouteId) === $route['id'])>
                                {{ $route['code'] }} · {{ ucfirst($route['vehicle_type'] ?? '') }} · {{ $route['name'] }}
                            </option>
                        @endforeach
                    </select>
                    <p class="field-help">A reroute must belong to an existing route; no new route is created.</p>
                </div>

                <div class="field">
                    <label for="direction">Direction</label>
                    <select id="direction" name="direction" required>
                        <option value="outbound" @selected(($editing['direction'] ?? 'outbound') === 'outbound')>Outbound</option>
                        <option value="return" @selected(($editing['direction'] ?? '') === 'return')>Return</option>
                    </select>
                </div>

                <div class="field">
                    <label for="reason">Reason</label>
                    <input type="text" id="reason" name="reason" maxlength="300" required
                           value="{{ old('reason', $editing['reason'] ?? '') }}"
                           placeholder="e.g. Road works, public event, temporary closure">
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="start_at">Start</label>
                        <input type="datetime-local" id="start_at" name="start_at" required
                               value="{{ old('start_at', isset($editing['start_at']) ? str_replace(' ', 'T', $editing['start_at']) : $now->format('Y-m-d\TH:i')) }}">
                    </div>
                    <div class="field">
                        <label for="end_at">End</label>
                        <input type="datetime-local" id="end_at" name="end_at" required
                               value="{{ old('end_at', isset($editing['end_at']) ? str_replace(' ', 'T', $editing['end_at']) : $now->addDay()->format('Y-m-d\TH:i')) }}">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="authority">Approval authority</label>
                        <select id="authority" name="authority" required>
                            <option value="local_traffic_management" @selected(($editing['authority'] ?? 'local_traffic_management') === 'local_traffic_management')>
                                Local traffic management (TOMECO)
                            </option>
                            <option value="ltfrb" @selected(($editing['authority'] ?? '') === 'ltfrb')>
                                Also requires LTFRB approval
                            </option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="status">Status</label>
                        <select id="status" name="status" required>
                            @foreach ($statuses as $status)
                                <option value="{{ $status }}" @selected(($editing['status'] ?? 'draft') === $status)>
                                    {{ ucfirst(str_replace('_', ' ', $status)) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="field">
                    <label for="authorization_ref">Authorization reference</label>
                    <input type="text" id="authorization_ref" name="authorization_ref" maxlength="120"
                           value="{{ old('authorization_ref', $editing['authorization_ref'] ?? '') }}">
                </div>

                <h2 style="font-size: 1rem; margin-top: 1rem;">Draw the alternative path</h2>
                <div class="builder-tools">
                    <button type="button" class="btn btn-primary btn-small" id="reroute-start">Start drawing</button>
                    <button type="button" class="btn btn-ghost btn-small" id="reroute-undo" disabled>Undo point</button>
                    <button type="button" class="btn btn-ghost btn-small" id="reroute-clear" disabled>Clear</button>
                    <button type="button" class="btn btn-ghost btn-small" id="reroute-fit" disabled>Zoom</button>
                </div>

                <div class="editor-status" id="reroute-status" role="status" aria-live="polite">
                    Select a route to show its current path, then click along the alternative roads.
                </div>

                <div class="route-preview-summary">
                    <div><span>Alternative points</span><strong id="reroute-point-count">0</strong></div>
                    <div><span>Direction</span><strong id="reroute-direction-label">—</strong></div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary" id="reroute-save">Preview &amp; save reroute</button>
                    <a class="btn btn-ghost" href="{{ route('admin.reroutes.index') }}">Cancel</a>
                </div>
            </form>
        </aside>

        <div class="editor-map-wrap reroute-map">
            <div id="reroute-map"></div>
            <div class="map-legend map-legend--floating" aria-label="Map legend">
                <span><i class="legend-line legend-line--original"></i> Original route</span>
                <span><i class="legend-line legend-line--proposed"></i> Proposed reroute</span>
                <span><i class="legend-line legend-line--active"></i> Active reroute</span>
            </div>
        </div>
    </div>

    <section class="panel" style="margin-top: 1.1rem;">
        <div class="panel-head">
            <h2>Recorded reroutes</h2>
            <span class="badge">{{ $now->format('M j Y g:i A') }} now</span>
        </div>

        @if ($reroutes === [])
            <p class="muted">No temporary reroutes recorded.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Reason</th>
                            <th>Routes</th>
                            <th>Direction</th>
                            <th>Effective period</th>
                            <th>Status</th>
                            <th>Applying now</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reroutes as $reroute)
                            <tr>
                                <td>
                                    {{ $reroute['reason'] }}
                                    <div class="record-meta">{{ str_replace('_', ' ', $reroute['authority'] ?? '') }}</div>
                                </td>
                                <td>{{ collect($reroute['_route_codes'] ?? [])->join(', ') }}</td>
                                <td>{{ ucfirst($reroute['direction'] ?? '') }}</td>
                                <td>
                                    {{ $reroute['start_at'] }}
                                    <div class="record-meta">to {{ $reroute['end_at'] }}</div>
                                </td>
                                <td><span class="badge badge--{{ $reroute['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $reroute['status'] ?? 'draft') }}</span></td>
                                <td>
                                    <span class="badge {{ ! empty($reroute['_active']) ? 'badge--published' : 'badge--draft' }}">
                                        {{ ! empty($reroute['_active']) ? 'Yes' : 'No' }}
                                    </span>
                                </td>
                                <td style="white-space: nowrap;">
                                    <a class="btn btn-ghost btn-small"
                                       href="{{ route('admin.reroutes.index', ['reroute' => $reroute['id'], 'route_id' => $reroute['route_ids'][0] ?? null]) }}">
                                        Edit
                                    </a>

                                    @if (in_array($reroute['status'] ?? '', ['draft', 'for_review', 'approved', 'expired', 'cancelled'], true))
                                        <form method="POST" action="{{ route('admin.reroutes.status', $reroute['id']) }}" style="display: inline;">
                                            @csrf
                                            <input type="hidden" name="action" value="activate">
                                            <button type="submit" class="btn btn-primary btn-small">Activate</button>
                                        </form>
                                    @else
                                        <form method="POST" action="{{ route('admin.reroutes.status', $reroute['id']) }}" style="display: inline;">
                                            @csrf
                                            <input type="hidden" name="action" value="deactivate">
                                            <button type="submit" class="btn btn-ghost btn-small">Deactivate</button>
                                        </form>
                                    @endif

                                    <form method="POST" action="{{ route('admin.reroutes.status', $reroute['id']) }}" style="display: inline;"
                                          onsubmit="return confirm('End this reroute and restore the original route?');">
                                        @csrf
                                        <input type="hidden" name="action" value="restore">
                                        <button type="submit" class="btn btn-ghost btn-small">Restore original</button>
                                    </form>

                                    <form method="POST" action="{{ route('admin.reroutes.destroy', $reroute['id']) }}" style="display: inline;"
                                          onsubmit="return confirm('Delete this reroute record? The original route remains unchanged.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-ghost btn-small">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <script type="application/json" id="reroute-map-config">
        {!! json_encode([
            'routes' => $mapRoutes,
            'selectedRouteId' => $editing['route_ids'][0] ?? $selectedRouteId,
            'direction' => $editing['direction'] ?? 'outbound',
            'editingCoordinates' => $editing['_coordinates'] ?? [],
            'mapCenter' => ['lat' => 11.2404, 'lng' => 125.0030],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-reroute-map.js') }}"></script>
@endpush
