{{--
    Activity log (GET /admin/history).

    Read-only table of every recorded administrative write. The GET search
    filters by action, summary, actor or timestamp; the page never mutates
    data. Entries are capped at 500 by the data provider.
--}}
@extends('layouts.admin')

@section('title', 'Change history')
@section('heading', 'Change history')
@section('subheading', 'Every administrative change is appended to data/activity_log.json.')

@section('content')
    <section class="panel">
        <form method="GET" action="{{ route('admin.history.index') }}" class="inline-form" style="margin-bottom: 1rem;">
            <div class="field">
                <label for="q">Filter history</label>
                <input type="search" id="q" name="q" value="{{ $search }}" placeholder="Action, summary, or account">
            </div>
            <button type="submit" class="btn btn-primary btn-small">Filter</button>
            @if ($search !== '')
                <a class="btn btn-ghost btn-small" href="{{ route('admin.history.index') }}">Clear</a>
            @endif
        </form>

        @if ($entries === [])
            <p class="muted">No history entries match this view.</p>
        @else
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Account</th>
                            <th>Action</th>
                            <th>Summary</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            <tr>
                                <td>{{ $entry['at'] ?? '' }}</td>
                                <td>{{ $entry['actor'] ?? 'system' }}</td>
                                <td><span class="badge">{{ $entry['action'] ?? '' }}</span></td>
                                <td>{{ $entry['summary'] ?? '' }}</td>
                                <td>
                                    <span class="record-meta">
                                        {{ collect($entry['details'] ?? [])->map(fn ($value, $key) => $key.': '.(is_array($value) ? json_encode($value) : $value))->join(', ') }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
