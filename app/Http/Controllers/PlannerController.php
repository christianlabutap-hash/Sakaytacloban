<?php

namespace App\Http\Controllers;

use App\Services\FareCalculator;
use App\Services\RouteMatcher;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;

/**
 * Commuter journey planner: the page plus the two JSON endpoints it calls.
 *
 * The controller only validates input and delegates matching/pricing to the
 * services; it never writes transportation data or stores search history.
 */
class PlannerController extends Controller
{
    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /**
     * Render the planner form with landmarks, fare categories and the current
     * Asia/Manila time (the optional override is a local testing aid).
     */
    public function index(RouteMatcher $matcher)
    {
        $landmarks = $this->data->landmarks();
        usort($landmarks, fn (array $a, array $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));

        // One timestamp for both the form value and the readable header label.
        $now = $this->schedule->now();

        return view('planner', [
            'landmarks' => $landmarks,
            'network' => $matcher->network(),
            'categories' => collect(FareCalculator::categories())->map(fn (string $category) => [
                'value' => $category,
                'label' => FareCalculator::categoryLabel($category),
            ])->values(),
            'dataLabel' => $this->data->raw('routes')['_meta']['label'] ?? 'SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION',
            'allowTimeOverride' => (bool) config('sakay.allow_time_override'),
            'currentTime' => $now->format('Y-m-d\TH:i'),
            'currentTimeLabel' => $now->format('D, M j · g:i A'),
            'timezone' => $this->schedule->timezone(),
        ]);
    }

    /** JSON list of landmarks (id, name, barangay, coordinates, aliases). */
    public function landmarks()
    {
        $landmarks = array_map(fn (array $landmark) => [
            'id' => $landmark['id'] ?? null,
            'name' => $landmark['name'] ?? null,
            'barangay' => $landmark['barangay'] ?? null,
            'lat' => $landmark['lat'] ?? null,
            'lng' => $landmark['lng'] ?? null,
            'aliases' => $landmark['aliases'] ?? [],
        ], $this->data->landmarks());

        return response()->json([
            'landmarks' => $landmarks,
            'data_label' => $this->data->raw('landmarks')['_meta']['label'] ?? null,
        ]);
    }

    /**
     * Validate a journey request and return matched journeys.
     *
     * Each end may be a landmark id or a map pin (lat/lng). The "at" override
     * is ignored unless config('sakay.allow_time_override') is enabled.
     */
    public function journeys(Request $request, RouteMatcher $matcher)
    {
        $validated = $request->validate([
            'origin_id' => ['nullable', 'required_without:origin_lat', 'string', 'max:100'],
            'origin_lat' => ['nullable', 'required_without:origin_id', 'numeric', 'between:10.5,12'],
            'origin_lng' => ['nullable', 'required_with:origin_lat', 'numeric', 'between:124,126'],
            'destination_id' => ['nullable', 'required_without:destination_lat', 'string', 'max:100'],
            'destination_lat' => ['nullable', 'required_without:destination_id', 'numeric', 'between:10.5,12'],
            'destination_lng' => ['nullable', 'required_with:destination_lat', 'numeric', 'between:124,126'],
            'category' => ['nullable', 'string', 'in:'.implode(',', FareCalculator::categories())],
            'at' => ['nullable', 'string', 'max:32'],
        ]);

        $at = $validated['at'] ?? null;

        // The time override is a local testing aid only.
        if ($at !== null && ! config('sakay.allow_time_override')) {
            $at = null;
        }

        $originPin = isset($validated['origin_lat'], $validated['origin_lng'])
            ? ['lat' => (float) $validated['origin_lat'], 'lng' => (float) $validated['origin_lng']]
            : null;

        $destinationPin = isset($validated['destination_lat'], $validated['destination_lng'])
            ? ['lat' => (float) $validated['destination_lat'], 'lng' => (float) $validated['destination_lng']]
            : null;

        return response()->json($matcher->plan(
            $validated['origin_id'] ?? null,
            $validated['destination_id'] ?? null,
            $at,
            $validated['category'] ?? 'regular',
            $originPin,
            $destinationPin
        ));
    }
}
