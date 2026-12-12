{{--
    Landmarks (GET /admin/landmarks).

    Personnel click the map to place a landmark instead of typing coordinates.
    public/js/admin-landmarks.js turns the click into a draggable pin, fills the
    hidden lat/lng fields and opens the dialog for the name and description.
    Existing landmarks are drawn as pins and open the same dialog in edit mode.
    Deletion stays blocked while a landmark is still referenced; the per-row
    usage counts come from AdminLandmarkController.
--}}
@extends('layouts.admin')

@section('title', 'Landmarks')
@section('heading', 'Landmarks and barangay stops')
@section('subheading', 'Click the map to add a landmark. Routes, stop orders and points all refer to these records, so coordinates drive every commuter search.')

@section('content')
    <div class="split">
        <section class="panel">
            <div class="panel-head">
                <h2>Add a landmark</h2>
                <span class="badge">{{ count($landmarks) }} landmarks</span>
            </div>

            <p class="muted" style="font-size: .84rem; margin-top: 0;">
                Click on the map to add a landmark. The pin records the latitude and longitude for you;
                drag it to correct the spot before saving. Click an existing pin to edit it.
            </p>

            <div id="landmark-map" class="landmark-map" aria-label="Map for adding and editing landmarks"></div>

            <p class="field-help" id="landmark-map-hint">
                Click anywhere on the map to place a new landmark, or click a saved pin to edit it.
            </p>

            <ul class="landmark-map__legend">
                <li><span class="landmark-legend landmark-legend--saved"></span> Saved landmark</li>
                <li><span class="landmark-legend landmark-legend--draft"></span> Unsaved pin</li>
            </ul>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2>Landmark records</h2>
                <span class="badge">{{ count($landmarks) }} total</span>
            </div>

            @if ($landmarks === [])
                <p class="muted">No landmarks recorded yet. Click the map to add the first one.</p>
            @else
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Landmark</th>
                                <th>Barangay</th>
                                <th>Coordinates</th>
                                <th>Used by</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($landmarks as $landmark)
                                @php($counts = $usage[$landmark['id']] ?? [])
                                @php($references = array_filter($counts, fn ($count) => $count > 0))
                                <tr>
                                    <td>
                                        <strong>{{ $landmark['name'] }}</strong>
                                        <div class="record-meta"><code>{{ $landmark['id'] }}</code></div>
                                        @if (! empty($landmark['description']))
                                            <div class="record-meta">{{ $landmark['description'] }}</div>
                                        @endif
                                    </td>
                                    <td>{{ $landmark['barangay'] ?? '—' }}</td>
                                    <td>
                                        {{ number_format((float) ($landmark['lat'] ?? 0), 5) }},
                                        {{ number_format((float) ($landmark['lng'] ?? 0), 5) }}
                                    </td>
                                    <td>
                                        @if ($references === [])
                                            <span class="record-meta">Unused</span>
                                        @else
                                            <span class="record-meta">
                                                {{ collect($references)->map(fn ($count, $kind) => $count.' '.$kind)->join(' · ') }}
                                            </span>
                                        @endif
                                    </td>
                                    <td style="white-space: nowrap;">
                                        <button type="button" class="btn btn-ghost btn-small"
                                                data-edit-landmark="{{ $landmark['id'] }}">
                                            Edit
                                        </button>

                                        <form method="POST" action="{{ route('admin.landmarks.destroy', $landmark['id']) }}"
                                              style="display: inline;"
                                              data-confirm="Delete {{ $landmark['name'] }}? This cannot be undone.">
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
    </div>

    <dialog id="landmark-dialog" class="landmark-dialog" aria-labelledby="landmark-dialog-title">
        <form method="POST" action="{{ route('admin.landmarks.store') }}" id="landmark-form">
            @csrf
            <input type="hidden" name="_method" value="POST" id="landmark-method">
            <input type="hidden" name="landmark_id" id="landmark-id" value="{{ old('landmark_id') }}">
            <input type="hidden" name="lat" id="landmark-lat" value="{{ old('lat') }}">
            <input type="hidden" name="lng" id="landmark-lng" value="{{ old('lng') }}">

            <div class="landmark-dialog__head">
                <h2 id="landmark-dialog-title">Add a landmark</h2>
                <p class="field-help" id="landmark-dialog-coords">Click the map to choose the exact spot.</p>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="landmark-name">Landmark name</label>
                    <input type="text" id="landmark-name" name="name" maxlength="150" required
                           value="{{ old('name') }}" placeholder="e.g. Tacloban City Hall">
                    <p class="field-help">The saved id is generated from this name and stays stable after edits.</p>
                </div>

                <div class="field">
                    <label for="landmark-barangay">Barangay (optional)</label>
                    <input type="text" id="landmark-barangay" name="barangay" maxlength="100"
                           value="{{ old('barangay') }}" placeholder="e.g. Downtown">
                </div>

                <div class="field field--full">
                    <label for="landmark-description">Description (optional)</label>
                    <textarea id="landmark-description" name="description" maxlength="500"
                              placeholder="What commuters should look for — a building, a sign, the side of the road…">{{ old('description') }}</textarea>
                </div>

                <div class="field field--full">
                    <label for="landmark-aliases">Search aliases (optional)</label>
                    <textarea id="landmark-aliases" name="aliases" maxlength="1000"
                              placeholder="city hall, lunsod">{{ old('aliases') }}</textarea>
                    <p class="field-help">Separate alternative names with commas or new lines. They only affect commuter search.</p>
                </div>
            </div>

            <div class="landmark-dialog__actions">
                <button type="button" class="btn btn-ghost" id="landmark-cancel">Cancel</button>
                <button type="submit" class="btn btn-primary" id="landmark-save">Save landmark</button>
            </div>
        </form>

        <form method="POST" action="" id="landmark-delete-form" hidden
              data-confirm="Delete this landmark? This cannot be undone.">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-ghost btn-small">Delete this landmark</button>
        </form>
    </dialog>

    <script type="application/json" id="landmark-map-config">
        {!! json_encode([
            'landmarks' => array_map(fn ($landmark) => [
                'id' => $landmark['id'] ?? null,
                'name' => $landmark['name'] ?? null,
                'barangay' => $landmark['barangay'] ?? null,
                'description' => $landmark['description'] ?? null,
                'lat' => isset($landmark['lat']) ? (float) $landmark['lat'] : null,
                'lng' => isset($landmark['lng']) ? (float) $landmark['lng'] : null,
                'aliases' => implode(', ', $landmark['aliases'] ?? []),
                'usage' => $usage[$landmark['id']] ?? [],
            ], $landmarks),
            'center' => $mapCenter,
            'storeUrl' => route('admin.landmarks.store'),
            'updateUrl' => route('admin.landmarks.update', '__ID__'),
            'deleteUrl' => route('admin.landmarks.destroy', '__ID__'),
            'hasErrors' => $errors->any(),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin-landmarks.js') }}"></script>
@endpush
