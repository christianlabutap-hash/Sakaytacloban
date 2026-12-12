<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * CRUD for landmarks: the named places routes, stops and points refer to.
 *
 * Landmark ids are referenced throughout the catalogue, so deletion is
 * blocked while any route, stop order, point or reroute still uses the record.
 */
class AdminLandmarkController extends Controller
{
    public function __construct(protected TransportationDataProvider $data) {}

    /** List landmarks alphabetically with reference counts for safe deletion. */
    public function index()
    {
        $landmarks = $this->data->landmarks();
        usort($landmarks, fn (array $a, array $b) => strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        return view('admin.landmarks.index', [
            'landmarks' => $landmarks,
            'usage' => $this->usage($landmarks),
            'mapCenter' => ['lat' => 11.2404, 'lng' => 125.0030],
        ]);
    }

    /**
     * Create a landmark with a slug-based id, rounded coordinates and parsed
     * aliases used by the planner's landmark search.
     */
    public function store(Request $request)
    {
        $validated = $this->validateLandmark($request);
        $landmarks = $this->data->landmarks();

        $record = [
            'id' => $this->uniqueId($validated['name'], $landmarks),
            'name' => $validated['name'],
            'barangay' => $validated['barangay'] ?? null,
            'description' => $validated['description'] ?? null,
            'lat' => round((float) $validated['lat'], 6),
            'lng' => round((float) $validated['lng'], 6),
            'aliases' => $this->parseAliases($validated['aliases'] ?? ''),
        ];

        $landmarks[] = $record;

        $this->data->replace(
            'landmarks',
            $landmarks,
            $request->user()?->email,
            'landmark.created',
            'Created landmark '.$record['name'].' ('.$record['id'].').'
        );

        return redirect()->route('admin.landmarks.index')
            ->with('status', 'Landmark added. Place it as a stop on the route directions that serve it.');
    }

    /** Update an existing landmark; its id stays stable for existing references. */
    public function update(Request $request, string $landmark)
    {
        $landmarks = $this->data->landmarks();
        $index = $this->indexOf($landmarks, $landmark);

        abort_if($index === null, 404, 'Landmark not found.');

        $validated = $this->validateLandmark($request, $landmarks[$index]);

        $landmarks[$index] = array_merge($landmarks[$index], [
            'name' => $validated['name'],
            'barangay' => $validated['barangay'] ?? null,
            'description' => $validated['description'] ?? null,
            'lat' => round((float) $validated['lat'], 6),
            'lng' => round((float) $validated['lng'], 6),
            'aliases' => $this->parseAliases($validated['aliases'] ?? ''),
        ]);

        $this->data->replace(
            'landmarks',
            $landmarks,
            $request->user()?->email,
            'landmark.updated',
            'Updated landmark '.$landmarks[$index]['name'].' ('.$landmark.').'
        );

        return redirect()->route('admin.landmarks.index')->with('status', 'Landmark updated.');
    }

    /**
     * Delete a landmark only when nothing references it.
     *
     * The error lists each reference kind with its count so personnel know
     * exactly what must be cleared first.
     */
    public function destroy(Request $request, string $landmark)
    {
        $landmarks = $this->data->landmarks();
        $index = $this->indexOf($landmarks, $landmark);

        abort_if($index === null, 404, 'Landmark not found.');

        $usage = $this->usage([$landmarks[$index]])[$landmark] ?? [];
        $references = array_filter($usage, fn (int $count) => $count > 0);

        if ($references !== []) {
            $parts = [];
            foreach ($references as $kind => $count) {
                $parts[] = $count.' '.$kind;
            }

            return back()->withErrors([
                'landmark' => 'This landmark is still used by '.implode(', ', $parts)
                    .'. Remove those references first, or edit the landmark instead of deleting it.',
            ]);
        }

        unset($landmarks[$index]);

        $this->data->replace(
            'landmarks',
            array_values($landmarks),
            $request->user()?->email,
            'landmark.deleted',
            'Deleted landmark '.$landmark.'.'
        );

        return redirect()->route('admin.landmarks.index')->with('status', 'Landmark removed.');
    }

    /**
     * Validate a landmark inside the Tacloban bounding box and reject duplicate
     * names, ignoring the record currently being edited.
     */
    protected function validateLandmark(Request $request, ?array $existing = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'barangay' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'lat' => ['required', 'numeric', 'between:10.5,12'],
            'lng' => ['required', 'numeric', 'between:124,126'],
            'aliases' => ['nullable', 'string', 'max:1000'],
        ], [
            'lat.between' => 'The latitude must be inside the Tacloban City area.',
            'lng.between' => 'The longitude must be inside the Tacloban City area.',
        ]);

        foreach ($this->data->landmarks() as $landmark) {
            if (($landmark['id'] ?? null) === ($existing['id'] ?? null)) {
                continue;
            }

            if (strcasecmp((string) ($landmark['name'] ?? ''), $validated['name']) === 0) {
                throw ValidationException::withMessages([
                    'name' => 'A landmark with that name already exists. Edit the existing record instead.',
                ]);
            }
        }

        return $validated;
    }

    /**
     * Count where each landmark is referenced, so deletion cannot silently break
     * route masters, direction stop orders, points or reroutes.
     *
     * @param  array<int, array>  $landmarks
     * @return array<string, array<string, int>>
     */
    protected function usage(array $landmarks): array
    {
        $usage = [];

        foreach ($landmarks as $landmark) {
            $id = (string) ($landmark['id'] ?? '');
            $usage[$id] = ['routes' => 0, 'stop orders' => 0, 'points' => 0, 'reroute stops' => 0];
        }

        foreach ($this->data->routes() as $route) {
            foreach (['origin_landmark_id', 'destination_landmark_id'] as $key) {
                $id = (string) ($route[$key] ?? '');
                if (isset($usage[$id])) {
                    $usage[$id]['routes']++;
                }
            }
        }

        foreach ($this->data->variants() as $variant) {
            foreach (array_unique($variant['stops'] ?? []) as $id) {
                if (isset($usage[$id])) {
                    $usage[$id]['stop orders']++;
                }
            }
        }

        foreach ([$this->data->boardingPoints(), $this->data->dropoffPoints(), $this->data->transferPoints()] as $points) {
            foreach ($points as $point) {
                $id = (string) ($point['landmark_id'] ?? '');
                if (isset($usage[$id])) {
                    $usage[$id]['points']++;
                }
            }
        }

        foreach ($this->data->reroutes() as $reroute) {
            foreach (array_unique($reroute['stops'] ?? []) as $id) {
                if (isset($usage[$id])) {
                    $usage[$id]['reroute stops']++;
                }
            }
        }

        return $usage;
    }

    /**
     * Build a stable slug id that is not already taken.
     */
    protected function uniqueId(string $name, array $landmarks): string
    {
        $base = Str::slug($name) ?: 'landmark';
        $existing = array_column($landmarks, 'id');
        $candidate = $base;
        $suffix = 2;

        while (in_array($candidate, $existing, true)) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Split textarea input on newlines or commas into lowercase unique aliases.
     *
     * @return array<int, string>
     */
    protected function parseAliases(string $aliases): array
    {
        $parts = preg_split('/[\r\n,]+/', $aliases) ?: [];

        $parts = array_map(fn (string $alias) => strtolower(trim($alias)), $parts);

        return array_values(array_unique(array_filter($parts, fn (string $alias) => $alias !== '')));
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
