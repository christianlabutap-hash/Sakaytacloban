<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RoadSnappingService;
use App\Services\RouteGeometryService;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Map editor for drawing route paths and placing boarding/drop-off points.
 *
 * A route is made of variants (one direction within one schedule window); a
 * variant may point at a stored GeoJSON LineString once its path is drawn.
 * This controller edits those geometries, stop orders and points, and enforces
 * the publishing roles.
 */
class AdminMapEditorController extends Controller
{
    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
        protected RouteGeometryService $geometry,
        protected RoadSnappingService $snapping,
    ) {}

    /**
     * Open the editor for one route and variant.
     *
     * The variant can be chosen with ?variant=, and ?duplicate= pre-fills a
     * new direction from an existing one. Only points that belong to the
     * selected direction are passed to the map.
     */
    public function edit(Request $request, string $route)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $variants = $this->data->variantsForRoute($route);
        $selectedId = (string) $request->query('variant', $variants[0]['id'] ?? '');
        $selected = null;

        foreach ($variants as $variant) {
            if ($variant['id'] === $selectedId) {
                $selected = $variant;
                break;
            }
        }

        $selected ??= $variants[0] ?? null;
        $geometryId = $selected['geometry_id'] ?? null;

        $routeSchedules = array_values(array_filter(
            $this->data->schedules(),
            fn (array $schedule) => ($schedule['route_id'] ?? null) === $route
        ));

        $duplicateSource = null;
        if ($request->filled('duplicate')) {
            $candidate = $this->data->variantById((string) $request->query('duplicate'));

            if ($candidate !== null && ($candidate['route_id'] ?? null) === $route) {
                $duplicateSource = $candidate;
            }
        }

        $direction = $selected['direction'] ?? null;

        // A point may only be attached to a landmark this direction actually
        // stops at, otherwise journey planning could never use it.
        $stopLandmarks = [];
        foreach ($selected['stops'] ?? [] as $landmarkId) {
            $landmark = $this->data->landmarkById((string) $landmarkId);

            if ($landmark !== null) {
                $stopLandmarks[] = $landmark;
            }
        }

        $pointsForDirection = fn (array $points) => array_values(array_filter(
            $points,
            fn (array $point) => ($point['route_id'] ?? null) === $route
                && ($point['direction'] ?? null) === $direction
        ));

        return view('admin.routes.editor', [
            'route' => $record,
            'variants' => $variants,
            'selected' => $selected,
            'geometry' => $this->data->geometryById($geometryId),
            'coordinates' => $this->geometry->coordinates($geometryId),
            'geometries' => $this->data->all('route_geometries'),
            'landmarks' => $this->data->landmarks(),
            'stopLandmarks' => $stopLandmarks,
            'boardingPoints' => $pointsForDirection($this->data->boardingPoints()),
            'dropoffPoints' => $pointsForDirection($this->data->dropoffPoints()),
            'duplicateSource' => $duplicateSource,
            'routeSchedules' => $routeSchedules,
            'variantStatuses' => $this->allowedVariantStatuses($request),
            'canPublish' => $this->canPublish($request),
            'snapping' => $this->snapping->status(),
            'timezone' => $this->schedule->timezone(),
        ]);
    }

    /**
     * Start a new direction from an existing path.
     *
     * The geometry is copied into its own record so editing the new direction
     * never changes the original. Stops are copied in the same order unless
     * copying is disabled. The path
     * is not reversed automatically, because return routes differ; when the
     * "reverse" option is checked, both the path and the stop order are
     * reversed for the opposite direction instead.
     */
    public function duplicateVariant(Request $request, string $route, string $variant)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $source = $this->data->variantById($variant);
        abort_if($source === null || ($source['route_id'] ?? null) !== $route, 404, 'Source direction not found for this route.');

        $scheduleIds = array_values(array_map(
            fn (array $schedule) => $schedule['id'],
            array_filter($this->data->schedules(), fn (array $schedule) => ($schedule['route_id'] ?? null) === $route)
        ));

        if ($scheduleIds === []) {
            return back()->withErrors(['schedule_id' => 'Create a schedule window for this route before duplicating a direction.']);
        }

        $validated = $request->validate([
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'schedule_id' => ['required', Rule::in($scheduleIds)],
            'status' => ['nullable', Rule::in($this->allowedVariantStatuses($request))],
            'notes' => ['nullable', 'string', 'max:300'],
            'copy_stops' => ['nullable', 'boolean'],
            'reverse' => ['nullable', 'boolean'],
        ]);

        $variants = $this->data->variants();
        $reverse = $request->boolean('reverse');
        $direction = $reverse
            ? (($source['direction'] ?? 'outbound') === 'outbound' ? 'return' : 'outbound')
            : $validated['direction'];

        foreach ($variants as $candidate) {
            if (($candidate['route_id'] ?? null) === $route
                && ($candidate['direction'] ?? null) === $direction
                && ($candidate['schedule_id'] ?? null) === $validated['schedule_id']) {
                return back()->withErrors([
                    'direction' => 'That direction already has a variant for this schedule. Duplicate into another schedule or open the existing direction.',
                ])->withInput();
            }
        }

        $code = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($record['code'] ?? 'rt')));
        $user = $request->user()?->email;
        $sourceGeometry = $this->data->geometryById($source['geometry_id'] ?? null);
        $sourceCoordinates = is_array($sourceGeometry['coordinates'] ?? null) ? $sourceGeometry['coordinates'] : [];
        $geometryId = null;

        if ($reverse) {
            $sourceCoordinates = array_reverse(array_values($sourceCoordinates));
        }

        if (count($sourceCoordinates) >= 2) {
            $geometryId = 'geom-'.$code.'-'.$direction.'-'.bin2hex(random_bytes(2));
            $geometries = $this->data->all('route_geometries');
            $geometries[] = [
                'id' => $geometryId,
                'route_code' => $record['code'],
                'direction' => $direction,
                'type' => 'LineString',
                'coordinates' => array_values($sourceCoordinates),
                'label' => ($reverse ? 'Reversed from ' : 'Copied from ')
                    .($source['geometry_id'] ?? 'an existing direction').' by TOMECO personnel',
            ];

            $this->data->replace(
                'route_geometries',
                $geometries,
                $user,
                'geometry.duplicated',
                'Copied geometry '.($source['geometry_id'] ?? '').' to '.$geometryId.' for route '.$record['code'].'.'
            );
        }

        $copyStops = $request->boolean('copy_stops', true);
        $stops = $copyStops ? array_values(array_map('strval', $source['stops'] ?? [])) : [];

        if ($reverse) {
            $stops = array_reverse($stops);
        }

        $duplicate = [
            'id' => 'var-'.$code.'-'.substr($direction, 0, 3).'-'.bin2hex(random_bytes(2)),
            'route_id' => $route,
            'direction' => $direction,
            'schedule_id' => $validated['schedule_id'],
            'geometry_id' => $geometryId,
            'stops' => $stops,
            'status' => $validated['status'] ?? 'draft',
            'notes' => $validated['notes'] ?? (($reverse ? 'Reversed from ' : 'Copied from ').($source['id'] ?? 'an existing direction')),
        ];

        $variants[] = $duplicate;

        $this->data->replace(
            'route_variants',
            $variants,
            $user,
            'variant.duplicated',
            'Duplicated '.($source['id'] ?? '').' into '.$duplicate['id'].' for route '.$record['code'].'.'
        );

        return redirect()
            ->route('admin.routes.editor', ['route' => $route, 'variant' => $duplicate['id']])
            ->with('status', $reverse
                ? 'Reverse direction created from this path. Check the reversed stop order and any one-way road detour before publishing.'
                : 'Direction duplicated from the existing path. The copy is independent: adjust the roads and stop order, then review before publishing.');
    }

    /**
     * Save a boarding or drop-off point placed on the map.
     *
     * The click supplies exact coordinates; the point still belongs to a
     * landmark the direction serves, so the planner can use it.
     */
    public function storePoint(Request $request, string $route)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $validated = $request->validate([
            'point_type' => ['required', Rule::in(['boarding', 'dropoff'])],
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'landmark_id' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'lat' => ['required', 'numeric', 'between:10.5,12'],
            'lng' => ['required', 'numeric', 'between:124,126'],
        ]);

        $variant = null;
        foreach ($this->data->variantsForRoute($route) as $candidate) {
            if (($candidate['direction'] ?? null) === $validated['direction']) {
                $variant = $candidate;
                break;
            }
        }

        if ($variant === null) {
            return back()->withErrors(['point_type' => 'Add a '.$validated['direction'].' direction for this route before placing points.'])->withInput();
        }

        $stops = array_map('strval', $variant['stops'] ?? []);

        if (! in_array($validated['landmark_id'], $stops, true)) {
            return back()->withErrors([
                'landmark_id' => 'That landmark is not a stop of this direction. Add it to the stop list first, then place the point.',
            ])->withInput();
        }

        $collection = $validated['point_type'] === 'boarding' ? 'boarding_points' : 'dropoff_points';
        $prefix = $validated['point_type'] === 'boarding' ? 'bp' : 'dp';
        $points = $this->data->all($collection);

        foreach ($points as $point) {
            if (($point['route_id'] ?? null) === $route
                && ($point['direction'] ?? null) === $validated['direction']
                && ($point['landmark_id'] ?? null) === $validated['landmark_id']) {
                return back()->withErrors([
                    'landmark_id' => 'This direction already has a '.$validated['point_type'].' point at that landmark. Remove it first to place a new one.',
                ])->withInput();
            }
        }

        $point = [
            'id' => $prefix.'-'.strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($record['code'] ?? 'rt'))).'-'.substr($validated['direction'], 0, 3).'-'.bin2hex(random_bytes(2)),
            'route_id' => $route,
            'direction' => $validated['direction'],
            'landmark_id' => $validated['landmark_id'],
            'name' => $validated['name'],
            'description' => $validated['description'] ?? '',
            'lat' => round((float) $validated['lat'], 6),
            'lng' => round((float) $validated['lng'], 6),
            'label' => 'Entered by TOMECO personnel',
        ];

        $points[] = $point;

        $this->data->replace(
            $collection,
            $points,
            $request->user()?->email,
            'stop.created',
            'Placed '.$validated['point_type'].' point '.$point['id'].' on the map for route '.$record['code'].'.'
        );

        return redirect()
            ->route('admin.routes.editor', ['route' => $route, 'variant' => $variant['id']])
            ->with('status', ucfirst($validated['point_type']).' point saved at the clicked location.');
    }

    /**
     * Remove a boarding or drop-off point from this route.
     *
     * The point is only deleted when it belongs to the route in the URL, so a
     * stale link cannot remove another route's data.
     */
    public function destroyPoint(Request $request, string $route, string $type, string $point)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');
        abort_unless(in_array($type, ['boarding', 'dropoff'], true), 404, 'Unknown point type.');

        $collection = $type === 'boarding' ? 'boarding_points' : 'dropoff_points';
        $points = $this->data->all($collection);
        $removed = null;

        $remaining = [];
        foreach ($points as $candidate) {
            $isTarget = ($candidate['id'] ?? null) === $point
                && ($candidate['route_id'] ?? null) === $route;

            if ($isTarget) {
                $removed = $candidate;

                continue;
            }

            $remaining[] = $candidate;
        }

        if ($removed === null) {
            return back()->withErrors(['point' => 'That point no longer exists on this route.']);
        }

        $direction = $removed['direction'] ?? 'outbound';
        $variant = null;
        foreach ($this->data->variantsForRoute($route) as $candidate) {
            if (($candidate['direction'] ?? null) === $direction) {
                $variant = $candidate;
                break;
            }
        }

        $this->data->replace(
            $collection,
            $remaining,
            $request->user()?->email,
            'stop.deleted',
            'Removed '.$type.' point '.$point.' from route '.$record['code'].'.'
        );

        return redirect()
            ->route('admin.routes.editor', array_filter(['route' => $route, 'variant' => $variant['id'] ?? null]))
            ->with('status', 'Point removed.');
    }

    /**
     * Create the direction variant that a route needs before its path can be
     * drawn. A variant always belongs to one schedule window.
     */
    public function storeVariant(Request $request, string $route)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $scheduleIds = array_values(array_map(
            fn (array $schedule) => $schedule['id'],
            array_filter($this->data->schedules(), fn (array $schedule) => ($schedule['route_id'] ?? null) === $route)
        ));

        if ($scheduleIds === []) {
            return redirect()
                ->route('admin.routes.editor', $route)
                ->withErrors(['schedule_id' => 'Create a schedule window for this route before adding a direction.']);
        }

        $validated = $request->validate([
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'schedule_id' => ['required', Rule::in($scheduleIds)],
            'status' => ['nullable', Rule::in($this->allowedVariantStatuses($request))],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $variants = $this->data->variants();

        foreach ($variants as $variant) {
            if (($variant['route_id'] ?? null) === $route
                && ($variant['direction'] ?? null) === $validated['direction']
                && ($variant['schedule_id'] ?? null) === $validated['schedule_id']) {
                return redirect()
                    ->route('admin.routes.editor', $route)
                    ->withErrors(['direction' => 'That direction already has a variant for this schedule. Open it to draw its path.']);
            }
        }

        $code = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($record['code'] ?? 'rt')));
        $status = $validated['status'] ?? 'draft';

        $variant = [
            'id' => 'var-'.$code.'-'.substr($validated['direction'], 0, 3).'-'.bin2hex(random_bytes(2)),
            'route_id' => $route,
            'direction' => $validated['direction'],
            'schedule_id' => $validated['schedule_id'],
            'geometry_id' => null,
            'stops' => [],
            'status' => $status,
            'notes' => $validated['notes'] ?? 'Created by TOMECO personnel',
        ];

        $variants[] = $variant;

        $this->data->replace(
            'route_variants',
            $variants,
            $request->user()?->email,
            'variant.created',
            'Created '.$validated['direction'].' variant '.$variant['id'].' for route '.$record['code'].'.'
        );

        return redirect()
            ->route('admin.routes.editor', ['route' => $route, 'variant' => $variant['id']])
            ->with('status', 'Direction added. Draw the road path, then save the draft.');
    }

    /**
     * Save the drawn path and stop order for one variant.
     *
     * Coordinates arrive as a JSON string from the editor (or a real array for
     * JSON requests) and are validated/normalised before being stored. An
     * existing geometry is updated in place; otherwise a new record is created.
     * The variant's direction and (when supplied) status are updated too, and
     * a submitted stop list replaces the previous order; without the
     * stops_submitted marker the old stops are kept.
     */
    public function save(Request $request, string $route)
    {
        $record = $this->data->routeById($route);
        abort_if($record === null, 404, 'Route not found.');

        $landmarkIds = array_column($this->data->landmarks(), 'id');

        $validated = $request->validate([
            'variant_id' => ['required', 'string', 'max:100'],
            'direction' => ['required', Rule::in(['outbound', 'return'])],
            'geometry_id' => ['nullable', 'string', 'max:100'],
            'geometry_label' => ['nullable', 'string', 'max:150'],
            'stops' => ['nullable', 'array'],
            'stops.*' => ['string', Rule::in($landmarkIds)],
            'stops_submitted' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in($this->allowedVariantStatuses($request))],
            'coordinates' => ['required'],
        ]);

        // The editor submits the drawn line as a JSON string in a hidden field,
        // but an application/json request with a real array is accepted too.
        $rawCoordinates = $validated['coordinates'];

        if (is_string($rawCoordinates)) {
            $rawCoordinates = json_decode($rawCoordinates, true);
        }

        if (! is_array($rawCoordinates) || count($rawCoordinates) < 2) {
            return back()->withErrors([
                'coordinates' => 'Draw at least two points along the road before saving.',
            ])->withInput();
        }

        $coordinates = RouteGeometryService::normalizeCoordinates($rawCoordinates);

        if (count($coordinates) < 2) {
            return back()->withErrors([
                'coordinates' => 'The drawn line is not usable. Draw at least two points inside the Tacloban City area.',
            ])->withInput();
        }

        $variants = $this->data->variants();
        $variantIndex = null;

        foreach ($variants as $index => $variant) {
            if (($variant['id'] ?? null) === $validated['variant_id']) {
                $variantIndex = $index;
                break;
            }
        }

        if ($variantIndex === null) {
            return back()->withErrors(['variant_id' => 'The selected route variant no longer exists.'])->withInput();
        }

        $routeCode = (string) ($record['code'] ?? 'RT');
        $geometryId = $validated['geometry_id'] ?: null;
        $geometries = $this->data->all('route_geometries');

        if ($geometryId !== null) {
            $geometryIndex = null;
            foreach ($geometries as $index => $geometry) {
                if (($geometry['id'] ?? null) === $geometryId) {
                    $geometryIndex = $index;
                    break;
                }
            }

            if ($geometryIndex === null) {
                return back()->withErrors(['geometry_id' => 'That geometry no longer exists. Reload the editor.'])->withInput();
            }

            $geometries[$geometryIndex]['coordinates'] = $coordinates;
            $geometries[$geometryIndex]['route_code'] = $routeCode;
            $geometries[$geometryIndex]['direction'] = $validated['direction'];
            $geometries[$geometryIndex]['label'] = 'Redrawn by TOMECO personnel';
        } else {
            $geometryId = 'geom-'.strtolower($routeCode).'-'.$validated['direction'].'-'.bin2hex(random_bytes(2));
            $geometries[] = [
                'id' => $geometryId,
                'route_code' => $routeCode,
                'direction' => $validated['direction'],
                'type' => 'LineString',
                'coordinates' => $coordinates,
                'label' => $validated['geometry_label'] ?: 'Drawn by TOMECO personnel',
            ];
        }

        $variants[$variantIndex]['geometry_id'] = $geometryId;
        $variants[$variantIndex]['direction'] = $validated['direction'];

        // The editor submits the whole ordered list, so a cleared list must also
        // be saved. Without the marker (older clients) keep the previous stops.
        $stopsSubmitted = $request->boolean('stops_submitted');

        if ($stopsSubmitted || ! empty($validated['stops'])) {
            $ordered = array_map('strval', $validated['stops'] ?? []);
            $variants[$variantIndex]['stops'] = array_values(array_unique($ordered));
        }

        if (! empty($validated['status'])) {
            $variants[$variantIndex]['status'] = $validated['status'];
        }

        $user = $request->user()?->email;

        $this->data->replace('route_geometries', $geometries, $user, 'geometry.saved', 'Saved geometry '.$geometryId.' for route '.$routeCode.'.');
        $this->data->replace('route_variants', $variants, $user, 'variant.updated', 'Linked geometry '.$geometryId.' to variant '.$validated['variant_id'].'.');

        return redirect()
            ->route('admin.routes.editor', ['route' => $route, 'variant' => $validated['variant_id']])
            ->with('status', 'Route path saved as '.$geometryId.' (variant status: '.$variants[$variantIndex]['status'].'). The route is shown to commuters only when its variant and master record are both published and its schedule is active.');
    }

    /**
     * Statuses this account may assign to a variant. Publishing a variant is a
     * supervisory action, so route editors are limited to draft and review.
     *
     * @return array<int, string>
     */
    protected function allowedVariantStatuses(Request $request): array
    {
        return $this->canPublish($request)
            ? ['draft', 'for_review', 'verified', 'published', 'archived']
            : ['draft', 'for_review'];
    }

    /** True when the signed-in role may publish variants. */
    protected function canPublish(Request $request): bool
    {
        return (bool) $request->user()?->canPublish();
    }

    /**
     * Snap submitted coordinates to roads through the external OSRM service.
     *
     * Returns the service's JSON response as-is; when OSRM is not configured,
     * RoadSnappingService reports that instead of failing.
     */
    public function snap(Request $request)
    {
        $validated = $request->validate([
            'coordinates' => ['required', 'array', 'min:2'],
            'coordinates.*' => ['array', 'min:2'],
            'coordinates.*.0' => ['numeric'],
            'coordinates.*.1' => ['numeric'],
        ]);

        $coordinates = RouteGeometryService::normalizeCoordinates($validated['coordinates']);

        return response()->json($this->snapping->match($coordinates));
    }
}
