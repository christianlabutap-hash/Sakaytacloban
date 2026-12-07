<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * TOMECO personnel pin the curbside spots where vehicles actually load and
 * unload passengers. Commuter pins resolve to the nearest of these points.
 */
class AdminLoadingPointController extends Controller
{
    /** Allowed point kinds, keyed by the value stored in the JSON record. */
    protected const KINDS = [
        'loading' => 'Loading point (pick up)',
        'unloading' => 'Unloading point (drop off)',
        'both' => 'Loading and unloading',
    ];

    public function __construct(protected TransportationDataProvider $data) {}

    /**
     * List pinned points alphabetically, with landmarks and a barangay count
     * so personnel can see where loading activity is concentrated.
     */
    public function index()
    {
        $points = $this->data->loadingPoints();
        usort($points, fn (array $a, array $b) => strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        $landmarks = $this->data->landmarks();
        usort($landmarks, fn (array $a, array $b) => strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        $landmarkNames = [];
        foreach ($landmarks as $landmark) {
            $landmarkNames[$landmark['id']] = $landmark['name'];
        }

        // Where loading and unloading concentrate: the busiest barangays.
        $barangays = [];
        foreach ($points as $point) {
            $name = $point['barangay'] ?? 'Unassigned barangay';
            $barangays[$name] = ($barangays[$name] ?? 0) + 1;
        }
        arsort($barangays);

        return view('admin.loading-points.index', [
            'points' => $points,
            'landmarks' => $landmarks,
            'landmarkNames' => $landmarkNames,
            'kinds' => self::KINDS,
            'barangays' => $barangays,
            'mapCenter' => ['lat' => 11.2404, 'lng' => 125.0030],
        ]);
    }

    /**
     * Pin a new point inside the Tacloban bounding box.
     *
     * The barangay is copied from the linked landmark, and the record is
     * marked verified immediately because a signed-in staff member created it.
     */
    public function store(Request $request)
    {
        $landmarkIds = array_column($this->data->landmarks(), 'id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'landmark_id' => ['required', Rule::in($landmarkIds)],
            'lat' => ['required', 'numeric', 'between:10.5,12'],
            'lng' => ['required', 'numeric', 'between:124,126'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $landmark = $this->data->landmarkById($validated['landmark_id']);
        $points = $this->data->loadingPoints();
        $user = $request->user()?->email;

        $record = [
            'id' => 'lp-'.bin2hex(random_bytes(4)),
            'name' => $validated['name'],
            'kind' => $validated['kind'],
            'landmark_id' => $validated['landmark_id'],
            'barangay' => $landmark['barangay'] ?? null,
            'lat' => round((float) $validated['lat'], 6),
            'lng' => round((float) $validated['lng'], 6),
            'description' => $validated['description'] ?? '',
            'status' => 'verified',
            'verified_by' => $user,
            'label' => 'Entered by TOMECO personnel',
        ];

        $points[] = $record;

        $this->data->replace(
            'loading_points',
            $points,
            $user,
            'loading_point.created',
            'Pinned '.self::KINDS[$record['kind']].' at '.$record['name'].' ('.$record['id'].').'
        );

        return redirect()->route('admin.loading-points.index')
            ->with('status', 'Loading point pinned. Commuter pins within 500 m will be guided here.');
    }

    /** Remove a pinned point so the planner stops routing commuters to it. */
    public function destroy(Request $request, string $loadingPoint)
    {
        $points = $this->data->loadingPoints();
        $filtered = array_values(array_filter(
            $points,
            fn (array $point) => ($point['id'] ?? null) !== $loadingPoint
        ));

        if (count($filtered) === count($points)) {
            return back()->withErrors(['loading_point' => 'That loading point no longer exists.']);
        }

        $this->data->replace(
            'loading_points',
            $filtered,
            $request->user()?->email,
            'loading_point.deleted',
            'Removed loading point ('.$loadingPoint.').'
        );

        return redirect()->route('admin.loading-points.index')->with('status', 'Loading point removed.');
    }
}
