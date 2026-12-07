{{--
    Data maintenance page (GET /admin/data).

    Lists each JSON collection with its size, record count and sample label,
    shows the newest backups, and offers per-route GeoJSON export plus import
    back into a chosen direction. All file access goes through the data
    provider and its backups.
--}}
@extends('layouts.admin')

@section('title', 'Data files')
@section('heading', 'Transportation data files')
@section('subheading', 'JSON reference data lives outside the public directory and is only accessed through the data provider.')

@section('content')
    <section class="panel">
        <h2>Collections</h2>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>File</th>
                        <th>Records</th>
                        <th>Size</th>
                        <th>Label</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($files as $file)
                        <tr>
                            <td><code>{{ $file['path'] }}</code></td>
                            <td>{{ $file['records'] }}</td>
                            <td>{{ number_format($file['bytes'] / 1024, 1) }} KB</td>
                            <td><span class="record-meta">{{ $file['label'] ?? '—' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="split">
        <section class="panel">
            <h2>GeoJSON export</h2>
            <p class="muted" style="font-size: .84rem;">
                Export a route's geometries, stop list and variant metadata for review or field work.
                Exported geometry keeps its draft or sample label.
            </p>

            @if ($routes === [])
                <p class="muted">No routes to export.</p>
            @else
                <ul class="record-list">
                    @foreach ($routes as $route)
                        <li>
                            <span>
                                <strong>{{ $route['code'] }}</strong> {{ $route['name'] }}
                                <span class="record-meta"> · {{ str_replace('_', ' ', $route['status'] ?? 'draft') }}</span>
                            </span>
                            <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.export', $route['id']) }}">Export</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="panel">
            <h2>Recent backups</h2>
            <p class="muted" style="font-size: .84rem;">
                Every save copies the previous file to <code>data/backups/</code> before writing.
            </p>

            @if ($backups === [])
                <p class="muted">No backups yet. They appear after the first saved change.</p>
            @else
                <ul class="record-list">
                    @foreach ($backups as $backup)
                        <li>
                            <span>
                                <code>{{ $backup['name'] }}</code>
                                <span class="record-meta"> · {{ number_format($backup['bytes'] / 1024, 1) }} KB</span>
                            </span>
                            <span class="record-meta">{{ $backup['at'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <section class="panel">
        <h2>Storage notes</h2>
        <ul class="check-list" style="margin-bottom: 0;">
            <li>JSON files are the prototype store. A shared deployment needs MySQL and stronger concurrency control.</li>
            <li>Committers' searches, origins and destinations are never written to these files.</li>
            <li>Administrative accounts and roles are stored in the database and authenticated by Laravel's web guard; transportation records remain JSON.</li>
            <li>All transportation data must be verified with TOMECO, LTFRB Regional Office VIII and field inspection before publication.</li>
        </ul>
    </section>
@endsection
