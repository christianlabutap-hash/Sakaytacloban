<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD for boarding, drop-off and transfer points.
 *
 * All three types share one controller; TYPES maps the URL segment to the
 * JSON collection and the label used in messages and the activity log.
 */
class AdminStopController extends Controller
{
    /** URL type => backing collection and singular label. */
    protected const TYPES = [
        'boarding' => ['collection' => 'boarding_points', 'label' => 'Boarding point'],
        'dropoff' => ['collection' => 'dropoff_points', 'label' => 'Drop-off point'],
        'transfer' => ['collection' => 'transfer_points', 'label' => 'Transfer point'],
    ];

    public function __construct(protected TransportationDataProvider $data) {}

    /** Show every point type plus the route/landmark lookups the forms need. */
    public function index()
    {
        $routes = $this->data->routes();
        $routeNames = [];
        foreach ($routes as $route) {
            $routeNames[$route['id']] = $route['code'].' – '.$route['name'];
        }

        $landmarks = $this->data->landmarks();
        $landmarkNames = [];
        foreach ($landmarks as $landmark) {
            $landmarkNames[$landmark['id']] = $landmark['name'];
        }

        return view('admin.stops.index', [
            'boarding' => $this->data->boardingPoints(),
            'dropoffs' => $this->data->dropoffPoints(),
            'transfers' => $this->data->transferPoints(),
            'routes' => $routes,
            'routeNames' => $routeNames,
            'landmarks' => $landmarks,
            'landmarkNames' => $landmarkNames,
            'types' => self::TYPES,
        ]);
    }

    /**
     * Validate and append a point to the collection for its type.
     *
     * Route and direction are required for boarding/drop-off points but not
     * for transfers, which instead list the routes that serve them.
     */
    public function store(Request $request)
    {
        $routeIds = array_column($this->data->routes(), 'id');
        $landmarkIds = array_column($this->data->landmarks(), 'id');

        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'route_id' => ['nullable', 'required_unless:type,transfer', Rule::in($routeIds)],
            'direction' => ['nullable', 'required_unless:type,transfer', Rule::in(['outbound', 'return'])],
            'landmark_id' => ['required', Rule::in($landmarkIds)],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'served_by_route_ids' => ['nullable', 'array'],
            'served_by_route_ids.*' => [Rule::in($routeIds)],
        ]);

        $definition = self::TYPES[$validated['type']];
        $collection = $definition['collection'];
        $records = $this->data->all($collection);

        $record = [
            'id' => strtolower($validated['type']).'-'.bin2hex(random_bytes(4)),
            'landmark_id' => $validated['landmark_id'],
            'name' => $validated['name'],
            'description' => $validated['description'] ?? '',
            'label' => 'Entered by TOMECO personnel',
        ];

        if ($validated['type'] === 'transfer') {
            $record['served_by_route_ids'] = array_values($validated['served_by_route_ids'] ?? []);
        } else {
            $record['route_id'] = $validated['route_id'];
            $record['direction'] = $validated['direction'];
        }

        $records[] = $record;
        $user = $request->user()?->email;

        $this->data->replace($collection, $records, $user, 'stop.created', $definition['label'].' created: '.$record['name']);

        return redirect()->route('admin.stops.index')->with('status', $definition['label'].' added.');
    }

    /** Remove one point of the given type; a missing record shows an error. */
    public function destroy(Request $request, string $type, string $id)
    {
        abort_unless(isset(self::TYPES[$type]), 404, 'Unknown point type.');

        $collection = self::TYPES[$type]['collection'];
        $records = $this->data->all($collection);
        $filtered = array_values(array_filter($records, fn (array $record) => ($record['id'] ?? null) !== $id));

        if (count($filtered) === count($records)) {
            return back()->withErrors(['stop' => 'That point no longer exists.']);
        }

        $this->data->replace(
            $collection,
            $filtered,
            $request->user()?->email,
            'stop.deleted',
            self::TYPES[$type]['label'].' removed ('.$id.').'
        );

        return redirect()->route('admin.stops.index')->with('status', self::TYPES[$type]['label'].' removed.');
    }
}
