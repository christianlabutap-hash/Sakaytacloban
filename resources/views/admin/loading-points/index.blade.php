{{--
    Loading and unloading points (GET /admin/loading-points).

    Pins the exact curbside spots used for pick-up/drop-off. The form posts a
    name, kind, landmark and coordinates; public/js/admin-loading-points.js
    draws the map and turns clicks into lat/lng. The page also shows a count
    per barangay and a delete button per point.
--}}
@extends('layouts.admin')

@section('title', 'Loading points')
@section('heading', 'Loading & unloading points')
@section('subheading', 'Pin the curbside spots where vehicles actually pick up and drop off passengers.')

@section('content')
    <div class="split">
        <section class="panel">
            <div class="panel-head">
                <h2>Pin a loading or unloading point</h2>
                <span class="badge">{{ count($points) }} pinned</span>
            </div>

            <p class="muted" style="font-size: .84rem; margin-top: 0;">
                Tap the map where the vehicle stops for passengers. The pin records the exact
                curbside spot, so commuter pins within 500 m are guided here instead of to a
                landmark's centre.
            </p>

            <div id="loading-point-map" class="loading-point-map" aria-label="Map for pinning loading and unloading points"></div>
            <p class="field-help" id="loading-point-hint">Tap the map to place a pin, or start from a landmark below.</p>

            <button type="button" class="btn btn-ghost btn-small" id="loading-point-use-landmark">
                Use the selected landmark's coordinates
            </button>

            <form method="POST" action="{{ route('admin.loading-points.store') }}" id="loading-point-form">
                @csrf

                <div class="field-row">
                    <div class="field">
                        <label for="lp-kind">Point type</label>
                        <select id="lp-kind" name="kind" required>
                            @foreach ($kinds as $value => $label)
                                <option value="{{ $value }}" @selected(old('kind', 'both') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field">
                        <label for="lp-landmark">Landmark / stop</label>
                        <select id="lp-landmark" name="landmark_id" required>
                            @foreach ($landmarks as $landmark)
                                <option value="{{ $landmark['id'] }}"
                                        data-lat="{{ $landmark['lat'] }}" data-lng="{{ $landmark['lng'] }}"
                                        @selected(old('landmark_id') === $landmark['id'])>
                                    {{ $landmark['name'] }}@if (! empty($landmark['barangay'])) — {{ $landmark['barangay'] }}@endif
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="field">
                    <label for="lp-name">Point name</label>
                    <input type="text" id="lp-name" name="name" maxlength="150" required
                           value="{{ old('name') }}"
                           placeholder="e.g. Curbside loading bay in front of the terminal">
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="lp-lat">Latitude</label>
                        <input type="number" id="lp-lat" name="lat" step="0.000001" min="10.5" max="12"
                               required value="{{ old('lat') }}" placeholder="11.240400">
                    </div>

                    <div class="field">
                        <label for="lp-lng">Longitude</label>
                        <input type="number" id="lp-lng" name="lng" step="0.000001" min="124" max="126"
                               required value="{{ old('lng') }}" placeholder="125.003000">
                    </div>
                </div>

                <div class="field">
                    <label for="lp-description">Description</label>
                    <textarea id="lp-description" name="description" maxlength="500"
                              placeholder="Which side of the road, nearby sign, time restrictions…">{{ old('description') }}</textarea>
                </div>

                <button type="submit" class="btn btn-primary">Save loading point</button>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2>Where loading is busiest</h2>
                <span class="badge">{{ count($barangays) }} barangay{{ count($barangays) === 1 ? '' : 's' }}</span>
            </div>

            @if ($barangays === [])
                <p class="muted">No loading points pinned yet.</p>
            @else
                <ul class="record-list">
                    @foreach ($barangays as $barangay => $count)
                        <li>
                            <span>{{ $barangay }}</span>
                            <span class="record-meta">{{ $count }} point{{ $count === 1 ? '' : 's' }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            <h2 class="subheading">Pinned points ({{ count($points) }})</h2>

            @if ($points === [])
                <p class="muted">No loading or unloading points pinned yet.</p>
            @else
                <ul class="record-list">
                    @foreach ($points as $point)
                        <li>
                            <span>
                                {{ $point['name'] }}
                                <span class="record-meta">
                                    · {{ $kinds[$point['kind'] ?? 'both'] ?? 'point' }}
                                    · {{ $landmarkNames[$point['landmark_id'] ?? ''] ?? 'unlinked landmark' }}
                                    · {{ $point['barangay'] ?? 'no barangay' }}
                                    · {{ number_format((float) ($point['lat'] ?? 0), 5) }}, {{ number_format((float) ($point['lng'] ?? 0), 5) }}
                                </span>
                            </span>
                            <form method="POST" action="{{ route('admin.loading-points.destroy', ['loadingPoint' => $point['id']]) }}">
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

    <script type="application/json" id="loading-points-config">
        {!! json_encode([
            'points' => $points,
            'landmarks' => array_map(fn ($landmark) => [
                'id' => $landmark['id'] ?? null,
                'name' => $landmark['name'] ?? null,
                'barangay' => $landmark['barangay'] ?? null,
                'lat' => $landmark['lat'] ?? null,
                'lng' => $landmark['lng'] ?? null,
            ], $landmarks),
            'center' => $mapCenter,
            'kinds' => $kinds,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-loading-points.js') }}"></script>
@endpush
