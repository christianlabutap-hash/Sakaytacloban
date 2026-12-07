<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteGeometryService;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;

/**
 * Vehicle-oriented entry point for route mapping.
 *
 * Lists jeepney and multicab routes, their outbound/return directions and the
 * stored path for each, so personnel can pick a vehicle type and start drawing.
 */
class AdminMapController extends Controller
{
    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteGeometryService $geometry,
        protected RouteScheduleService $schedule,
    ) {}

    /**
     * List routes with a jeepney/multicab filter and a per-direction summary.
     *
     * For each direction the view gets the variant ids and stored point count,
     * so personnel can see which routes still need a drawn path.
     */
    public function index(Request $request)
    {
        $vehicle = (string) $request->query('vehicle', 'all');

        if (! in_array($vehicle, ['all', 'jeepney', 'multicab'], true)) {
            $vehicle = 'all';
        }

        $now = $this->schedule->now();
        $schedules = $this->data->schedules();
        $routes = $this->data->routes();

        usort($routes, fn (array $a, array $b) => strcmp((string) ($a['code'] ?? ''), (string) ($b['code'] ?? '')));

        $landmarkNames = [];
        foreach ($this->data->landmarks() as $landmark) {
            $landmarkNames[$landmark['id']] = $landmark['name'];
        }

        $rows = [];

        foreach ($routes as $route) {
            if ($vehicle !== 'all' && ($route['vehicle_type'] ?? null) !== $vehicle) {
                continue;
            }

            $variants = $this->data->variantsForRoute((string) $route['id']);
            $directions = [];

            foreach (['outbound', 'return'] as $direction) {
                $matching = array_values(array_filter(
                    $variants,
                    fn (array $variant) => ($variant['direction'] ?? null) === $direction
                ));

                $geometryCount = 0;
                $variantIds = [];

                foreach ($matching as $variant) {
                    $variantIds[] = $variant['id'];
                    $geometryCount += count($this->geometry->coordinates($variant['geometry_id'] ?? null));
                }

                $directions[$direction] = [
                    'variant_ids' => $variantIds,
                    'point_count' => $geometryCount,
                    'mapped' => $geometryCount >= 2,
                ];
            }

            $rows[] = [
                'route' => $route,
                'directions' => $directions,
                'variant_count' => count($variants),
                'schedule_count' => count(array_filter(
                    $schedules,
                    fn (array $schedule) => ($schedule['route_id'] ?? null) === ($route['id'] ?? null)
                )),
            ];
        }

        return view('admin.map.index', [
            'rows' => $rows,
            'vehicle' => $vehicle,
            'now' => $now,
            'landmarkNames' => $landmarkNames,
            'vehicleLabels' => ['jeepney' => 'Jeepney', 'multicab' => 'Multicab'],
            'sampleLabel' => $this->data->raw('routes')['_meta']['label'] ?? null,
        ]);
    }
}
