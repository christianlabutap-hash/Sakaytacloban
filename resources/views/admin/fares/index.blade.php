{{--
    Fare references (GET /admin/fares).

    Lists stored references with the route codes attached to each, and hosts
    the create/edit forms and delete buttons. Verification is role-gated:
    $canVerify is true only for administrators and publishers, and the planner
    applies a discount only when its rule is marked verified.
--}}
@extends('layouts.admin')

@section('title', 'Fares')
@section('heading', 'Fare references')
@section('subheading', 'The planner never invents an amount. It prices a leg only from a stored reference attached to the route.')

@section('content')
    @php($categories = ['student', 'senior', 'pwd'])

    <section class="panel">
        <h2>Add a fare reference</h2>

        <form method="POST" action="{{ route('admin.fares.store') }}">
            @csrf

            <div class="form-grid">
                <div class="field">
                    <label for="vehicle_type">Vehicle type</label>
                    <select id="vehicle_type" name="vehicle_type" required>
                        @foreach ($vehicleTypes as $type)
                            <option value="{{ $type }}" @selected(old('vehicle_type', 'jeepney') === $type)>
                                {{ ucfirst($type) }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="label">Reference label</label>
                    <input type="text" id="label" name="label" maxlength="150" required value="{{ old('label') }}"
                           placeholder="e.g. LTFRB approved matrix, effective 2026">
                </div>

                <div class="field">
                    <label for="base_fare">Base fare (PHP)</label>
                    <input type="number" id="base_fare" name="base_fare" step="0.01" min="0" max="1000" required
                           value="{{ old('base_fare', '13.00') }}">
                </div>

                <div class="field">
                    <label for="base_km">Base distance covered (km)</label>
                    <input type="number" id="base_km" name="base_km" step="0.01" min="0" max="200" required
                           value="{{ old('base_km', '4') }}">
                </div>

                <div class="field">
                    <label for="per_km">Rate per increment (PHP)</label>
                    <input type="number" id="per_km" name="per_km" step="0.01" min="0" max="100" required
                           value="{{ old('per_km', '1.80') }}">
                </div>

                <div class="field">
                    <label for="increment_km">Increment distance (km)</label>
                    <input type="number" id="increment_km" name="increment_km" step="0.01" min="0.1" max="100" required
                           value="{{ old('increment_km', '1') }}">
                </div>

                <div class="field">
                    <label for="round_to">Round total to (PHP, optional)</label>
                    <input type="number" id="round_to" name="round_to" step="0.01" min="0" max="100"
                           value="{{ old('round_to') }}" placeholder="e.g. 0.25">
                </div>

                <div class="field">
                    <label for="source">Source</label>
                    <input type="text" id="source" name="source" maxlength="200" value="{{ old('source') }}"
                           placeholder="e.g. LTFRB Regional Office VIII matrix no.">
                </div>

                <div class="field">
                    <label for="approval_reference">Approval reference</label>
                    <input type="text" id="approval_reference" name="approval_reference" maxlength="120"
                           value="{{ old('approval_reference') }}">
                </div>

                <div class="field">
                    <label for="effective_date">Effective date</label>
                    <input type="date" id="effective_date" name="effective_date" value="{{ old('effective_date') }}">
                </div>

                @if ($canVerify)
                    <div class="field field--full">
                        <label>
                            <input type="checkbox" name="verified" value="1" @checked(old('verified'))>
                            Mark this fare reference as verified
                        </label>
                        <p class="field-help">
                            A verified reference is still labelled with its source and effective date in the planner.
                            LTFRB approval remains a separate regulatory action.
                        </p>
                    </div>
                @else
                    <div class="field field--full">
                        <p class="field-help">
                            Only administrators and TOMECO publishers can mark a fare reference as verified. Your entry
                            is saved as a sample reference until a publisher verifies it.
                        </p>
                    </div>
                @endif

                <div class="field field--full">
                    <label>Passenger categories</label>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Category</th>
                                    <th>Multiplier</th>
                                    <th>Discount verified</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>Regular passenger</td>
                                    <td>1.00</td>
                                    <td>Always shown</td>
                                </tr>
                                @foreach ($categories as $category)
                                    <tr>
                                        <td>{{ \App\Services\FareCalculator::categoryLabel($category) }}</td>
                                        <td>
                                            <input type="number" name="categories[{{ $category }}][multiplier]"
                                                   step="0.01" min="0" max="1"
                                                   value="{{ old("categories.$category.multiplier", '0.80') }}">
                                        </td>
                                        <td>
                                            <label>
                                                <input type="checkbox" name="categories[{{ $category }}][discount_verified]" value="1"
                                                       @checked(old("categories.$category.discount_verified"))>
                                                Verified
                                            </label>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="field-help">
                        A discount is applied only when its rule is marked verified and the multiplier is below 1.
                        Otherwise the regular fare is shown with a note.
                    </p>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save fare reference</button>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Stored fare references</h2>
            <span class="badge">{{ count($fares) }} references</span>
        </div>

        @if ($fares === [])
            <p class="muted">No fare references recorded. A route without one shows no fare estimate.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Vehicle</th>
                            <th>Formula</th>
                            <th>Categories</th>
                            <th>Attached routes</th>
                            <th>Verified</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($fares as $fare)
                            <tr>
                                <td>
                                    <strong>{{ $fare['label'] ?? $fare['id'] }}</strong>
                                    <div class="record-meta"><code>{{ $fare['id'] }}</code></div>
                                    @if (! empty($fare['approval_reference']))
                                        <div class="record-meta">Approval: {{ $fare['approval_reference'] }}</div>
                                    @endif
                                </td>
                                <td>{{ ucfirst($fare['vehicle_type'] ?? '') }}</td>
                                <td>
                                    PHP {{ number_format((float) ($fare['base_fare'] ?? 0), 2) }} for the first
                                    {{ (float) ($fare['base_km'] ?? 0) }} km, then
                                    PHP {{ number_format((float) ($fare['per_km'] ?? 0), 2) }} per
                                    {{ (float) ($fare['increment_km'] ?? 1) }} km
                                    @if (! empty($fare['round_to']))
                                        <div class="record-meta">Rounded to PHP {{ (float) $fare['round_to'] }}</div>
                                    @endif
                                </td>
                                <td>
                                    @foreach (($fare['categories'] ?? []) as $category => $rule)
                                        <div class="record-meta">
                                            {{ $rule['label'] ?? \App\Services\FareCalculator::categoryLabel($category) }}:
                                            ×{{ number_format((float) ($rule['multiplier'] ?? 1), 2) }}
                                            {{ ($rule['discount_verified'] ?? false) ? 'verified' : 'not verified' }}
                                        </div>
                                    @endforeach
                                </td>
                                <td>
                                    @if (empty($routeCodes[$fare['id']]))
                                        <span class="record-meta">Not attached</span>
                                    @else
                                        <span class="record-meta">{{ implode(', ', $routeCodes[$fare['id']]) }}</span>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ ($fare['verified'] ?? false) ? 'badge--published' : 'badge--draft' }}">
                                        {{ ($fare['verified'] ?? false) ? 'Verified' : 'Sample' }}
                                    </span>
                                </td>
                                <td style="white-space: nowrap;">
                                    <details class="collapsible" style="margin: 0;">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.fares.update', $fare['id']) }}" style="min-width: 260px;">
                                            @csrf
                                            @method('PUT')
                                            <div class="field">
                                                <label>Label</label>
                                                <input type="text" name="label" maxlength="150" required
                                                       value="{{ $fare['label'] ?? '' }}">
                                            </div>
                                            <div class="field">
                                                <label>Vehicle type</label>
                                                <select name="vehicle_type">
                                                    @foreach ($vehicleTypes as $type)
                                                        <option value="{{ $type }}" @selected(($fare['vehicle_type'] ?? '') === $type)>
                                                            {{ ucfirst($type) }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Base fare / base km</label>
                                                <div style="display: flex; gap: .4rem;">
                                                    <input type="number" name="base_fare" step="0.01" min="0" max="1000" required
                                                           value="{{ $fare['base_fare'] ?? 0 }}">
                                                    <input type="number" name="base_km" step="0.01" min="0" max="200" required
                                                           value="{{ $fare['base_km'] ?? 0 }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Per km / increment km</label>
                                                <div style="display: flex; gap: .4rem;">
                                                    <input type="number" name="per_km" step="0.01" min="0" max="100" required
                                                           value="{{ $fare['per_km'] ?? 0 }}">
                                                    <input type="number" name="increment_km" step="0.01" min="0.1" max="100" required
                                                           value="{{ $fare['increment_km'] ?? 1 }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Round to</label>
                                                <input type="number" name="round_to" step="0.01" min="0" max="100"
                                                       value="{{ $fare['round_to'] ?? '' }}">
                                            </div>
                                            <div class="field">
                                                <label>Source</label>
                                                <input type="text" name="source" maxlength="200"
                                                       value="{{ $fare['source'] ?? '' }}">
                                            </div>
                                            <div class="field">
                                                <label>Approval reference</label>
                                                <input type="text" name="approval_reference" maxlength="120"
                                                       value="{{ $fare['approval_reference'] ?? '' }}">
                                            </div>
                                            <div class="field">
                                                <label>Effective date</label>
                                                <input type="date" name="effective_date"
                                                       value="{{ $fare['effective_date'] ?? '' }}">
                                            </div>

                                            @foreach ($categories as $category)
                                                @php($rule = $fare['categories'][$category] ?? [])
                                                <div class="field">
                                                    <label>{{ \App\Services\FareCalculator::categoryLabel($category) }}</label>
                                                    <div style="display: flex; gap: .4rem; align-items: center;">
                                                        <input type="number" name="categories[{{ $category }}][multiplier]"
                                                               step="0.01" min="0" max="1"
                                                               value="{{ $rule['multiplier'] ?? 1 }}">
                                                        <label>
                                                            <input type="checkbox" name="categories[{{ $category }}][discount_verified]" value="1"
                                                                   @checked($rule['discount_verified'] ?? false)>
                                                            Verified
                                                        </label>
                                                    </div>
                                                </div>
                                            @endforeach

                                            @if ($canVerify)
                                                <div class="field">
                                                    <label>
                                                        <input type="checkbox" name="verified" value="1"
                                                               @checked($fare['verified'] ?? false)>
                                                        Verified reference
                                                    </label>
                                                </div>
                                            @else
                                                <p class="field-help">
                                                    Only administrators and TOMECO publishers can verify this reference.
                                                </p>
                                            @endif

                                            <button type="submit" class="btn btn-primary btn-small">Save</button>
                                        </form>
                                    </details>

                                    <form method="POST" action="{{ route('admin.fares.destroy', $fare['id']) }}" style="display: inline;">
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
