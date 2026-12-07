<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\FareCalculator;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CRUD for fare references (base fare, per-kilometre rate and discount
 * multipliers) that routes attach to.
 *
 * Only administrators and TOMECO publishers may mark a reference verified;
 * editors can enter amounts but cannot present them to commuters as verified.
 */
class AdminFareController extends Controller
{
    /** Vehicle types a fare reference may apply to. */
    protected const VEHICLE_TYPES = ['jeepney', 'multicab'];

    /** Discount groups stored alongside the regular fare. */
    protected const DISCOUNT_CATEGORIES = ['student', 'senior', 'pwd'];

    public function __construct(protected TransportationDataProvider $data) {}

    /**
     * List fare references with the route codes that currently use each one,
     * plus whether this session may verify them.
     */
    public function index(Request $request)
    {
        $fares = $this->data->all('fares');
        usort($fares, fn (array $a, array $b) => strcmp((string) ($a['vehicle_type'] ?? ''), (string) ($b['vehicle_type'] ?? '')));

        $routeCodes = [];
        foreach ($this->data->routes() as $route) {
            $reference = (string) ($route['fare_reference'] ?? '');

            if ($reference === '') {
                continue;
            }

            $routeCodes[$reference][] = (string) ($route['code'] ?? $route['id'] ?? '');
        }

        return view('admin.fares.index', [
            'fares' => $fares,
            'routeCodes' => $routeCodes,
            'vehicleTypes' => self::VEHICLE_TYPES,
            'discountCategories' => self::DISCOUNT_CATEGORIES,
            'canVerify' => $this->canVerify($request),
        ]);
    }

    /** Create a fare reference, recording verifier and timestamp when verified. */
    public function store(Request $request)
    {
        $validated = $this->validateFare($request);
        $verified = $this->resolveVerified($request, null);

        $fares = $this->data->all('fares');

        $record = [
            'id' => $this->uniqueId($validated['vehicle_type'], $fares),
            'vehicle_type' => $validated['vehicle_type'],
            'label' => $validated['label'],
            'currency' => 'PHP',
            'base_fare' => round((float) $validated['base_fare'], 2),
            'base_km' => round((float) $validated['base_km'], 2),
            'per_km' => round((float) $validated['per_km'], 2),
            'increment_km' => round((float) $validated['increment_km'], 2),
            'round_to' => isset($validated['round_to']) && $validated['round_to'] !== null
                ? round((float) $validated['round_to'], 2)
                : null,
            'verified' => $verified,
            'verified_by' => $verified ? $request->user()?->email : null,
            'verified_at' => $verified ? now()->toDateTimeString() : null,
            'source' => $validated['source'] ?? null,
            'approval_reference' => $validated['approval_reference'] ?? null,
            'effective_date' => $validated['effective_date'] ?? null,
            'categories' => $this->categories($validated),
        ];

        $fares[] = $record;

        $this->data->replace(
            'fares',
            $fares,
            $request->user()?->email,
            'fare.created',
            'Created fare reference '.$record['label'].' ('.$record['id'].').'
        );

        return redirect()->route('admin.fares.index')
            ->with('status', 'Fare reference added. Attach it to route records that use the same vehicle type.');
    }

    /** Update a reference, preserving who verified it first when still verified. */
    public function update(Request $request, string $fare)
    {
        $fares = $this->data->all('fares');
        $index = $this->indexOf($fares, $fare);

        abort_if($index === null, 404, 'Fare reference not found.');

        $validated = $this->validateFare($request);
        $existing = $fares[$index];
        $verified = $this->resolveVerified($request, $existing);

        $fares[$index] = array_merge($existing, [
            'vehicle_type' => $validated['vehicle_type'],
            'label' => $validated['label'],
            'base_fare' => round((float) $validated['base_fare'], 2),
            'base_km' => round((float) $validated['base_km'], 2),
            'per_km' => round((float) $validated['per_km'], 2),
            'increment_km' => round((float) $validated['increment_km'], 2),
            'round_to' => isset($validated['round_to']) && $validated['round_to'] !== null
                ? round((float) $validated['round_to'], 2)
                : null,
            'verified' => $verified,
            'verified_by' => $verified
                ? ($existing['verified_by'] ?? $request->user()?->email)
                : null,
            'verified_at' => $verified
                ? ($existing['verified_at'] ?? now()->toDateTimeString())
                : null,
            'source' => $validated['source'] ?? null,
            'approval_reference' => $validated['approval_reference'] ?? null,
            'effective_date' => $validated['effective_date'] ?? null,
            'categories' => $this->categories($validated),
        ]);

        $this->data->replace(
            'fares',
            $fares,
            $request->user()?->email,
            'fare.updated',
            'Updated fare reference '.$fares[$index]['label'].' ('.$fare.').'
        );

        return redirect()->route('admin.fares.index')->with('status', 'Fare reference updated.');
    }

