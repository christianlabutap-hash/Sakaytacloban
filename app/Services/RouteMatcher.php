<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * Finds direct (A → B) and single-transfer (A → B → C) journeys.
 *
 * Rules:
 *  - only route variants that are published/verified and in service now;
 *  - a direct journey is always preferred and shown alone when it exists;
 *  - a transfer is offered only when the transfer location is a recorded
 *    transfer point that is served by both routes;
 *  - transfers are rejected when a route runs the wrong direction or is
 *    blocked by an active road restriction.
 */
class RouteMatcher
{
    protected const MAX_RESULTS = 5;

    // A pinned spot further than this from every loading/unloading point (or
    // stop) is outside walking distance, so the planner asks for a closer pin
    // instead.
    protected const MAX_WALK_METRES = 500;

    /** @var array<int, array> */
    protected array $notices = [];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
        protected RouteGeometryService $geometry,
        protected FareCalculator $fares,
        protected JourneyInstructionService $instructions,
    ) {}

    /**
     * Main planner entry point: find journeys between two landmarks (or pins).
     *
     * Pins are resolved to the nearest usable loading/unloading point first.
     * Direct journeys win over transfers, and every answer carries the search
     * context, advisories and a sample-data label. User-facing messages explain
     * why nothing was found instead of returning an empty list.
     *
     * @return array{
     *     context: array,
     *     journeys: array<int, array>,
     *     message: string|null,
     *     data_label: string
     * }
     */
    public function plan(?string $originId, ?string $destinationId, ?string $at = null, string $category = 'regular', ?array $originPin = null, ?array $destinationPin = null): array
    {
        $now = $this->schedule->now($at);
        // Notices belong to one search only.
        $this->notices = [];
        $origin = $this->data->landmarkById($originId);
        $destination = $this->data->landmarkById($destinationId);
        $dataLabel = (string) ($this->data->raw('routes')['_meta']['label'] ?? 'SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION');

        $context = [
            'origin' => $origin ? $this->landmarkSummary($origin) : null,
            'destination' => $destination ? $this->landmarkSummary($destination) : null,
            'at' => $now->format('Y-m-d H:i'),
            'at_label' => $now->format('D, M j Y g:i A'),
            'day' => strtolower($now->format('D')),
            'timezone' => $this->schedule->timezone(),
            'category' => $category,
            'category_label' => FareCalculator::categoryLabel($category),
            'data_label' => $dataLabel,
        ];

        if (! $destination && ! $this->isPin($destinationPin)) {
            return $this->result($context, [], $dataLabel, 'Choose a destination to see journeys.');
        }

        $prepared = $this->prepareVariants($now);
        $this->notices = $this->rushHourNotices($now);
        $pin = null;
        $endPin = null;

        // A pinned spot on the map is not a landmark. Resolve each pin to the
        // closest stop on a route, then add walking steps at both ends.
        $originIsPin = $origin === null && $this->isPin($originPin);
        $destinationIsPin = $destination === null && $this->isPin($destinationPin);

        if ($originIsPin && $destinationIsPin) {
            $pair = $this->nearestStopPair($prepared, $originPin, $destinationPin);

            if ($pair === null) {
                return $this->result(
                    $context,
                    [],
                    $dataLabel,
                    'No single direction has a loading or unloading point within about 500 m of both pinned spots. Pin spots nearer the same route, or choose landmarks to allow a transfer.'
                );
            }

            [$pin, $endPin] = $pair;
        } elseif ($destinationIsPin) {
            $endPin = $origin === null
                ? $this->nearestStopAnywhere($prepared, $destinationPin)
                : $this->nearestStopAfter($prepared, $origin['id'], $destinationPin);

            if ($endPin === null) {
                return $this->result(
                    $context,
                    [],
                    $dataLabel,
                    'No loading or unloading point is within about 500 m of that pinned destination. Pin a spot nearer a route or choose a landmark instead.'
                );
            }
        }

        if ($endPin !== null) {
            $destination = $this->data->landmarkById($endPin['stop_id']);
            $context['destination'] = $destination ? $this->landmarkSummary($destination) : null;
            $context['destination_pin'] = $endPin;
        }

        if (! $destination) {
            return $this->result(
                $context,
                [],
                $dataLabel,
                'No loading or unloading point is within about 500 m of that pinned spot for this destination. Pin a spot nearer a route or choose a landmark instead.'
            );
        }

        if ($originIsPin && $pin === null) {
            $pin = $this->nearestStopBefore(
                $prepared,
                $destination['id'],
                $originPin
            );

            if ($pin === null) {
                return $this->result(
                    $context,
                    [],
                    $dataLabel,
                    'No loading or unloading point is within about 500 m of that pinned spot for this destination. Pin a spot nearer a route or choose a landmark instead.'
                );
            }
        }

        if ($pin !== null) {
            $originId = $pin['stop_id'];
            $origin = $this->data->landmarkById($originId);
            $context['origin'] = $origin ? $this->landmarkSummary($origin) : null;
            $context['origin_pin'] = $pin;
        }

        if (! $origin) {
            return $this->result($context, [], $dataLabel, 'Choose a starting point to see journeys.');
        }

        $this->notices = array_merge(
            $this->notices,
            $this->oneWayNotices($prepared, $origin, $destination, $now)
        );

        if ($origin['id'] === $destination['id']) {
            return $this->result($context, [], $dataLabel, 'Your starting point and destination are the same place.');
        }

        $direct = $this->findDirectJourneys($prepared, $origin['id'], $destination['id'], $now, $category);

        if ($direct !== []) {
            usort($direct, fn (array $a, array $b) => $a['sort_distance'] <=> $b['sort_distance']);
            $journeys = array_map(
                fn (array $journey) => $this->finalise($this->attachPins($journey, $pin, $endPin)),
                array_slice($direct, 0, self::MAX_RESULTS)
            );

            return $this->result($context, $journeys, $dataLabel, null);
        }

        $transfers = $this->findTransferJourneys($prepared, $origin['id'], $destination['id'], $now, $category);
        usort($transfers, fn (array $a, array $b) => $a['sort_distance'] <=> $b['sort_distance']);
        $journeys = array_map(
            fn (array $journey) => $this->finalise($this->attachPins($journey, $pin, $endPin)),
            array_slice($transfers, 0, self::MAX_RESULTS)
        );

        if ($journeys === []) {
            return $this->result(
                $context,
                [],
                $dataLabel,
                'No direct or one-transfer journey is available between these points at '.$context['at_label']
                .'. Routes may be unpublished, outside their operating schedule, or blocked by a road restriction.'
            );
        }

        return $this->result($context, $journeys, $dataLabel, null);
    }

    // ---------------------------------------------------------------------
    // Matching
    // ---------------------------------------------------------------------

    /**
     * Snapshot the variants in service right now in a shape that is fast to
     * search: stop list plus stop id => index map for direction checks.
     *
     * Variants with fewer than two stops cannot carry a passenger and are
     * skipped.
     *
     * @return array<int, array{variant: array, stops: array, positions: array}>
     */
    protected function prepareVariants(CarbonImmutable $now): array
    {
        $prepared = [];

        foreach ($this->schedule->availableVariants($now) as $variant) {
            $stops = $this->schedule->effectiveStops($variant, $now);

            if (count($stops) < 2) {
                continue;
            }

            $prepared[] = [
                'variant' => $variant,
                'stops' => $stops,
                'positions' => array_flip($stops),
            ];
        }

        return $prepared;
    }

    /**
     * Direct journeys: variants that visit the origin before the destination.
     *
     * Results are deduplicated by route, direction and stop order so the same
     * ride is not listed twice.
     */
    protected function findDirectJourneys(array $prepared, string $originId, string $destinationId, CarbonImmutable $now, string $category): array
    {
        $journeys = [];
        $seen = [];

        foreach ($prepared as $candidate) {
            $positions = $candidate['positions'];

            if (! isset($positions[$originId], $positions[$destinationId])) {
                continue;
            }

            if ($positions[$originId] >= $positions[$destinationId]) {
                continue;
            }

            $leg = $this->buildLeg($candidate, $originId, $destinationId, $now, $category);
            $key = $leg['route']['id'].'|'.$leg['variant']['direction'].'|'.implode('>', $candidate['stops']);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $journey = [
                'id' => 'direct-'.md5($key),
                'type' => 'direct',
                'summary' => $this->directSummary($leg),
                'legs' => [$leg],
                'transfer' => null,
                'markers' => [
                    $this->marker('A', 'origin', $leg['board']['landmark']),
                    $this->marker('B', 'destination', $leg['alight']['landmark']),
                ],
                'fare' => $this->fares->total([$leg['fare']]),
                'sort_distance' => $leg['distance_km'],
                'is_sample' => $leg['is_sample'],
            ];

            $journeys[] = $journey;
        }

        return $journeys;
    }

    /**
     * One-transfer journeys: first route reaches a shared transfer stop, the
     * second continues onward without doubling back.
     *
     * A candidate is only kept when a recorded transfer point exists and lists
     * both routes as served.
     */
    protected function findTransferJourneys(array $prepared, string $originId, string $destinationId, CarbonImmutable $now, string $category): array
    {
        $journeys = [];
        $seen = [];

        foreach ($prepared as $first) {
            if (! isset($first['positions'][$originId])) {
                continue;
            }

            $originIndex = $first['positions'][$originId];
            $firstStops = $first['stops'];

            foreach ($prepared as $second) {
                if ($second['variant']['route_id'] === $first['variant']['route_id']) {
                    continue;
                }

                if (! isset($second['positions'][$destinationId])) {
                    continue;
                }

                $destinationIndex = $second['positions'][$destinationId];

                for ($index = $originIndex + 1, $count = count($firstStops); $index < $count; $index++) {
                    $transferId = $firstStops[$index];

                    if (! isset($second['positions'][$transferId])) {
                        continue;
                    }

                    // The second vehicle must travel onward, not backwards.
                    if ($second['positions'][$transferId] >= $destinationIndex) {
                        continue;
                    }

                    $transferPoint = $this->data->transferPointFor($transferId);

                    if (! $transferPoint || ! $this->transferPointServesRoutes($transferPoint, $first, $second)) {
                        continue;
                    }

                    $firstLeg = $this->buildLeg($first, $originId, $transferId, $now, $category);
                    $secondLeg = $this->buildLeg($second, $transferId, $destinationId, $now, $category);

                    $key = $firstLeg['route']['id'].'|'.$secondLeg['route']['id'].'|'.$transferId;

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;

                    $journey = [
                        'id' => 'transfer-'.md5($key),
                        'type' => 'transfer',
                        'summary' => $this->transferSummary($firstLeg, $secondLeg, $transferPoint),
                        'legs' => [$firstLeg, $secondLeg],
                        'transfer' => [
                            'landmark' => $firstLeg['alight']['landmark'],
                            'transfer_point' => $transferPoint,
                        ],
                        'markers' => [
                            $this->marker('A', 'origin', $firstLeg['board']['landmark']),
                            $this->marker('B', 'transfer', $firstLeg['alight']['landmark']),
                            $this->marker('C', 'destination', $secondLeg['alight']['landmark']),
                        ],
                        'fare' => $this->fares->total([$firstLeg['fare'], $secondLeg['fare']]),
                        'sort_distance' => $firstLeg['distance_km'] + $secondLeg['distance_km'],
                        'is_sample' => $firstLeg['is_sample'] || $secondLeg['is_sample'],
                    ];

                    $journeys[] = $journey;
                }
            }
        }

        return $journeys;
    }

    /**
     * True when the transfer point is recorded as served by both routes.
     *
     * An empty served_by_route_ids list is treated as "no restriction" for
     * backwards compatibility with older sample records.
     */
    protected function transferPointServesRoutes(array $transferPoint, array $first, array $second): bool
    {
        $served = $transferPoint['served_by_route_ids'] ?? [];

        if ($served === []) {
            return true;
        }

        return in_array($first['variant']['route_id'], $served, true)
            && in_array($second['variant']['route_id'], $served, true);
    }

    // ---------------------------------------------------------------------
    // Building blocks
    // ---------------------------------------------------------------------

    /** True when the value looks like a map pin with numeric lat/lng. */
    protected function isPin(?array $pin): bool
    {
        return is_array($pin)
            && is_numeric($pin['lat'] ?? null)
            && is_numeric($pin['lng'] ?? null);
    }

    /**
     * Straight-line distance from a pinned spot to a landmark, in metres.
     */
    protected function walkMetres(array $pin, array $landmark): ?int
    {
        if (! isset($landmark['lat'], $landmark['lng'])) {
            return null;
        }

        $km = RouteGeometryService::haversineKm(
            (float) $pin['lat'],
            (float) $pin['lng'],
            (float) $landmark['lat'],
            (float) $landmark['lng']
        );

        return (int) round($km * 1000);
    }

    /**
     * The curbside spot where vehicles actually load (pick up) or unload (drop
     * off) passengers for a stop. When TOMECO has not pinned one, the landmark
     * itself is the fallback.
     *
     * @return array{lat: float, lng: float, name: ?string, walk_metres: ?int, loading_point: ?array}|null
     */
    protected function stopAccess(string $stopId, array $pin, ?string $kind): ?array
    {
        $landmark = $this->data->landmarkById($stopId);

        if (! $landmark || ! isset($landmark['lat'], $landmark['lng'])) {
            return null;
        }

        $best = null;
        $bestMetres = null;

        foreach ($this->data->loadingPointsForLandmark($stopId) as $point) {
            if (! $this->loadingPointMatches($point, $kind)) {
                continue;
            }

            if (! isset($point['lat'], $point['lng'])) {
                continue;
            }

            $metres = $this->walkMetres($pin, $point);

            if ($metres === null) {
                continue;
            }

            if ($bestMetres === null || $metres < $bestMetres) {
                $best = $point;
                $bestMetres = $metres;
            }
        }

        if ($best !== null && $bestMetres !== null && $bestMetres <= self::MAX_WALK_METRES) {
            return [
                'lat' => (float) $best['lat'],
                'lng' => (float) $best['lng'],
                'name' => $best['name'] ?? $landmark['name'] ?? null,
                'walk_metres' => $bestMetres,
                'loading_point' => [
                    'id' => $best['id'] ?? null,
                    'name' => $best['name'] ?? null,
                    'kind' => $best['kind'] ?? 'both',
                    'lat' => (float) $best['lat'],
                    'lng' => (float) $best['lng'],
                ],
            ];
        }

        return [
            'lat' => (float) $landmark['lat'],
            'lng' => (float) $landmark['lng'],
            'name' => $landmark['name'] ?? null,
            'walk_metres' => $this->walkMetres($pin, $landmark),
            'loading_point' => null,
        ];
    }

    /**
     * A loading point only serves one end of a trip: boarding (loading),
     * alighting (unloading), or both.
     */
    protected function loadingPointMatches(array $point, ?string $kind): bool
    {
        if ($kind === null) {
            return true;
        }

        $pointKind = $point['kind'] ?? 'both';

        return $pointKind === 'both' || $pointKind === $kind;
    }

    /**
     * Closest loading point before the destination on any direction that reaches
     * the destination. The straight-line distance is an estimate for the walking
     * instructions shown before boarding.
     */
    protected function nearestStopBefore(array $prepared, string $destinationId, array $pin): ?array
    {
        $best = null;

        foreach ($prepared as $candidate) {
            $positions = $candidate['positions'];

            if (! isset($positions[$destinationId])) {
                continue;
            }

            $destinationIndex = $positions[$destinationId];

            foreach ($candidate['stops'] as $stopId) {
                if (! isset($positions[$stopId]) || $positions[$stopId] >= $destinationIndex) {
                    continue;
                }

                $best = $this->considerStop($best, $candidate, (string) $stopId, $pin, 'loading');
            }
        }

        return $best;
    }

    /**
     * Closest unloading point after the origin on any direction that serves the
     * origin. This is where a commuter pinning a destination gets off.
     */
    protected function nearestStopAfter(array $prepared, string $originId, array $pin): ?array
    {
        $best = null;

        foreach ($prepared as $candidate) {
            $positions = $candidate['positions'];

            if (! isset($positions[$originId])) {
                continue;
            }

            $originIndex = $positions[$originId];

            foreach ($candidate['stops'] as $stopId) {
                if (! isset($positions[$stopId]) || $positions[$stopId] <= $originIndex) {
                    continue;
                }

                $best = $this->considerStop($best, $candidate, (string) $stopId, $pin, 'unloading');
            }
        }

        return $best;
    }

    /**
     * Closest usable stop on any available direction, used when the destination
     * is pinned but no origin landmark has been chosen yet.
     */
    protected function nearestStopAnywhere(array $prepared, array $pin): ?array
    {
        $best = null;

        foreach ($prepared as $candidate) {
            foreach ($candidate['stops'] as $stopId) {
                $best = $this->considerStop($best, $candidate, (string) $stopId, $pin, null);
            }
        }

        return $best;
    }

    /**
     * Best board/alight pair for two pinned spots on the same direction, so the
     * total walking at both ends is as short as possible.
     *
     * @return array{0: array, 1: array}|null
     */
    protected function nearestStopPair(array $prepared, array $originPin, array $destinationPin): ?array
    {
        $best = null;

        foreach ($prepared as $candidate) {
            $stops = $candidate['stops'];
            $count = count($stops);

            for ($board = 0; $board < $count; $board++) {
                $boardStopId = (string) $stops[$board];
                $boardAccess = $this->stopAccess($boardStopId, $originPin, 'loading');

                if ($boardAccess === null
                    || $boardAccess['walk_metres'] === null
                    || $boardAccess['walk_metres'] > self::MAX_WALK_METRES) {
                    continue;
                }

                $boardLandmark = $this->data->landmarkById($boardStopId) ?? [];

                for ($alight = $board + 1; $alight < $count; $alight++) {
                    $alightStopId = (string) $stops[$alight];
                    $alightAccess = $this->stopAccess($alightStopId, $destinationPin, 'unloading');

                    if ($alightAccess === null
                        || $alightAccess['walk_metres'] === null
                        || $alightAccess['walk_metres'] > self::MAX_WALK_METRES) {
                        continue;
                    }

                    $alightLandmark = $this->data->landmarkById($alightStopId) ?? [];
                    $total = $boardAccess['walk_metres'] + $alightAccess['walk_metres'];

                    if ($best === null || $total < $best['total']) {
                        $best = [
                            'total' => $total,
                            'origin' => $this->pinSummary($candidate, $boardStopId, $boardLandmark, $originPin, $boardAccess),
                            'destination' => $this->pinSummary($candidate, $alightStopId, $alightLandmark, $destinationPin, $alightAccess),
                        ];
                    }
                }
            }
        }

        return $best === null ? null : [$best['origin'], $best['destination']];
    }

    /**
     * Keep whichever stop has the shortest acceptable walk from the pin.
     *
     * Stops beyond MAX_WALK_METRES are ignored rather than offered as a long
     * walk.
     */
    protected function considerStop(?array $best, array $candidate, string $stopId, array $pin, ?string $kind = null): ?array
    {
        $access = $this->stopAccess($stopId, $pin, $kind);

        if ($access === null
            || $access['walk_metres'] === null
            || $access['walk_metres'] > self::MAX_WALK_METRES) {
            return $best;
        }

        if ($best !== null && $access['walk_metres'] >= $best['walk_metres']) {
            return $best;
        }

        $landmark = $this->data->landmarkById($stopId) ?? [];

        return $this->pinSummary($candidate, $stopId, $landmark, $pin, $access);
    }

    /** Shape a resolved pin/stop pair for the planner payload and map. */
    protected function pinSummary(array $candidate, string $stopId, array $landmark, array $pin, array $access): array
    {
        return [
            'stop_id' => $stopId,
            'stop_name' => $landmark['name'] ?? null,
            'stop_lat' => $access['lat'],
            'stop_lng' => $access['lng'],
            'walk_metres' => $access['walk_metres'],
            'lat' => (float) $pin['lat'],
            'lng' => (float) $pin['lng'],
            'route_id' => $candidate['variant']['route_id'] ?? null,
            'access_name' => $access['name'],
            'loading_point' => $access['loading_point'],
        ];
    }

    // ---------------------------------------------------------------------
    // Commuter notices
    // ---------------------------------------------------------------------

    /**
     * Rush-hour advisories configured in config/sakay.php.
     *
     * @return array<int, array>
     */
    protected function rushHourNotices(CarbonImmutable $now): array
    {
        $notices = [];

        foreach ((array) config('sakay.rush_hours', []) as $window) {
            if (! is_array($window)) {
                continue;
            }

            if (! $this->schedule->dayApplies((array) ($window['days'] ?? []), $now)) {
                continue;
            }

            if (! $this->schedule->timeApplies($window['start_time'] ?? null, $window['end_time'] ?? null, $now)) {
                continue;
            }

            $label = (string) ($window['label'] ?? 'rush hour');
            $windowLabel = $this->timeWindow($window['start_time'] ?? null, $window['end_time'] ?? null);

            $notices[] = [
                'kind' => 'rush_hour',
                'title' => 'Rush hour: '.ucfirst($label),
                'detail' => 'It is the '.$label.($windowLabel ? ' ('.$windowLabel.')' : '')
                    .' on a weekday. Vehicles may be full and run late, so allow extra time and expect busy loading points.'
                    .' Sample estimate – not an official service alert.',
                'start_time' => $window['start_time'] ?? null,
                'end_time' => $window['end_time'] ?? null,
            ];
        }

        return $notices;
    }

    /**
     * Active, verified one-way rules on a road that serves this trip.
     *
     * @return array<int, array>
     */
    protected function oneWayNotices(array $prepared, array $origin, array $destination, CarbonImmutable $now): array
    {
        $relevantRoutes = [];

        foreach ($prepared as $candidate) {
            $stops = $candidate['stops'];

            if (! in_array($origin['id'] ?? null, $stops, true)
                && ! in_array($destination['id'] ?? null, $stops, true)) {
                continue;
            }

            $routeId = $candidate['variant']['route_id'] ?? null;

            if ($routeId !== null) {
                $relevantRoutes[$routeId] = true;
            }
        }

        if ($relevantRoutes === []) {
            return [];
        }

        $variantRoutes = [];
        foreach ($this->data->variants() as $variant) {
            $variantRoutes[(string) ($variant['id'] ?? '')] = $variant['route_id'] ?? null;
        }

        $notices = [];

        foreach ($this->data->restrictions() as $restriction) {
            if (! $this->schedule->restrictionIsActive($restriction, $now)) {
                continue;
            }

            $affectsTrip = false;

            foreach ((array) ($restriction['prohibited_variant_ids'] ?? []) as $variantId) {
                $routeId = $variantRoutes[(string) $variantId] ?? null;

                if ($routeId !== null && isset($relevantRoutes[$routeId])) {
                    $affectsTrip = true;
                    break;
                }
            }

            if (! $affectsTrip) {
                continue;
            }

            $road = $restriction['road'] ?? $restriction['name'] ?? 'a road on this trip';
            $windowLabel = $this->timeWindow($restriction['start_time'] ?? null, $restriction['end_time'] ?? null);

            $notices[] = [
                'kind' => 'one_way',
                'title' => 'Road change: one-way on '.$road,
                'detail' => 'A verified one-way rule is active'
                    .($windowLabel ? ' '.$windowLabel : '')
                    .' ('.$this->dayList((array) ($restriction['days'] ?? [])).').'
                    .' The opposite direction is not offered while it is in effect, so check road signage and ask the driver before boarding.'
                    .' Sample traffic information – follow official signs.',
                'road' => $road,
                'start_time' => $restriction['start_time'] ?? null,
                'end_time' => $restriction['end_time'] ?? null,
            ];
        }

        return $notices;
    }

    /** Format a notice window such as "4:00 PM – 7:00 PM". */
    protected function timeWindow(?string $start, ?string $end): ?string
    {
        $from = $this->readableTime($start);
        $to = $this->readableTime($end);

        if ($from === null || $to === null) {
            return null;
        }

        return $from.' – '.$to;
    }

    /** Convert "16:00" to "4:00 PM"; unknown input is returned unchanged. */
    protected function readableTime(?string $time): ?string
    {
        if ($time === null || ! preg_match('/^(\d{1,2}):([0-5]\d)$/', trim($time), $matches)) {
            return $time;
        }

        $hour = ((int) $matches[1]) % 24;
        $suffix = $hour >= 12 ? 'PM' : 'AM';
        $hour12 = $hour % 12;
        $hour12 = $hour12 === 0 ? 12 : $hour12;

        return $hour12.':'.str_pad($matches[2], 2, '0', STR_PAD_LEFT).' '.$suffix;
    }

    /**
     * Readable day list for a notice.
     */
    protected function dayList(array $days): string
    {
        $labels = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];
        $normalized = [];

        foreach ($days as $day) {
            $label = $labels[strtolower((string) $day)] ?? null;

            if ($label !== null) {
                $normalized[] = $label;
            }
        }

        if ($normalized === [] || count($normalized) === 7) {
            return 'every day';
        }

        if ($normalized === ['Mon', 'Tue', 'Wed', 'Thu', 'Fri']) {
            return 'weekdays';
        }

        if ($normalized === ['Sat', 'Sun']) {
            return 'weekends';
        }

        return implode(', ', $normalized);
    }

    /** Attach resolved pin details to a journey so the UI can show walking steps. */
    protected function attachPins(array $journey, ?array $originPin, ?array $destinationPin): array
    {
        if ($originPin !== null) {
            $journey['origin_pin'] = $originPin;
        }

        if ($destinationPin !== null) {
            $journey['destination_pin'] = $destinationPin;
        }

        return $journey;
    }

    /**
     * Build one ride leg: route details, trimmed geometry, distance, stops,
     * active reroute and an estimated fare.
     *
     * The geometry is trimmed to the ridden segment; a leg without stored
     * geometry still prices by fallback distance and carries a warning.
     */
    protected function buildLeg(array $candidate, string $boardId, string $alightId, CarbonImmutable $now, string $category): array
    {
        $variant = $candidate['variant'];
        $route = $variant['_route'] ?? $this->data->routeById($variant['route_id']) ?? [];
        $stops = $candidate['stops'];
        $board = $this->data->landmarkById($boardId) ?? [];
        $alight = $this->data->landmarkById($alightId) ?? [];

        $geometryId = $this->schedule->effectiveGeometryId($variant, $now);
        $legGeometry = $this->geometry->legGeometry($geometryId, $board, $alight);
        $distance = (float) $legGeometry['distance_km'];

        $fare = $this->fares->calculate(
            $route['fare_reference'] ?? null,
            $route['vehicle_type'] ?? 'jeepney',
            $distance,
            $category
        );

        $boardIndex = array_search($boardId, $stops, true);
        $alightIndex = array_search($alightId, $stops, true);
        $stopCount = ($boardIndex !== false && $alightIndex !== false) ? max(0, $alightIndex - $boardIndex) : 0;

        $reroute = $this->schedule->activeReroute($variant, $now);
        $schedule = $variant['_schedule'] ?? $this->data->scheduleById($variant['schedule_id'] ?? null);

        return [
            'route' => [
                'id' => $route['id'] ?? null,
                'code' => $route['code'] ?? null,
                'name' => $route['name'] ?? null,
                'vehicle_type' => $route['vehicle_type'] ?? 'jeepney',
                'signage' => $route['signage'] ?? null,
                'status' => $route['status'] ?? null,
                'data_label' => $route['_meta'] ?? null,
            ],
            'variant' => [
                'id' => $variant['id'] ?? null,
                'direction' => $variant['direction'] ?? null,
                'direction_label' => ($variant['direction'] ?? '') === 'return' ? 'Return' : 'Outbound',
                'geometry_id' => $geometryId,
                'schedule_id' => $variant['schedule_id'] ?? null,
            ],
            'schedule' => $schedule ? [
                'id' => $schedule['id'],
                'name' => $schedule['name'] ?? null,
                'start_time' => $schedule['start_time'] ?? null,
                'end_time' => $schedule['end_time'] ?? null,
                'days' => $schedule['days'] ?? [],
            ] : null,
            'board' => [
                'landmark' => $this->landmarkSummary($board),
                'boarding_point' => $this->data->boardingPointFor(
                    (string) ($route['id'] ?? ''),
                    (string) ($variant['direction'] ?? ''),
                    $boardId
                ),
            ],
            'alight' => [
                'landmark' => $this->landmarkSummary($alight),
                'dropoff_point' => $this->data->dropoffPointFor(
                    (string) ($route['id'] ?? ''),
                    (string) ($variant['direction'] ?? ''),
                    $alightId
                ),
            ],
            'stop_count' => $stopCount,
            'distance_km' => round($distance, 2),
            'estimated_minutes' => max(3, (int) round(($distance / 18) * 60) + 4),
            'geometry' => $legGeometry['geometry'],
            'geometry_warning' => $legGeometry['warning'] ?? null,
            'reroute' => $reroute ? [
                'id' => $reroute['id'] ?? null,
                'reason' => $reroute['reason'] ?? null,
                'authorization_ref' => $reroute['authorization_ref'] ?? null,
                'end_at' => $reroute['end_at'] ?? null,
            ] : null,
            'fare' => $fare,
            'is_sample' => (bool) $fare['is_sample'] || $route['status'] !== 'published',
        ];
    }

    /** One-sentence description of a direct ride. */
    protected function directSummary(array $leg): string
    {
        return 'Ride the '.$this->vehicleLabel($leg['route']['vehicle_type'] ?? null)
            .' on route '.($leg['route']['code'] ?? '')
            .' from '.($leg['board']['landmark']['name'] ?? 'your origin')
            .' to '.($leg['alight']['landmark']['name'] ?? 'your destination').'.';
    }

    /** One-sentence description of a two-ride journey. */
    protected function transferSummary(array $firstLeg, array $secondLeg, array $transferPoint): string
    {
        return 'Ride route '.($firstLeg['route']['code'] ?? '')
            .' to '.($transferPoint['name'] ?? $firstLeg['alight']['landmark']['name'])
            .', then transfer to route '.($secondLeg['route']['code'] ?? '')
            .' to '.($secondLeg['alight']['landmark']['name'] ?? 'your destination').'.';
    }

    /**
     * Finish a journey: drop the internal sort key, add plain-language
     * instructions, leg count and total estimated minutes.
     */
    protected function finalise(array $journey): array
    {
        unset($journey['sort_distance']);

        $journey['instructions'] = $this->instructions->build($journey);
        $journey['leg_count'] = count($journey['legs']);
        $journey['estimated_minutes'] = array_sum(array_map(
            fn (array $leg) => (int) ($leg['estimated_minutes'] ?? 0),
            $journey['legs']
        ));

        return $journey;
    }

    /** A labelled map marker (A/B or A/B/C) built from a landmark. */
    protected function marker(string $label, string $kind, array $landmark): array
    {
        return [
            'label' => $label,
            'kind' => $kind,
            'landmark' => $landmark,
            'name' => $landmark['name'] ?? null,
            'lat' => $landmark['lat'] ?? null,
            'lng' => $landmark['lng'] ?? null,
        ];
    }

    /** The landmark fields exposed to the planner UI. */
    protected function landmarkSummary(array $landmark): array
    {
        return [
            'id' => $landmark['id'] ?? null,
            'name' => $landmark['name'] ?? null,
            'barangay' => $landmark['barangay'] ?? null,
            'lat' => $landmark['lat'] ?? null,
            'lng' => $landmark['lng'] ?? null,
        ];
    }

    /** Readable vehicle noun for summaries and instructions. */
    protected function vehicleLabel(?string $type): string
    {
        return match ($type) {
            'jeepney' => 'jeepney',
            'multicab' => 'multicab',
            default => 'vehicle',
        };
    }

    /** Assemble the planner response, including any advisories collected. */
    protected function result(array $context, array $journeys, string $dataLabel, ?string $message): array
    {
        return [
            'context' => $context,
            'journeys' => $journeys,
            'message' => $message,
            'data_label' => $dataLabel,
            'notices' => $this->notices,
        ];
    }
}
