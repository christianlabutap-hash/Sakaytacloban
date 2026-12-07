<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Carbon\CarbonImmutable;

/**
 * TOMECO landing dashboard.
 *
 * Summarises the catalogue at a glance: route counts by status, variants in
 * service now, active restrictions/reroutes, routes awaiting review, recent
 * activity and total landmarks.
 */
class AdminDashboardController extends Controller
{
    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /** Build the dashboard using the same Asia/Manila clock as the planner. */
    public function index()
    {
        $now = $this->schedule->now();

        $routes = $this->data->routes();
        $byStatus = [];

        foreach ($routes as $route) {
            $status = (string) ($route['status'] ?? 'draft');
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
        }

        $availableVariants = $this->schedule->availableVariants($now);

        $activeRestrictions = array_values(array_filter(
            $this->data->restrictions(),
            fn (array $restriction) => $this->schedule->restrictionIsActive($restriction, $now)
        ));

        $activeReroutes = array_values(array_filter(
            $this->data->reroutes(),
            function (array $reroute) use ($now) {
                $status = strtolower((string) ($reroute['status'] ?? ''));
                if (! in_array($status, ['approved', 'published'], true)) {
                    return false;
                }

                $start = $reroute['start_at'] ?? null;
                $end = $reroute['end_at'] ?? null;

                if (! $start || ! $end) {
                    return false;
                }

                try {
                    return $now->betweenIncluded(
                        CarbonImmutable::parse($start, $this->schedule->timezone()),
                        CarbonImmutable::parse($end, $this->schedule->timezone())
                    );
                } catch (\Throwable) {
                    return false;
                }
            }
        ));

        return view('admin.dashboard', [
            'now' => $now,
            'routeCount' => count($routes),
            'byStatus' => $byStatus,
            'availableVariantCount' => count($availableVariants),
            'availableVariants' => array_slice($availableVariants, 0, 8),
            'activeRestrictions' => $activeRestrictions,
            'activeReroutes' => $activeReroutes,
            'pendingRoutes' => array_values(array_filter($routes, fn (array $route) => in_array($route['status'] ?? null, ['draft', 'for_review'], true))),
            'history' => array_slice($this->data->logEntries(), 0, 8),
            'landmarkCount' => count($this->data->landmarks()),
            'dataLabel' => $this->data->raw('routes')['_meta']['label'] ?? null,
        ]);
    }
}
