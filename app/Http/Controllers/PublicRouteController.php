<?php

namespace App\Http\Controllers;

use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;

/**
 * Commuter-facing route directory.
 *
 * Mirrors the planner's visibility rules: only verified/published routes and
 * variants are listed, and nothing here writes transportation data.
 */
class PublicRouteController extends Controller
{
    /** Route statuses commuters are allowed to see (drafts stay hidden). */
    protected const COMMUTER_STATUSES = ['verified', 'published'];

    /** Short display labels, kept in calendar order for stable formatting. */
    protected const DAY_LABELS = [
        'mon' => 'Mon',
        'tue' => 'Tue',
        'wed' => 'Wed',
        'thu' => 'Thu',
        'fri' => 'Fri',
        'sat' => 'Sat',
        'sun' => 'Sun',
    ];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /**
     * Build the browse page (`GET /routes`).
     *
     * Filters published routes by free-text search (code, name, description,
     * signage and stop names) and by vehicle type, then adds the origin /
     * destination names, operating windows and a live "in service" flag.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $vehicle = (string) $request->query('vehicle', '');

        if (! in_array($vehicle, ['jeepney', 'multicab'], true)) {
            $vehicle = '';
        }

        $now = $this->schedule->now();
        $landmarkNames = $this->landmarkNames();

        $cards = [];

        foreach ($this->data->routes() as $route) {
            if (! in_array($route['status'] ?? null, self::COMMUTER_STATUSES, true)) {
                continue;
            }

            if ($vehicle !== '' && ($route['vehicle_type'] ?? null) !== $vehicle) {
                continue;
            }

            $variants = $this->visibleVariants((string) ($route['id'] ?? ''));
            $stops = $this->routeStopNames($variants, $landmarkNames);
            $windows = $this->routeWindows($variants);

            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $route['code'] ?? '',
                    $route['name'] ?? '',
                    $route['description'] ?? '',
                    $route['signage'] ?? '',
                    implode(' ', $stops),
                ]));

                if (! str_contains($haystack, strtolower($search))) {
                    continue;
                }
            }

            $cards[] = [
                'route' => $route,
                'origin' => $landmarkNames[$route['origin_landmark_id'] ?? ''] ?? null,
                'destination' => $landmarkNames[$route['destination_landmark_id'] ?? ''] ?? null,
                'stops' => $stops,
                'windows' => $windows,
                'in_service_now' => $this->anyAvailableNow($variants, $now),
            ];
        }

        usort($cards, fn (array $a, array $b) => strcmp((string) ($a['route']['code'] ?? ''), (string) ($b['route']['code'] ?? '')));

        return view('routes.index', [
            'cards' => $cards,
            'search' => $search,
            'vehicle' => $vehicle,
            'nowLabel' => $now->format('D, M j · g:i A'),
            'timezone' => $this->schedule->timezone(),
            'dataLabel' => $this->data->raw('routes')['_meta']['label'] ?? 'SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION',
        ]);
    }

    /**
     * Render one published route (`GET /routes/{code}`).
     *
     * Builds the visible direction windows with their stops, the fare
     * reference and the GeoJSON payload the Leaflet map draws. Unknown or
     * unpublished codes return 404 rather than revealing draft data.
     */
    public function show(string $code)
    {
        $route = $this->data->routeByCode($code);

        abort_if($route === null || ! in_array($route['status'] ?? null, self::COMMUTER_STATUSES, true), 404, 'Route not found.');

        $now = $this->schedule->now();
        $landmarkNames = $this->landmarkNames();
        $landmarkById = [];

        foreach ($this->data->landmarks() as $landmark) {
            if (isset($landmark['id'])) {
                $landmarkById[$landmark['id']] = $landmark;
            }
        }

        $services = [];
        $mapVariants = [];

        foreach ($this->visibleVariants((string) ($route['id'] ?? '')) as $variant) {
            $schedule = $this->data->scheduleById($variant['schedule_id'] ?? null);
            $stops = [];

            // An active temporary reroute supplies temporary stops when it has
            // them; otherwise the route's normal stop order is kept.
            foreach ($this->schedule->effectiveStops($variant, $now) as $landmarkId) {
                $landmark = $landmarkById[$landmarkId] ?? null;

                if ($landmark === null) {
                    continue;
                }

                $stops[] = [
                    'id' => $landmarkId,
                    'name' => $landmark['name'] ?? null,
                    'barangay' => $landmark['barangay'] ?? null,
                    'lat' => is_numeric($landmark['lat'] ?? null) ? (float) $landmark['lat'] : null,
                    'lng' => is_numeric($landmark['lng'] ?? null) ? (float) $landmark['lng'] : null,
                ];
            }

            // Commuters must receive the alternative path while a reroute is in
            // effect, then automatically fall back to the stored route path.
            $reroute = $this->schedule->activeReroute($variant, $now);
            $geometry = $this->data->geometryById($this->schedule->effectiveGeometryId($variant, $now));
            $coordinates = is_array($geometry['coordinates'] ?? null) ? $geometry['coordinates'] : [];
            $availableNow = $this->schedule->variantIsAvailable($variant, $now);

            $label = trim(sprintf(
                '%s · %s',
                $schedule['name'] ?? 'Service window',
                $this->directionLabel($variant['direction'] ?? null)
            ));

            $service = [
                'variant' => $variant,
                'direction' => $variant['direction'] ?? null,
                'direction_label' => $this->directionLabel($variant['direction'] ?? null),
                'schedule' => $schedule,
                'days_label' => $this->daysLabel($schedule['days'] ?? []),
                'start_time' => (string) ($schedule['start_time'] ?? ''),
                'time_label' => $this->timeRangeLabel($schedule['start_time'] ?? null, $schedule['end_time'] ?? null),
                'effective_label' => $this->effectiveLabel($schedule),
                'stops' => $stops,
                'available_now' => $availableNow,
                'has_path' => count($coordinates) >= 2,
                'rerouted' => $reroute !== null,
                'reroute_reason' => $reroute['reason'] ?? null,
            ];

            $services[] = $service;

            if ($service['has_path']) {
                $mapVariants[] = [
                    'id' => $variant['id'] ?? $label,
                    'label' => $label,
                    'direction' => $variant['direction'] ?? null,
                    'vehicle_type' => $route['vehicle_type'] ?? 'jeepney',
                    'coordinates' => $coordinates,
                    'stops' => array_values(array_filter($stops, fn (array $stop) => $stop['lat'] !== null && $stop['lng'] !== null)),
                ];
            }
        }

        // Outbound first, then return, each in start-time order.
        usort($services, function (array $a, array $b) {
            return [$a['direction'] === 'outbound' ? 0 : 1, $a['start_time']]
                <=>
                [$b['direction'] === 'outbound' ? 0 : 1, $b['start_time']];
        });

        $fare = $this->data->fareByRef($route['fare_reference'] ?? null);

        return view('routes.show', [
            'route' => $route,
            'origin' => $landmarkNames[$route['origin_landmark_id'] ?? ''] ?? null,
            'destination' => $landmarkNames[$route['destination_landmark_id'] ?? ''] ?? null,
            'services' => $services,
            'mapVariants' => $mapVariants,
            'fare' => $fare,
            'nowLabel' => $now->format('D, M j · g:i A'),
            'timezone' => $this->schedule->timezone(),
            'dataLabel' => $this->data->raw('routes')['_meta']['label'] ?? 'SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION',
        ]);
    }

