<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Route master records: list, create, edit and move through verification.
 *
 * A route starts as a draft and gains variants, geometry and schedules on the
 * editor page. Publishing is a separate, role-restricted status change.
 */
class AdminRouteController extends Controller
{
    /** Lifecycle statuses a route may hold. */
    protected const STATUSES = ['draft', 'for_review', 'verified', 'published', 'archived'];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /**
     * Searchable route list with a variant/direction count per route.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $routes = $this->data->routes();

        if ($search !== '') {
            $routes = array_values(array_filter($routes, function (array $route) use ($search) {
                $haystack = strtolower(implode(' ', [
                    $route['code'] ?? '',
                    $route['name'] ?? '',
                    $route['description'] ?? '',
                ]));

                return str_contains($haystack, strtolower($search));
            }));
        }

        usort($routes, fn (array $a, array $b) => strcmp((string) ($a['code'] ?? ''), (string) ($b['code'] ?? '')));

        $rows = array_map(function (array $route) {
            $variants = $this->data->variantsForRoute((string) ($route['id'] ?? ''));

            return [
                'route' => $route,
                'variant_count' => count($variants),
                'outbound_count' => count(array_filter($variants, fn (array $v) => ($v['direction'] ?? '') === 'outbound')),
                'return_count' => count(array_filter($variants, fn (array $v) => ($v['direction'] ?? '') === 'return')),
            ];
        }, $routes);

        $landmarkNames = [];
        foreach ($this->data->landmarks() as $landmark) {
            $landmarkNames[$landmark['id']] = $landmark['name'];
        }

        return view('admin.routes.index', [
            'rows' => $rows,
            'search' => $search,
            'statuses' => self::STATUSES,
            'landmarkNames' => $landmarkNames,
        ]);
    }

    /** Show the empty create form; new routes may only start as draft/review. */
    public function create()
    {
        return view('admin.routes.form', [
            'route' => null,
            'landmarks' => $this->sortedLandmarks(),
            'fares' => $this->data->all('fares'),
            'statuses' => ['draft', 'for_review'],
        ]);
    }

    /**
     * Create a draft route and redirect to its editor so variants can be added
     * immediately.
     */
    public function store(Request $request)
    {
        $validated = $this->validateRoute($request);
        $routes = $this->data->routes();

        $route = [
            'id' => 'route-'.bin2hex(random_bytes(4)),
            'code' => strtoupper($validated['code']),
            'name' => $validated['name'],
            'vehicle_type' => $validated['vehicle_type'],
            'origin_landmark_id' => $validated['origin_landmark_id'],
            'destination_landmark_id' => $validated['destination_landmark_id'],
            'description' => $validated['description'] ?? '',
            'signage' => $validated['signage'] ?? null,
            'status' => $validated['status'] ?? 'draft',
            'verification_status' => $validated['status'] ?? 'draft',
            'fare_reference' => $validated['fare_reference'] ?? null,
            'verified_by' => null,
            'verified_at' => null,
            'approval_reference' => null,
            'effective_date' => null,
            'published_at' => null,
            'last_updated' => now()->toDateString(),
        ];

        $routes[] = $route;
        $user = $this->user($request);

        $this->data->replace('routes', $routes, $user, 'route.created', 'Created route '.$route['code'].' ('.$route['name'].').');

        return redirect()->route('admin.routes.edit', $route['id'])
            ->with('status', 'Route '.$route['code'].' created as '.$route['status'].'. Add variants, geometry and a schedule next.');
    }

    /**
     * Edit form, enriched with each variant's schedule and live availability so
     * personnel can see what commuters would currently be offered.
     */
    public function edit(string $route)
    {
        $record = $this->data->routeById($route);

        abort_if($record === null, 404, 'Route not found.');

        $variants = $this->data->variantsForRoute($route);
        $now = $this->schedule->now();

        foreach ($variants as &$variant) {
            $variant['_schedule'] = $this->data->scheduleById($variant['schedule_id'] ?? null);
            $variant['_available_now'] = $this->schedule->variantIsAvailable($variant, $now);
        }
        unset($variant);

        return view('admin.routes.form', [
            'route' => $record,
            'variants' => $variants,
            'landmarks' => $this->sortedLandmarks(),
            'fares' => $this->data->all('fares'),
            'statuses' => self::STATUSES,
            'now' => $now,
        ]);
    }

    /** Save the editable route master fields (status is changed separately). */
    public function update(Request $request, string $route)
    {
        $routes = $this->data->routes();
        $index = $this->indexOf($routes, $route);

        abort_if($index === null, 404, 'Route not found.');

        $validated = $this->validateRoute($request, $routes[$index]);

        $routes[$index] = array_merge($routes[$index], [
            'code' => strtoupper($validated['code']),
            'name' => $validated['name'],
            'vehicle_type' => $validated['vehicle_type'],
            'origin_landmark_id' => $validated['origin_landmark_id'],
            'destination_landmark_id' => $validated['destination_landmark_id'],
            'description' => $validated['description'] ?? '',
            'signage' => $validated['signage'] ?? null,
            'fare_reference' => $validated['fare_reference'] ?? null,
            'last_updated' => now()->toDateString(),
        ]);

        $user = $this->user($request);
        $this->data->replace('routes', $routes, $user, 'route.updated', 'Updated route '.$routes[$index]['code'].'.');

        return redirect()->route('admin.routes.edit', $route)->with('status', 'Route details saved.');
    }

