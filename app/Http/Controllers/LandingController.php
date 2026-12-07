<?php

namespace App\Http\Controllers;

use App\Services\TransportationDataProvider;

/**
 * Public home page (`GET /`).
 *
 * Supplies the optional hero image (only when the file exists), headline
 * counts for published routes and landmarks, and the sample-data notice.
 */
class LandingController extends Controller
{
    public function __construct(protected TransportationDataProvider $data) {}

    /** Build the landing page data. */
    public function index()
    {
        $heroPath = 'images/tacloban-hero.jpg';
        $landmarks = $this->data->landmarks();
        usort($landmarks, fn (array $a, array $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));

        // A small, data-driven shortcut row for the home search. Names only
        // appear when the landmark exists in the verified dataset.
        $popularNames = [
            'Tacloban City Hall',
            'Robinsons Place Marasbaras',
            'V&G Subdivision',
            'Abucay Terminal',
            'Tacloban City Public Market',
            'Daniel Z. Romualdez Airport',
        ];

        $popularLandmarks = array_values(array_filter(
            $landmarks,
            fn (array $landmark) => in_array($landmark['name'] ?? '', $popularNames, true)
        ));

        return view('landing', [
            'heroPath' => $heroPath,
            'heroAvailable' => is_file(public_path($heroPath)),
            'landmarks' => $landmarks,
            'popularLandmarks' => $popularLandmarks,
            'landmarkCount' => count($landmarks),
            'routeCount' => count(array_filter(
                $this->data->routes(),
                fn (array $route) => in_array($route['status'] ?? null, ['verified', 'published'], true)
            )),
            'dataLabel' => $this->data->raw('routes')['_meta']['label'] ?? 'SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION',
        ]);
    }
}