    /** Delete a reference only when no route is attached to it. */
    public function destroy(Request $request, string $fare)
    {
        $fares = $this->data->all('fares');
        $index = $this->indexOf($fares, $fare);

        abort_if($index === null, 404, 'Fare reference not found.');

        $routes = array_values(array_filter(
            $this->data->routes(),
            fn (array $route) => ($route['fare_reference'] ?? null) === $fare
        ));

        if ($routes !== []) {
            $codes = array_map(fn (array $route) => (string) ($route['code'] ?? $route['id'] ?? '?'), $routes);

            return back()->withErrors([
                'fare' => 'This fare reference is still attached to route '.implode(', ', $codes)
                    .'. Attach another reference to those routes first.',
            ]);
        }

        unset($fares[$index]);

        $this->data->replace(
            'fares',
            array_values($fares),
            $request->user()?->email,
            'fare.deleted',
            'Deleted fare reference '.$fare.'.'
        );

        return redirect()->route('admin.fares.index')->with('status', 'Fare reference removed.');
    }

    /** Validate fare amounts, rounding, verification flag and per-category rules. */
    protected function validateFare(Request $request): array
    {
        $rules = [
            'vehicle_type' => ['required', Rule::in(self::VEHICLE_TYPES)],
            'label' => ['required', 'string', 'max:150'],
            'base_fare' => ['required', 'numeric', 'min:0', 'max:1000'],
            'base_km' => ['required', 'numeric', 'min:0', 'max:200'],
            'per_km' => ['required', 'numeric', 'min:0', 'max:100'],
            'increment_km' => ['required', 'numeric', 'min:0.1', 'max:100'],
            'round_to' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'source' => ['nullable', 'string', 'max:200'],
            'approval_reference' => ['nullable', 'string', 'max:120'],
            'effective_date' => ['nullable', 'date'],
            'verified' => ['nullable', 'boolean'],
            'categories' => ['nullable', 'array'],
        ];

        foreach (self::DISCOUNT_CATEGORIES as $category) {
            $rules['categories.'.$category] = ['nullable', 'array'];
            $rules['categories.'.$category.'.multiplier'] = ['nullable', 'numeric', 'min:0', 'max:1'];
            $rules['categories.'.$category.'.discount_verified'] = ['nullable', 'boolean'];
        }

        return $request->validate($rules);
    }

    /**
     * Verification of a fare reference is a supervisory action: route editors may
     * enter the amount but cannot present it to commuters as verified.
     */
    protected function resolveVerified(Request $request, ?array $existing): bool
    {
        $requested = $request->boolean('verified');

        if ($this->canVerify($request)) {
            return $requested;
        }

        $alreadyVerified = (bool) ($existing['verified'] ?? false);

        if ($requested && ! $alreadyVerified) {
            throw ValidationException::withMessages([
                'verified' => 'Only administrators and TOMECO publishers can mark a fare reference as verified.',
            ]);
        }

        return $alreadyVerified;
    }

    /** True when the signed-in role may verify fare references. */
    protected function canVerify(Request $request): bool
    {
        return (bool) $request->user()?->canPublish();
    }

    /**
     * Normalise the discount form into the stored categories map.
     *
     * A discount counts as verified only when its multiplier is below 1 and the
     * form explicitly marked it verified.
     *
     * @return array<string, array{label: string, multiplier: float, discount_verified: bool}>
     */
    protected function categories(array $validated): array
    {
        $categories = [
            'regular' => [
                'label' => FareCalculator::categoryLabel('regular'),
                'multiplier' => 1.0,
                'discount_verified' => true,
            ],
        ];

        foreach (self::DISCOUNT_CATEGORIES as $category) {
            $rule = $validated['categories'][$category] ?? [];
            $multiplier = isset($rule['multiplier']) && $rule['multiplier'] !== null
                ? (float) $rule['multiplier']
                : 1.0;

            $categories[$category] = [
                'label' => FareCalculator::categoryLabel($category),
                'multiplier' => $multiplier,
                'discount_verified' => $multiplier < 1 && (bool) ($rule['discount_verified'] ?? false),
            ];
        }

        return $categories;
    }

    /** Generate an unused fare id prefixed with the vehicle type. */
    protected function uniqueId(string $vehicleType, array $fares): string
    {
        $base = 'fare-'.$vehicleType.'-';
        $existing = array_column($fares, 'id');
        $candidate = $base.bin2hex(random_bytes(3));

        while (in_array($candidate, $existing, true)) {
            $candidate = $base.bin2hex(random_bytes(3));
        }

        return $candidate;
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
