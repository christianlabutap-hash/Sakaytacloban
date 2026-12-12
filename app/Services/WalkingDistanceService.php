<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Walking distance between two map points.
 *
 * A pedestrian route is measured through the OSRM foot profile when a routing
 * server is configured. Without a routing server the distance is a conservative
 * estimate: the straight line plus a detour factor, because real footpaths are
 * longer than a straight line. `measured` tells the caller which one it got, so
 * the planner never presents an estimate as a measured walking route.
 */
class WalkingDistanceService
{
    /** @var array<string, array> */
    protected array $cache = [];

    /** Routing calls made during this request, so a search stays bounded. */
    protected int $calls = 0;

    /** The longest walk a commuter is asked to make, in metres. */
    public function limit(): int
    {
        return max(50, (int) config('sakay.walking.max_metres', 500));
    }

    /**
     * Walking distance and, when routed, the footpath between two points.
     *
     * @return array{metres: int, measured: bool, path: array<int, array{0: float, 1: float}>|null}
     */
    public function estimate(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $straight = RouteGeometryService::haversineKm($fromLat, $fromLng, $toLat, $toLng) * 1000;

        if ($straight < 1.0) {
            return ['metres' => 0, 'measured' => true, 'path' => null];
        }

        $key = $this->key($fromLat, $fromLng, $toLat, $toLng);

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $routed = $this->route($fromLat, $fromLng, $toLat, $toLng);

        if ($routed !== null) {
            // Routing may not be shorter than the straight line; if it claims to
            // be, the road network is incomplete, so keep the longer figure.
            $metres = (int) ceil(max($straight, $routed['metres']));

            return $this->cache[$key] = [
                'metres' => $metres,
                'measured' => true,
                'path' => $routed['path'],
            ];
        }

        return $this->cache[$key] = [
            'metres' => $this->estimatedMetres($straight),
            'measured' => false,
            'path' => null,
        ];
    }

    /** Conservative walking estimate when no pedestrian routing is available. */
    public function estimatedMetres(float $straightMetres): int
    {
        $factor = max(1.0, (float) config('sakay.walking.detour_factor', 1.35));

        return (int) ceil($straightMetres * $factor);
    }

    /** True when a pedestrian routing server is configured. */
    public function isConfigured(): bool
    {
        return filled(config('sakay.osrm.base_url'));
    }

    /**
     * Ask OSRM for a pedestrian route.
     *
     * Every failure returns null so the caller falls back to the estimate. Only
     * a bounded number of routing calls are made per request, because a single
     * planner run evaluates many candidate journeys.
     *
     * @return array{metres: float, path: array<int, array{0: float, 1: float}>}|null
     */
    protected function route(float $fromLat, float $fromLng, float $toLat, float $toLng): ?array
    {
        if (! $this->isConfigured() || $this->calls >= $this->maxCalls()) {
            return null;
        }

        $this->calls++;

        $base = rtrim((string) config('sakay.osrm.base_url'), '/');
        $profile = (string) config('sakay.walking.osrm_profile', 'foot');
        $coordinates = $fromLng.','.$fromLat.';'.$toLng.','.$toLat;

        try {
            $response = Http::timeout((int) config('sakay.walking.osrm_timeout', 6))
                ->acceptJson()
                ->get($base.'/route/v1/'.$profile.'/'.$coordinates, [
                    'overview' => 'full',
                    'geometries' => 'geojson',
                    'steps' => 'false',
                ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful() || $response->json('code') !== 'Ok') {
            return null;
        }

        $route = $response->json('routes.0');
        $distance = $route['distance'] ?? null;

        if (! is_numeric($distance)) {
            return null;
        }

        $coordinates = $route['geometry']['coordinates'] ?? null;
        $path = is_array($coordinates) && count($coordinates) >= 2
            ? RouteGeometryService::normalizeCoordinates($coordinates)
            : null;

        return ['metres' => (float) $distance, 'path' => $path];
    }

    /** Routing calls allowed per planner run. */
    protected function maxCalls(): int
    {
        return max(0, (int) config('sakay.walking.osrm_max_calls', 24));
    }

    /** Cache key rounded to about a metre, so repeated pairs reuse one call. */
    protected function key(float $fromLat, float $fromLng, float $toLat, float $toLng): string
    {
        return implode(',', array_map(fn (float $value) => number_format($value, 5, '.', ''), [
            $fromLat, $fromLng, $toLat, $toLng,
        ]));
    }
}
