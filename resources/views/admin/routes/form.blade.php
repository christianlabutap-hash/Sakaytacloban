{{--
    Route details and verification (edit only).

    $route is the existing record. The route code is read-only (generated on
    creation) and a loop route no longer has origin/destination or description
    fields. Directions, availability and publication live here; the map path
    itself is edited in the map editor.
--}}
@extends('layouts.admin')

@php
    $variants = $variants ?? [];
    $adminUser = auth()->user();
    $canPublish = (bool) $adminUser?->canPublish();
@endphp

@section('title', 'Edit route '.$route['code'])
@section('heading', 'Route '.$route['code'].' · '.$route['name'])
@section('subheading', 'Details, mapped loops and publication status.')

@section('actions')
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">Back to route management</a>
    <a class="btn btn-primary btn-small" href="{{ route('admin.routes.editor', $route['id']) }}">Edit map path</a>
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.export', $route['id']) }}">Export GeoJSON</a>
@endsection

@section('content')
    <div class="split">
        <section class="panel">
            <h2>Route information</h2>
            <p class="record-meta" style="margin-top: 0;">
                Route code <strong>{{ $route['code'] }}</strong> is generated automatically and cannot be changed.
                @if (($route['route_type'] ?? null) === 'loop')
                    · Loop route
                @endif
            </p>

            <form method="POST" action="{{ route('admin.routes.update', $route['id']) }}">
                @csrf
                @method('PUT')

                <div class="form-grid">
                    <div class="field field--full">
                        <label for="name">Route name</label>
                        <input type="text" id="name" name="name" maxlength="150"
                               value="{{ old('name', $route['name'] ?? '') }}" placeholder="e.g. Downtown loop">
                    </div>

                    <div class="field">
                        <label for="vehicle_type">Vehicle type</label>
                        <select id="vehicle_type" name="vehicle_type" required>
                            @foreach (['jeepney' => 'Jeepney', 'multicab' => 'Multicab'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('vehicle_type', $route['vehicle_type'] ?? 'jeepney') === $value)>
                                    {{ $label }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field">
                        <label for="fare_reference">Fare reference</label>
                        <select id="fare_reference" name="fare_reference">
                            <option value="">No fare reference</option>
                            @foreach ($fares as $fare)
                                <option value="{{ $fare['id'] }}"
                                    @selected(old('fare_reference', $route['fare_reference'] ?? '') === $fare['id'])>
                                    {{ $fare['label'] ?? $fare['id'] }} · {{ ucfirst($fare['vehicle_type'] ?? '') }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field field--full">
                        <label for="signage">Route signage (verified only)</label>
                        <input type="text" id="signage" name="signage" maxlength="150"
                               value="{{ old('signage', $route['signage'] ?? '') }}"
                               placeholder="Leave blank unless the signboard was verified in the field">
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Save route details</button>
                    <a class="btn btn-ghost" href="{{ route('admin.routes.index') }}">Cancel</a>
                </div>
            </form>
        </section>

        <section class="panel">
            <h2>Verification and publication</h2>

            <p style="font-size: .86rem;">
                Current status:
                <span class="badge badge--{{ $route['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $route['status'] ?? 'draft') }}</span>
                @if (! empty($route['verified_at']))
                    <span class="record-meta"> · verified {{ $route['verified_at'] }} by {{ $route['verified_by'] }}</span>
                @endif
            </p>

            @if ($canPublish)
                <form method="POST" action="{{ route('admin.routes.status', $route['id']) }}">
                    @csrf

                    <div class="field">
                        <label for="status">New status</label>
                        <select id="status" name="status" required>
                            @foreach ($statuses as $status)
                                <option value="{{ $status }}" @selected(($route['status'] ?? 'draft') === $status)>
                                    {{ ucfirst(str_replace('_', ' ', $status)) }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field">
                        <label for="approval_authority">Approval type</label>
                        <select id="approval_authority" name="approval_authority">
                            <option value="tomeco_local">Local traffic management (TOMECO)</option>
                            <option value="ltfrb">Also requires LTFRB Regional Office VIII approval</option>
                        </select>
                        <p class="field-help">
                            TOMECO cannot approve changes that legally require LTFRB authorization. Selecting the
                            LTFRB option records that the change still needs that approval.
                        </p>
                    </div>

                    <div class="field">
                        <label for="approval_reference">Approval reference</label>
                        <input type="text" id="approval_reference" name="approval_reference" maxlength="120"
                               value="{{ $route['approval_reference'] ?? '' }}">
                    </div>

                    <div class="field">
                        <label for="effective_date">Effective date</label>
                        <input type="date" id="effective_date" name="effective_date"
                               value="{{ $route['effective_date'] ?? '' }}">
                    </div>

                    <button type="submit" class="btn btn-primary">Update status</button>
                </form>
            @else
                <p class="muted" style="font-size: .86rem;">
                    Your role can edit and map routes but cannot verify or publish them.
                    An administrator or TOMECO publisher must complete this step.
                </p>
            @endif

            <h3 class="subheading">Import GeoJSON</h3>
            <form method="POST" action="{{ route('admin.routes.import', $route['id']) }}" enctype="multipart/form-data">
                @csrf
                <div class="field">
                    <label for="import_direction">Attach to direction</label>
                    <select id="import_direction" name="direction" required>
                        <option value="outbound">Outbound</option>
                        <option value="return">Return</option>
                    </select>
                </div>
                <div class="field">
                    <label for="file">GeoJSON file</label>
                    <input type="file" id="file" name="file" accept=".json,.geojson,application/geo+json" required>
                    <p class="field-help">Imported geometry becomes a draft path and still needs review.</p>
                </div>
                <button type="submit" class="btn btn-ghost btn-small">Import geometry</button>
            </form>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2>Mapped directions</h2>
            <a class="btn btn-ghost btn-small" href="{{ route('admin.schedules.index') }}">Route schedules</a>
        </div>

        @if ($variants === [])
            <p class="muted" style="font-size: .86rem;">
                No direction is mapped yet. Open the map editor to draw the loop.
            </p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Variant</th>
                            <th>Direction</th>
                            <th>Path</th>
                            <th>Schedule</th>
                            <th>Stops</th>
                            <th>In service now</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($variants as $variant)
                            <tr>
                                <td><code>{{ $variant['id'] }}</code></td>
                                <td>{{ ucfirst($variant['direction'] ?? '') }}</td>
                                <td>
                                    @if (count($variant['_coordinates'] ?? []) >= 2)
                                        <span class="badge badge--published">Drawn</span>
                                        <div class="record-meta">{{ count($variant['_coordinates']) }} points</div>
                                    @else
                                        <span class="badge badge--draft">Not drawn</span>
                                    @endif
                                </td>
                                <td>
                                    {{ $variant['_schedule']['name'] ?? 'Service window' }}
                                    @if (! empty($variant['_schedule']))
                                        <div class="record-meta">
                                            {{ $variant['_schedule']['start_time'] }}–{{ $variant['_schedule']['end_time'] }}
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    {{ count($variant['stops'] ?? []) }}
                                    <div class="record-meta">ordered landmarks</div>
                                </td>
                                <td>
                                    <span class="badge {{ ! empty($variant['_available_now']) ? 'badge--published' : 'badge--draft' }}">
                                        {{ ! empty($variant['_available_now']) ? 'Yes' : 'No' }}
                                    </span>
                                </td>
                                <td>
                                    <a class="btn btn-ghost btn-small"
                                       href="{{ route('admin.routes.editor', ['route' => $route['id'], 'variant' => $variant['id']]) }}">
                                        Edit path
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="muted" style="font-size: .8rem; margin-top: .8rem;">
            Each direction keeps its own geometry, stops and schedule. Loop routes are drawn as one continuous path;
            return paths are only added when the vehicle uses different roads.
        </p>
    </section>
@endsection
