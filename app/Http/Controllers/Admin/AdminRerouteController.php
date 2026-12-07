<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD for temporary reroutes: an approved detour path that replaces a
 * variant's normal geometry while its effective period is open.
 *
 * Only approved/published reroutes are considered by the planner, and only
 * between start_at and end_at.
 */
class AdminRerouteController extends Controller
{
    /** Lifecycle statuses a reroute may hold. */
    protected const STATUSES = ['draft', 'for_review', 'approved', 'published', 'expired', 'cancelled'];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /**
     * List reroutes with resolved route codes and a computed "active now" flag
     * based on their approval status and effective period.
     */
    public function index()
    {
        $now = $this->schedule->now();
        $reroutes = $this->data->reroutes();

        $routeCodes = [];
        foreach ($this->data->routes() as $route) {
            $routeCodes[$route['id']] = $route['code'];
        }

        foreach ($reroutes as &$reroute) {
            $reroute['_active'] = false;
            $status = strtolower((string) ($reroute['status'] ?? ''));

            if (in_array($status, ['approved', 'published'], true) && ! empty($reroute['start_at']) && ! empty($reroute['end_at'])) {
                try {
                    $reroute['_active'] = $now->betweenIncluded(
                        CarbonImmutable::parse($reroute['start_at'], $this->schedule->timezone()),
                        CarbonImmutable::parse($reroute['end_at'], $this->schedule->timezone())
                    );
                } catch (\Throwable) {
                    $reroute['_active'] = false;
                }
            }

            $reroute['_route_codes'] = array_map(fn ($id) => $routeCodes[$id] ?? $id, $reroute['route_ids'] ?? []);
        }
        unset($reroute);

        return view('admin.reroutes.index', [
            'reroutes' => $reroutes,
            'routes' => $this->data->routes(),
            'geometries' => $this->data->all('route_geometries'),
            'landmarks' => $this->data->landmarks(),
            'statuses' => self::STATUSES,
            'now' => $now,
        ]);
    }

    /** Create a reroute pointing at an existing geometry and authority. */
    public function store(Request $request)
    {
        $validated = $this->validateReroute($request);
        $reroutes = $this->data->reroutes();

        $reroute = [
            'id' => 'reroute-'.bin2hex(random_bytes(4)),
            'reason' => $validated['reason'],
            'route_ids' => array_values($validated['route_ids']),
            'direction' => $validated['direction'],
            'start_at' => $validated['start_at'],
            'end_at' => $validated['end_at'],
            'geometry_id' => $validated['geometry_id'],
            'stops' => array_values($validated['stops'] ?? []),
            'authorization_ref' => $validated['authorization_ref'] ?? null,
            'authority' => $validated['authority'],
            'status' => $validated['status'],
            'label' => 'Entered by TOMECO personnel',
        ];

        $reroutes[] = $reroute;
        $this->data->replace(
            'temporary_reroutes',
            $reroutes,
            $request->user()?->email,
            'reroute.created',
            'Created temporary reroute: '.$reroute['reason'].'.'
        );

        return redirect()->route('admin.reroutes.index')->with('status', 'Temporary reroute saved. It only applies while approved and inside its effective period.');
    }

    /** Replace the editable fields of an existing reroute. */
    public function update(Request $request, string $reroute)
    {
        $reroutes = $this->data->reroutes();
        $index = $this->indexOf($reroutes, $reroute);

        abort_if($index === null, 404, 'Temporary reroute not found.');

        $validated = $this->validateReroute($request);

        $reroutes[$index] = array_merge($reroutes[$index], [
            'reason' => $validated['reason'],
            'route_ids' => array_values($validated['route_ids']),
            'direction' => $validated['direction'],
            'start_at' => $validated['start_at'],
            'end_at' => $validated['end_at'],
            'geometry_id' => $validated['geometry_id'],
            'stops' => array_values($validated['stops'] ?? []),
            'authorization_ref' => $validated['authorization_ref'] ?? null,
            'authority' => $validated['authority'],
            'status' => $validated['status'],
        ]);

        $this->data->replace(
            'temporary_reroutes',
            $reroutes,
            $request->user()?->email,
            'reroute.updated',
            'Updated temporary reroute '.$reroute.'.'
        );

        return redirect()->route('admin.reroutes.index')->with('status', 'Temporary reroute updated.');
    }

    /** Delete a reroute; a missing record returns an error message. */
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

        return redirect()->route('admin.reroutes.index')->with('status', 'Temporary reroute deleted.');
    }

    /**
     * Shared validation for create and update.
     *
     * Routes, geometry and stops must already exist, end_at must be after
     * start_at, and the authority must be one the prototype recognises.
     */
    protected function validateReroute(Request $request): array
    {
        $routeIds = array_column($this->data->routes(), 'id');
        $geometryIds = array_column($this->data->all('route_geometries'), 'id');
        $landmarkIds = array_column($this->data->landmarks(), 'id');

        return $request->validate([
            'reason' => ['required', 'string', 'max:300'],
            'route_ids' => ['required', 'array', 'min:1'],
            'route_ids.*' => [Rule::in($routeIds)],
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'geometry_id' => ['required', Rule::in($geometryIds)],
            'stops' => ['nullable', 'array'],
            'stops.*' => [Rule::in($landmarkIds)],
            'authorization_ref' => ['nullable', 'string', 'max:120'],
            'authority' => ['required', Rule::in(['local_traffic_management', 'ltfrb'])],
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);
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
