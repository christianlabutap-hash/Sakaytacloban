<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Optional road snapping through OSRM.
 *
 * Nothing here is required for route editing: if OSRM is not configured or not
 * reachable the service reports that clearly and manual drawing continues.
 * A snapped path is only ever a suggestion until TOMECO personnel confirm it.
 */
class RoadSnappingService
{
    /** True when an OSRM base URL is configured. */
    public function isConfigured(): bool
    {
        return filled(config('sakay.osrm.base_url'));
    }

    /** Describe snapping availability for the editor UI, without calling OSRM. */
    public function status(): array
    {
        if (! $this->isConfigured()) {
            return [
                'available' => false,
                'message' => 'Road snapping is not configured. Manual drawing is fully available. Set OSRM_BASE_URL to enable it.',
            ];
        }

        return [
            'available' => true,
            'message' => 'Road snapping is configured. Snapped paths are suggestions only and must be reviewed.',
            'base_url' => config('sakay.osrm.base_url'),
            'profile' => config('sakay.osrm.profile', 'driving'),
        ];
    }

    /**
     * Ask OSRM to match drawn points to the road network.
     *
     * Every failure (not configured, fewer than two points, unreachable host,
     * non-2xx response, unusable geometry) returns available=false with a
     * message instead of throwing, so the editor can keep the manual line.
     *
     * @param  array<int, array{0: float, 1: float}>  $coordinates  [lng, lat] pairs
     * @return array{available: bool, coordinates: array, message: string}
     */
    public function match(array $coordinates): array
    {
        if (! $this->isConfigured()) {
            return [
                'available' => false,
                'coordinates' => [],
                'message' => 'Road snapping service is not configured. Continue with manual drawing.',
            ];
        }

        // OSRM needs at least two points.
        if (count($coordinates) < 2) {
            return [
                'available' => false,
                'coordinates' => [],
                'message' => 'Draw at least two points before requesting a snapped path.',
            ];
        }

        $base = rtrim((string) config('sakay.osrm.base_url'), '/');
        $profile = (string) config('sakay.osrm.profile', 'driving');
        $path = implode(';', array_map(
            fn (array $point) => $point[0].','.$point[1],
            $coordinates
        ));

        $url = $base.'/match/v1/'.$profile.'/'.$path;

        try {
            $response = Http::timeout((int) config('sakay.osrm.timeout', 10))
                ->acceptJson()
                ->get($url, [
                    'geometries' => 'geojson',
                    'overview' => 'full',
                    'tidy' => 'true',
                ]);
        } catch (Throwable $exception) {
            return [
                'available' => false,
                'coordinates' => [],
                'message' => 'Road snapping service could not be reached. Manual drawing still works.',
            ];
        }

        if (! $response->successful()) {
            return [
                'available' => false,
                'coordinates' => [],
                'message' => 'Road snapping service returned HTTP '.$response->status().'. Manual drawing still works.',
            ];
        }

        $matches = $response->json('matchings');
        $snapped = is_array($matches) ? ($matches[0]['geometry']['coordinates'] ?? null) : null;

        if (! is_array($snapped) || count($snapped) < 2) {
            return [
                'available' => false,
                'coordinates' => [],
                'message' => 'The snapping service did not return a usable path. Adjust the drawn points or keep the manual line.',
            ];
        }

        return [
            'available' => true,
            'coordinates' => RouteGeometryService::normalizeCoordinates($snapped),
            'message' => 'Suggested snapped path returned. Inspect it before accepting — it may not follow the actual vehicle route.',
        ];
    }
}
