<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteGeometryService;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Map-based temporary reroutes.
 *
 * A reroute always belongs to an existing route: the administrator selects it,
 * sees its normal path, draws the alternative roads, previews both lines and
 * saves. The original geometry is never modified, so ending the reroute
 * automatically restores the normal route.
 */
class AdminRerouteController extends Controller
{
    /** Lifecycle statuses a reroute may hold. */
    protected const STATUSES = ['draft', 'for_review', 'approved', 'published', 'expired', 'cancelled'];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /** Route selector, drawable map and recorded reroutes in one page. */
    public function index(Request $request)
    {
        $now = $this->schedule->now();
        $routes = $this->data->routes();
        usort($routes, fn (array $a, array $b) => strcmp((string) ($a['code'] ?? ''), (string) ($b['code'] ?? '')));

        $routeCodes = [];
        $mapRoutes = [];

        foreach ($routes as $route) {
            $routeCodes[$route['id']] = $route['code'];
            $variants = [];

            foreach ($this->data->variantsForRoute((string) $route['id']) as $variant) {
                $coordinates = $this->geometryCoordinates($variant['geometry_id'] ?? null);

                if ($coordinates === []) {
                    continue;
                }

                $variants[] = [
                    'id' => $variant['id'] ?? null,
                    'direction' => $variant['direction'] ?? 'outbound',
                    'status' => $variant['status'] ?? 'draft',
                    'coordinates' => $coordinates,
                ];
            }

            $mapRoutes[] = [
                'id' => $route['id'],
                'code' => $route['code'] ?? '',
                'name' => $route['name'] ?? '',
                'vehicle_type' => $route['vehicle_type'] ?? 'jeepney',
                'variants' => $variants,
            ];
        }

        $reroutes = $this->data->reroutes();

        foreach ($reroutes as &$reroute) {
            $reroute['_active'] = $this->isActiveNow($reroute, $now);
            $reroute['_route_codes'] = array_map(fn ($id) => $routeCodes[$id] ?? $id, $reroute['route_ids'] ?? []);
            $reroute['_coordinates'] = $this->geometryCoordinates($reroute['geometry_id'] ?? null);
        }
        unset($reroute);

        $editing = null;

        if ($request->filled('reroute')) {
            foreach ($reroutes as $candidate) {
                if (($candidate['id'] ?? null) === (string) $request->query('reroute')) {
                    $editing = $candidate;
                    break;
                }
            }
        }

        $selectedRouteId = (string) $request->query('route_id', $editing['route_ids'][0] ?? ($routes[0]['id'] ?? ''));

        return view('admin.reroutes.index', [
            'reroutes' => $reroutes,
            'routes' => $routes,
            'mapRoutes' => $mapRoutes,
            'routeCodes' => $routeCodes,
            'statuses' => self::STATUSES,
            'now' => $now,
            'editing' => $editing,
            'selectedRouteId' => $selectedRouteId,
        ]);
    }

    /**
     * Create a reroute from a selected route and a drawn alternative path.
     * A pre-existing geometry id is still accepted for older clients.
     */
    public function store(Request $request)
    {
        $validated = $this->validateReroute($request);
        $user = $request->user()?->email;
        $geometryId = $this->resolveGeometry($request, $validated, $user);
        $reroutes = $this->data->reroutes();

        $reroute = [
            'id' => 'reroute-'.bin2hex(random_bytes(4)),
            'reason' => $validated['reason'],
            'route_ids' => array_values($validated['route_ids']),
            'direction' => $validated['direction'],
            'start_at' => $validated['start_at'],
            'end_at' => $validated['end_at'],
            'geometry_id' => $geometryId,
            'stops' => array_values($validated['stops'] ?? []),
            'authorization_ref' => $validated['authorization_ref'] ?? null,
            'authority' => $validated['authority'],
            'status' => $validated['status'],
            'label' => 'Drawn by TOMECO personnel',
        ];

        $reroutes[] = $reroute;
        $this->data->replace(
            'temporary_reroutes',
            $reroutes,
            $user,
            'reroute.created',
            'Created temporary reroute: '.$reroute['reason'].'.'
        );

        return redirect()->route('admin.reroutes.index')
            ->with('status', 'Temporary reroute saved. It only applies while approved/published and inside its effective period; the original route stays intact.');
    }