    /**
     * Move a route through the verification workflow.
     * Publishing is limited to administrators and TOMECO publishers.
     */
    public function changeStatus(Request $request, string $route)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'approval_reference' => ['nullable', 'string', 'max:120'],
            'effective_date' => ['nullable', 'date'],
            'approval_authority' => ['nullable', Rule::in(['tomeco_local', 'ltfrb'])],
        ]);

        $routes = $this->data->routes();
        $index = $this->indexOf($routes, $route);
        abort_if($index === null, 404, 'Route not found.');

        $user = $request->user();
        $status = $validated['status'];
        $record = $routes[$index];

        $record['status'] = $status;
        $record['verification_status'] = $status;
        $record['approval_reference'] = $validated['approval_reference'] ?? $record['approval_reference'] ?? null;
        $record['effective_date'] = $validated['effective_date'] ?? $record['effective_date'] ?? null;
        $record['last_updated'] = now()->toDateString();

        if (in_array($status, ['verified', 'published'], true)) {
            $record['verified_by'] = $user?->email ?? ($user?->name ?? 'unknown');
            $record['verified_by_name'] = $user?->name;
            $record['verified_at'] = now()->toDateTimeString();
        }

        if ($status === 'published') {
            $record['published_at'] = now()->toDateTimeString();
        }

        if ($status === 'archived') {
            $record['published_at'] = null;
        }

        $routes[$index] = $record;

        $authority = $validated['approval_authority'] ?? 'tomeco_local';
        $note = $authority === 'ltfrb'
            ? 'Recorded as a change that also requires LTFRB Regional Office VIII approval. TOMECO publication does not replace that approval.'
            : 'Recorded as a local traffic-management change.';

        $this->data->replace(
            'routes',
            $routes,
            $user?->email,
            'route.status_changed',
            'Route '.$record['code'].' moved to '.$status.'. '.$note
        );

        return redirect()->route('admin.routes.edit', $route)->with('status', 'Route status set to '.$status.'. '.$note);
    }

    /**
     * Validate route fields and enforce cross-record rules: unique code,
     * different origin/destination, and a fare reference for the same vehicle
     * type.
     */
    protected function validateRoute(Request $request, ?array $existing = null): array
    {
        $landmarkIds = array_column($this->data->landmarks(), 'id');
        $fareIds = array_column($this->data->all('fares'), 'id');

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9\-]+$/'],
            'name' => ['required', 'string', 'max:150'],
            'vehicle_type' => ['required', Rule::in(['jeepney', 'multicab'])],
            'origin_landmark_id' => ['required', Rule::in($landmarkIds)],
            'destination_landmark_id' => ['required', Rule::in($landmarkIds), 'different:origin_landmark_id'],
            'description' => ['nullable', 'string', 'max:1000'],
            'signage' => ['nullable', 'string', 'max:150'],
            'fare_reference' => ['nullable', Rule::in($fareIds)],
            'status' => ['nullable', Rule::in(['draft', 'for_review'])],
        ], [
            'destination_landmark_id.different' => 'The destination must differ from the origin.',
        ]);

        // A jeepney and a multicab fare matrix are not interchangeable.
        if (! empty($validated['fare_reference'])) {
            $fare = $this->data->fareByRef($validated['fare_reference']);

            if ($fare !== null && ($fare['vehicle_type'] ?? null) !== $validated['vehicle_type']) {
                throw ValidationException::withMessages([
                    'fare_reference' => 'That fare reference is for a '.($fare['vehicle_type'] ?? 'different').
                        ' service. Attach a '.$validated['vehicle_type'].' reference instead.',
                ]);
            }
        }

        $code = strtoupper($validated['code']);

        foreach ($this->data->routes() as $route) {
            $isSameRoute = ($existing['id'] ?? null) !== null && ($route['id'] ?? null) === $existing['id'];

            if (! $isSameRoute && strcasecmp((string) ($route['code'] ?? ''), $code) === 0) {
                throw ValidationException::withMessages(['code' => 'That route code already exists.']);
            }
        }

        return $validated;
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

    /** Landmarks sorted by name for the origin/destination selects. */
    protected function sortedLandmarks(): array
    {
        $landmarks = $this->data->landmarks();
        usort($landmarks, fn (array $a, array $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));

        return $landmarks;
    }

    /** Email of the authenticated admin user, used as the activity-log actor. */
    protected function user(Request $request): ?string
    {
        return $request->user()?->email;
    }
}