    /**
     * Variants of a route whose status commuters may see.
     *
     * Uses the same rule as the planner so drafts never leak through the
     * directory.
     *
     * @return array<int, array>
     */
    protected function visibleVariants(string $routeId): array
    {
        return array_values(array_filter(
            $this->data->variantsForRoute($routeId),
            fn (array $variant) => $this->schedule->areCommutersAllowedToSee($variant['status'] ?? null)
        ));
    }

    /**
     * Collect the unique stop names across all variants of a route.
     *
     * Used both for the card summary and as searchable text, so a commuter can
     * find a route by the places it passes through.
     *
     * @param  array<int, array>  $variants
     * @param  array<string, string>  $landmarkNames
     * @return array<int, string>
     */
    protected function routeStopNames(array $variants, array $landmarkNames): array
    {
        $names = [];

        foreach ($variants as $variant) {
            foreach ($variant['stops'] ?? [] as $landmarkId) {
                $name = $landmarkNames[$landmarkId] ?? null;

                if ($name !== null && ! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * Group a route's schedules into unique operating windows for the cards.
     *
     * Several variants can share one schedule (outbound + return), so results
     * are keyed by schedule id and list every direction that uses it.
     *
     * @param  array<int, array>  $variants
     * @return array<int, array{name: string, days: string, time: string, direction: string}>
     */
    protected function routeWindows(array $variants): array
    {
        $windows = [];

        foreach ($variants as $variant) {
            $schedule = $this->data->scheduleById($variant['schedule_id'] ?? null);

            if (! $schedule || ! $this->schedule->areCommutersAllowedToSee($schedule['status'] ?? null)) {
                continue;
            }

            $key = (string) ($schedule['id'] ?? '');
            $direction = $this->directionLabel($variant['direction'] ?? null);

            if (! isset($windows[$key])) {
                $windows[$key] = [
                    'name' => $schedule['name'] ?? 'Service window',
                    'days' => $this->daysLabel($schedule['days'] ?? []),
                    'time' => $this->timeRangeLabel($schedule['start_time'] ?? null, $schedule['end_time'] ?? null),
                    'directions' => [],
                ];
            }

            if (! in_array($direction, $windows[$key]['directions'], true)) {
                $windows[$key]['directions'][] = $direction;
            }
        }

        return array_values($windows);
    }

    /** True when at least one variant is in service at the supplied time. */
    protected function anyAvailableNow(array $variants, $now): bool
    {
        foreach ($variants as $variant) {
            if ($this->schedule->variantIsAvailable($variant, $now)) {
                return true;
            }
        }

        return false;
    }

    /** Turn a stored direction value into the label shown to commuters. */
    protected function directionLabel(?string $direction): string
    {
        return match (strtolower((string) $direction)) {
            'outbound' => 'Outbound',
            'return' => 'Return',
            default => 'Direction',
        };
    }

    /**
     * Landmark id => display name lookup.
     *
     * Routes store landmark ids; views should never have to resolve those
     * themselves.
     *
     * @return array<string, string>
     */
    protected function landmarkNames(): array
    {
        $names = [];

        foreach ($this->data->landmarks() as $landmark) {
            if (isset($landmark['id'])) {
                $names[$landmark['id']] = (string) ($landmark['name'] ?? $landmark['id']);
            }
        }

        return $names;
    }

    /**
     * Collapse a schedule's day list into the shortest readable label.
     *
     * Produces "Daily", "Monday to Friday", etc., falling back to a comma
     * list for unusual combinations. Empty input means every day.
     *
     * @param  array<int, string>  $days
     */
    protected function daysLabel(array $days): string
    {
        $ordered = array_keys(self::DAY_LABELS);
        $days = array_values(array_intersect($ordered, array_map('strtolower', $days)));

        if ($days === []) {
            return 'Every day';
        }

        if (count($days) === 7) {
            return 'Daily';
        }

        if ($days === ['mon', 'tue', 'wed', 'thu', 'fri']) {
            return 'Monday to Friday';
        }

        if ($days === ['sat', 'sun']) {
            return 'Saturday and Sunday';
        }

        return implode(', ', array_map(fn (string $day) => self::DAY_LABELS[$day], $days));
    }

    /** Format a schedule window as "5:00 AM – 8:59 AM". */
    protected function timeRangeLabel(?string $start, ?string $end): string
    {
        $startLabel = $this->timeLabel($start);
        $endLabel = $this->timeLabel($end);

        if ($startLabel === null || $endLabel === null) {
            return 'Time not published';
        }

        return $startLabel.' – '.$endLabel;
    }

    /**
     * Convert a stored 24-hour "H:i" time to a 12-hour label.
     *
     * Returns null for missing or malformed values so callers can show a
     * "not published" fallback instead of a broken time.
     */
    protected function timeLabel(?string $time): ?string
    {
        if ($time === null || ! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($time), $matches)) {
            return null;
        }

        $hour = (int) $matches[1];
        $minute = $matches[2];
        $suffix = $hour >= 12 ? 'PM' : 'AM';
        $display = $hour % 12 === 0 ? 12 : $hour % 12;

        return $display.':'.$minute.' '.$suffix;
    }

    /** Describe a schedule's effective date range in words. */
    protected function effectiveLabel(?array $schedule): string
    {
        $from = $schedule['effective_from'] ?? null;
        $to = $schedule['effective_to'] ?? null;

        if ($from && $to) {
            return $from.' to '.$to;
        }

        if ($from) {
            return 'From '.$from;
        }

        if ($to) {
            return 'Until '.$to;
        }

        return 'No end date recorded';
    }
}
