<?php

namespace App\Services;

/**
 * Estimates a fare from a stored fare reference.
 *
 * It never invents an amount: when a reference is missing the result is marked
 * unavailable. Discounts are applied only when the reference explicitly marks
 * that passenger category as verified.
 */
class FareCalculator
{
    /** Passenger categories the fare form and calculator recognise. */
    protected const CATEGORIES = ['regular', 'student', 'senior', 'pwd'];

    public function __construct(protected TransportationDataProvider $data) {}

    /** All supported passenger category keys. */
    public static function categories(): array
    {
        return self::CATEGORIES;
    }

    /** Human-readable label for a passenger category. */
    public static function categoryLabel(string $category): string
    {
        return match ($category) {
            'student' => 'Student',
            'senior' => 'Senior citizen',
            'pwd' => 'Person with disability',
            default => 'Regular passenger',
        };
    }

    /**
     * Add whole per-kilometre increments beyond the base distance, apply a
     * discount only when its rule is verified, then round to the configured
     * step when one exists. Unknown categories fall back to regular.
     *
     * @return array{
     *     available: bool,
     *     amount: float|null,
     *     currency: string,
     *     is_sample: bool,
     *     distance_km: float,
     *     category: string,
     *     category_label: string,
     *     discount_applied: bool,
     *     notes: array<int, string>,
     *     reference: array|null
     * }
     */
    public function calculate(?string $fareReference, string $vehicleType, float $distanceKm, string $category = 'regular'): array
    {
        $category = in_array($category, self::CATEGORIES, true) ? $category : 'regular';
        $reference = $this->data->fareByRef($fareReference);
        $notes = [];

        if (! $reference) {
            return [
                'available' => false,
                'amount' => null,
                'currency' => 'PHP',
                'is_sample' => true,
                'distance_km' => round($distanceKm, 2),
                'category' => $category,
                'category_label' => self::categoryLabel($category),
                'discount_applied' => false,
                'notes' => ['No fare reference is stored for this vehicle service. Fare information is unavailable.'],
                'reference' => null,
            ];
        }

        $isSample = ! (bool) ($reference['verified'] ?? false);
        if ($isSample) {
            $notes[] = 'Fare reference is not verified. The amount below is a sample estimate, not an official fare.';
        }

        $baseFare = (float) ($reference['base_fare'] ?? 0);
        $baseKm = (float) ($reference['base_km'] ?? 0);
        $perKm = (float) ($reference['per_km'] ?? 0);
        $increment = (float) ($reference['increment_km'] ?? 1);
        $increment = $increment > 0 ? $increment : 1.0;

        $excess = max(0.0, $distanceKm - $baseKm);
        $increments = $excess > 0 ? (int) ceil($excess / $increment) : 0;
        $amount = $baseFare + ($increments * $perKm);

        $categories = $reference['categories'] ?? [];
        $rule = is_array($categories) ? ($categories[$category] ?? null) : null;
        $discountApplied = false;

        if ($category !== 'regular') {
            if (! is_array($rule)) {
                $notes[] = 'No fare rule is stored for this passenger category. The regular fare is shown instead.';
            } elseif (($rule['discount_verified'] ?? false) === true) {
                $multiplier = (float) ($rule['multiplier'] ?? 1);
                $amount *= $multiplier;
                $discountApplied = $multiplier < 1;
                if ($discountApplied) {
                    $notes[] = 'A verified discount rule was applied for '.self::categoryLabel($category).'.';
                }
            } else {
                $notes[] = 'The discount for '.self::categoryLabel($category).' is not verified, so the regular fare is shown.';
            }
        }

        $roundTo = (float) ($reference['round_to'] ?? 0);
        if ($roundTo > 0) {
            $amount = round($amount / $roundTo) * $roundTo;
        }

        return [
            'available' => true,
            'amount' => round($amount, 2),
            'currency' => (string) ($reference['currency'] ?? 'PHP'),
            'is_sample' => $isSample,
            'distance_km' => round($distanceKm, 2),
            'category' => $category,
            'category_label' => self::categoryLabel($category),
            'discount_applied' => $discountApplied,
            'notes' => $notes,
            'reference' => [
                'id' => $reference['id'] ?? null,
                'label' => $reference['label'] ?? null,
                'verified' => (bool) ($reference['verified'] ?? false),
                'source' => $reference['source'] ?? null,
                'effective_date' => $reference['effective_date'] ?? null,
                'vehicle_type' => $reference['vehicle_type'] ?? $vehicleType,
            ],
        ];
    }

    /**
     * Combine leg fares into a journey total.
     *
     * @param  array<int, array>  $legFares
     */
    public function total(array $legFares): array
    {
        $notes = [];
        $available = $legFares !== [];
        $isSample = false;
        $sum = 0.0;

        foreach ($legFares as $fare) {
            if (! ($fare['available'] ?? false)) {
                $available = false;
            } else {
                $sum += (float) $fare['amount'];
            }

            $isSample = $isSample || (bool) ($fare['is_sample'] ?? false);

            foreach ($fare['notes'] ?? [] as $note) {
                if (! in_array($note, $notes, true)) {
                    $notes[] = $note;
                }
            }
        }

        return [
            'available' => $available,
            'amount' => $available ? round($sum, 2) : null,
            'currency' => 'PHP',
            'is_sample' => $isSample,
            'notes' => $notes,
            'segments' => $legFares,
        ];
    }
}
