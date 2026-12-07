{{--
    Temporary reroutes (GET /admin/reroutes).

    Lists detours with route codes, direction, geometry and effective period,
    plus an "active now" flag computed by AdminRerouteController. Create/edit
    forms choose routes, an existing geometry, optional stops and the
    authorising body; only approved/published reroutes inside their period
    override a variant's normal path.
--}}
@extends('layouts.admin')

@section('title', 'Temporary reroutes')
@section('heading', 'Temporary rerouting')
@section('subheading', 'Approved reroutes override geometry and stops only inside their effective period, then stop applying automatically.')

@section('content')
    <section class="panel">
        <h2>Create a temporary reroute</h2>

        <form method="POST" action="{{ route('admin.reroutes.store') }}">
            @csrf

            <div class="form-grid">
                <div class="field field--full">
                    <label for="reason">Reason</label>
                    <input type="text" id="reason" name="reason" maxlength="300" required value="{{ old('reason') }}"
                           placeholder="e.g. Road works, public event, temporary closure">
                </div>

                <div class="field">
                    <label for="start_at">Start date and time</label>
                    <input type="datetime-local" id="start_at" name="start_at" required value="{{ old('start_at') }}">
                </div>

                <div class="field">
                    <label for="end_at">End date and time</label>
                    <input type="datetime-local" id="end_at" name="end_at" required value="{{ old('end_at') }}">
                </div>

                <div class="field">
                    <label for="direction">Direction</label>
                    <select id="direction" name="direction" required>
                        <option value="outbound" @selected(old('direction') === 'outbound')>Outbound</option>
                        <option value="return" @selected(old('direction') === 'return')>Return</option>
                    </select>
                </div>

                <div class="field">
                    <label for="geometry_id">Alternative geometry</label>
                    <select id="geometry_id" name="geometry_id" required>
                        @foreach ($geometries as $geometryOption)
                            <option value="{{ $geometryOption['id'] }}" @selected(old('geometry_id') === $geometryOption['id'])>
                                {{ $geometryOption['id'] }} ({{ $geometryOption['route_code'] ?? '?' }} {{ $geometryOption['direction'] ?? '' }})
                            </option>
                        @endforeach
                    </select>
                    <p class="field-help">Draw the alternative path in the map editor first, then select it here.</p>
                </div>

                <div class="field">
                    <label for="authorization_ref">Authorization reference</label>
                    <input type="text" id="authorization_ref" name="authorization_ref" maxlength="120"
                           value="{{ old('authorization_ref') }}">
                </div>

                <div class="field">
                    <label for="authority">Approval authority</label>
                    <select id="authority" name="authority" required>
                        <option value="local_traffic_management" @selected(old('authority') === 'local_traffic_management')>
                            Local traffic management (TOMECO)
                        </option>
                        <option value="ltfrb" @selected(old('authority') === 'ltfrb')>
                            Also requires LTFRB Regional Office VIII approval
                        </option>
                    </select>
                </div>

                <div class="field">
                    <label for="status">Status</label>
                    <select id="status" name="status" required>
                        @foreach ($statuses as $status)
                            <option value="{{ $status }}" @selected(old('status', 'draft') === $status)>
                                {{ ucfirst(str_replace('_', ' ', $status)) }}
                            </option>
                        @endforeach
                    </select>
                    <p class="field-help">Only approved or published reroutes are used by the planner.</p>
                </div>

                <div class="field field--full">
                    <label for="route_ids">Affected routes</label>
                    <select id="route_ids" name="route_ids[]" multiple required>
                        @foreach ($routes as $route)
                            <option value="{{ $route['id'] }}">{{ $route['code'] }} – {{ $route['name'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field field--full">
                    <label for="stops">Replacement stop order (optional)</label>
                    <select id="stops" name="stops[]" multiple>
                        @foreach ($landmarks as $landmark)
                            <option value="{{ $landmark['id'] }}">{{ $landmark['name'] }}</option>
                        @endforeach
                    </select>
                    <p class="field-help">Leave empty to keep the variant's normal stop order.</p>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save temporary reroute</button>
        </form>
    </section>

    <section class="panel">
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
                            <th>Authority</th>
                            <th>Status</th>
                            <th>Applying now</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reroutes as $reroute)
                            <tr>
                                <td>{{ $reroute['reason'] }}</td>
                                <td>{{ collect($reroute['_route_codes'] ?? [])->join(', ') }}</td>
                                <td>{{ ucfirst($reroute['direction'] ?? '') }}</td>
                                <td>
                                    {{ $reroute['start_at'] }}
                                    <div class="record-meta">to {{ $reroute['end_at'] }}</div>
                                </td>
                                <td>{{ str_replace('_', ' ', $reroute['authority'] ?? '') }}</td>
                                <td><span class="badge badge--{{ $reroute['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $reroute['status'] ?? 'draft') }}</span></td>
                                <td>
                                    <span class="badge {{ ! empty($reroute['_active']) ? 'badge--published' : 'badge--draft' }}">
                                        {{ ! empty($reroute['_active']) ? 'Yes' : 'No' }}
                                    </span>
                                </td>
                                <td style="white-space: nowrap;">
                                    <details class="collapsible" style="margin: 0;">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.reroutes.update', $reroute['id']) }}" style="min-width: 260px;">
                                            @csrf
                                            @method('PUT')
                                            <div class="field">
                                                <label>Reason</label>
                                                <input type="text" name="reason" maxlength="300" required value="{{ $reroute['reason'] }}">
                                            </div>
                                            <div class="field">
                                                <label>Effective period</label>
                                                <div style="display: grid; gap: .4rem;">
                                                    <input type="datetime-local" name="start_at" required
                                                           value="{{ str_replace(' ', 'T', $reroute['start_at'] ?? '') }}">
                                                    <input type="datetime-local" name="end_at" required
                                                           value="{{ str_replace(' ', 'T', $reroute['end_at'] ?? '') }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Direction</label>
                                                <select name="direction" required>
                                                    <option value="outbound" @selected(($reroute['direction'] ?? '') === 'outbound')>Outbound</option>
                                                    <option value="return" @selected(($reroute['direction'] ?? '') === 'return')>Return</option>
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Alternative geometry</label>
                                                <select name="geometry_id" required>
                                                    @foreach ($geometries as $geometryOption)
                                                        <option value="{{ $geometryOption['id'] }}" @selected(($reroute['geometry_id'] ?? '') === $geometryOption['id'])>
                                                            {{ $geometryOption['id'] }} ({{ $geometryOption['route_code'] ?? '?' }} {{ $geometryOption['direction'] ?? '' }})
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Affected routes</label>
                                                <select name="route_ids[]" multiple required>
                                                    @foreach ($routes as $route)
                                                        <option value="{{ $route['id'] }}" @selected(in_array($route['id'], $reroute['route_ids'] ?? [], true))>
                                                            {{ $route['code'] }} – {{ $route['name'] }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Replacement stops</label>
                                                <select name="stops[]" multiple>
                                                    @foreach ($landmarks as $landmark)
                                                        <option value="{{ $landmark['id'] }}" @selected(in_array($landmark['id'], $reroute['stops'] ?? [], true))>
                                                            {{ $landmark['name'] }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                                <p class="field-help">Leave empty to keep the variant's normal stop order.</p>
                                            </div>
                                            <div class="field">
                                                <label>Authorization reference</label>
                                                <input type="text" name="authorization_ref" maxlength="120"
                                                       value="{{ $reroute['authorization_ref'] ?? '' }}">
                                            </div>
                                            <div class="field">
                                                <label>Approval authority</label>
                                                <select name="authority" required>
                                                    <option value="local_traffic_management" @selected(($reroute['authority'] ?? '') === 'local_traffic_management')>
                                                        Local traffic management (TOMECO)
                                                    </option>
                                                    <option value="ltfrb" @selected(($reroute['authority'] ?? '') === 'ltfrb')>
                                                        Also requires LTFRB Regional Office VIII approval
                                                    </option>
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Status</label>
                                                <select name="status">
                                                    @foreach ($statuses as $status)
                                                        <option value="{{ $status }}" @selected(($reroute['status'] ?? 'draft') === $status)>
                                                            {{ ucfirst(str_replace('_', ' ', $status)) }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <button type="submit" class="btn btn-primary btn-small">Save</button>
                                        </form>
                                    </details>

                                    <form method="POST" action="{{ route('admin.reroutes.destroy', $reroute['id']) }}" style="display: inline;">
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
@endsection
