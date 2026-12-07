<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteGeometryService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Data maintenance screen: catalogue file sizes/record counts, recent
 * backups, plus GeoJSON export and import for a single route.
 */
class AdminDataController extends Controller
{
    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteGeometryService $geometry,
    ) {}

    /** Summarise every JSON collection and list the newest backup files. */
    public function index()
    {
        $files = [];

        foreach ([
            'routes', 'route_variants', 'route_schedules', 'route_geometries', 'landmarks',
            'boarding_points', 'dropoff_points', 'loading_points', 'transfer_points', 'fares',
            'road_restrictions', 'temporary_reroutes', 'activity_log',
        ] as $name) {
            $path = $this->data->filePath($name);
            $files[] = [
                'name' => $name,
                'path' => 'data/'.$name.'.json',
                'bytes' => is_file($path) ? filesize($path) : 0,
                'records' => count($this->data->all($name)),
                'label' => $this->data->raw($name)['_meta']['label'] ?? null,
            ];
        }

        return view('admin.data.index', [
            'files' => $files,
            'routes' => $this->data->routes(),
            'backups' => $this->backupFiles(),
            'dataLabel' => $this->data->raw('routes')['_meta']['label'] ?? null,
        ]);
    }

    /**
     * Download a route (all directions, stops and schedules) as GeoJSON.
     */
    public function exportRoute(string $route)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $features = [];
        $variants = $this->data->variantsForRoute($route);

        foreach ($variants as $variant) {
            $feature = $this->geometry->feature($variant['geometry_id'] ?? null);

            if ($feature === null) {
                continue;
            }

            $features[] = [
                'type' => 'Feature',
                'properties' => [
                    'route_id' => $record['id'],
                    'route_code' => $record['code'],
                    'route_name' => $record['name'],
                    'vehicle_type' => $record['vehicle_type'],
                    'variant_id' => $variant['id'],
                    'direction' => $variant['direction'],
                    'schedule_id' => $variant['schedule_id'] ?? null,
                    'status' => $variant['status'] ?? null,
                    'stops' => $variant['stops'] ?? [],
                    'label' => $this->data->raw('routes')['_meta']['label'] ?? null,
                ],
                'geometry' => $feature['geometry'],
            ];
        }

        foreach (array_unique(array_merge(...array_map(fn (array $variant) => $variant['stops'] ?? [], $variants ?: [[]]))) as $landmarkId) {
            $landmark = $this->data->landmarkById((string) $landmarkId);

            if (! $landmark) {
                continue;
            }

            $features[] = [
                'type' => 'Feature',
                'properties' => [
                    'kind' => 'stop',
                    'landmark_id' => $landmark['id'],
                    'name' => $landmark['name'],
                    'barangay' => $landmark['barangay'] ?? null,
                ],
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [(float) $landmark['lng'], (float) $landmark['lat']],
                ],
            ];
        }

        $collection = [
            'type' => 'FeatureCollection',
            'properties' => [
                'route_code' => $record['code'],
                'route_name' => $record['name'],
                'exported_at' => now()->toIso8601String(),
                'label' => $this->data->raw('routes')['_meta']['label'] ?? null,
                'warning' => 'Exported geometry may be draft or sample data. Verify before publishing.',
            ],
            'features' => $features,
        ];

        $filename = 'sakaytacloban-route-'.strtolower((string) $record['code']).'.geojson';

        return response()->json($collection, 200, [
            'Content-Type' => 'application/geo+json',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Import a GeoJSON LineString and attach it to a route direction.
     */
    public function importRoute(Request $request, string $route)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $validated = $request->validate([
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'variant_id' => ['nullable', 'string', 'max:100'],
            'file' => ['required', 'file', 'mimes:json,geojson,txt', 'max:2048'],
        ]);

        $raw = (string) file_get_contents($validated['file']->getRealPath());
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return back()->withErrors(['file' => 'The uploaded file is not valid JSON.']);
        }

        $lineString = $this->extractLineString($decoded);

        if ($lineString === null || ! RouteGeometryService::isValidLineString($lineString)) {
            return back()->withErrors([
                'file' => 'No usable LineString was found. Upload a GeoJSON LineString or a file exported from this system.',
            ]);
        }

        $coordinates = RouteGeometryService::normalizeCoordinates($lineString['coordinates']);

        $geometries = $this->data->all('route_geometries');
        $geometryId = 'geom-'.strtolower((string) $record['code']).'-'.$validated['direction'].'-'.bin2hex(random_bytes(2));

        $geometries[] = [
            'id' => $geometryId,
            'route_code' => $record['code'],
            'direction' => $validated['direction'],
            'type' => 'LineString',
            'coordinates' => $coordinates,
            'label' => 'Imported GeoJSON',
        ];

        $variants = $this->data->variants();
        $updatedVariant = null;

        foreach ($variants as $index => $variant) {
            if (($variant['route_id'] ?? null) !== $route) {
                continue;
            }

            if (($variant['direction'] ?? null) !== $validated['direction']) {
                continue;
            }

            if (! empty($validated['variant_id']) && ($variant['id'] ?? null) !== $validated['variant_id']) {
                continue;
            }

            $variants[$index]['geometry_id'] = $geometryId;
            $updatedVariant = $variants[$index]['id'];
            break;
        }

        $user = $request->user()?->email;

        $this->data->replace('route_geometries', $geometries, $user, 'geometry.imported', 'Imported GeoJSON as '.$geometryId.' for route '.$record['code'].'.');

        if ($updatedVariant !== null) {
            $this->data->replace('route_variants', $variants, $user, 'variant.geometry_linked', 'Linked imported geometry to variant '.$updatedVariant.'.');
        }

        return redirect()->route('admin.routes.editor', ['route' => $route, 'variant' => $updatedVariant ?? ''])
            ->with('status', 'GeoJSON imported as '.$geometryId.'.'
                .($updatedVariant === null ? ' No variant of that direction was linked — attach it manually.' : ''));
    }

    /**
     * Pull the first LineString out of a bare geometry, a Feature or a
     * FeatureCollection. Returns null when the file has none.
     *
     * @return array|null Geometry object with type + coordinates
     */
    protected function extractLineString(array $decoded): ?array
    {
        if (($decoded['type'] ?? null) === 'LineString') {
            return $decoded;
        }

        if (($decoded['type'] ?? null) === 'Feature' && ($decoded['geometry']['type'] ?? null) === 'LineString') {
            return $decoded['geometry'];
        }

        if (($decoded['type'] ?? null) === 'FeatureCollection' && is_array($decoded['features'] ?? null)) {
            foreach ($decoded['features'] as $feature) {
                if (($feature['geometry']['type'] ?? null) === 'LineString') {
                    return $feature['geometry'];
                }
            }
        }

        return null;
    }

    /** Newest 20 JSON backups in data/backups, with size and timestamp. */
    protected function backupFiles(): array
    {
        $path = rtrim((string) config('sakay.data_path'), '/\\').DIRECTORY_SEPARATOR.'backups';
        $files = glob($path.DIRECTORY_SEPARATOR.'*.json') ?: [];
        rsort($files);

        return array_map(fn (string $file) => [
            'name' => basename($file),
            'bytes' => filesize($file),
            'at' => date('Y-m-d H:i:s', filemtime($file)),
        ], array_slice($files, 0, 20));
    }
}
