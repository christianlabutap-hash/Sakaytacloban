<?php

/*
 * SakayTacloban settings.
 *
 * Every value is env-driven so deployments can change data location, timezone,
 * the test-only time override, optional OSRM snapping, rush-hour notices and
 * backup retention without editing code.
 */

return [
    /*
    |--------------------------------------------------------------------------
    | Transportation data location
    |--------------------------------------------------------------------------
    | JSON reference data lives outside the public directory. Only the
    | TransportationDataProvider reads and writes these files.
    */
    'data_path' => env('SAKAY_DATA_PATH', base_path('data')),

    /*
    |--------------------------------------------------------------------------
    | Local time
    |--------------------------------------------------------------------------
    | All schedules and reroutes are evaluated in Philippine local time.
    */
    'timezone' => env('SAKAY_TIMEZONE', 'Asia/Manila'),

    /*
    |--------------------------------------------------------------------------
    | Testing aid: fix the "current" time
    |--------------------------------------------------------------------------
    | When enabled, /api/journeys accepts an "at" parameter (for example
    | 2026-12-02T07:30) so schedule variants can be tested. Disable this in
    | production so commuters always get the real local time.
    */
    'allow_time_override' => (bool) env('SAKAY_ALLOW_TIME_OVERRIDE', env('APP_ENV', 'production') !== 'production'),

    /*
    |--------------------------------------------------------------------------
    | Optional OSRM road snapping
    |--------------------------------------------------------------------------
    | Manual drawing always works. Road snapping is optional and only appears
    | as available when OSRM_BASE_URL is configured and reachable.
    */
    'osrm' => [
        'base_url' => env('OSRM_BASE_URL'),
        'profile' => env('OSRM_PROFILE', 'driving'),
        'timeout' => (int) env('OSRM_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Journey matching
    |--------------------------------------------------------------------------
    | The planner projects any picked point onto the stored route geometry, so
    | a commuter is not required to pick a landmark, terminal or loading point.
    |
    | max_walk_metres      How far a commuter may walk from a picked point to
    |                      the route they board or leave (500 m limit).
    | transfer_walk_metres How far they may walk between two connecting routes.
    | stop_snap_metres     Use a recorded stop when the route passes this close
    |                      to the picked point; otherwise the exact road point.
    | max_transfers        Extra rides searched for after the first one.
    */
    'planner' => [
        'max_walk_metres' => (int) env('SAKAY_MAX_WALK_METRES', 500),
        'transfer_walk_metres' => (int) env('SAKAY_TRANSFER_WALK_METRES', 500),
        'stop_snap_metres' => (int) env('SAKAY_STOP_SNAP_METRES', 250),
        'max_transfers' => (int) env('SAKAY_MAX_TRANSFERS', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Walking segments
    |--------------------------------------------------------------------------
    | Every walk in a recommended journey (start to boarding point, between
    | connecting routes, drop-off to destination) must be no more than
    | max_metres. When an OSRM server is configured the distance is the measured
    | pedestrian route using the foot profile; otherwise it is an estimate of
    | the straight line times detour_factor, which is deliberately longer than
    | the straight line so a walk is never understated.
    */
    'walking' => [
        'max_metres' => (int) env('SAKAY_MAX_WALK_METRES', 500),
        'detour_factor' => (float) env('SAKAY_WALK_DETOUR_FACTOR', 1.35),
        'osrm_profile' => env('SAKAY_WALK_OSRM_PROFILE', 'foot'),
        'osrm_timeout' => (int) env('SAKAY_WALK_OSRM_TIMEOUT', 6),
        'osrm_max_calls' => (int) env('SAKAY_WALK_OSRM_MAX_CALLS', 24),

        // Side of the road. The stored route path is the road centreline, so
        // a point further than road_side_metres to one side is on that kerb.
        // Traffic keeps right, so passengers board and alight from the right
        // of the direction of travel; a point across the road is only
        // accepted when a pedestrian route can prove the crossing.
        'road_side_metres' => (float) env('SAKAY_ROAD_SIDE_METRES', 12),

        // A point farther than this from the centreline is not beside the road
        // (it is up a side street or set back), so no kerb is assumed for it.
        'road_max_side_metres' => (float) env('SAKAY_ROAD_MAX_SIDE_METRES', 35),
        'boarding_side' => env('SAKAY_BOARDING_SIDE', 'right'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rush hour windows
    |--------------------------------------------------------------------------
    | These sample weekday windows drive the rush-hour notice commuters see in
    | the planner. Adjust them once TOMECO supplies observed peak periods.
    */
    'rush_hours' => [
        [
            'label' => 'morning rush hour',
            'days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'start_time' => '06:30',
            'end_time' => '08:30',
        ],
        [
            'label' => 'evening rush hour',
            'days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'start_time' => '16:30',
            'end_time' => '18:30',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Backup retention
    |--------------------------------------------------------------------------
    | Every write copies the previous JSON file to data/backups first.
    */
    'backup_keep' => (int) env('SAKAY_BACKUP_KEEP', 40),
];
