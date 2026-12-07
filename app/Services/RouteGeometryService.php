<?php

namespace App\Services;

/**
 * Reads stored GeoJSON LineStrings and answers geometry questions.
 *
 * Coordinates are always [longitude, latitude], as required by GeoJSON.
 */
class RouteGeometryService
{
    public function __construct(protected TransportationDataProvider $data) {}

    /**
     * Default `[lng, lat]` coordinates for a stored LineString, or [] when the
     * geometry is missing or the wrong type.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public function coordinates(?string $geometryId): array
    {
        $geometry = $this->data->geometryById($geometryId);

        if (! $geometry || ($geometry['type'] ?? null) !== 'LineString') {
            return [];
        }

        $coordinates = $geometry['coordinates'] ?? [];

        return is_array($coordinates) ? self::normalizeCoordinates($coordinates) : [];
    }

    /** Wrap a stored geometry as a GeoJSON Feature for export, or null. */
    public function feature(?string $geometryId): ?array
    {
        $geometry = $this->data->geometryById($geometryId);

        if (! $geometry) {
            return null;
        }

        return [
            'type' => 'Feature',
            'properties' => [
                'id' => $geometry['id'] ?? null,
                'route_code' => $geometry['route_code'] ?? null,
                'direction' => $geometry['direction'] ?? null,
                'label' => $geometry['label'] ?? null,
            ],
            'geometry' => [
                'type' => 'LineString',
                'coordinates' => $this->coordinates($geometryId),
            ],
        ];
    }

    /**
     * GeoJSON geometry for a leg between two landmarks, following the stored
     * road path and trimmed to the part the passenger actually rides.
     */
    public function legGeometry(?string $geometryId, array $fromLandmark, array $toLandmark): array
    {
        $coordinates = $this->coordinates($geometryId);

        if ($coordinates === []) {
            return [
                'geometry' => ['type' => 'LineString', 'coordinates' => []],
                'distance_km' => 0.0,
                'warning' => 'Route geometry is missing for this service.',
            ];
        }

        $fromIndex = $this->nearestIndex($coordinates, (float) ($fromLandmark['lat'] ?? 0), (float) ($fromLandmark['lng'] ?? 0));
        $toIndex = $this->nearestIndex($coordinates, (float) ($toLandmark['lat'] ?? 0), (float) ($toLandmark['lng'] ?? 0));

        if ($fromIndex === null || $toIndex === null) {
            return [
                'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates],
                'distance_km' => $this->distanceKm($coordinates),
                'warning' => null,
            ];
        }

        $segment = $this->segment($coordinates, $fromIndex, $toIndex);

        return [
            'geometry' => ['type' => 'LineString', 'coordinates' => $segment],
            'distance_km' => round($this->distanceKm($segment), 2),
            'from_index' => $fromIndex,
            'to_index' => $toIndex,
            'warning' => null,
        ];
    }

    /**
     * Index of the path point closest to a landmark, or null for empty paths.
     *
     * Used to trim a full route to the segment between boarding and alighting.
     */
    public function nearestIndex(array $coordinates, float $lat, float $lng): ?int
    {
        if ($coordinates === []) {
            return null;
        }

        $bestIndex = null;
        $bestDistance = INF;

        foreach ($coordinates as $index => $point) {
            [$pointLng, $pointLat] = $point;
            $distance = self::haversineKm($lat, $lng, $pointLat, $pointLng);

            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $bestIndex = $index;
            }
        }

        return $bestIndex;
    }

    /**
     * Slice a path between two indices in travel direction.
     *
     * The slice is reversed when the destination index comes first, because a
     * stored path only runs one way.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public function segment(array $coordinates, int $fromIndex, int $toIndex): array
    {
        if ($fromIndex <= $toIndex) {
            return array_slice($coordinates, $fromIndex, $toIndex - $fromIndex + 1);
        }

        return array_reverse(array_slice($coordinates, $toIndex, $fromIndex - $toIndex + 1));
    }

    /** Total great-circle length of a path in kilometres. */
    public function distanceKm(array $coordinates): float
    {
        $total = 0.0;

        for ($i = 1, $count = count($coordinates); $i < $count; $i++) {
            $previous = $coordinates[$i - 1];
            $current = $coordinates[$i];
            $total += self::haversineKm($previous[1], $previous[0], $current[1], $current[0]);
        }

        return $total;
    }

    /** Great-circle distance between two points, in kilometres. */
    public static function haversineKm(float $latFrom, float $lngFrom, float $latTo, float $lngTo): float
    {
        $earthRadius = 6371.0;
        $latDelta = deg2rad($latTo - $latFrom);
        $lngDelta = deg2rad($lngTo - $lngFrom);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($latFrom)) * cos(deg2rad($latTo)) * sin($lngDelta / 2) ** 2;

        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }

    /**
     * Accepts [lng, lat] pairs and drops malformed entries.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public static function normalizeCoordinates(array $coordinates): array
    {
        $normalized = [];

        foreach ($coordinates as $point) {
            if (! is_array($point) || count($point) < 2 || ! is_numeric($point[0]) || ! is_numeric($point[1])) {
                continue;
            }

            $lng = (float) $point[0];
            $lat = (float) $point[1];

            if ($lng < 124.0 || $lng > 126.0 || $lat < 10.5 || $lat > 12.0) {
                // Reject points far outside the Tacloban area.
                continue;
            }

            $normalized[] = [round($lng, 6), round($lat, 6)];
        }

        return $normalized;
    }

    /** True when the value is a LineString with at least two usable points. */
    public static function isValidLineString(array $geometry): bool
    {
        return ($geometry['type'] ?? null) === 'LineString'
            && is_array($geometry['coordinates'] ?? null)
            && count(self::normalizeCoordinates($geometry['coordinates'])) >= 2;
    }
}
