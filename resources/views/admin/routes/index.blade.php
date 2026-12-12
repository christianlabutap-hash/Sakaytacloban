{{--
    Unified Route Management (GET /admin/routes).

    One page for the route list, automatic codes and map preview. Creating a
    route opens the map drawing screen; editing opens the map path editor.
    The old "Map routes" page redirects here.
--}}
@extends('layouts.admin')

@section('title', 'Route management')
@section('heading', 'Route management')
@section('subheading', 'Loop routes, automatic route codes and the roads each jeepney or multicab travels.')

@section('actions')
    <a class="btn btn-primary btn-small" href="{{ route('admin.routes.create') }}">Draw new route</a>
    <a class="btn btn-ghost btn-small" href="{{ route('admin.schedules.index') }}">Route schedules</a>
@endsection

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.routes.index') }}" class="inline-form route-filter-form">
            <div class="field">
                <label for="q">Search routes</label>
                <input type="search" id="q" name="q" value="{{ $search }}" placeholder="Code, name or signage">
            </div>
            <div class="field">
                <label for="vehicle">Vehicle</label>
                <select id="vehicle" name="vehicle">
                    @foreach (['all' => 'All vehicles', 'jeepney' => 'Jeepneys', 'multicab' => 'Multicabs'] as $value => $label)
                        <option value="{{ $value }}" @selected($vehicle === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-primary btn-small">Filter</button>
            @if ($search !== '' || $vehicle !== 'all')
                <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">Clear</a>
            @endif
        </form>

        <div class="route-management-grid">
            <div class="route-management-list">
                <div class="panel-head">
                    <h2>{{ count($rows) }} route{{ count($rows) === 1 ? '' : 's' }}</h2>
                    <span class="record-meta">
                        Next codes: <strong>{{ $nextCodes['jeepney'] }}</strong> ·
                        <strong>{{ $nextCodes['multicab'] }}</strong>
                    </span>
                </div>

                @if ($rows === [])
                    <p class="muted">
                        No route matches this view. Use <strong>Draw new route</strong> to select a vehicle type and
                        draw the loop on the map.
                    </p>
                @else
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Code</th>
                                    <th>Route</th>
                                    <th>Vehicle</th>
                                    <th>Path</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    @php($route = $row['route'])
                                    <tr>
                                        <td><strong>{{ $route['code'] }}</strong></td>
                                        <td>
                                            {{ $route['name'] }}
                                            <div class="record-meta">{{ $row['variant_count'] }} direction{{ $row['variant_count'] === 1 ? '' : 's' }}</div>
                                        </td>
                                        <td>{{ ucfirst($route['vehicle_type'] ?? '') }}</td>
                                        <td>
                                            @if ($row['mapped'])
                                                <span class="badge badge--published">Drawn loop</span>
                                                <div class="record-meta">{{ $row['path_points'] }} points</div>
                                            @else
                                                <span class="badge badge--draft">Not drawn</span>
                                            @endif
                                        </td>
                                        <td><span class="badge badge--{{ $route['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $route['status'] ?? 'draft') }}</span></td>
                                        <td style="white-space: nowrap;">
                                            <button type="button" class="btn btn-ghost btn-small"
                                                    data-preview-route="{{ $route['id'] }}"
                                                    data-preview-name="{{ $route['code'].' · '.$route['name'] }}">
                                                Preview
                                            </button>
                                            <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.editor', $route['id']) }}">Edit map</a>
                                            <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.edit', $route['id']) }}">Details</a>
                                            @if ($canPublish && ($route['status'] ?? '') !== 'archived')
                                                <form method="POST" action="{{ route('admin.routes.status', $route['id']) }}" style="display: inline;"
                                                      onsubmit="return confirm('Archive {{ $route['code'] }}? It will be hidden from commuters and can be restored later.');">
                                                    @csrf
                                                    <input type="hidden" name="status" value="archived">
                                                    <button type="submit" class="btn btn-ghost btn-small">Archive</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <aside class="route-management-map" aria-label="Route map preview">
                <div class="panel-head">
                    <h2 id="route-preview-title">Route preview</h2>
                    <span class="badge" id="route-preview-count">{{ count($mapRoutes) }} on map</span>
                </div>
                <div class="route-preview-canvas">
                    <div id="route-preview-map"></div>
                </div>
                <div class="map-legend" aria-label="Map legend">
                    <span><i class="legend-line legend-line--jeepney"></i> Jeepney loop</span>
                    <span><i class="legend-line legend-line--multicab"></i> Multicab loop</span>
                    <span><i class="legend-line legend-line--selected"></i> Selected route</span>
                    <span><i class="legend-dot"></i> Begin / end of loop</span>
                </div>
                <p class="record-meta" style="margin: .6rem 0 0;">
                    Select <strong>Preview</strong> on a route to highlight it. Routes without a drawn path cannot be previewed.
                </p>
            </aside>
        </div>
    </section>

    <script type="application/json" id="routes-map-config">
        {!! json_encode([
            'routes' => $mapRoutes,
            'center' => ['lat' => 11.2404, 'lng' => 125.0030],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-routes-map.js') }}"></script>
@endpush
