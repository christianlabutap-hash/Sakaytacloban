{{--
    Landmarks (GET /admin/landmarks).

    Table of named places with barangay, coordinates and alias list, plus
    create/edit/delete forms. Deletion is blocked while a landmark is still
    referenced; the per-row usage counts come from AdminLandmarkController.
--}}
@extends('layouts.admin')

@section('title', 'Landmarks')
@section('heading', 'Landmarks and barangay stops')
@section('subheading', 'Routes, stop orders and points all refer to these records. Coordinates are approximate until field-checked.')

@section('content')
    <section class="panel">
        <h2>Add a landmark</h2>

        <form method="POST" action="{{ route('admin.landmarks.store') }}">
            @csrf

            <div class="form-grid">
                <div class="field">
                    <label for="name">Landmark name</label>
                    <input type="text" id="name" name="name" maxlength="150" required value="{{ old('name') }}"
                           placeholder="e.g. Tacloban City Hall">
                    <p class="field-help">The saved id is generated from this name and stays stable after edits.</p>
                </div>

                <div class="field">
                    <label for="barangay">Barangay</label>
                    <input type="text" id="barangay" name="barangay" maxlength="100" value="{{ old('barangay') }}"
                           placeholder="e.g. Downtown">
                </div>

                <div class="field">
                    <label for="lat">Latitude</label>
                    <input type="number" id="lat" name="lat" step="0.000001" min="10.5" max="12" required
                           value="{{ old('lat') }}" placeholder="11.2437">
                </div>

                <div class="field">
                    <label for="lng">Longitude</label>
                    <input type="number" id="lng" name="lng" step="0.000001" min="124" max="126" required
                           value="{{ old('lng') }}" placeholder="125.0030">
                </div>

                <div class="field field--full">
                    <label for="aliases">Search aliases</label>
                    <textarea id="aliases" name="aliases" maxlength="1000"
                              placeholder="city hall, lunsod">{{ old('aliases') }}</textarea>
                    <p class="field-help">Separate alternative names with commas or new lines. They only affect commuter search.</p>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save landmark</button>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Landmark records</h2>
            <span class="badge">{{ count($landmarks) }} landmarks</span>
        </div>

        @if ($landmarks === [])
            <p class="muted">No landmarks recorded.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Landmark</th>
                            <th>Barangay</th>
                            <th>Coordinates</th>
                            <th>Search aliases</th>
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
                                </td>
                                <td>{{ $landmark['barangay'] ?? '—' }}</td>
                                <td>
                                    {{ number_format((float) ($landmark['lat'] ?? 0), 5) }},
                                    {{ number_format((float) ($landmark['lng'] ?? 0), 5) }}
                                </td>
                                <td>
                                    {{ implode(', ', $landmark['aliases'] ?? []) ?: '—' }}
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
                                    <details class="collapsible" style="margin: 0;">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.landmarks.update', $landmark['id']) }}" style="min-width: 260px;">
                                            @csrf
                                            @method('PUT')
                                            <div class="field">
                                                <label>Name</label>
                                                <input type="text" name="name" maxlength="150" required value="{{ $landmark['name'] }}">
                                            </div>
                                            <div class="field">
                                                <label>Barangay</label>
                                                <input type="text" name="barangay" maxlength="100" value="{{ $landmark['barangay'] ?? '' }}">
                                            </div>
                                            <div class="field">
                                                <label>Coordinates</label>
                                                <div style="display: flex; gap: .4rem;">
                                                    <input type="number" name="lat" step="0.000001" min="10.5" max="12" required value="{{ $landmark['lat'] ?? '' }}">
                                                    <input type="number" name="lng" step="0.000001" min="124" max="126" required value="{{ $landmark['lng'] ?? '' }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Search aliases</label>
                                                <textarea name="aliases" maxlength="1000">{{ implode(', ', $landmark['aliases'] ?? []) }}</textarea>
                                            </div>
                                            <button type="submit" class="btn btn-primary btn-small">Save</button>
                                        </form>
                                    </details>

                                    <form method="POST" action="{{ route('admin.landmarks.destroy', $landmark['id']) }}" style="display: inline;">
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
