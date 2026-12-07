{{--
    Route management list (GET /admin/routes).

    Searchable table of route masters with vehicle type, origin/destination,
    status and outbound/return variant counts. Rows link to the edit form and
    map editor; create starts a draft.
--}}
@extends('layouts.admin')

@section('title', 'Routes')
@section('heading', 'Route management')
@section('subheading', 'Route master records, directions and verification status.')

@section('actions')
    <a class="btn btn-primary btn-small" href="{{ route('admin.routes.create') }}">New route</a>
@endsection

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.routes.index') }}" class="inline-form" style="margin-bottom: 1rem;">
            <div class="field">
                <label for="q">Search routes</label>
                <input type="search" id="q" name="q" value="{{ $search }}" placeholder="Code, name or description">
            </div>
            <button type="submit" class="btn btn-primary btn-small">Search</button>
            @if ($search !== '')
                <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">Clear</a>
            @endif
        </form>

        @if ($rows === [])
            <p class="muted">No route matches this view.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Route</th>
                            <th>Vehicle</th>
                            <th>Path</th>
                            <th>Variants</th>
                            <th>Status</th>
                            <th>Updated</th>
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
                                    @if (! empty($route['signage']))
                                        <div class="record-meta">Signage: {{ $route['signage'] }}</div>
                                    @endif
                                </td>
                                <td>{{ ucfirst($route['vehicle_type'] ?? '') }}</td>
                                <td>
                                    {{ $landmarkNames[$route['origin_landmark_id'] ?? ''] ?? '?' }}
                                    →
                                    {{ $landmarkNames[$route['destination_landmark_id'] ?? ''] ?? '?' }}
                                </td>
                                <td>
                                    {{ $row['variant_count'] }}
                                    <span class="record-meta">({{ $row['outbound_count'] }} out / {{ $row['return_count'] }} return)</span>
                                </td>
                                <td><span class="badge badge--{{ $route['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $route['status'] ?? 'draft') }}</span></td>
                                <td>{{ $route['last_updated'] ?? '—' }}</td>
                                <td style="white-space: nowrap;">
                                    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.edit', $route['id']) }}">Open</a>
                                    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.editor', $route['id']) }}">Map</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
