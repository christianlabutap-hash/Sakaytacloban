{{--
    Route master form, shared by create and edit.

    $route is null when creating; $isEdit distinguishes the two modes. On edit
    the page also lists variants with their schedules and live availability and
    links to the map editor. Status changes are handled by a separate form so
    only permitted roles can publish.
--}}
@extends('layouts.admin')

@php
    $isEdit = $route !== null;
    $variants = $variants ?? [];
    $adminUser = auth()->user();
    $canPublish = (bool) $adminUser?->canPublish();
    $landmarkNames = [];
    foreach ($landmarks as $landmark) {
        $landmarkNames[$landmark['id']] = $landmark['name'];
    }
@endphp

@section('title', $isEdit ? 'Edit route '.$route['code'] : 'New route')
@section('heading', $isEdit ? 'Route '.$route['code'].' · '.$route['name'] : 'New route')
@section('subheading', $isEdit ? 'Details, directions and publication status.' : 'Create the route record first, then map its paths.')

@section('actions')
    <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">Back to routes</a>
    @if ($isEdit)
        <a class="btn btn-primary btn-small" href="{{ route('admin.routes.editor', $route['id']) }}">Open map editor</a>
        <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.export', $route['id']) }}">Export GeoJSON</a>
    @endif
@endsection

@section('content')
    <section class="panel">
        <h2>Route information</h2>

        <form method="POST"
              action="{{ $isEdit ? route('admin.routes.update', $route['id']) : route('admin.routes.store') }}">
            @csrf
            @if ($isEdit)
                @method('PUT')
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="code">Route code</label>
                    <input type="text" id="code" name="code" maxlength="12" required
                           value="{{ old('code', $route['code'] ?? '') }}" placeholder="e.g. J01">
                    <p class="field-help">Unique code shown to commuters. Letters, numbers and hyphens.</p>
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

                <div class="field field--full">
                    <label for="name">Route name</label>
                    <input type="text" id="name" name="name" maxlength="150" required
                           value="{{ old('name', $route['name'] ?? '') }}" placeholder="e.g. Downtown – Marasbaras">
                </div>

                <div class="field">
                    <label for="origin_landmark_id">Origin</label>
                    <select id="origin_landmark_id" name="origin_landmark_id" required>
                        @foreach ($landmarks as $landmark)
                            <option value="{{ $landmark['id'] }}"
                                @selected(old('origin_landmark_id', $route['origin_landmark_id'] ?? '') === $landmark['id'])>
                                {{ $landmark['name'] }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="destination_landmark_id">Destination</label>
                    <select id="destination_landmark_id" name="destination_landmark_id" required>
                        @foreach ($landmarks as $landmark)
                            <option value="{{ $landmark['id'] }}"
                                @selected(old('destination_landmark_id', $route['destination_landmark_id'] ?? '') === $landmark['id'])>
                                {{ $landmark['name'] }}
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
                                {{ $fare['label'] ?? $fare['id'] }} ·
                                {{ ucfirst($fare['vehicle_type'] ?? '') }}
                                ({{ $fare['verified'] ?? false ? 'verified' : 'sample' }})
                            </option>
                        @endforeach
                    </select>
                </div>

                @unless ($isEdit)
                    <div class="field">
                        <label for="status">Initial status</label>
                        <select id="status" name="status">
                            <option value="draft" @selected(old('status') === 'draft')>Draft</option>
                            <option value="for_review" @selected(old('status') === 'for_review')>For review</option>
                        </select>
                    </div>
                @endunless

                <div class="field field--full">
                    <label for="signage">Route signage (verified only)</label>
                    <input type="text" id="signage" name="signage" maxlength="150"
                           value="{{ old('signage', $route['signage'] ?? '') }}"
                           placeholder="Leave blank unless the signboard was verified in the field">
                </div>

                <div class="field field--full">
                    <label for="description">Route description</label>
                    <textarea id="description" name="description" maxlength="1000"
                              placeholder="Describe the corridor, notable stops and any verified notes.">{{ old('description', $route['description'] ?? '') }}</textarea>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">{{ $isEdit ? 'Save route details' : 'Create route' }}</button>
                <a class="btn btn-ghost" href="{{ route('admin.routes.index') }}">Cancel</a>
            </div>
        </form>
    </section>

    @if ($isEdit)
        <div class="split">
            <section class="panel">
                <div class="panel-head">
                    <h2>Directions and variants</h2>
                    <a class="btn btn-ghost btn-small" href="{{ route('admin.schedules.index') }}">Schedules</a>
                </div>

                @if ($variants === [])
                    <p class="muted" style="font-size: .86rem;">
                        No variant is linked yet. Draw the outbound path in the map editor to create the first one.
                    </p>
                @else
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Variant</th>
                                    <th>Direction</th>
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
                                            {{ $variant['_schedule']['name'] ?? 'Missing schedule' }}
                                            @if (! empty($variant['_schedule']))
                                                <div class="record-meta">
                                                    {{ $variant['_schedule']['start_time'] }}–{{ $variant['_schedule']['end_time'] }}
                                                </div>
                                            @endif
                                        </td>
                                        <td>
                                            {{ count($variant['stops'] ?? []) }}
                                            <div class="record-meta">
                                                {{ collect($variant['stops'] ?? [])->map(fn ($id) => $landmarkNames[$id] ?? $id)->take(3)->join(', ') }}
                                            </div>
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
                    Each direction keeps its own geometry, stops and schedule. Outbound paths are never mirrored
                    automatically because one-way roads and loading zones differ.
                </p>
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
    @endif
@endsection
