<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Geographic journey planner.
 *
 * Any point on the map can be a starting point or destination: the planner
 * projects it onto the stored route geometry instead of requiring a landmark,
 * terminal or registered stop. Direct rides are preferred; when no single route
 * serves both ends, corridor-to-corridor connections are searched for one or
 * two transfers.
 *
 * Only published/verified variants that are in service now are considered, and
 * temporary reroutes replace the stored path while they are active.
 */
class RouteMatcher
{
    protected const MAX_RESULTS = 5;

    /** Shortest ride worth offering, so boarding and alighting at one spot is ignored. */
    protected const MIN_RIDE_METRES = 120;

    /** Path ends this close are one continuous loop, not two terminals. */
    protected const LOOP_CLOSE_METRES = 150;

    /** @var array<int, array> */
    protected array $notices = [];

    /** @var array<int, array> */
    protected array $corridors = [];

    /** @var array<string, array|null> */
    protected array $stopCache = [];

    /** @var array<string, array|null> */
    protected array $projectionCache = [];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
        protected RouteGeometryService $geometry,
        protected FareCalculator $fares,
        protected JourneyInstructionService $instructions,
        protected WalkingDistanceService $walking,
    ) {}

    /**
     * Main planner entry point: find journeys between two points.
     *
     * Each end may be a saved landmark/stop id or a map pin. The planner
     * matches on actual route geometry, so a pin does not need to sit on a
     * terminal or a registered stop.
     *
     * @return array{
     *     context: array,
     *     journeys: array<int, array>,
     *     message: string|null,
     *     data_label: string,
     *     notices: array<int, array>
     * }
     */
    public function plan(?string $originId, ?string $destinationId, ?string $at = null, string $category = 'regular', ?array $originPin = null, ?array $destinationPin = null): array
    {
        $now = $this->schedule->now($at);
        $this->notices = [];
        $this->corridors = [];
        $this->stopCache = [];
        $this->projectionCache = [];

        $dataLabel = (string) ($this->data->raw('routes')['_meta']['label'] ?? 'SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION');

        $origin = $this->resolvePlace($originId, $originPin);
        $destination = $this->resolvePlace($destinationId, $destinationPin);

        $context = [
            'origin' => $origin ? $this->placeSummary($origin) : null,
            'destination' => $destination ? $this->placeSummary($destination) : null,
            'at' => $now->format('Y-m-d H:i'),
            'at_label' => $now->format('D, M j Y g:i A'),
            'day' => strtolower($now->format('D')),
            'timezone' => $this->schedule->timezone(),
            'category' => $category,
            'category_label' => FareCalculator::categoryLabel($category),
            'data_label' => $dataLabel,
        ];

        if ($destination === null) {
            return $this->result($context, [], $dataLabel, 'Choose a destination to see journeys.');
        }

        $this->corridors = $this->buildCorridors($now);
        $this->notices = $this->rushHourNotices($now);

        if ($origin === null) {
            return $this->result($context, [], $dataLabel, 'Choose a starting point to see journeys.');
        }

        if ($this->distanceMetres($origin['lat'], $origin['lng'], $destination['lat'], $destination['lng']) < 25) {
            return $this->result($context, [], $dataLabel, 'Your starting point and destination are the same place.');
        }

        $journeys = $this->directJourneys($origin, $destination, $now, $category);

        // A direct ride always wins: transfers are only searched when no single
        // route can carry the commuter the whole way.
        if ($journeys === []) {
            $journeys = $this->transferJourneys($origin, $destination, $now, $category);
        }

        if ($journeys === []) {
            $this->notices = $this->mergeNotices(
                $this->notices,
                $this->restrictionNoticesForNearbyRoutes($origin, $destination, $now)
            );

            return $this->result($context, [], $dataLabel, $this->noJourneyMessage($origin, $destination));
        }

        usort($journeys, fn (array $a, array $b) => $a['sort_score'] <=> $b['sort_score']);

        // Every walk is measured on the pedestrian route before a journey is
        // shown. A journey with any segment over the walking limit is dropped,
        // and the next-best combination is checked instead.
        $visible = [];

        foreach ($journeys as $journey) {
            if (count($visible) >= self::MAX_RESULTS) {
                break;
            }

            $checked = $this->refineWalking($journey, $origin, $destination);

            if ($checked === null) {
                continue;
            }

            $visible[] = $checked;
        }

        if ($visible === []) {
            $this->notices = $this->mergeNotices(
                $this->notices,
                $this->restrictionNoticesForNearbyRoutes($origin, $destination, $now)
            );

            return $this->result(
                $context,
                [],
                $dataLabel,
                'A nearby route can carry you, but every option needs more than '
                    .$this->maxWalkMetres().' m of walking to board it. Pin a spot closer'
                    .' to a jeepney or multicab stop and try again.'
            );
        }

        usort($visible, fn (array $a, array $b) => $a['sort_score'] <=> $b['sort_score']);
        $journeys = $visible;

        $this->notices = $this->mergeNotices(
            $this->notices,
            $this->restrictionNotices($journeys, $now),
            $this->restrictionNoticesForNearbyRoutes($origin, $destination, $now)
        );

        $originPinContext = null;
        $destinationPinContext = null;

        $journeys = array_map(function (array $journey) use ($origin, $destination, &$originPinContext, &$destinationPinContext): array {
            $firstLeg = $journey['legs'][0] ?? null;
            $lastLeg = $journey['legs'][count($journey['legs']) - 1] ?? null;

            if ($origin['pin'] && $firstLeg !== null) {
                $originPinContext ??= $this->pinContext($origin, $firstLeg['board'], $firstLeg['route']['id'] ?? null);
                $journey['origin_pin'] = $originPinContext;
            }

            if ($destination['pin'] && $lastLeg !== null) {
                $destinationPinContext ??= $this->pinContext($destination, $lastLeg['alight'], $lastLeg['route']['id'] ?? null);
                $journey['destination_pin'] = $destinationPinContext;
            }

            return $this->finalise($journey);
        }, $journeys);

        if ($originPinContext !== null) {
            $context['origin_pin'] = $originPinContext;
        }

        if ($destinationPinContext !== null) {
            $context['destination_pin'] = $destinationPinContext;
        }

        return $this->result($context, $journeys, $dataLabel, null);
    }

    /**
     * Route signage for the commuter map.
     *
     * One entry per published/verified route direction, using the path in
     * service at the given time (or the direction's stored path outside its
     * service window) and the reroute path while a reroute is active. The sign
     * text is derived from the route record (code, vehicle and name), so editing
     * a route updates its signage automatically; there are no signage records.
     *
     * @return array<int, array>
     */
    public function network(?string $at = null): array
    {
        $now = $this->schedule->now($at);
        $chosen = [];

        // Prefer the direction that is operating right now, so signage follows
        // the schedule-specific path when one exists.
        foreach ($this->schedule->availableVariants($now) as $variant) {
            $route = $variant['_route'] ?? $this->data->routeById($variant['route_id'] ?? null);

            if (! is_array($route) || empty($route['id']) || empty($route['code'])) {
                continue;
            }

            $chosen[$route['id'].'|'.(string) ($variant['direction'] ?? '')] = $variant;
        }

        // A map of the network still shows a published route outside its
        // service window; its first stored direction is the fallback path.
        foreach ($this->data->variants() as $variant) {
            $status = strtolower((string) ($variant['status'] ?? ''));

            if (! in_array($status, ['published', 'verified'], true)) {
                continue;
            }

            $route = $this->data->routeById($variant['route_id'] ?? null);

            if (! is_array($route) || empty($route['id']) || empty($route['code'])) {
                continue;
            }

            $routeStatus = strtolower((string) ($route['status'] ?? ''));

            if (! in_array($routeStatus, ['published', 'verified'], true)) {
                continue;
            }

            // Among overlapping service windows, one sign per route direction
            // is enough for the map.
            $key = $route['id'].'|'.(string) ($variant['direction'] ?? '');

            if (! isset($chosen[$key])) {
                $chosen[$key] = $variant;
            }
        }

        $items = [];

        foreach ($chosen as $variant) {
            $route = $this->data->routeById($variant['route_id'] ?? null);

            if (! is_array($route) || empty($route['id']) || empty($route['code'])) {
                continue;
            }

            $geometryId = $this->schedule->effectiveGeometryId($variant, $now);
            $coordinates = $this->geometry->coordinates($geometryId);

            if (count($coordinates) < 2) {
                continue;
            }

            $reroute = $this->schedule->activeReroute($variant, $now);

            $items[] = [
                'route_id' => (string) $route['id'],
                'code' => (string) $route['code'],
                'name' => (string) ($route['name'] ?? ''),
                'vehicle_type' => (string) ($route['vehicle_type'] ?? 'jeepney'),
                'direction' => (string) ($variant['direction'] ?? ''),
                'direction_label' => (string) ($variant['direction_label'] ?? ''),
                'rerouted' => $reroute !== null,
                'geometry_id' => (string) $geometryId,
                'coordinates' => $coordinates,
            ];
        }

        usort($items, fn (array $a, array $b) => [$a['code'], $a['direction']] <=> [$b['code'], $b['direction']]);

        return $items;
    }

    // ---------------------------------------------------------------------
    // Places
    // ---------------------------------------------------------------------

    /**
     * Resolve one end of the trip.
     *
     * A known landmark or route-stop id wins; otherwise a map pin is used as
     * given. Pins need no landmark, terminal or registered stop.
     *
     * @return array{id: ?string, name: ?string, lat: float, lng: float, pin: bool}|null
     */
    protected function resolvePlace(?string $id, ?array $pin): ?array
    {
        if ($id !== null && $id !== '') {
            $landmark = $this->data->landmarkById($id);

            if ($landmark && isset($landmark['lat'], $landmark['lng'])) {
                return [
                    'id' => (string) ($landmark['id'] ?? $id),
                    'name' => $landmark['name'] ?? $this->humanize($id),
                    'lat' => (float) $landmark['lat'],
                    'lng' => (float) $landmark['lng'],
                    'pin' => false,
                ];
            }

            $stop = $this->stopInfo($id);

            if ($stop !== null) {
                return [
                    'id' => $id,
                    'name' => $stop['name'],
                    'lat' => $stop['lat'],
                    'lng' => $stop['lng'],
                    'pin' => false,
                ];
            }
        }

        if ($this->isPin($pin)) {
            return [
                'id' => null,
                'name' => null,
                'lat' => (float) $pin['lat'],
                'lng' => (float) $pin['lng'],
                'pin' => true,
            ];
        }

        return null;
    }

    /** The landmark fields exposed to the planner UI. */
    protected function placeSummary(array $place): array
    {
        return [
            'id' => $place['id'] ?? null,
            'name' => $place['name'] ?? null,
            'barangay' => null,
            'lat' => $place['lat'],
            'lng' => $place['lng'],
        ];
    }

    /**
     * Coordinates and display name for a route stop id.
     *
     * Route variants store stop ids. A stop is optional: planning falls back
     * to the route geometry when no landmark record exists, so a stop never
     * has to be registered before a commuter can board.
     *
     * @return array{id: string, name: string, lat: float, lng: float}|null
     */
    protected function stopInfo(?string $id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }

        if (array_key_exists($id, $this->stopCache)) {
            return $this->stopCache[$id];
        }

        $landmark = $this->data->landmarkById($id);

        if ($landmark === null || ! isset($landmark['lat'], $landmark['lng'])) {
            return $this->stopCache[$id] = null;
        }

        return $this->stopCache[$id] = [
            'id' => $id,
            'name' => $landmark['name'] ?? $this->humanize($id),
            'lat' => (float) $landmark['lat'],
            'lng' => (float) $landmark['lng'],
        ];
    }

    /** "city-hall" or "vg-subdivision" as a readable stop name. */
    protected function humanize(string $id): string
    {
        return Str::headline(str_replace(['-', '_'], ' ', $id));
    }

    // ---------------------------------------------------------------------
    // Corridors
    // ---------------------------------------------------------------------

    /**
     * Snapshot every route in service now as a searchable corridor: its
     * effective path (including an active reroute), cumulative distances and
     * located stops.
     *
     * @return array<int, array>
     */
    protected function buildCorridors(CarbonImmutable $now): array
    {
        $corridors = [];

        foreach ($this->schedule->availableVariants($now) as $variant) {
            $route = $variant['_route'] ?? $this->data->routeById($variant['route_id'] ?? null);

            if (! is_array($route) || empty($route['id'])) {
                continue;
            }

            $geometryId = $this->schedule->effectiveGeometryId($variant, $now);
            $coordinates = $this->geometry->coordinates($geometryId);

            if (count($coordinates) < 2) {
                continue;
            }

            $cumulative = $this->cumulativeMetres($coordinates);
            $stops = $this->locateStops($this->schedule->effectiveStops($variant, $now), $coordinates, $cumulative);

            // An administrator's stop order defines travel direction. If the
            // stored path was drawn the other way round, reverse the corridor
            // so its direction matches the declared service order.
            if ($this->stopOrderRunsBackwards($stops)) {
                $coordinates = array_reverse($coordinates);
                $cumulative = $this->cumulativeMetres($coordinates);
                $stops = $this->locateStops($this->schedule->effectiveStops($variant, $now), $coordinates, $cumulative);
            }

            $corridors[] = [
                'id' => (string) ($variant['id'] ?? '').'|'.(string) $geometryId,
                'variant' => $variant,
                'route' => $route,
                'geometry_id' => $geometryId,
                'coordinates' => $coordinates,
                'cumulative' => $cumulative,
                'length' => $cumulative[count($cumulative) - 1],
                'loop' => $this->pathIsLoop($coordinates),
                'stops' => $stops,
                'schedule' => $variant['_schedule'] ?? $this->data->scheduleById($variant['schedule_id'] ?? null),
            ];
        }

        return $corridors;
    }

    /**
     * Locate each stop in order on a path.
     *
     * @param  array<int, string>  $stopIds
     * @return array<int, array>
     */
    protected function locateStops(array $stopIds, array $coordinates, array $cumulative): array
    {
        $stops = [];

        foreach ($stopIds as $stopId) {
            $stop = $this->stopInfo((string) $stopId);

            if ($stop === null) {
                continue;
            }

            $projection = $this->projectOnPath($coordinates, $cumulative, $stop['lat'], $stop['lng']);

            if ($projection === null) {
                continue;
            }

            $stops[] = [
                'id' => $stop['id'],
                'name' => $stop['name'],
                'lat' => $stop['lat'],
                'lng' => $stop['lng'],
                'along' => $projection['along'],
                'offset' => $projection['metres'],
            ];
        }

        return $stops;
    }

    /** True when most consecutive stops run backwards along the stored path. */
    protected function stopOrderRunsBackwards(array $stops): bool
    {
        $up = 0;
        $down = 0;

        for ($i = 1, $count = count($stops); $i < $count; $i++) {
            if ($stops[$i]['along'] > $stops[$i - 1]['along']) {
                $up++;
            } elseif ($stops[$i]['along'] < $stops[$i - 1]['along']) {
                $down++;
            }
        }

        return $down > $up;
    }

    /**
     * True when the stored path closes on itself, so a vehicle can continue
     * past the final vertex and start the loop again.
     *
     * The threshold is deliberately tight: two terminals a few hundred metres
     * apart are a there-and-back route, not a loop.
     */
    protected function pathIsLoop(array $coordinates): bool
    {
        $count = count($coordinates);

        if ($count < 3) {
            return false;
        }

        $first = $coordinates[0];
        $last = $coordinates[$count - 1];

        return $this->distanceMetres(
            (float) $first[1],
            (float) $first[0],
            (float) $last[1],
            (float) $last[0]
        ) <= self::LOOP_CLOSE_METRES;
    }

    /**
     * Distance travelled from one point on a corridor to another, following
     * the vehicle's direction.
     *
     * Null means the point cannot be reached at all: an open route does not
     * run backwards. On a closed loop, a point behind the boarding spot is
     * reached by finishing the loop rather than by taking a geographic
     * shortcut across it.
     */
    protected function rideDistance(array $corridor, float $fromAlong, float $toAlong): ?float
    {
        if ($toAlong >= $fromAlong) {
            return $toAlong - $fromAlong;
        }

        if (empty($corridor['loop'])) {
            return null;
        }

        return ($corridor['length'] - $fromAlong) + $toAlong;
    }

    /**
     * Path for one ride, including the wrap past the end of a loop. The drawn
     * line is always the distance the vehicle actually travels, never a
     * straight shortcut between the two points.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    protected function rideGeometry(array $corridor, float $fromAlong, float $toAlong): array
    {
        if ($toAlong >= $fromAlong) {
            return $this->geometryBetween($corridor, $fromAlong, $toAlong);
        }

        if (empty($corridor['loop'])) {
            return [];
        }

        $tail = $this->geometryBetween($corridor, $fromAlong, (float) $corridor['length']);
        $head = $toAlong > 0 ? $this->geometryBetween($corridor, 0.0, $toAlong) : [];

        return $this->mergePaths($tail, $head);
    }

    /**
     * Join two path slices, removing the duplicate point where a loop wraps.
     *
     * @param  array<int, array{0: float, 1: float}>  ...$paths
     * @return array<int, array{0: float, 1: float}>
     */
    protected function mergePaths(array ...$paths): array
    {
        $merged = [];

        foreach ($paths as $path) {
            foreach ($path as $point) {
                $previous = $merged === [] ? null : $merged[count($merged) - 1];

                if ($previous !== null
                    && abs($previous[0] - $point[0]) < 1e-9
                    && abs($previous[1] - $point[1]) < 1e-9) {
                    continue;
                }

                $merged[] = $point;
            }
        }

        return $merged;
    }

    /** Running distance in metres along a path, one entry per vertex. */
    protected function cumulativeMetres(array $coordinates): array
    {
        $cumulative = [0.0];

        for ($i = 1, $count = count($coordinates); $i < $count; $i++) {
            $cumulative[$i] = $cumulative[$i - 1] + $this->distanceMetres(
                (float) $coordinates[$i - 1][1],
                (float) $coordinates[$i - 1][0],
                (float) $coordinates[$i][1],
                (float) $coordinates[$i][0]
            );
        }

        return $cumulative;
    }

    /**
     * Nearest place on a corridor's path to a point, including the distance
     * along the path so direction of travel can be checked.
     *
     * @return array{metres: float, along: float, lat: float, lng: float, segment: int, t: float, from_lat: float, from_lng: float}|null
     */
    protected function projectOnCorridor(array $corridor, float $lat, float $lng): ?array
    {
        $key = $corridor['id'].'|'.$lat.','.$lng;

        if (array_key_exists($key, $this->projectionCache)) {
            return $this->projectionCache[$key];
        }

        return $this->projectionCache[$key] = $this->projectOnPath($corridor['coordinates'], $corridor['cumulative'], $lat, $lng);
    }

    /**
     * Local planar projection of a point onto a polyline.
     *
     * Distances are computed with an equirectangular approximation around the
     * pin, which is accurate at city scale and avoids thousands of trig calls.
     */
    protected function projectOnPath(array $coordinates, array $cumulative, float $lat, float $lng): ?array
    {
        $count = count($coordinates);

        if ($count < 2) {
            return null;
        }

        $lngScale = 111320.0 * cos(deg2rad($lat));
        $latScale = 110540.0;
        $best = null;

        for ($i = 0; $i < $count - 1; $i++) {
            $ax = ((float) $coordinates[$i][0] - $lng) * $lngScale;
            $ay = ((float) $coordinates[$i][1] - $lat) * $latScale;
            $bx = ((float) $coordinates[$i + 1][0] - $lng) * $lngScale;
            $by = ((float) $coordinates[$i + 1][1] - $lat) * $latScale;

            $dx = $bx - $ax;
            $dy = $by - $ay;
            $lengthSquared = $dx * $dx + $dy * $dy;
            $t = $lengthSquared > 0 ? max(0.0, min(1.0, -(($ax * $dx) + ($ay * $dy)) / $lengthSquared)) : 0.0;
            $px = $ax + $t * $dx;
            $py = $ay + $t * $dy;
            $metres = sqrt($px * $px + $py * $py);

            if ($best !== null && $metres >= $best['metres']) {
                continue;
            }

            $segmentLength = $cumulative[$i + 1] - $cumulative[$i];
            $best = [
                'metres' => $metres,
                'along' => $cumulative[$i] + $t * $segmentLength,
                'lat' => (float) $coordinates[$i][1] + $t * ((float) $coordinates[$i + 1][1] - (float) $coordinates[$i][1]),
                'lng' => (float) $coordinates[$i][0] + $t * ((float) $coordinates[$i + 1][0] - (float) $coordinates[$i][0]),
                'segment' => $i,
                't' => $t,
                'from_lat' => $lat,
                'from_lng' => $lng,
            ];
        }

        return $best;
    }

    /** Point at a distance along a corridor's path. */
    protected function pointAlong(array $corridor, float $along): array
    {
        $cumulative = $corridor['cumulative'];
        $coordinates = $corridor['coordinates'];
        $last = count($coordinates) - 1;
        $along = max(0.0, min((float) $corridor['length'], $along));

        for ($i = 0; $i < $last; $i++) {
            if ($along <= $cumulative[$i + 1]) {
                $segmentLength = $cumulative[$i + 1] - $cumulative[$i];
                $t = $segmentLength > 0 ? ($along - $cumulative[$i]) / $segmentLength : 0.0;

                return [
                    'lat' => (float) $coordinates[$i][1] + $t * ((float) $coordinates[$i + 1][1] - (float) $coordinates[$i][1]),
                    'lng' => (float) $coordinates[$i][0] + $t * ((float) $coordinates[$i + 1][0] - (float) $coordinates[$i][0]),
                    'along' => $along,
                ];
            }
        }

        return [
            'lat' => (float) $coordinates[$last][1],
            'lng' => (float) $coordinates[$last][0],
            'along' => $along,
        ];
    }

    /**
     * Crop a corridor's path between two distances, inserting the exact start
     * and end points so the drawn leg matches boarding and alighting spots.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    protected function geometryBetween(array $corridor, float $startAlong, float $endAlong): array
    {
        $start = $this->pointAlong($corridor, $startAlong);
        $end = $this->pointAlong($corridor, $endAlong);
        $slice = [[$start['lng'], $start['lat']]];

        foreach ($corridor['coordinates'] as $index => $coordinate) {
            $along = $corridor['cumulative'][$index];

            if ($along > $startAlong && $along < $endAlong) {
                $slice[] = $coordinate;
            }
        }

        $slice[] = [$end['lng'], $end['lat']];

        $deduped = [];
        foreach ($slice as $point) {
            $previous = $deduped === [] ? null : $deduped[count($deduped) - 1];

            if ($previous !== null
                && abs($previous[0] - $point[0]) < 1e-9
                && abs($previous[1] - $point[1]) < 1e-9) {
                continue;
            }

            $deduped[] = $point;
        }

        return count($deduped) >= 2 ? $deduped : [];
    }

    // ---------------------------------------------------------------------
    // Boarding and alighting spots
    // ---------------------------------------------------------------------

    /**
     * Side of the road a point stands on, relative to the vehicle's travel
     * direction: "right", "left" or "unknown".
     *
     * The route path is the centreline. A point close to it (within the
     * road-side threshold) could be on either kerb, so no side is claimed. A
     * point further away is on the left or right of the direction of travel,
     * but only while it is still beside this road: beyond the maximum side
     * distance it is off the carriageway (a side street, a lot or a building),
     * not on the opposite kerb, so the side is unknown and the walk to the
     * route is measured instead of assuming a crossing.
     */
    protected function roadSide(array $corridor, array $projection): string
    {
        if ($projection['metres'] <= $this->roadSideMetres()
            || $projection['metres'] > $this->maxRoadSideMetres()) {
            return 'unknown';
        }

        $index = (int) ($projection['segment'] ?? 0);
        $coordinates = $corridor['coordinates'];

        if (! isset($coordinates[$index + 1])) {
            return 'unknown';
        }

        $from = $coordinates[$index];
        $to = $coordinates[$index + 1];
        $lngScale = 111320.0 * cos(deg2rad((float) $projection['lat']));
        $dx = ((float) $to[0] - (float) $from[0]) * $lngScale;
        $dy = ((float) $to[1] - (float) $from[1]) * 110540.0;
        $px = ((float) $projection['from_lng'] - (float) $from[0]) * $lngScale;
        $py = ((float) $projection['from_lat'] - (float) $from[1]) * 110540.0;
        $cross = ($dx * $py) - ($dy * $px);

        if (abs($cross) < 1e-9) {
            return 'unknown';
        }

        return $cross > 0 ? 'left' : 'right';
    }

    /** True when the point is on the kerb the vehicle can pick up/drop off at. */
    protected function onBoardingSide(string $side): bool
    {
        if ($side === 'unknown') {
            return true;
        }

        return $side === strtolower((string) config('sakay.walking.boarding_side', 'right'));
    }

    /**
     * Whether the commuter can reach a point without an unverified road
     * crossing.
     *
     * Traffic keeps right, so a point on the left of the travel direction is
     * across the road. When pedestrian routing is configured the walk (and any
     * crossing it uses) is measured later; without it a crossing cannot be
     * verified, so the point is not offered instead of assuming one exists.
     */
    protected function reachableWithoutCrossing(array $corridor, array $projection): bool
    {
        return $this->onBoardingSide($this->roadSide($corridor, $projection))
            || $this->walking->isConfigured();
    }

    /** Lateral distance in metres at which a kerb is unambiguous. */
    protected function roadSideMetres(): float
    {
        return max(1.0, (float) config('sakay.walking.road_side_metres', 12));
    }

    /**
     * Farthest a point may be from the centreline and still count as standing
     * beside that road. Past this the point is off the carriageway.
     */
    protected function maxRoadSideMetres(): float
    {
        return max(
            $this->roadSideMetres() + 1.0,
            (float) config('sakay.walking.road_max_side_metres', 35)
        );
    }

    /** Projection of a located stop onto its corridor, for side checks. */
    protected function projectionForStop(array $corridor, array $stop): ?array
    {
        return $this->projectOnCorridor($corridor, (float) $stop['lat'], (float) $stop['lng']);
    }

    /**
     * Where the commuter gets on/off for a projected point.
     *
     * The nearest registered landmark that can be reached within the walking
     * limit is used when there is one, so boarding and drop-off happen at a
     * place the commuter can name. Otherwise the exact point on the road is
     * used, so any destination along the route remains reachable.
     *
     * A landmark on the opposite side of the road is only used when a
     * pedestrian route can prove the crossing; the exact road projection is
     * likewise never snapped to from the far side of an unverifiable road.
     */
    protected function accessPoint(array $corridor, array $projection, string $kind, ?float $notBefore = null): ?array
    {
        $maxWalk = $this->maxWalkMetres();
        $best = null;

        foreach ($corridor['stops'] as $stop) {
            // On a loop a stop behind the boarding point means riding almost
            // the whole loop. Skip those when a stop ahead will do.
            if ($notBefore !== null && $stop['along'] < $notBefore) {
                continue;
            }

            $walk = $this->walkMetres(
                $projection['from_lat'],
                $projection['from_lng'],
                $stop['lat'],
                $stop['lng']
            );

            if ($walk > $maxWalk) {
                continue;
            }

            // A landmark across the road is not reachable unless the crossing
            // can be measured. Skipping it lets the planner board where the
            // commuter actually stands (or use the route in the other
            // direction) instead of crossing an unverified road.
            $stopProjection = $this->projectionForStop($corridor, $stop);

            if ($stopProjection === null || ! $this->reachableWithoutCrossing($corridor, $stopProjection)) {
                continue;
            }

            // Prefer a landmark that is both close to walk to and close to the
            // point where the route passes the commuter; a stop far along the
            // road means walking past the vehicle rather than boarding it.
            $score = $walk + (abs($stop['along'] - $projection['along']) * 0.25);

            if ($best === null || $score < $best['score']) {
                $best = [
                    'score' => $score,
                    'stop_id' => $stop['id'],
                    'name' => $stop['name'],
                    'lat' => $stop['lat'],
                    'lng' => $stop['lng'],
                    'along' => $stop['along'],
                    'walk_metres' => $walk,
                    'curbside' => $this->curbsideRecord($corridor, $stop, $kind),
                ];
            }
        }

        if ($best !== null) {
            unset($best['score']);

            return $best;
        }

        if ($notBefore !== null && $projection['along'] < $notBefore) {
            return null;
        }

        // No recorded landmark within reach: the commuter boards where the
        // route passes them, but only if that is not the far side of a road
        // whose crossing cannot be verified.
        if (! $this->reachableWithoutCrossing($corridor, $projection)) {
            return null;
        }

        $walk = $this->walking->estimatedMetres($projection['metres']);

        if ($walk > $maxWalk) {
            return null;
        }

        return [
            'stop_id' => null,
            'name' => 'Along route '.($corridor['route']['code'] ?? ''),
            'lat' => $projection['lat'],
            'lng' => $projection['lng'],
            'along' => $projection['along'],
            'walk_metres' => $walk,
            'curbside' => null,
        ];
    }

    /**
     * Every valid place to get off this corridor, best first.
     *
     * A commuter does not need to ride to the destination's exact point. Any
     * stop ahead of the boarding point that is within the walking limit of the
     * destination can be the drop-off, so the vehicle distance is compared with
     * the walk instead of snapping to the nearest landmark regardless of where
     * it sits on the loop. The exact road projection is included when it can be
     * reached from the correct kerb.
     *
     * @return array<int, array>
     */
    protected function alightCandidates(array $corridor, array $projection, float $boardAlong): array
    {
        $maxWalk = $this->maxWalkMetres();
        $candidates = [];

        foreach ($corridor['stops'] as $stop) {
            $stopProjection = $this->projectionForStop($corridor, $stop);

            if ($stopProjection === null || ! $this->reachableWithoutCrossing($corridor, $stopProjection)) {
                continue;
            }

            $walk = $this->walkMetres(
                $projection['from_lat'],
                $projection['from_lng'],
                $stop['lat'],
                $stop['lng']
            );

            if ($walk > $maxWalk) {
                continue;
            }

            $ride = $this->rideDistance($corridor, $boardAlong, $stop['along']);

            if ($ride === null || $ride < self::MIN_RIDE_METRES) {
                continue;
            }

            $candidates[] = [
                'stop_id' => $stop['id'],
                'name' => $stop['name'],
                'lat' => $stop['lat'],
                'lng' => $stop['lng'],
                'along' => $stop['along'],
                'walk_metres' => $walk,
                'ride_metres' => $ride,
                'curbside' => $this->curbsideRecord($corridor, $stop, 'unloading'),
                'score' => $ride + ($walk * 3),
            ];
        }

        if ($this->reachableWithoutCrossing($corridor, $projection)) {
            $walk = $this->walking->estimatedMetres($projection['metres']);
            $ride = $this->rideDistance($corridor, $boardAlong, $projection['along']);

            if ($walk <= $maxWalk && $ride !== null && $ride >= self::MIN_RIDE_METRES) {
                $candidates[] = [
                    'stop_id' => null,
                    'name' => 'Along route '.($corridor['route']['code'] ?? ''),
                    'lat' => $projection['lat'],
                    'lng' => $projection['lng'],
                    'along' => $projection['along'],
                    'walk_metres' => $walk,
                    'ride_metres' => $ride,
                    'curbside' => null,
                    'score' => $ride + ($walk * 3),
                ];
            }
        }

        usort($candidates, fn (array $a, array $b) => $a['score'] <=> $b['score']);

        return $candidates;
    }

    /**
     * Curbside boarding/drop-off point recorded for this stop, if any.
     */
    protected function curbsideRecord(array $corridor, array $stop, string $kind): ?array
    {
        $routeId = (string) ($corridor['route']['id'] ?? '');
        $direction = (string) ($corridor['variant']['direction'] ?? '');
        $stopId = (string) ($stop['id'] ?? '');

        $curated = $kind === 'loading'
            ? $this->data->boardingPointFor($routeId, $direction, $stopId)
            : $this->data->dropoffPointFor($routeId, $direction, $stopId);

        if ($curated !== null) {
            return [
                'id' => $curated['id'] ?? null,
                'name' => $curated['name'] ?? $stop['name'],
                'kind' => $kind,
                'lat' => (float) ($curated['lat'] ?? $stop['lat']),
                'lng' => (float) ($curated['lng'] ?? $stop['lng']),
                'description' => $curated['description'] ?? null,
            ];
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // Direct rides
    // ---------------------------------------------------------------------

    /**
     * One-route journeys: the destination projects further along the same
     * direction than the starting point.
     *
     * @return array<int, array>
     */
    protected function directJourneys(array $origin, array $destination, CarbonImmutable $now, string $category): array
    {
        $journeys = [];
        $seen = [];
        $maxWalk = $this->maxWalkMetres();

        foreach ($this->corridors as $corridor) {
            $from = $this->projectOnCorridor($corridor, $origin['lat'], $origin['lng']);
            $to = $this->projectOnCorridor($corridor, $destination['lat'], $destination['lng']);

            if ($from === null || $to === null) {
                continue;
            }

            if ($from['metres'] > $maxWalk || $to['metres'] > $maxWalk) {
                continue;
            }

            // The boarding point must be on the side this direction can stop
            // at. The destination itself may be across the road: a drop-off
            // landmark on the correct side plus a measured walk is checked
            // below, so the projection on the far kerb is not rejected here.
            if (! $this->reachableWithoutCrossing($corridor, $from)) {
                continue;
            }

            // Travel happens along the stored direction. A point behind the
            // boarding spot is still reachable on a loop, but only the long
            // way round; on an open route it is the wrong direction.
            $ride = $this->rideDistance($corridor, $from['along'], $to['along']);

            if ($ride === null || $ride < self::MIN_RIDE_METRES) {
                continue;
            }

            $board = $this->accessPoint($corridor, $from, 'loading');

            if ($board === null) {
                continue;
            }

            // Compare every valid drop-off: get off early and walk, or stay on
            // the vehicle. A full loop is only used when it is really the best
            // valid option.
            $alightOptions = $this->alightCandidates($corridor, $to, $board['along']);
            $alight = $alightOptions[0] ?? null;
            $ride = $alight['ride_metres'] ?? null;

            if ($alight === null || $ride === null) {
                continue;
            }

            unset($alight['score'], $alight['ride_metres']);

            $leg = $this->buildLeg($corridor, $board, $alight, $now, $category);
            $key = ($leg['route']['id'] ?? '').'|'.($leg['variant']['direction'] ?? '');

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $journeys[] = $this->assembleJourney([$leg], [], $origin, $destination);
        }

        return $journeys;
    }

    // ---------------------------------------------------------------------
    // Transfers
    // ---------------------------------------------------------------------

    /**
     * Multi-route journeys, searched outward from every route serving the
     * starting point.
     *
     * @return array<int, array>
     */
    protected function transferJourneys(array $origin, array $destination, CarbonImmutable $now, string $category): array
    {
        $results = [];
        $maxLegs = 1 + $this->maxTransfers();

        foreach ($this->corridors as $corridor) {
            $from = $this->projectOnCorridor($corridor, $origin['lat'], $origin['lng']);

            if ($from === null || $from['metres'] > $this->maxWalkMetres()) {
                continue;
            }

            if (! $this->reachableWithoutCrossing($corridor, $from)) {
                continue;
            }

            $board = $this->accessPoint($corridor, $from, 'loading');

            if ($board === null) {
                continue;
            }

            $this->extendJourney(
                $corridor,
                $board,
                [(string) $corridor['route']['id'] => true],
                [],
                [],
                $origin,
                $destination,
                $now,
                $category,
                $maxLegs,
                $results
            );
        }

        return array_values($results);
    }

    /**
     * Recursively extend a journey along connecting routes.
     *
     * The recursion stops when a route reaches the destination, or when the
     * transfer limit is reached. Routes already used are never repeated.
     */
    protected function extendJourney(
        array $corridor,
        array $board,
        array $usedRoutes,
        array $legs,
        array $transfers,
        array $origin,
        array $destination,
        CarbonImmutable $now,
        string $category,
        int $maxLegs,
        array &$results
    ): void {
        $to = $this->projectOnCorridor($corridor, $destination['lat'], $destination['lng']);

        if ($to !== null && $to['metres'] <= $this->maxWalkMetres()) {
            // Same rule as a direct ride: compare an early drop-off and a walk
            // with staying on the vehicle, so a loop does not force a full lap.
            $alightOptions = $this->alightCandidates($corridor, $to, $board['along']);
            $alight = $alightOptions[0] ?? null;
            $ride = $alight['ride_metres'] ?? null;

            if ($alight !== null && $ride !== null) {
                unset($alight['score'], $alight['ride_metres']);
                $legs[] = $this->buildLeg($corridor, $board, $alight, $now, $category);
                $journey = $this->assembleJourney($legs, $transfers, $origin, $destination);
                $key = $this->journeyKey($journey);

                if (! isset($results[$key]) || $results[$key]['sort_score'] > $journey['sort_score']) {
                    $results[$key] = $journey;
                }

                return;
            }
        }

        if (count($legs) + 1 >= $maxLegs) {
            return;
        }

        foreach ($this->corridors as $next) {
            $nextRouteId = (string) ($next['route']['id'] ?? '');

            if ($nextRouteId === '' || isset($usedRoutes[$nextRouteId])) {
                continue;
            }

            if ($next['id'] === $corridor['id']) {
                continue;
            }

            $connection = $this->closestApproach($corridor, $board['along'], $next);

            if ($connection === null) {
                continue;
            }

            $transfer = $this->transferBetween($corridor, $connection['a'], $next, $connection['b']);

            if ($transfer === null) {
                continue;
            }

            $ride = $this->rideDistance($corridor, $board['along'], $transfer['a_point']['along']);

            if ($ride === null || $ride < self::MIN_RIDE_METRES) {
                continue;
            }

            $firstLeg = $this->buildLeg($corridor, $board, $transfer['a_point'], $now, $category);
            $nextUsed = $usedRoutes;
            $nextUsed[$nextRouteId] = true;

            $this->extendJourney(
                $next,
                $transfer['b_point'],
                $nextUsed,
                array_merge($legs, [$firstLeg]),
                array_merge($transfers, [$transfer['info']]),
                $origin,
                $destination,
                $now,
                $category,
                $maxLegs,
                $results
            );
        }
    }

    /**
     * Find where two corridors come closest, respecting the first route's
     * direction from the boarding point.
     *
     * On a loop, points behind the boarding spot are reachable by finishing
     * the loop, but that detour is scored so a nearby forward transfer is
     * preferred when one exists.
     *
     * A coarse geographic grid keeps the comparison cheap even with several
     * hundred path points per route.
     *
     * @return array{a: array{lat: float, lng: float, along: float}, b: array{lat: float, lng: float, along: float}}|null
     */
    protected function closestApproach(array $from, float $boardAlong, array $to): ?array
    {
        $fromPoints = $this->reachablePoints($from, $boardAlong);
        $toPoints = $this->pathPoints($to);

        if ($fromPoints === [] || $toPoints === []) {
            return null;
        }

        $cell = 0.005;
        $grid = [];

        foreach ($toPoints as $point) {
            $grid[$this->cellKey($point['lat'], $point['lng'], $cell)][] = $point;
        }

        $best = null;
        $limit = $this->transferWalkMetres();

        foreach ($fromPoints as $point) {
            $ride = $this->rideDistance($from, $boardAlong, $point['along']);

            if ($ride === null || $ride < self::MIN_RIDE_METRES) {
                continue;
            }

            $latCell = (int) floor($point['lat'] / $cell);
            $lngCell = (int) floor($point['lng'] / $cell);

            for ($latOffset = -1; $latOffset <= 1; $latOffset++) {
                for ($lngOffset = -1; $lngOffset <= 1; $lngOffset++) {
                    $bucket = $grid[($latCell + $latOffset).':'.($lngCell + $lngOffset)] ?? [];

                    foreach ($bucket as $candidate) {
                        // Walking, not straight-line distance, decides whether a
                        // connection is allowed: the 500 m rule is about the
                        // walk the commuter actually makes.
                        $walk = $this->walking->estimatedMetres(
                            $this->distanceMetres($point['lat'], $point['lng'], $candidate['lat'], $candidate['lng'])
                        );

                        if ($walk > $limit) {
                            continue;
                        }

                        // Walking is the hard part of a transfer. A short ride
                        // penalty stops a full loop being chosen over a nearby
                        // forward transfer simply because it is geographically
                        // a few metres closer.
                        $score = $walk + ($ride * 0.05);

                        if ($best !== null && $score >= $best['score']) {
                            continue;
                        }

                        $best = [
                            'score' => $score,
                            'metres' => $walk,
                            'a' => ['lat' => $point['lat'], 'lng' => $point['lng'], 'along' => $point['along']],
                            'b' => ['lat' => $candidate['lat'], 'lng' => $candidate['lng'], 'along' => $candidate['along']],
                        ];
                    }
                }
            }
        }

        if ($best === null || $best['metres'] > $limit) {
            return null;
        }

        return ['a' => $best['a'], 'b' => $best['b']];
    }

    /**
     * Path vertices reachable after boarding, including the start of a loop
     * after its final vertex.
     *
     * @return array<int, array{lat: float, lng: float, along: float}>
     */
    protected function reachablePoints(array $corridor, float $boardAlong): array
    {
        $points = $this->pointsAfter($corridor, $boardAlong);

        if (empty($corridor['loop'])) {
            return $points;
        }

        foreach ($this->pathPoints($corridor) as $point) {
            if ($point['along'] < $boardAlong) {
                $points[] = $point;
            }
        }

        return $points;
    }

    /** Grid key for a coordinate. */
    protected function cellKey(float $lat, float $lng, float $cell): string
    {
        return ((int) floor($lat / $cell)).':'.((int) floor($lng / $cell));
    }

    /**
     * Every path vertex with its distance along the route.
     *
     * @return array<int, array{lat: float, lng: float, along: float}>
     */
    protected function pathPoints(array $corridor): array
    {
        $points = [];

        foreach ($corridor['coordinates'] as $index => $coordinate) {
            $points[] = [
                'lat' => (float) $coordinate[1],
                'lng' => (float) $coordinate[0],
                'along' => $corridor['cumulative'][$index],
            ];
        }

        return $points;
    }

    /**
     * Path vertices at or after a distance, plus the exact starting point.
     *
     * @return array<int, array{lat: float, lng: float, along: float}>
     */
    protected function pointsAfter(array $corridor, float $along): array
    {
        $points = [];
        $start = $this->pointAlong($corridor, $along);
        $points[] = $start;

        foreach ($corridor['coordinates'] as $index => $coordinate) {
            $pointAlong = $corridor['cumulative'][$index];

            if ($pointAlong <= $along) {
                continue;
            }

            $points[] = [
                'lat' => (float) $coordinate[1],
                'lng' => (float) $coordinate[0],
                'along' => $pointAlong,
            ];
        }

        return $points;
    }

    /**
     * Build the transfer description between two corridors.
     *
     * A recorded transfer point that both routes serve is preferred, so the
     * map and instructions point at a known place. Otherwise the physical
     * meeting point of the two paths is used.
     *
     * @return array{a_point: array, b_point: array, info: array}|null
     */
    protected function transferBetween(array $from, array $fromPosition, array $to, array $toPosition): ?array
    {
        $fromRouteId = (string) ($from['route']['id'] ?? '');
        $toRouteId = (string) ($to['route']['id'] ?? '');
        $maxWalk = $this->transferWalkMetres();
        $midLat = ($fromPosition['lat'] + $toPosition['lat']) / 2;
        $midLng = ($fromPosition['lng'] + $toPosition['lng']) / 2;

        $record = null;
        $recordStop = null;
        $recordDistance = null;

        foreach ($this->data->transferPoints() as $candidate) {
            $served = $candidate['served_by_route_ids'] ?? [];

            if ($served !== []
                && (! in_array($fromRouteId, $served, true) || ! in_array($toRouteId, $served, true))) {
                continue;
            }

            $stop = $this->stopInfo($candidate['landmark_id'] ?? null);

            if ($stop === null) {
                continue;
            }

            $metres = $this->distanceMetres($midLat, $midLng, $stop['lat'], $stop['lng']);

            if ($metres > $this->stopSnapMetres() + $maxWalk) {
                continue;
            }

            if ($recordDistance === null || $metres < $recordDistance) {
                $record = $candidate;
                $recordStop = $stop;
                $recordDistance = $metres;
            }
        }

        if ($record !== null && $recordStop !== null) {
            $fromStop = $this->corridorStop($from, $recordStop['id']) ?? $this->stopLocatedAt($from, $recordStop);
            $toStop = $this->corridorStop($to, $recordStop['id']) ?? $this->stopLocatedAt($to, $recordStop);

            if ($fromStop === null || $toStop === null) {
                return null;
            }

            // On an open route a stop behind the boarding point is the wrong
            // direction; on a loop it is simply reached the long way round.
            if ($this->rideDistance($from, $fromPosition['along'], $fromStop['along']) === null) {
                return null;
            }

            $walk = $this->walkMetres($fromStop['lat'], $fromStop['lng'], $toStop['lat'], $toStop['lng']);

            // A shared landmark is a zero-metre transfer; two nearby landmarks
            // are only usable when the whole walk between them is short enough.
            if ($walk > $maxWalk) {
                return null;
            }

            $aPoint = $this->pointAtStop($from, $fromStop, 'unloading', $walk);
            $bPoint = $this->pointAtStop($to, $toStop, 'loading', $walk);

            return [
                'a_point' => $aPoint,
                'b_point' => $bPoint,
                'info' => $this->transferInfo($aPoint, $bPoint, $record, $walk, $from, $to),
            ];
        }

        $aPoint = $this->transferAccess($from, $fromPosition, 'unloading');
        $bPoint = $this->transferAccess($to, $toPosition, 'loading');
        $walk = $this->walkMetres($aPoint['lat'], $aPoint['lng'], $bPoint['lat'], $bPoint['lng']);

        if ($walk > $maxWalk) {
            return null;
        }

        $aPoint['walk_metres'] = $walk;
        $bPoint['walk_metres'] = $walk;

        return [
            'a_point' => $aPoint,
            'b_point' => $bPoint,
            'info' => $this->transferInfo($aPoint, $bPoint, null, $walk, $from, $to),
        ];
    }

    /** Find a stop on a corridor by id. */
    protected function corridorStop(array $corridor, string $stopId): ?array
    {
        foreach ($corridor['stops'] as $stop) {
            if ($stop['id'] === $stopId) {
                return $stop;
            }
        }

        return null;
    }

    /** Locate a stop record on a corridor's path. */
    protected function stopLocatedAt(array $corridor, array $stop): ?array
    {
        $projection = $this->projectOnCorridor($corridor, $stop['lat'], $stop['lng']);

        if ($projection === null || $projection['metres'] > $this->stopSnapMetres() * 2) {
            return null;
        }

        return [
            'id' => $stop['id'],
            'name' => $stop['name'],
            'lat' => $stop['lat'],
            'lng' => $stop['lng'],
            'along' => $projection['along'],
            'offset' => $projection['metres'],
        ];
    }

    /** A transfer access point, snapping to a nearby recorded stop if there is one. */
    protected function transferAccess(array $corridor, array $position, string $kind): array
    {
        $best = null;

        foreach ($corridor['stops'] as $stop) {
            if (abs($stop['along'] - $position['along']) > $this->stopSnapMetres()) {
                continue;
            }

            $metres = $this->distanceMetres($position['lat'], $position['lng'], $stop['lat'], $stop['lng']);

            if ($best === null || $metres < $best['metres']) {
                $best = ['metres' => $metres, 'stop' => $stop];
            }
        }

        if ($best !== null) {
            return $this->pointAtStop($corridor, $best['stop'], $kind, 0);
        }

        return [
            'stop_id' => null,
            'name' => 'Transfer point on '.($corridor['route']['code'] ?? 'route'),
            'lat' => $position['lat'],
            'lng' => $position['lng'],
            'along' => $position['along'],
            'walk_metres' => 0,
            'curbside' => null,
        ];
    }

    /** Shape a located stop as a leg endpoint. */
    protected function pointAtStop(array $corridor, array $stop, string $kind, int $walk): array
    {
        return [
            'stop_id' => $stop['id'],
            'name' => $stop['name'],
            'lat' => $stop['lat'],
            'lng' => $stop['lng'],
            'along' => $stop['along'],
            'walk_metres' => $walk,
            'curbside' => $this->curbsideRecord($corridor, $stop, $kind),
        ];
    }

    /** Descriptor for one transfer, used by markers, cards and instructions. */
    protected function transferInfo(array $aPoint, array $bPoint, ?array $record, int $walk, array $from, array $to): array
    {
        $served = $record['served_by_route_ids'] ?? [
            $from['route']['id'] ?? null,
            $to['route']['id'] ?? null,
        ];

        return [
            'landmark' => [
                'id' => $aPoint['stop_id'],
                'name' => $aPoint['name'],
                'barangay' => null,
                'lat' => $aPoint['lat'],
                'lng' => $aPoint['lng'],
            ],
            'transfer_point' => [
                'id' => $record['id'] ?? null,
                'name' => $record['name'] ?? $aPoint['name'],
                'description' => $record['description'] ?? null,
                'served_by_route_ids' => array_values(array_filter($served)),
                'lat' => $aPoint['lat'],
                'lng' => $aPoint['lng'],
            ],
            'walk_metres' => $walk,
            'from' => ['lat' => $aPoint['lat'], 'lng' => $aPoint['lng']],
            'to' => ['lat' => $bPoint['lat'], 'lng' => $bPoint['lng']],
            'routes' => [
                $from['route']['code'] ?? null,
                $to['route']['code'] ?? null,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Building journeys
    // ---------------------------------------------------------------------

    /**
     * Build one ride leg: route details, cropped geometry, distance, boarding
     * and alighting spots, active reroute and a fare estimate.
     */
    protected function buildLeg(array $corridor, array $board, array $alight, CarbonImmutable $now, string $category): array
    {
        $variant = $corridor['variant'];
        $route = $corridor['route'];
        $rideMetres = $this->rideDistance($corridor, $board['along'], $alight['along']) ?? 0.0;
        $distance = max(0.0, $rideMetres / 1000);

        $fare = $this->fares->calculate(
            $route['fare_reference'] ?? null,
            $route['vehicle_type'] ?? 'jeepney',
            $distance,
            $category
        );

        $stopsBetween = 0;
        $wraps = $alight['along'] < $board['along'];

        foreach ($corridor['stops'] as $stop) {
            $afterBoard = $stop['along'] > $board['along'];
            $beforeAlight = $stop['along'] <= $alight['along'];

            if ($wraps ? ($afterBoard || $beforeAlight) : ($afterBoard && $beforeAlight)) {
                $stopsBetween++;
            }
        }

        $reroute = $this->schedule->activeReroute($variant, $now);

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
                'geometry_id' => $corridor['geometry_id'],
                'schedule_id' => $variant['schedule_id'] ?? null,
            ],
            'schedule' => $corridor['schedule'] ? [
                'id' => $corridor['schedule']['id'],
                'name' => $corridor['schedule']['name'] ?? null,
                'start_time' => $corridor['schedule']['start_time'] ?? null,
                'end_time' => $corridor['schedule']['end_time'] ?? null,
                'days' => $corridor['schedule']['days'] ?? [],
            ] : null,
            'board' => $this->legEndpoint($board, 'boarding_point'),
            'alight' => $this->legEndpoint($alight, 'dropoff_point'),
            'stop_count' => $stopsBetween,
            'distance_km' => round($distance, 2),
            'estimated_minutes' => max(3, (int) round(($distance / 18) * 60) + 4),
            'geometry' => [
                'type' => 'LineString',
                'coordinates' => $this->rideGeometry($corridor, $board['along'], $alight['along']),
            ],
            'geometry_warning' => null,
            'reroute' => $reroute ? [
                'id' => $reroute['id'] ?? null,
                'reason' => $reroute['reason'] ?? null,
                'authorization_ref' => $reroute['authorization_ref'] ?? null,
                'end_at' => $reroute['end_at'] ?? null,
            ] : null,
            'fare' => $fare,
            'is_sample' => (bool) $fare['is_sample'] || ($route['status'] ?? null) !== 'published',
        ];
    }

    /** Shape a boarding/alighting point as a leg endpoint. */
    protected function legEndpoint(array $point, string $key): array
    {
        $curbside = $point['curbside'] ?? null;

        return [
            'landmark' => [
                'id' => $point['stop_id'],
                'name' => $point['name'],
                'barangay' => null,
                'lat' => $point['lat'],
                'lng' => $point['lng'],
            ],
            $key => $curbside === null ? null : [
                'id' => $curbside['id'] ?? null,
                'name' => $curbside['name'] ?? $point['name'],
                'description' => $curbside['description'] ?? null,
                'kind' => $curbside['kind'] ?? 'both',
                'lat' => $curbside['lat'],
                'lng' => $curbside['lng'],
            ],
            'walk_metres' => (int) ($point['walk_metres'] ?? 0),
        ];
    }

    /**
     * Assemble a journey payload: legs, transfers, markers, walking segments,
     * fare, distance and a plain-language summary.
     */
    protected function assembleJourney(array $legs, array $transfers, array $origin, array $destination): array
    {
        $walkLegs = [];
        $firstLeg = $legs[0];
        $lastLeg = $legs[count($legs) - 1];

        $originWalk = (int) ($firstLeg['board']['walk_metres'] ?? 0);

        if ($originWalk > 15) {
            $walkLegs[] = [
                'kind' => 'origin',
                'label' => 'Walk to '.($firstLeg['board']['landmark']['name'] ?? 'your boarding point'),
                'metres' => $originWalk,
                'measured' => false,
                'path' => null,
                'from' => ['lat' => $origin['lat'], 'lng' => $origin['lng']],
                'to' => ['lat' => $firstLeg['board']['landmark']['lat'], 'lng' => $firstLeg['board']['landmark']['lng']],
            ];
        }

        foreach ($transfers as $transfer) {
            if ((int) ($transfer['walk_metres'] ?? 0) <= 15) {
                continue;
            }

            $walkLegs[] = [
                'kind' => 'transfer',
                'label' => 'Walk between routes at '.($transfer['landmark']['name'] ?? 'the transfer point'),
                'metres' => (int) $transfer['walk_metres'],
                'measured' => false,
                'path' => null,
                'from' => $transfer['from'],
                'to' => $transfer['to'],
            ];
        }

        $destinationWalk = (int) ($lastLeg['alight']['walk_metres'] ?? 0);

        if ($destinationWalk > 15) {
            $walkLegs[] = [
                'kind' => 'destination',
                'label' => 'Walk to your destination',
                'metres' => $destinationWalk,
                'measured' => false,
                'path' => null,
                'from' => ['lat' => $lastLeg['alight']['landmark']['lat'], 'lng' => $lastLeg['alight']['landmark']['lng']],
                'to' => ['lat' => $destination['lat'], 'lng' => $destination['lng']],
            ];
        }

        $markers = [[
            'label' => 'A',
            'kind' => 'origin',
            'landmark' => $this->markerLandmark($origin),
            'name' => $origin['name'],
            'lat' => $origin['lat'],
            'lng' => $origin['lng'],
        ]];

        foreach ($transfers as $index => $transfer) {
            $markers[] = [
                'label' => $this->markerLabel($index + 1),
                'kind' => 'transfer',
                'landmark' => $transfer['landmark'],
                'name' => $transfer['landmark']['name'] ?? 'Transfer',
                'lat' => $transfer['landmark']['lat'] ?? null,
                'lng' => $transfer['landmark']['lng'] ?? null,
            ];
        }

        $markers[] = [
            'label' => $this->markerLabel(count($transfers) + 1),
            'kind' => 'destination',
            'landmark' => $this->markerLandmark($destination),
            'name' => $destination['name'],
            'lat' => $destination['lat'],
            'lng' => $destination['lng'],
        ];

        $transportKm = 0.0;
        foreach ($legs as $leg) {
            $transportKm += (float) $leg['distance_km'];
        }

        $walkMetres = array_sum(array_map(fn (array $walk) => (int) $walk['metres'], $walkLegs));
        $fare = $this->fares->total(array_map(fn (array $leg) => $leg['fare'], $legs));
        $routeCodes = array_values(array_filter(array_map(
            fn (array $leg) => $leg['route']['code'] ?? null,
            $legs
        )));

        return [
            'id' => 'journey-'.md5($this->journeyKeySeed($legs, $transfers)),
            'type' => count($legs) === 1 ? 'direct' : 'transfer',
            'summary' => $this->summary($legs, $transfers),
            'legs' => $legs,
            'transfer' => $transfers[0] ?? null,
            'transfers' => $transfers,
            'walk_legs' => $walkLegs,
            'walk_metres' => $walkMetres,
            'transport_km' => round($transportKm, 2),
            'markers' => $markers,
            'fare' => $fare,
            'walk_measured' => false,
            'walk_limit_metres' => $this->maxWalkMetres(),
            'totals' => [
                'fare' => (float) ($fare['amount'] ?? 0),
                'walk_metres' => $walkMetres,
                'walk_limit_metres' => $this->maxWalkMetres(),
                'transport_km' => round($transportKm, 2),
                'transfers' => count($transfers),
                'routes' => $routeCodes,
            ],
            // Walking is expensive: one metre on foot counts for about three
            // metres in a vehicle, so a slightly longer ride that boards at the
            // kerb beats a shorter ride with a long walk to reach it.
            'sort_score' => ($transportKm * 1000) + ($walkMetres * 3) + (count($legs) - 1) * 300,
            'is_sample' => (bool) array_filter($legs, fn (array $leg) => (bool) ($leg['is_sample'] ?? false)),
        ];
    }

    /**
     * Measure every walking segment of a journey and enforce the walking limit.
     *
     * The search uses conservative estimates; this pass resolves the real
     * pedestrian route for the origin walk, each transfer walk and the final
     * walk, updates the endpoints and walk legs, and returns null when any
     * segment is longer than the limit. A rejected journey is replaced by the
     * next-best combination rather than shown with a long walk.
     */
    protected function refineWalking(array $journey, array $origin, array $destination): ?array
    {
        $limit = $this->maxWalkMetres();
        $legs = $journey['legs'];
        $transfers = $journey['transfers'];
        $walkLegs = [];
        $total = 0;
        $allMeasured = true;

        $addWalk = function (string $kind, string $label, array $from, array $to) use (&$walkLegs, &$total, &$allMeasured, $limit): ?array {
            $walk = $this->walking->estimate($from['lat'], $from['lng'], $to['lat'], $to['lng']);

            if ($walk['metres'] > $limit) {
                return null;
            }

            $total += $walk['metres'];
            $allMeasured = $allMeasured && $walk['measured'];

            if ($walk['metres'] > 15) {
                $walkLegs[] = [
                    'kind' => $kind,
                    'label' => $label,
                    'metres' => $walk['metres'],
                    'measured' => $walk['measured'],
                    'path' => $walk['path'],
                    'from' => ['lat' => $from['lat'], 'lng' => $from['lng']],
                    'to' => ['lat' => $to['lat'], 'lng' => $to['lng']],
                ];
            }

            return $walk;
        };

        $board = $legs[0]['board'];
        $originWalk = $addWalk(
            'origin',
            'Walk to '.($board['landmark']['name'] ?? 'your boarding point'),
            ['lat' => $origin['lat'], 'lng' => $origin['lng']],
            $board['landmark']
        );

        if ($originWalk === null) {
            return null;
        }

        $legs[0]['board']['walk_metres'] = $originWalk['metres'];
        $legs[0]['board']['walk_measured'] = $originWalk['measured'];

        foreach ($transfers as $index => $transfer) {
            $from = $legs[$index]['alight']['landmark'];
            $to = $legs[$index + 1]['board']['landmark'];
            $walk = $addWalk(
                'transfer',
                'Walk between routes at '.($transfer['landmark']['name'] ?? 'the transfer point'),
                $from,
                $to
            );

            if ($walk === null) {
                return null;
            }

            $transfers[$index]['walk_metres'] = $walk['metres'];
            $transfers[$index]['walk_measured'] = $walk['measured'];
            $transfers[$index]['walk_path'] = $walk['path'];
            $transfers[$index]['from'] = ['lat' => $from['lat'], 'lng' => $from['lng']];
            $transfers[$index]['to'] = ['lat' => $to['lat'], 'lng' => $to['lng']];
        }

        $last = count($legs) - 1;
        $alight = $legs[$last]['alight'];
        $destinationWalk = $addWalk(
            'destination',
            'Walk to your destination',
            $alight['landmark'],
            ['lat' => $destination['lat'], 'lng' => $destination['lng']]
        );

        if ($destinationWalk === null) {
            return null;
        }

        $legs[$last]['alight']['walk_metres'] = $destinationWalk['metres'];
        $legs[$last]['alight']['walk_measured'] = $destinationWalk['measured'];

        $journey['legs'] = $legs;
        $journey['transfers'] = $transfers;
        $journey['transfer'] = $transfers[0] ?? null;
        $journey['walk_legs'] = $walkLegs;
        $journey['walk_metres'] = $total;
        $journey['walk_measured'] = $allMeasured;
        $journey['walk_limit_metres'] = $limit;
        $journey['totals']['fare'] = (float) ($journey['fare']['amount'] ?? 0);
        $journey['totals']['walk_metres'] = $total;
        $journey['totals']['walk_limit_metres'] = $limit;
        $journey['sort_score'] = ($journey['transport_km'] * 1000) + ($total * 3) + (count($legs) - 1) * 300;

        return $journey;
    }

    /** Marker letters A, B, C… (never more than a few transfers). */
    protected function markerLabel(int $index): string
    {
        return chr(65 + min(25, $index));
    }

    /** A labelled map marker built from a place. */
    protected function markerLandmark(array $place): array
    {
        return [
            'id' => $place['id'] ?? null,
            'name' => $place['name'],
            'barangay' => null,
            'lat' => $place['lat'],
            'lng' => $place['lng'],
        ];
    }

    /** Walk context attached to a journey for the map pins and instructions. */
    protected function pinContext(array $place, array $endpoint, ?string $routeId): array
    {
        $landmark = $endpoint['landmark'];
        $curbside = $endpoint['boarding_point'] ?? $endpoint['dropoff_point'] ?? null;

        return [
            'stop_id' => $landmark['id'] ?? null,
            'stop_name' => $landmark['name'] ?? null,
            'stop_lat' => $landmark['lat'] ?? null,
            'stop_lng' => $landmark['lng'] ?? null,
            'walk_metres' => (int) ($endpoint['walk_metres'] ?? 0),
            'walk_measured' => (bool) ($endpoint['walk_measured'] ?? false),
            'lat' => $place['lat'],
            'lng' => $place['lng'],
            'route_id' => $routeId,
            'access_name' => $curbside['name'] ?? $landmark['name'] ?? null,
        ];
    }

    /** Plain-language journey summary. */
    protected function summary(array $legs, array $transfers): string
    {
        if (count($legs) === 1) {
            $leg = $legs[0];
            $signage = trim((string) ($leg['route']['signage'] ?? ''));

            // Riders identify a vehicle by its signboard, so the summary uses
            // the stored signage instead of the vehicle name and route code.
            $ride = $signage !== ''
                ? $signage
                : 'the '.$this->vehicleLabel($leg['route']['vehicle_type'] ?? null)
                    .' on route '.($leg['route']['code'] ?? '');

            $from = $this->summaryPlaceName($leg['board']['landmark'] ?? null);
            $to = $this->summaryPlaceName($leg['alight']['landmark'] ?? null);

            // A loop, or a boarding/alighting point on the open road, has no
            // named ends; naming the same generic spot twice reads as nonsense.
            if ($from !== null && $to !== null && $from !== $to) {
                return 'Ride '.$ride.' from '.$from.' to '.$to.'.';
            }

            if ($from !== null) {
                return 'Ride '.$ride.' from '.$from.'.';
            }

            if ($to !== null) {
                return 'Ride '.$ride.' to '.$to.'.';
            }

            return 'Ride '.$ride.'.';
        }

        return 'Take '.count($legs).' rides: '
            .implode(' → ', array_map(
                fn (array $leg) => ($leg['route']['code'] ?? 'route')
                    .' to '.($leg['alight']['landmark']['name'] ?? 'the transfer point'),
                $legs
            )).'.';
    }

    /**
     * End name for a summary sentence.
     *
     * "Along route ..." is the planner's label for a position on the road, not
     * a place a rider would recognise, so it is omitted from the summary.
     */
    protected function summaryPlaceName(?array $landmark): ?string
    {
        $name = trim((string) ($landmark['name'] ?? ''));

        if ($name === '' || str_starts_with($name, 'Along route ')) {
            return null;
        }

        return $name;
    }

    /** Stable key for a journey, used to keep the cheapest variant of each chain. */
    protected function journeyKey(array $journey): string
    {
        return $this->journeyKeySeed($journey['legs'] ?? [], $journey['transfers'] ?? []);
    }

    /**
     * Route chain plus transfer stops, so the same itinerary discovered from
     * two directions is only shown once.
     */
    protected function journeyKeySeed(array $legs, array $transfers): string
    {
        $routes = array_map(
            fn (array $leg) => ($leg['route']['id'] ?? '').':'.($leg['variant']['direction'] ?? ''),
            $legs
        );

        $stops = array_map(
            fn (array $transfer) => $transfer['landmark']['id'] ?? $transfer['landmark']['name'] ?? '',
            $transfers
        );

        return implode('>', $routes).'|'.implode('>', $stops);
    }

    /**
     * Finish a journey: drop internal keys, add instructions and totals.
     */
    protected function finalise(array $journey): array
    {
        unset($journey['sort_score']);

        $journey['instructions'] = $this->instructions->build($journey);
        $journey['leg_count'] = count($journey['legs']);
        $journey['estimated_minutes'] = array_sum(array_map(
            fn (array $leg) => (int) ($leg['estimated_minutes'] ?? 0),
            $journey['legs']
        )) + (int) round(($journey['walk_metres'] ?? 0) / 75);

        return $journey;
    }

    // ---------------------------------------------------------------------
    // Messages and notices
    // ---------------------------------------------------------------------

    /** Friendly explanation when no combination of routes works. */
    protected function noJourneyMessage(array $origin, array $destination): string
    {
        if ($this->corridors === []) {
            return 'No jeepney or multicab route is in service at this time. Check the schedule and try again during operating hours.';
        }

        $destinationGap = $this->nearestCorridorMetres($destination);

        if ($destination['pin'] && $destinationGap !== null && $destinationGap > $this->maxWalkMetres()) {
            return 'No available route passes near your pinned destination. Try pinning a spot closer to a road that a jeepney or multicab route follows.';
        }

        $originGap = $this->nearestCorridorMetres($origin);

        if ($origin['pin'] && $originGap !== null && $originGap > $this->maxWalkMetres()) {
            return 'No available route passes near your pinned starting point. Try pinning a spot closer to a road that a jeepney or multicab route follows.';
        }

        // Routes reach both ends, so the missing piece is a connection: either
        // no route continues in the right direction, or every transfer would
        // need more walking than the limit allows.
        if ($originGap !== null && $destinationGap !== null
            && $originGap <= $this->maxWalkMetres()
            && $destinationGap <= $this->maxWalkMetres()) {
            return 'Routes pass near both ends of this trip, but no combination connects them '
                .'while keeping every walk under '.$this->maxWalkMetres().' m. Try a starting point'
                .' or destination closer to a shared stop, or a different route.';
        }

        return 'No available jeepney or multicab combination can serve this journey right now. Try a nearby starting point or destination, or check again when more routes are in service.';
    }

    /** Straight-line distance from a place to the closest active route path, in metres. */
    protected function nearestCorridorMetres(array $place): ?int
    {
        $best = null;

        foreach ($this->corridors as $corridor) {
            $projection = $this->projectOnCorridor($corridor, $place['lat'], $place['lng']);

            if ($projection === null) {
                continue;
            }

            if ($best === null || $projection['metres'] < $best) {
                $best = $projection['metres'];
            }
        }

        return $best === null ? null : (int) round($best);
    }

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
                    .' on a weekday. Vehicles may be full and run late, so allow extra time and expect busy stops.'
                    .' Sample estimate – not an official service alert.',
                'start_time' => $window['start_time'] ?? null,
                'end_time' => $window['end_time'] ?? null,
            ];
        }

        return $notices;
    }

    /**
     * Active one-way rules on any route used by the returned journeys.
     *
     * @return array<int, array>
     */
    protected function restrictionNotices(array $journeys, CarbonImmutable $now): array
    {
        $routeIds = [];

        foreach ($journeys as $journey) {
            foreach ($journey['legs'] as $leg) {
                $routeId = $leg['route']['id'] ?? null;

                if ($routeId !== null) {
                    $routeIds[$routeId] = true;
                }
            }
        }

        return $this->restrictionNoticesForRoutes($routeIds, $now);
    }

    /**
     * Active one-way rules near either end of a search that found nothing, so
     * the commuter learns why a normally usable road is unavailable.
     *
     * @return array<int, array>
     */
    protected function restrictionNoticesForNearbyRoutes(array $origin, array $destination, CarbonImmutable $now): array
    {
        $routeIds = [];

        foreach ($this->corridors as $corridor) {
            $from = $this->projectOnCorridor($corridor, $origin['lat'], $origin['lng']);
            $to = $this->projectOnCorridor($corridor, $destination['lat'], $destination['lng']);

            if (($from !== null && $from['metres'] <= $this->maxWalkMetres())
                || ($to !== null && $to['metres'] <= $this->maxWalkMetres())) {
                $routeIds[(string) ($corridor['route']['id'] ?? '')] = true;
            }
        }

        // A blocked variant is absent from the active corridors, so it would
        // never produce a notice. Check its stored path directly: the commuter
        // still needs to know why the usual vehicle is missing from the road.
        foreach ($this->data->restrictions() as $restriction) {
            if (! $this->schedule->restrictionIsActive($restriction, $now)) {
                continue;
            }

            foreach ((array) ($restriction['prohibited_variant_ids'] ?? []) as $variantId) {
                $variant = $this->data->variantById((string) $variantId);

                if ($variant === null) {
                    continue;
                }

                $route = $this->data->routeById($variant['route_id'] ?? null);

                if (! is_array($route)
                    || ! $this->schedule->areCommutersAllowedToSee($route['status'] ?? null)) {
                    continue;
                }

                $coordinates = $this->geometry->coordinates(
                    $this->schedule->effectiveGeometryId($variant, $now)
                );

                if (count($coordinates) < 2) {
                    continue;
                }

                $cumulative = $this->cumulativeMetres($coordinates);

                foreach ([$origin, $destination] as $place) {
                    $projection = $this->projectOnPath($coordinates, $cumulative, $place['lat'], $place['lng']);

                    if ($projection !== null && $projection['metres'] <= $this->maxWalkMetres()) {
                        $routeIds[(string) ($route['id'] ?? '')] = true;
                        break;
                    }
                }
            }
        }

        return $this->restrictionNoticesForRoutes($routeIds, $now);
    }

    /**
     * @param  array<string, bool>  $routeIds
     * @return array<int, array>
     */
    protected function restrictionNoticesForRoutes(array $routeIds, CarbonImmutable $now): array
    {
        if ($routeIds === []) {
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

                if ($routeId !== null && isset($routeIds[$routeId])) {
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
                'id' => $restriction['id'] ?? null,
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

    /**
     * Merge notice lists without showing the same advisory twice.
     *
     * @return array<int, array>
     */
    protected function mergeNotices(array ...$groups): array
    {
        $merged = [];

        foreach ($groups as $group) {
            foreach ($group as $notice) {
                $key = ($notice['kind'] ?? '').'|'.($notice['id'] ?? '').'|'.($notice['title'] ?? '');

                if (! isset($merged[$key])) {
                    $merged[$key] = $notice;
                }
            }
        }

        return array_values($merged);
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

    /** Readable day list for a notice. */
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

    // ---------------------------------------------------------------------
    // Small helpers
    // ---------------------------------------------------------------------

    /**
     * Longest walk allowed for any walking segment (start, transfer, finish).
     *
     * One limit is used everywhere: the 500 m rule applies to every walk in a
     * journey, so a route is never recommended because the total walk happens
     * to look short while one segment is long.
     */
    protected function maxWalkMetres(): int
    {
        return min(
            $this->walking->limit(),
            max(50, (int) config('sakay.planner.max_walk_metres', 500))
        );
    }

    /** Walking distance allowed between two connecting routes. */
    protected function transferWalkMetres(): int
    {
        return min(
            $this->maxWalkMetres(),
            max(50, (int) config('sakay.planner.transfer_walk_metres', 500))
        );
    }

    /**
     * Walking distance used while searching, in metres.
     *
     * The search evaluates hundreds of candidate connections, so it uses the
     * conservative estimate (straight line times the detour factor) and never
     * calls a routing server. Journeys that survive are re-measured on the real
     * footpath before they are shown.
     */
    protected function walkMetres(float $fromLat, float $fromLng, float $toLat, float $toLng): int
    {
        return $this->walking->estimatedMetres(
            $this->distanceMetres($fromLat, $fromLng, $toLat, $toLng)
        );
    }

    /** How close a projected point must be to a recorded stop to use it. */
    protected function stopSnapMetres(): int
    {
        return max(20, (int) config('sakay.planner.stop_snap_metres', 250));
    }

    /** Maximum number of transfers to search for. */
    protected function maxTransfers(): int
    {
        return min(4, max(0, (int) config('sakay.planner.max_transfers', 2)));
    }

    /** True when the value looks like a map pin with numeric lat/lng. */
    protected function isPin(?array $pin): bool
    {
        return is_array($pin)
            && is_numeric($pin['lat'] ?? null)
            && is_numeric($pin['lng'] ?? null);
    }

    /** Straight-line distance between two coordinates, in metres. */
    protected function distanceMetres(float $latFrom, float $lngFrom, float $latTo, float $lngTo): float
    {
        return RouteGeometryService::haversineKm($latFrom, $lngFrom, $latTo, $lngTo) * 1000;
    }

    /** Readable vehicle noun for summaries. */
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
