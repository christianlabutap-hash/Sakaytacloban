{{--
    Admin overview (GET /admin).

    Rendered by AdminDashboardController with route counts by status, variants
    in service now, active restrictions and reroutes, routes awaiting review,
    recent activity and the landmark total. Times use Asia/Manila.
--}}
@extends('layouts.admin')

@section('title', 'Overview')
@section('heading', 'Dashboard overview')
@section('subheading', 'What is published, what is in service now, and what needs review.')

@section('actions')
    <a class="btn btn-primary btn-small" href="{{ route('admin.routes.create') }}">New route</a>
    <a class="btn btn-ghost btn-small" href="{{ route('admin.schedules.index') }}">Schedules</a>
@endsection

@section('content')
    <div class="grid-cards" style="margin-bottom: 1.1rem;">
        <div class="stat-card">
            <div class="stat-card__value">{{ $routeCount }}</div>
            <div class="stat-card__label">Routes on file</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value">{{ $availableVariantCount }}</div>
            <div class="stat-card__label">Variants in service now</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value">{{ count($activeRestrictions) }}</div>
            <div class="stat-card__label">Active restrictions</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value">{{ count($activeReroutes) }}</div>
            <div class="stat-card__label">Active temporary reroutes</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value">{{ $landmarkCount }}</div>
            <div class="stat-card__label">Landmarks</div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <h2>Local evaluation clock</h2>
            <span class="badge badge--published">{{ $now->format('D, M j Y g:i A') }} · {{ config('sakay.timezone') }}</span>
        </div>
        <p class="muted" style="font-size: .84rem; margin: 0;">
            Route variants are selected against this Philippine local time, the day of week, effective dates,
            published schedules and active road restrictions. Variants outside their schedule are never offered.
        </p>
        <div style="display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .7rem;">
            @foreach (['draft', 'for_review', 'verified', 'published', 'archived'] as $status)
                <span class="badge badge--{{ $status }}">{{ str_replace('_', ' ', $status) }}: {{ $byStatus[$status] ?? 0 }}</span>
            @endforeach
        </div>
    </div>

    <div class="split">
        <section class="panel">
            <div class="panel-head">
                <h2>In service right now</h2>
                <a class="btn btn-ghost btn-small" href="{{ route('admin.schedules.index') }}">Manage schedules</a>
            </div>

            @if ($availableVariants === [])
                <p class="muted" style="font-size: .86rem; margin: 0;">
                    No variant is currently in service. Check schedules, route status and active restrictions.
                </p>
            @else
                <ul class="record-list">
                    @foreach ($availableVariants as $variant)
                        @php($routeRecord = $variant['_route'] ?? [])
                        <li>
                            <span>
                                <strong>{{ $routeRecord['code'] ?? '?' }}</strong>
                                {{ $routeRecord['name'] ?? '' }}
                                <span class="record-meta"> · {{ ucfirst($variant['direction'] ?? '') }} · {{ $variant['_schedule']['name'] ?? 'no schedule' }}</span>
                            </span>
                            <span class="badge">{{ $routeRecord['vehicle_type'] ?? 'vehicle' }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2>Needs review</h2>
                <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.index') }}">All routes</a>
            </div>

            @if ($pendingRoutes === [])
                <p class="muted" style="font-size: .86rem; margin: 0;">No draft or review-pending routes.</p>
            @else
                <ul class="record-list">
                    @foreach ($pendingRoutes as $pending)
                        <li>
                            <span>
                                <strong>{{ $pending['code'] }}</strong> {{ $pending['name'] }}
                                <span class="record-meta"> · updated {{ $pending['last_updated'] ?? 'unknown' }}</span>
                            </span>
                            <a class="btn btn-ghost btn-small" href="{{ route('admin.routes.edit', $pending['id']) }}">Review</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <div class="split">
        <section class="panel">
            <h2>Active road restrictions</h2>
            @if ($activeRestrictions === [])
                <p class="muted" style="font-size: .86rem; margin: 0;">No restriction is active at this time.</p>
            @else
                <ul class="record-list">
                    @foreach ($activeRestrictions as $restriction)
                        <li>
                            <span>
                                {{ $restriction['name'] }}
                                <span class="record-meta"> · {{ $restriction['start_time'] }}–{{ $restriction['end_time'] }}</span>
                            </span>
                            <span class="badge badge--sample">active</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="panel">
            <h2>Active temporary reroutes</h2>
            @if ($activeReroutes === [])
                <p class="muted" style="font-size: .86rem; margin: 0;">No reroute is inside its effective period.</p>
            @else
                <ul class="record-list">
                    @foreach ($activeReroutes as $reroute)
                        <li>
                            <span>
                                {{ $reroute['reason'] }}
                                <span class="record-meta"> · until {{ $reroute['end_at'] }}</span>
                            </span>
                            <span class="badge badge--for_review">{{ $reroute['status'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2>Recent changes</h2>
            <a class="btn btn-ghost btn-small" href="{{ route('admin.history.index') }}">Full history</a>
        </div>

        @if ($history === [])
            <p class="muted" style="font-size: .86rem; margin: 0;">No changes recorded yet.</p>
        @else
            <ul class="record-list">
                @foreach ($history as $entry)
                    <li>
                        <span>
                            {{ $entry['summary'] ?: $entry['action'] }}
                            <span class="record-meta"> · {{ $entry['at'] }} · {{ $entry['actor'] ?: 'system' }}</span>
                        </span>
                        <span class="badge">{{ $entry['action'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