    /** Replace the editable fields, and the drawn path when a new one is supplied. */
    public function update(Request $request, string $reroute)
    {
        $reroutes = $this->data->reroutes();
        $index = $this->indexOf($reroutes, $reroute);

        abort_if($index === null, 404, 'Temporary reroute not found.');

        $validated = $this->validateReroute($request);
        $user = $request->user()?->email;
        $geometryId = $this->resolveGeometry($request, $validated, $user);

        $reroutes[$index] = array_merge($reroutes[$index], [
            'reason' => $validated['reason'],
            'route_ids' => array_values($validated['route_ids']),
            'direction' => $validated['direction'],
            'start_at' => $validated['start_at'],
            'end_at' => $validated['end_at'],
            'geometry_id' => $geometryId,
            'stops' => array_values($validated['stops'] ?? []),
            'authorization_ref' => $validated['authorization_ref'] ?? null,
            'authority' => $validated['authority'],
            'status' => $validated['status'],
        ]);

        $this->data->replace(
            'temporary_reroutes',
            $reroutes,
            $user,
            'reroute.updated',
            'Updated temporary reroute '.$reroute.'.'
        );

        return redirect()->route('admin.reroutes.index')
            ->with('status', 'Temporary reroute updated.');
    }

    /** Delete a reroute; its geometry record is retained for history. */
    public function destroy(Request $request, string $reroute)
    {
        $reroutes = $this->data->reroutes();
        $filtered = array_values(array_filter($reroutes, fn (array $item) => ($item['id'] ?? null) !== $reroute));

        if (count($filtered) === count($reroutes)) {
            return back()->withErrors(['reroute' => 'That reroute no longer exists.']);
        }

        $this->data->replace(
            'temporary_reroutes',
            $filtered,
            $request->user()?->email,
            'reroute.deleted',
            'Deleted temporary reroute '.$reroute.'.'
        );

        return redirect()->route('admin.reroutes.index')->with('status', 'Temporary reroute deleted. The normal route is unchanged.');
    }

