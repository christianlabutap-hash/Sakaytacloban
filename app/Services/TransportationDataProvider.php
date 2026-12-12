<?php

namespace App\Services;

use RuntimeException;

/**
 * Single gateway to the JSON transportation data store.
 *
 * Nothing else in the application reads data/*.json directly. That keeps the
 * storage format (prototype JSON today, MySQL later) in one place.
 */
class TransportationDataProvider
{
    /**
     * File name (without .json) => key that holds the collection.
     *
     * @var array<string, string>
     */
    protected array $collections = [
        'routes' => 'routes',
        'route_variants' => 'variants',
        'route_schedules' => 'schedules',
        'route_geometries' => 'geometries',
        'landmarks' => 'landmarks',
        'boarding_points' => 'boarding_points',
        'dropoff_points' => 'dropoff_points',
        'transfer_points' => 'transfer_points',
        'fares' => 'fares',
        'road_restrictions' => 'restrictions',
        'temporary_reroutes' => 'reroutes',
        'activity_log' => 'entries',
    ];

    /** @var array<string, array> */
    protected array $cache = [];

    protected string $dataPath;

    protected string $backupPath;

    public function __construct(?string $dataPath = null)
    {
        $this->dataPath = rtrim($dataPath ?: (string) config('sakay.data_path'), '/\\');
        $this->backupPath = $this->dataPath.DIRECTORY_SEPARATOR.'backups';
    }

    // ---------------------------------------------------------------------
    // Generic collection access
    // ---------------------------------------------------------------------

    /** Map a file/collection name to the JSON key that holds its records. */
    public function collectionKey(string $name): string
    {
        if (! isset($this->collections[$name])) {
            throw new RuntimeException("Unknown transportation data collection [{$name}].");
        }

        return $this->collections[$name];
    }

