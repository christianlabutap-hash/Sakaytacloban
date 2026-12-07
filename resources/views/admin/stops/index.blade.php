{{--
    Boarding, drop-off and transfer points (GET /admin/stops).

    Lists all three point types with their route and landmark labels, plus a
    shared create form. Boarding/drop-off points need a route and direction;
    transfer points instead record which routes serve them.
--}}
@extends('layouts.admin')

@section('title', 'Points')
@section('heading', 'Boarding, drop-off and transfer points')
@section('subheading', 'Points are attached to landmarks and to the directions that actually serve them.')

@section('content')
    <div class="split">
        <section class="panel">
            <h2>Add a point</h2>

            <form method="POST" action="{{ route('admin.stops.store') }}">
                @csrf

                <div class="field">
                    <label for="type">Point type</label>
                    <select id="type" name="type" required>
                        <option value="boarding" @selected(old('type') === 'boarding')>Boarding point</option>
                        <option value="dropoff" @selected(old('type') === 'dropoff')>Drop-off point</option>
                        <option value="transfer" @selected(old('type') === 'transfer')>Transfer point</option>
                    </select>
                </div>

                <div class="field">
                    <label for="route_id">Route (boarding and drop-off only)</label>
                    <select id="route_id" name="route_id">
                        <option value="">—</option>
                        @foreach ($routes as $route)
                            <option value="{{ $route['id'] }}" @selected(old('route_id') === $route['id'])>
                                {{ $route['code'] }} – {{ $route['name'] }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="direction">Direction</label>
                    <select id="direction" name="direction">
                        <option value="">—</option>
                        <option value="outbound" @selected(old('direction') === 'outbound')>Outbound</option>
                        <option value="return" @selected(old('direction') === 'return')>Return</option>
                    </select>
                </div>

                <div class="field">
                    <label for="landmark_id">Landmark</label>
                    <select id="landmark_id" name="landmark_id" required>
                        @foreach ($landmarks as $landmark)
                            <option value="{{ $landmark['id'] }}" @selected(old('landmark_id') === $landmark['id'])>
                                {{ $landmark['name'] }}@if (! empty($landmark['barangay'])) — {{ $landmark['barangay'] }}@endif
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="name">Point name</label>
                    <input type="text" id="name" name="name" maxlength="150" required value="{{ old('name') }}"
                           placeholder="e.g. Curbside waiting area in front of the terminal">
                </div>

                <div class="field">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" maxlength="500">{{ old('description') }}</textarea>
                </div>

                <div class="field">
                    <label for="served_by_route_ids">Served by routes (transfer points only)</label>
                    <select id="served_by_route_ids" name="served_by_route_ids[]" multiple>
                        @foreach ($routes as $route)
                            <option value="{{ $route['id'] }}">{{ $route['code'] }} – {{ $route['name'] }}</option>
                        @endforeach
                    </select>
                    <p class="field-help">
                        A transfer is offered only when both routes are listed here and genuinely stop at this landmark.
                    </p>
                </div>

                <button type="submit" class="btn btn-primary">Save point</button>
            </form>
        </section>

        <section class="panel">
            <h2>Transfer points</h2>
            <p class="muted" style="font-size: .84rem;">
                Transfer points drive the A → B → C behaviour. Nothing else can create a transfer.
            </p>

            @if ($transfers === [])
                <p class="muted">No transfer points recorded.</p>
            @else
                <ul class="record-list">
                    @foreach ($transfers as $point)
                        <li>
                            <span>
                                {{ $point['name'] }}
                                <span class="record-meta">
                                    · {{ $landmarkNames[$point['landmark_id'] ?? ''] ?? 'unknown landmark' }}
                                    · {{ collect($point['served_by_route_ids'] ?? [])->map(fn ($id) => $routeNames[$id] ?? $id)->join(', ') }}
                                </span>
                            </span>
                            <form method="POST" action="{{ route('admin.stops.remove', ['type' => 'transfer', 'stop' => $point['id']]) }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-ghost btn-small" type="submit">Remove</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif

            <h2 class="subheading">Boarding points ({{ count($boarding) }})</h2>
            @if ($boarding === [])
                <p class="muted">No boarding points recorded.</p>
            @else
                <ul class="record-list">
                    @foreach ($boarding as $point)
                        <li>
                            <span>
                                {{ $point['name'] }}
                                <span class="record-meta">
                                    · {{ $routeNames[$point['route_id'] ?? ''] ?? 'unlinked route' }}
                                    · {{ ucfirst($point['direction'] ?? '') }}
                                    · {{ $landmarkNames[$point['landmark_id'] ?? ''] ?? '' }}
                                </span>
                            </span>
                            <form method="POST" action="{{ route('admin.stops.remove', ['type' => 'boarding', 'stop' => $point['id']]) }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-ghost btn-small" type="submit">Remove</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif

            <h2 class="subheading">Drop-off points ({{ count($dropoffs) }})</h2>
            @if ($dropoffs === [])
                <p class="muted">No drop-off points recorded.</p>
            @else
                <ul class="record-list">
                    @foreach ($dropoffs as $point)
                        <li>
                            <span>
                                {{ $point['name'] }}
                                <span class="record-meta">
                                    · {{ $routeNames[$point['route_id'] ?? ''] ?? 'unlinked route' }}
                                    · {{ ucfirst($point['direction'] ?? '') }}
                                    · {{ $landmarkNames[$point['landmark_id'] ?? ''] ?? '' }}
                                </span>
                            </span>
                            <form method="POST" action="{{ route('admin.stops.remove', ['type' => 'dropoff', 'stop' => $point['id']]) }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-ghost btn-small" type="submit">Remove</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
@endsection