    /**
     * Activate, deactivate or restore a reroute.
     *
     * Deactivating/restoring only changes the reroute status: the original
     * route geometry was never replaced, so commuters immediately see it again.
     */
    public function changeStatus(Request $request, string $reroute)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'deactivate', 'restore', 'expire'])],
        ]);

        $reroutes = $this->data->reroutes();
        $index = $this->indexOf($reroutes, $reroute);
        abort_if($index === null, 404, 'Temporary reroute not found.');

        $now = $this->schedule->now();
        $record = $reroutes[$index];
        $action = $validated['action'];

        if ($action === 'activate') {
            $record['status'] = 'published';
            $record['start_at'] = $now->format('Y-m-d H:i');
            $end = $this->parseDateTime($record['end_at'] ?? null);

            if ($end === null || $end->lessThanOrEqualTo($now)) {
                $record['end_at'] = $now->addDays(7)->format('Y-m-d H:i');
            }
        } elseif ($action === 'deactivate') {
            $record['status'] = 'cancelled';
        } else {
            $record['status'] = 'expired';
        }

        $reroutes[$index] = $record;

        $this->data->replace(
            'temporary_reroutes',
            $reroutes,
            $request->user()?->email,
            'reroute.status_changed',
            'Temporary reroute '.$reroute.' set to '.$record['status'].'.'
        );

        $message = match ($action) {
            'activate' => 'Reroute activated. Commuters now see the alternative path until the end of its period.',
            'deactivate' => 'Reroute deactivated. The original route is in use again.',
            default => 'Reroute ended. The original route is in use again.',
        };

        return redirect()->route('admin.reroutes.index')
            ->with('status', $message);
    }

    /**
     * Shared validation for create and update.
     *
     * Accepts either route_id (map form) or route_ids[] (older clients).
     * A reroute always needs geometry, either drawn coordinates or an
     * existing geometry id.
     */
    protected function validateReroute(Request $request): array
    {
        $routeIds = array_column($this->data->routes(), 'id');
        $geometryIds = array_column($this->data->all('route_geometries'), 'id');
        $landmarkIds = array_column($this->data->landmarks(), 'id');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:300'],
            'route_id' => ['nullable', 'string', Rule::in($routeIds)],
            'route_ids' => ['nullable', 'array', 'min:1'],
            'route_ids.*' => [Rule::in($routeIds)],
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'geometry_id' => ['nullable', 'string', Rule::in($geometryIds)],
            'coordinates' => ['nullable'],
            'stops' => ['nullable', 'array'],
            'stops.*' => [Rule::in($landmarkIds)],
            'authorization_ref' => ['nullable', 'string', 'max:120'],
            'authority' => ['required', Rule::in(['local_traffic_management', 'ltfrb'])],
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);

        $routeIds = array_values(array_filter(array_merge(
            (array) ($validated['route_ids'] ?? []),
            ! empty($validated['route_id']) ? [$validated['route_id']] : []
        )));

        if ($routeIds === []) {
            throw ValidationException::withMessages([
                'route_id' => 'Select the existing route this reroute belongs to.',
            ]);
        }

        $converted = RouteGeometryService::normalizeCoordinates($this->decodeCoordinates($request->input('coordinates')));

        if ($converted === [] && empty($validated['geometry_id'])) {
            throw ValidationException::withMessages([
                'coordinates' => 'Draw the alternative path on the map before saving the reroute.',
            ]);
        }

        $validated['route_ids'] = array_values(array_unique($routeIds));

        return $validated;
    }

    /**
     * Return the geometry id to store: a new record for freshly drawn
     * coordinates, otherwise the chosen existing record.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function resolveGeometry(Request $request, array $validated, ?string $user): string
    {
        $coordinates = RouteGeometryService::normalizeCoordinates($this->decodeCoordinates($request->input('coordinates')));

        if ($coordinates !== []) {
            $route = $this->data->routeById($validated['route_ids'][0] ?? null);
            abort_if($route === null, 422, 'The selected route no longer exists.');

            $geometries = $this->data->all('route_geometries');
            $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($route['code'] ?? 'rt')));
            $geometryId = 'geom-reroute-'.$slug.'-'.bin2hex(random_bytes(3));

            $geometries[] = [
                'id' => $geometryId,
                'route_code' => $route['code'],
                'direction' => $validated['direction'],
                'type' => 'LineString',
                'loop' => false,
                'reroute' => true,
                'coordinates' => $coordinates,
                'label' => 'Reroute drawn: '.$validated['reason'],
            ];

            $this->data->replace(
                'route_geometries',
                $geometries,
                $user,
                'geometry.rerouted',
                'Stored the alternative path '.$geometryId.' for route '.$route['code'].'.'
            );

            return $geometryId;
        }

        // Validation guarantees an id is present when nothing was drawn.
        return (string) $validated['geometry_id'];
    }

    /** True when the reroute is approved/published and inside its period. */
    protected function isActiveNow(array $reroute, CarbonImmutable $now): bool
    {
        if (! in_array(strtolower((string) ($reroute['status'] ?? '')), ['approved', 'published'], true)) {
            return false;
        }

        $start = $this->parseDateTime($reroute['start_at'] ?? null);
        $end = $this->parseDateTime($reroute['end_at'] ?? null);

        if ($start === null || $end === null) {
            return false;
        }

        return $now->betweenIncluded($start, $end);
    }

    /** Normalise a JSON string or array of [lng, lat] coordinates. */
    protected function decodeCoordinates(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return [];
        }

        return RouteGeometryService::normalizeCoordinates($raw);
    }

    /** Stored coordinates for a geometry id, or an empty list. */
    protected function geometryCoordinates(?string $geometryId): array
    {
        $geometry = $this->data->geometryById($geometryId);

        if ($geometry === null || ! is_array($geometry['coordinates'] ?? null)) {
            return [];
        }

        return RouteGeometryService::normalizeCoordinates($geometry['coordinates']);
    }

    protected function parseDateTime(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $this->schedule->timezone());
        } catch (\Throwable) {
            return null;
        }
    }

    /** Find a record's array position by id, or null when absent. */
    protected function indexOf(array $records, string $id): ?int
    {
        foreach ($records as $index => $record) {
            if (($record['id'] ?? null) === $id) {
                return $index;
            }
        }

        return null;
    }
}
