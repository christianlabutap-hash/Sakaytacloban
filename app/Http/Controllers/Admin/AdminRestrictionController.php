<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD for road restrictions (for example one-way rules active at certain
 * hours) that temporarily block specific route variants.
 *
 * The planner consults these records, so only verified/published restrictions
 * affect commuter journeys.
 */
class AdminRestrictionController extends Controller
{
    /** Schedule day keys accepted by the form. */
    protected const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** Lifecycle statuses a restriction may hold. */
    protected const STATUSES = ['draft', 'for_review', 'verified', 'published', 'archived'];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /** List restrictions with a computed "active now" flag and variant labels. */
    public function index()
    {
        $now = $this->schedule->now();
        $restrictions = $this->data->restrictions();

        foreach ($restrictions as &$restriction) {
            $restriction['_active'] = $this->schedule->restrictionIsActive($restriction, $now);
        }
        unset($restriction);

        $variants = $this->data->variants();
        $routeCodes = [];
        foreach ($this->data->routes() as $route) {
            $routeCodes[$route['id']] = $route['code'];
        }

        $variantLabels = [];
        foreach ($variants as $variant) {
            $variantLabels[$variant['id']] = ($routeCodes[$variant['route_id'] ?? ''] ?? '?')
                .' '.ucfirst((string) ($variant['direction'] ?? ''))
                .' ('.$variant['id'].')';
        }

        return view('admin.restrictions.index', [
            'restrictions' => $restrictions,
            'variants' => $variants,
            'variantLabels' => $variantLabels,
            'days' => self::DAYS,
            'statuses' => self::STATUSES,
            'now' => $now,
        ]);
    }

    /** Create a restriction and record who verified it when applicable. */
    public function store(Request $request)
    {
        $validated = $this->validateRestriction($request);
        $restrictions = $this->data->restrictions();

        $restriction = [
            'id' => 'res-'.bin2hex(random_bytes(4)),
            'name' => $validated['name'],
            'road' => $validated['road'],
            'description' => $validated['description'] ?? '',
            'prohibited_variant_ids' => array_values($validated['prohibited_variant_ids']),
            'days' => array_values($validated['days']),
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'effective_from' => $validated['effective_from'] ?? null,
            'effective_to' => $validated['effective_to'] ?? null,
            'status' => $validated['status'],
            'verified_by' => $validated['status'] === 'verified' || $validated['status'] === 'published'
                ? $request->user()?->email
                : null,
            'label' => 'Entered by TOMECO personnel',
        ];

        $restrictions[] = $restriction;
        $this->data->replace(
            'road_restrictions',
            $restrictions,
            $request->user()?->email,
            'restriction.created',
            'Created restriction: '.$restriction['name'].'.'
        );

        return redirect()->route('admin.restrictions.index')->with('status', 'Road restriction created.');
    }

    /** Replace the editable fields of an existing restriction. */
    public function update(Request $request, string $restriction)
    {
        $restrictions = $this->data->restrictions();
        $index = $this->indexOf($restrictions, $restriction);

        abort_if($index === null, 404, 'Restriction not found.');

        $validated = $this->validateRestriction($request);

        $restrictions[$index] = array_merge($restrictions[$index], [
            'name' => $validated['name'],
            'road' => $validated['road'],
            'description' => $validated['description'] ?? '',
            'prohibited_variant_ids' => array_values($validated['prohibited_variant_ids']),
            'days' => array_values($validated['days']),
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'effective_from' => $validated['effective_from'] ?? null,
            'effective_to' => $validated['effective_to'] ?? null,
            'status' => $validated['status'],
        ]);

        $this->data->replace(
            'road_restrictions',
            $restrictions,
            $request->user()?->email,
            'restriction.updated',
            'Updated restriction: '.$restrictions[$index]['name'].'.'
        );

        return redirect()->route('admin.restrictions.index')->with('status', 'Road restriction updated.');
    }

    /** Delete a restriction; a missing record returns an error message. */
    public function destroy(Request $request, string $restriction)
    {
        $restrictions = $this->data->restrictions();
        $filtered = array_values(array_filter($restrictions, fn (array $item) => ($item['id'] ?? null) !== $restriction));

        if (count($filtered) === count($restrictions)) {
            return back()->withErrors(['restriction' => 'That restriction no longer exists.']);
        }

        $this->data->replace(
            'road_restrictions',
            $filtered,
            $request->user()?->email,
            'restriction.deleted',
            'Deleted restriction '.$restriction.'.'
        );

        return redirect()->route('admin.restrictions.index')->with('status', 'Road restriction deleted.');
    }

    /**
     * Shared validation for create and update.
     *
     * Variant ids, day keys and status values must already exist, and the end
     * date cannot precede the start date.
     */
    protected function validateRestriction(Request $request): array
    {
        $variantIds = array_column($this->data->variants(), 'id');

        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'road' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'prohibited_variant_ids' => ['required', 'array', 'min:1'],
            'prohibited_variant_ids.*' => [Rule::in($variantIds)],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => [Rule::in(self::DAYS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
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
