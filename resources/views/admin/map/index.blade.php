{{--
    Map route overview (GET /admin/map).

    Vehicle-type filter over all routes. Each row summarises outbound and
    return directions with variant ids and stored point counts, so personnel
    can jump to the editor for routes that still need a drawn path.
--}}
@extends('layouts.admin')

@section('title', 'Map routes')
@section('heading', 'Map vehicle routes')
@section('subheading', 'Choose a vehicle type, then draw the outbound and return roads each service actually uses.')

@section('actions')
    <a class="btn btn-primary btn-small" href="{{ route('admin.routes.create') }}">New route</a>
    <a class="btn btn-ghost btn-small" href="{{ route('admin.schedules.index') }}">Schedules</a>
@endsection

@section('content')
    <section class="panel">
        <div class="panel-head">
            <h2>Vehicle type</h2>
            <span class="badge">{{ $now->format('D g:i A') }} · {{ config('sakay.timezone') }}</span>
        </div>

        <div style="display: flex; gap: .5rem; flex-wrap: wrap;">
            @foreach (['all' => 'All vehicles', 'jeepney' => 'Jeepneys', 'multicab' => 'Multicabs'] as $value => $label)
                <a class="btn btn-small {{ $vehicle === $value ? 'btn-primary' : 'btn-ghost' }}"
                   href="{{ route('admin.map.index', ['vehicle' => $value]) }}">{{ $label }}</a>
            @endforeach
        </div>

        <p class="muted" style="font-size: .84rem; margin: .8rem 0 0;">
            A direction can be mapped only after it exists. Use “Add direction” to create the outbound or
            return variant, then draw its path. A variant without a saved path is never shown to commuters.
        </p>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>{{ $vehicle === 'all' ? 'All routes' : (($vehicleLabels[$vehicle] ?? 'Vehicle').' routes') }}</h2>
            <span class="badge">{{ count($rows) }} route{{ count($rows) === 1 ? '' : 's' }}</span>
        </div>

        @if ($rows === [])
            <p class="muted">
                No route exists for this vehicle type yet. Create a route first, then add a schedule and map its directions.
            </p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Route</th>
                            <th>Vehicle</th>
                            <th>Path</th>
                            <th>Outbound</th>
                            <th>Return</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($route = $row['route'])
                            <tr>
                                <td>
                                    <strong>{{ $route['code'] }}</strong> {{ $route['name'] }}
                                    <div class="record-meta">
                                        {{ $landmarkNames[$route['origin_landmark_id'] ?? ''] ?? '?' }}
                                        →
                                        {{ $landmarkNames[$route['destination_landmark_id'] ?? ''] ?? '?' }}
                                        · {{ $row['variant_count'] }} variant{{ $row['variant_count'] === 1 ? '' : 's' }}
                                    </div>
                                </td>
                                <td>{{ $vehicleLabels[$route['vehicle_type'] ?? ''] ?? ucfirst($route['vehicle_type'] ?? '') }}</td>
                                <td>
                                    @if ($row['directions']['outbound']['mapped'] && $row['directions']['return']['mapped'])
                                        <span class="badge badge--published">Both directions</span>
                                    @elseif ($row['directions']['outbound']['mapped'] || $row['directions']['return']['mapped'])
                                        <span class="badge badge--for_review">One direction</span>
                                    @else
                                        <span class="badge badge--draft">Not mapped</span>
                                    @endif
                                </td>
                                @foreach (['outbound', 'return'] as $direction)
                                    <td>
                                        @if ($row['directions'][$direction]['mapped'])
                                            <span class="badge badge--published">Mapped</span>
                                            <div class="record-meta">
                                                {{ $row['directions'][$direction]['point_count'] }} points
                                                · {{ count($row['directions'][$direction]['variant_ids']) }} variant
                                            </div>
                                        @else
                                            <span class="badge badge--draft">No path</span>
                                            <div class="record-meta">
                                                @if ($row['schedule_count'] === 0)
                                                    needs a schedule
                                                @else
                                                    <a href="{{ route('admin.routes.editor', $route['id']) }}">Add direction</a>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                @endforeach
                                <td>
                                    <span class="badge badge--{{ $route['status'] ?? 'draft' }}">
                                        {{ str_replace('_', ' ', $route['status'] ?? 'draft') }}
                                    </span>
                                </td>
                                <td style="white-space: nowrap;">
                                    @php($firstVariant = $row['directions']['outbound']['variant_ids'][0] ?? $row['directions']['return']['variant_ids'][0] ?? null)
                                    <a class="btn btn-primary btn-small"
                                       href="{{ route('admin.routes.editor', array_filter(['route' => $route['id'], 'variant' => $firstVariant])) }}">
                                        Open map editor
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="panel">
        <h2>How route mapping works</h2>
        <ol class="check-list" style="margin-bottom: 0;">
            <li>Create the route record with its vehicle type, origin and destination.</li>
            <li>Add a schedule window, because a variant belongs to one operating window.</li>
            <li>Add the outbound and return directions from the map editor, then draw each road path.</li>
            <li>Save the draft, add boarding and drop-off points, and set the variant status.</li>
            <li>A publisher verifies and publishes the route. Only then can commuters see it.</li>
        </ol>
    </section>
@endsection
