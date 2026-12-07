{{--
    Road restrictions (GET /admin/restrictions).

    Lists one-way/closure rules with affected variant labels, days, time
    window, effective dates and an "active now" flag. Create/edit forms pick
    the prohibited variants; an active verified restriction removes those
    variants from journey planning for its window.
--}}
@extends('layouts.admin')

@section('title', 'Restrictions')
@section('heading', 'Road restrictions and one-way rules')
@section('subheading', 'A verified active restriction removes the listed variants from journey planning for its window.')

@section('content')
    <section class="panel">
        <h2>Add a restriction</h2>

        <form method="POST" action="{{ route('admin.restrictions.store') }}">
            @csrf

            <div class="form-grid">
                <div class="field">
                    <label for="name">Restriction name</label>
                    <input type="text" id="name" name="name" maxlength="150" required value="{{ old('name') }}"
                           placeholder="e.g. Evening one-way on a named street">
                </div>

                <div class="field">
                    <label for="road">Road</label>
                    <input type="text" id="road" name="road" maxlength="150" required value="{{ old('road') }}">
                </div>

                <div class="field">
                    <label for="start_time">From</label>
                    <input type="time" id="start_time" name="start_time" required value="{{ old('start_time', '16:00') }}">
                </div>

                <div class="field">
                    <label for="end_time">Until</label>
                    <input type="time" id="end_time" name="end_time" required value="{{ old('end_time', '19:00') }}">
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
                            <option value="{{ $status }}" @selected(old('status', 'for_review') === $status)>
                                {{ ucfirst(str_replace('_', ' ', $status)) }}
                            </option>
                        @endforeach
                    </select>
                    <p class="field-help">Only verified or published restrictions affect journey planning.</p>
                </div>

                <div class="field field--full">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" maxlength="500">{{ old('description') }}</textarea>
                </div>

                <div class="field field--full">
                    <label for="prohibited_variant_ids">Blocked route variants</label>
                    <select id="prohibited_variant_ids" name="prohibited_variant_ids[]" multiple required>
                        @foreach ($variantLabels as $variantId => $label)
                            <option value="{{ $variantId }}" @selected(in_array($variantId, old('prohibited_variant_ids', []), true))>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field field--full">
                    <label>Days</label>
                    <div class="checkbox-list">
                        @foreach ($days as $day)
                            <label>
                                <input type="checkbox" name="days[]" value="{{ $day }}"
                                       @checked(in_array($day, old('days', $days), true))>
                                {{ ucfirst($day) }}
                            </label>
                        @endforeach
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save restriction</button>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Recorded restrictions</h2>
            <span class="badge">{{ $now->format('D g:i A') }} now</span>
        </div>

        @if ($restrictions === [])
            <p class="muted">No restrictions recorded.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Restriction</th>
                            <th>Road</th>
                            <th>Blocked variants</th>
                            <th>Window</th>
                            <th>Status</th>
                            <th>Active now</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($restrictions as $restriction)
                            <tr>
                                <td>{{ $restriction['name'] }}</td>
                                <td>{{ $restriction['road'] }}</td>
                                <td>
                                    @foreach ($restriction['prohibited_variant_ids'] ?? [] as $variantId)
                                        <div class="record-meta">{{ $variantLabels[$variantId] ?? $variantId }}</div>
                                    @endforeach
                                </td>
                                <td>
                                    {{ $restriction['start_time'] }}–{{ $restriction['end_time'] }}
                                    <div class="record-meta">
                                        {{ collect($restriction['days'] ?? [])->map(fn ($day) => ucfirst($day))->join(', ') }}
                                    </div>
                                </td>
                                <td><span class="badge badge--{{ $restriction['status'] ?? 'draft' }}">{{ str_replace('_', ' ', $restriction['status'] ?? 'draft') }}</span></td>
                                <td>
                                    <span class="badge {{ $restriction['_active'] ? 'badge--published' : 'badge--draft' }}">
                                        {{ $restriction['_active'] ? 'Blocking' : 'Not active' }}
                                    </span>
                                </td>
                                <td style="white-space: nowrap;">
                                    <details class="collapsible" style="margin: 0;">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.restrictions.update', $restriction['id']) }}" style="min-width: 260px;">
                                            @csrf
                                            @method('PUT')
                                            <div class="field">
                                                <label>Name</label>
                                                <input type="text" name="name" maxlength="150" required value="{{ $restriction['name'] }}">
                                            </div>
                                            <div class="field">
                                                <label>Road</label>
                                                <input type="text" name="road" maxlength="150" required value="{{ $restriction['road'] }}">
                                            </div>
                                            <div class="field">
                                                <label>Times</label>
                                                <div style="display: flex; gap: .4rem;">
                                                    <input type="time" name="start_time" required value="{{ $restriction['start_time'] }}">
                                                    <input type="time" name="end_time" required value="{{ $restriction['end_time'] }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Effective from / until</label>
                                                <div style="display: flex; gap: .4rem;">
                                                    <input type="date" name="effective_from" value="{{ $restriction['effective_from'] ?? '' }}">
                                                    <input type="date" name="effective_to" value="{{ $restriction['effective_to'] ?? '' }}">
                                                </div>
                                            </div>
                                            <div class="field">
                                                <label>Status</label>
                                                <select name="status">
                                                    @foreach ($statuses as $status)
                                                        <option value="{{ $status }}" @selected(($restriction['status'] ?? 'draft') === $status)>
                                                            {{ ucfirst(str_replace('_', ' ', $status)) }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Description</label>
                                                <textarea name="description" maxlength="500">{{ $restriction['description'] ?? '' }}</textarea>
                                            </div>
                                            <div class="field">
                                                <label>Blocked route variants</label>
                                                <select name="prohibited_variant_ids[]" multiple required>
                                                    @foreach ($variantLabels as $variantId => $label)
                                                        <option value="{{ $variantId }}" @selected(in_array($variantId, $restriction['prohibited_variant_ids'] ?? [], true))>
                                                            {{ $label }}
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
                                                                   @checked(in_array($day, $restriction['days'] ?? [], true))>
                                                            {{ ucfirst($day) }}
                                                        </label>
                                                    @endforeach
                                                </div>
                                            </div>
                                            <button type="submit" class="btn btn-primary btn-small">Save</button>
                                        </form>
                                    </details>

                                    <form method="POST" action="{{ route('admin.restrictions.destroy', $restriction['id']) }}" style="display: inline;">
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