    /**
     * Full decoded file including its _meta block.
     *
     * @return array{_meta?: array, 0?: mixed}
     */
    public function raw(string $name): array
    {
        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        $file = $this->filePath($name);
        if (! is_file($file)) {
            throw new RuntimeException("Transportation data file is missing: {$file}");
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        if (! is_array($decoded)) {
            throw new RuntimeException("Transportation data file is not valid JSON: {$file}");
        }

        return $this->cache[$name] = $decoded;
    }

    /**
     * @return array<int, array>
     */
    public function all(string $name): array
    {
        $key = $this->collectionKey($name);
        $items = $this->raw($name)[$key] ?? [];

        return is_array($items) ? array_values($items) : [];
    }

    /** Find one record by id in any collection, or null when absent. */
    public function find(string $name, ?string $id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }

        foreach ($this->all($name) as $item) {
            if (($item['id'] ?? null) === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Replace a whole collection. The previous file is backed up first.
     *
     * @param  array<int, array>  $items
     */
    public function replace(string $name, array $items, ?string $actor = null, string $action = 'update', string $summary = ''): void
    {
        $key = $this->collectionKey($name);
        $file = $this->filePath($name);

        if (! is_dir($this->dataPath) && ! mkdir($this->dataPath, 0755, true) && ! is_dir($this->dataPath)) {
            throw new RuntimeException("Unable to create data directory: {$this->dataPath}");
        }

        $lock = fopen($file.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException("Unable to open data lock file for {$name}.");
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException("Unable to lock transportation data file for {$name}.");
            }

            $meta = $this->raw($name)['_meta'] ?? [];
            $meta['updated'] = now()->toDateString();

            $payload = ['_meta' => $meta, $key => array_values($items)];
            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if ($json === false) {
                throw new RuntimeException("Unable to encode transportation data for {$name}.");
            }

            $temporary = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
            if (file_put_contents($temporary, $json."\n") === false) {
                throw new RuntimeException("Unable to write temporary data file for {$name}.");
            }

            // Validate the written payload before it replaces the live file.
            if (json_decode((string) file_get_contents($temporary), true) === null) {
                @unlink($temporary);
                throw new RuntimeException("Refusing to save invalid JSON for {$name}.");
            }

            $this->backup($name);
            rename($temporary, $file);
            $this->cache[$name] = $payload;

            if ($action !== '') {
                $this->log($action, $actor, ['collection' => $name], $summary);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ---------------------------------------------------------------------
    // Change history
    // ---------------------------------------------------------------------

    /**
     * Prepend an entry to the activity log, keeping the newest 500 records.
     *
     * Writes go through replace(), so the log is backed up and written
     * atomically like every other collection.
     */
    public function log(string $action, ?string $actor, array $details = [], string $summary = ''): void
    {
        $entries = $this->all('activity_log');

        array_unshift($entries, [
            'id' => 'log-'.now()->format('YmdHis').'-'.bin2hex(random_bytes(3)),
            'at' => now()->toDateTimeString(),
            'actor' => $actor,
            'action' => $action,
            'summary' => $summary,
            'details' => $details,
        ]);

        $this->replace('activity_log', array_slice($entries, 0, 500), null, '', '');
    }

    /**
     * @return array<int, array>
     */
    public function logEntries(): array
    {
        return $this->all('activity_log');
    }

    // ---------------------------------------------------------------------
    // Domain helpers
    // ---------------------------------------------------------------------

    /** @return array<int, array> */
    public function routes(): array
    {
        return $this->all('routes');
    }

    /** One route by its internal id. */
    public function routeById(?string $id): ?array
    {
        return $this->find('routes', $id);
    }

    /**
     * Next route code for a vehicle type, for display only.
     *
     * The authoritative code is assigned by createRoute() while the routes
     * file is locked, so two administrators saving at the same moment can
     * never receive the same code.
     */
    public function nextRouteCode(string $vehicleType): string
    {
        return $this->nextAvailableRouteCode($this->routes(), $vehicleType);
    }

    /**
     * Append a route with the next sequential code for its vehicle type.
     *
     * Jeepneys use JEEP-001, JEEP-002…; multicabs use MULTI-001, MULTI-002…
     * Existing codes (including legacy codes such as J01) are never changed.
     * The route file is re-read and written while holding an exclusive lock,
     * so simultaneous saves cannot produce duplicate codes.
     *
     * @param  array<string, mixed>  $attributes
     * @return array The stored route, including its generated code.
     */
    public function createRoute(array $attributes, ?string $actor = null, string $summary = ''): array
    {
        $file = $this->filePath('routes');
        $lock = fopen($file.'.lock', 'c');

        if ($lock === false) {
            throw new RuntimeException('Unable to open the route data lock file.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the route data file.');
            }

            // Re-read from disk: another request may have added a route while
            // this one was waiting for the lock.
            $decoded = json_decode((string) file_get_contents($file), true);

            if (! is_array($decoded)) {
                throw new RuntimeException('The route data file is not valid JSON.');
            }

            $routes = array_values(is_array($decoded['routes'] ?? null) ? $decoded['routes'] : []);
            $vehicleType = (string) ($attributes['vehicle_type'] ?? 'jeepney');
            $route = array_merge($attributes, [
                'id' => $attributes['id'] ?? 'route-'.bin2hex(random_bytes(4)),
                'code' => $this->nextAvailableRouteCode($routes, $vehicleType),
                'created_at' => $attributes['created_at'] ?? now()->toDateTimeString(),
            ]);

            $routes[] = $route;

            $meta = is_array($decoded['_meta'] ?? null) ? $decoded['_meta'] : [];
            $meta['updated'] = now()->toDateString();
            $decoded['_meta'] = $meta;
            $decoded['routes'] = array_values($routes);

            $json = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if ($json === false) {
                throw new RuntimeException('Unable to encode the route data file.');
            }

            $temporary = $file.'.'.bin2hex(random_bytes(4)).'.tmp';

            if (file_put_contents($temporary, $json."\n") === false) {
                throw new RuntimeException('Unable to write the temporary route data file.');
            }

            if (json_decode((string) file_get_contents($temporary), true) === null) {
                @unlink($temporary);
                throw new RuntimeException('Refusing to save invalid route JSON.');
            }

            $this->backup('routes');
            rename($temporary, $file);
            $this->cache['routes'] = $decoded;

            $this->log(
                'route.created',
                $actor,
                ['route_id' => $route['id'], 'code' => $route['code']],
                $summary !== '' ? $summary : 'Created route '.$route['code'].' ('.($route['name'] ?? '').').'
            );

            return $route;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Next free code in a route list for a vehicle type.
     *
     * Scans only codes matching the type's own prefix, so JEEP and MULTI
     * sequences stay independent. Legacy codes are ignored, not reused.
     *
     * @param  array<int, array>  $routes
     */
    protected function nextAvailableRouteCode(array $routes, string $vehicleType): string
    {
        $prefix = $vehicleType === 'multicab' ? 'MULTI' : 'JEEP';
        $highest = 0;

        foreach ($routes as $route) {
            $code = (string) ($route['code'] ?? '');

            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/i', $code, $matches)) {
                $highest = max($highest, (int) $matches[1]);
            }
        }

        $next = $highest + 1;
        $taken = array_map(
            fn (array $route) => strtoupper((string) ($route['code'] ?? '')),
            $routes
        );

        do {
            $code = sprintf('%s-%03d', $prefix, $next);
            $next++;
        } while (in_array(strtoupper($code), $taken, true));

        return $code;
    }

    /** One route by code, case-insensitively (used by the public /routes/{code}). */
    public function routeByCode(?string $code): ?array
    {
        if ($code === null || $code === '') {
            return null;
        }

        foreach ($this->routes() as $route) {
            if (strcasecmp((string) ($route['code'] ?? ''), $code) === 0) {
                return $route;
            }
        }

        return null;
    }

    /** @return array<int, array> */
    public function variants(): array
    {
        return $this->all('route_variants');
    }

    /** One variant (direction + schedule pairing) by id. */
    public function variantById(?string $id): ?array
    {
        return $this->find('route_variants', $id);
    }

    /** All variants belonging to a route. */
    public function variantsForRoute(string $routeId): array
    {
        return array_values(array_filter(
            $this->variants(),
            fn (array $variant) => ($variant['route_id'] ?? null) === $routeId
        ));
    }

    /** @return array<int, array> */
    public function schedules(): array
    {
        return $this->all('route_schedules');
    }

    /** One schedule window by id. */
    public function scheduleById(?string $id): ?array
    {
        return $this->find('route_schedules', $id);
    }

    /** One stored GeoJSON geometry by id. */
    public function geometryById(?string $id): ?array
    {
        return $this->find('route_geometries', $id);
    }

    /** @return array<int, array> */
    public function landmarks(): array
    {
        return $this->all('landmarks');
    }

    /** One landmark by id. */
    public function landmarkById(?string $id): ?array
    {
        return $this->find('landmarks', $id);
    }

    /** @return array<int, array> */
    public function boardingPoints(): array
    {
        return $this->all('boarding_points');
    }

    /** Boarding point for a route/direction at a specific stop, or null. */
    public function boardingPointFor(string $routeId, string $direction, string $landmarkId): ?array
    {
        foreach ($this->boardingPoints() as $point) {
            if (($point['route_id'] ?? null) === $routeId
                && ($point['direction'] ?? null) === $direction
                && ($point['landmark_id'] ?? null) === $landmarkId) {
                return $point;
            }
        }

        return null;
    }

    /** @return array<int, array> */
    public function dropoffPoints(): array
    {
        return $this->all('dropoff_points');
    }

    /** Drop-off point for a route/direction at a specific stop, or null. */
    public function dropoffPointFor(string $routeId, string $direction, string $landmarkId): ?array
    {
        foreach ($this->dropoffPoints() as $point) {
            if (($point['route_id'] ?? null) === $routeId
                && ($point['direction'] ?? null) === $direction
                && ($point['landmark_id'] ?? null) === $landmarkId) {
                return $point;
            }
        }

        return null;
    }

    /** @return array<int, array> */
    public function transferPoints(): array
    {
        return $this->all('transfer_points');
    }

    /** Transfer-point record at a landmark, if one is recorded. */
    public function transferPointFor(string $landmarkId): ?array
    {
        foreach ($this->transferPoints() as $point) {
            if (($point['landmark_id'] ?? null) === $landmarkId) {
                return $point;
            }
        }

        return null;
    }

    /** Fare reference by its id/reference value. */
    public function fareByRef(?string $reference): ?array
    {
        return $this->find('fares', $reference);
    }

    /** @return array<int, array> */
    public function restrictions(): array
    {
        return $this->all('road_restrictions');
    }

    /** @return array<int, array> */
    public function reroutes(): array
    {
        return $this->all('temporary_reroutes');
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /** Absolute path of a collection's JSON file; validates the name first. */
    public function filePath(string $name): string
    {
        $this->collectionKey($name);

        return $this->dataPath.DIRECTORY_SEPARATOR.$name.'.json';
    }

    /**
     * Copy a collection file into data/backups before it is overwritten.
     *
     * Older backups beyond sakay.backup_keep are pruned; failures here are
     * deliberately silent so a backup problem never blocks the save.
     */
    protected function backup(string $name): void
    {
        $source = $this->filePath($name);
        if (! is_file($source)) {
            return;
        }

        if (! is_dir($this->backupPath) && ! mkdir($this->backupPath, 0755, true) && ! is_dir($this->backupPath)) {
            return;
        }

        $target = $this->backupPath.DIRECTORY_SEPARATOR.$name.'-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
        copy($source, $target);

        $keep = max(1, (int) config('sakay.backup_keep', 40));
        $files = glob($this->backupPath.DIRECTORY_SEPARATOR.$name.'-*.json') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $stale) {
            @unlink($stale);
        }
    }
}
