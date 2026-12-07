{{--
    Route schedules (GET /admin/schedules).

    Lists operating windows by start time with route code and an active flag.
    The create/edit forms choose days and times; AdminScheduleController rejects
    windows that overlap another schedule on the same route and day.
--}}
@extends('layouts.admin')

@section('title', 'Schedules')
@section('heading', 'Route schedules')
@section('subheading', 'Time windows decide which route variant is in service. Overlapping windows for the same route and day are rejected.')

@section('content')
    <section class="panel">
        <h2>Add a schedule window</h2>

        <form method="POST" action="{{ route('admin.schedules.store') }}">
            @csrf

            <div class="form-grid">
                <div class="field">
                    <label for="route_id">Route</label>
                    <select id="route_id" name="route_id" required>
                        @foreach ($routes as $route)
                            <option value="{{ $route['id'] }}" @selected(old('route_id') === $route['id'])>
                                {{ $route['code'] }} – {{ $route['name'] }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="name">Window name</label>
                    <input type="text" id="name" name="name" maxlength="120" required
                           value="{{ old('name') }}" placeholder="e.g. Morning service">
                </div>

                <div class="field">
                    <label for="start_time">Start time (Asia/Manila)</label>
                    <input type="time" id="start_time" name="start_time" required value="{{ old('start_time', '05:00') }}">
                </div>

                <div class="field">
                    <label for="end_time">End time</label>
                    <input type="time" id="end_time" name="end_time" required value="{{ old('end_time', '09:00') }}">
                </div>

                <div class="field">
                    <label for="effective_from">Effective from</label>
                    <input type="date" id="effective_from" name="effective_from" value="{{ old('effective_from') }}">
                </div>

                <div class="field">
                    <label for="effective_to">Effective until</label>
                    <input type="date" id="effective_to" name="effective_to" value="{{ old('effective_to') }}">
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
                </div>

                <div class="field field--full">
                    <label>Days of the week</label>
                    <div class="checkbox-list">
                        @foreach ($days as $day)
                            <label>
                                <input type="checkbox" name="days[]" value="{{ $day }}"
                                       @checked(in_array($day, old('days', ['mon', 'tue', 'wed', 'thu', 'fri']), true))>
                                {{ ucfirst($day) }}
                            </label>
                        @endforeach
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save schedule window</button>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Schedule windows</h2>
            <span class="badge">{{ $now->format('D g:i A') }} now</span>
        </div>

        @if ($schedules === [])
            <p class="muted">No schedule windows recorded.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Route</th>
                            <th>Window</th>
                            <th>Days</th>
                            <th>Times</th>
                            <th>Effective</th>
                            <th>Status</th>
                            <th>Active now</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($schedules as $schedule)
                            <tr>
                                <td>{{ $schedule['_route_code'] }}</td>
                                <td>{{ $schedule['name'] }}</td>
                                <td>{{ collect($schedule['days'] ?? [])->map(fn ($day) => ucfirst($day))->join(', ') }}</td>
                                <td>{{ $schedule['start_time'] }} – {{ $schedule['end_time'] }}</td>
                                <td>
                                    {{ $schedule['effective_from'] ?? '—' }}
                                    →
                                    {{ $schedule['effective_to'] ?? 'open' }}
                                </td>
                                <td><span class="badge badge--{{ $schedule['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $schedule['status'] ?? 'draft') }}</span></td>
                                <td>
                                    <span class="badge {{ $schedule['_active'] ? 'badge--published' : 'badge--draft' }}">
                                        {{ $schedule['_active'] ? 'In service' : 'Outside window' }}
                                    </span>
                                </td>
                                <td style="white-space: nowrap;">
                                    <details class="collapsible" style="margin: 0;">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.schedules.update', $schedule['id']) }}" style="min-width: 240px;">
                                            @csrf
                                            @method('PUT')
                                            <div class="field">
                                                <label>Name</label>
                                                <input type="text" name="name" value="{{ $schedule['name'] }}" required>
                                            </div>
                                            <div class="field">
                                                <label>Route</label>
                                                <select name="route_id">
                                                    @foreach ($routes as $route)
                                                        <option value="{{ $route['id'] }}" @selected($route['id'] === $schedule['route_id'])>
                                                            {{ $route['code'] }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Times</label>
                                                <div style="display: flex; gap: .4rem;">
                                                    <input type="time" name="start_time" value="{{ $schedule['start_time'] }}" required>
                                                    <input type="time" name="end_time" value="{{ $schedule['end_time'] }}" required>
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Status</label>
                                                <select name="status">
                                                    @foreach ($statuses as $status)
                                                        <option value="{{ $status }}" @selected($schedule['status'] === $status)>
                                                            {{ ucfirst(str_replace('_', ' ', $status)) }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Days</label>
                                                <div class="checkbox-list">
                                                    @foreach ($days as $day)
                                                        <label>
                                                            <input type="checkbox" name="days[]" value="{{ $day }}"
                                                                   @checked(in_array($day, $schedule['days'] ?? [], true))>
                                                            {{ ucfirst($day) }}
                                                        </label>
                                                    @endforeach
                                                </div>
                                            </div>
                                            <input type="hidden" name="effective_from" value="{{ $schedule['effective_from'] }}">
                                            <input type="hidden" name="effective_to" value="{{ $schedule['effective_to'] }}">
                                            <button type="submit" class="btn btn-primary btn-small">Save</button>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('admin.schedules.destroy', $schedule['id']) }}" style="display: inline;">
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
