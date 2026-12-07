<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Resolves which route variants are in service right now.
 *
 * Every decision here uses Philippine local time (Asia/Manila) and works on
 * published/verified data only, so commuters never see drafts.
 */
class RouteScheduleService
{
    /** Carbon day-of-week (0 = Sunday) => schedule day key. */
    protected const DAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    /** Statuses that may be shown to commuters. */
    protected const COMMUTER_STATUSES = ['verified', 'published'];

    public function __construct(protected TransportationDataProvider $data) {}

    /** Timezone every schedule decision is evaluated in. */
    public function timezone(): string
    {
        return (string) config('sakay.timezone', 'Asia/Manila');
    }

    /**
     * Current moment in the configured timezone.
     *
     * A test/override timestamp may be supplied; unparseable values fall back
     * silently to the real clock.
     */
    public function now(?string $at = null): CarbonImmutable
    {
        $timezone = $this->timezone();

        if ($at !== null && trim($at) !== '') {
            try {
                return CarbonImmutable::parse($at, $timezone);
            } catch (Throwable) {
                // Fall through to the real clock when the value cannot be parsed.
            }
        }

        return CarbonImmutable::now($timezone);
    }

    /** True when a record's status is safe to show to commuters. */
    public function areCommutersAllowedToSee(?string $status): bool
    {
        return in_array($status, self::COMMUTER_STATUSES, true);
    }

    // ---------------------------------------------------------------------
    // Schedules
    // ---------------------------------------------------------------------

    /**
     * True when a schedule is published, inside its effective dates and inside
     * today's day/time window.
     */
    public function scheduleIsActive(?array $schedule, CarbonImmutable $now): bool
    {
        if (! $schedule || ! $this->areCommutersAllowedToSee($schedule['status'] ?? null)) {
            return false;
        }

        if ($this->isOutsideEffectiveDates($schedule, $now)) {
            return false;
        }

        return $this->dayApplies($schedule['days'] ?? [], $now)
            && $this->timeApplies($schedule['start_time'] ?? null, $schedule['end_time'] ?? null, $now);
    }

    // ---------------------------------------------------------------------
    // Restrictions
    // ---------------------------------------------------------------------

    /** True when a restriction is published and currently inside its window. */
    public function restrictionIsActive(?array $restriction, CarbonImmutable $now): bool
    {
        if (! $restriction || ! $this->areCommutersAllowedToSee($restriction['status'] ?? null)) {
            return false;
        }

        if ($this->isOutsideEffectiveDates($restriction, $now)) {
            return false;
        }

        return $this->dayApplies($restriction['days'] ?? [], $now)
            && $this->timeApplies($restriction['start_time'] ?? null, $restriction['end_time'] ?? null, $now);
    }

    /**
     * Active restrictions that prohibit this variant.
     *
     * @return array<int, array>
     */
    public function blockingRestrictions(array $variant, CarbonImmutable $now): array
    {
        $variantId = $variant['id'] ?? null;
        if ($variantId === null) {
            return [];
        }

        return array_values(array_filter(
            $this->data->restrictions(),
            fn (array $restriction) => $this->restrictionIsActive($restriction, $now)
                && in_array($variantId, $restriction['prohibited_variant_ids'] ?? [], true)
        ));
    }

    // ---------------------------------------------------------------------
    // Variants and reroutes
    // ---------------------------------------------------------------------

    /**
     * Can this variant be offered to commuters at the given moment?
     *
     * Requires a visible variant and route, a drawn path of at least two
     * points, an active schedule and no blocking restriction.
     */
    public function variantIsAvailable(array $variant, CarbonImmutable $now): bool
    {
        if (! $this->areCommutersAllowedToSee($variant['status'] ?? null)) {
            return false;
        }

        $route = $this->data->routeById($variant['route_id'] ?? null);
        if (! $route || ! $this->areCommutersAllowedToSee($route['status'] ?? null)) {
            return false;
        }

        // A variant without a drawn road path must never be offered: the planner
        // cannot invent geometry for it.
        $geometry = $this->data->geometryById($variant['geometry_id'] ?? null);
        $coordinates = is_array($geometry['coordinates'] ?? null) ? $geometry['coordinates'] : [];

        if (count($coordinates) < 2) {
            return false;
        }

        $schedule = $this->data->scheduleById($variant['schedule_id'] ?? null);
        if (! $this->scheduleIsActive($schedule, $now)) {
            return false;
        }

        if ($this->blockingRestrictions($variant, $now) !== []) {
            return false;
        }

        return true;
    }

    /**
     * Variants that can be offered to commuters right now.
     *
     * @return array<int, array>
     */
    public function availableVariants(CarbonImmutable $now): array
    {
        $available = [];

        foreach ($this->data->variants() as $variant) {
            if ($this->variantIsAvailable($variant, $now)) {
                $variant['_route'] = $this->data->routeById($variant['route_id'] ?? null);
                $variant['_schedule'] = $this->data->scheduleById($variant['schedule_id'] ?? null);
                $available[] = $variant;
            }
        }

        return $available;
    }

    /**
     * An approved temporary reroute that is inside its effective period.
     */
    public function activeReroute(array $variant, CarbonImmutable $now): ?array
    {
        foreach ($this->data->reroutes() as $reroute) {
            $status = strtolower((string) ($reroute['status'] ?? ''));
            if (! in_array($status, ['approved', 'published'], true)) {
                continue;
            }

            if (! in_array($variant['route_id'] ?? null, $reroute['route_ids'] ?? [], true)) {
                continue;
            }

            if (($reroute['direction'] ?? null) !== ($variant['direction'] ?? null)) {
                continue;
            }

            $start = $this->parseDateTime($reroute['start_at'] ?? null);
            $end = $this->parseDateTime($reroute['end_at'] ?? null);

            if ($start === null || $end === null) {
                continue;
            }

            if ($now->greaterThanOrEqualTo($start) && $now->lessThanOrEqualTo($end)) {
                return $reroute;
            }
        }

        return null;
    }

    /** Reroute geometry when one is active, otherwise the variant's own path. */
    public function effectiveGeometryId(array $variant, CarbonImmutable $now): ?string
    {
        $reroute = $this->activeReroute($variant, $now);

        return $reroute['geometry_id'] ?? $variant['geometry_id'] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function effectiveStops(array $variant, CarbonImmutable $now): array
    {
        $reroute = $this->activeReroute($variant, $now);

        if ($reroute && ! empty($reroute['stops'])) {
            return array_values(array_map('strval', $reroute['stops']));
        }

        return array_values(array_map('strval', $variant['stops'] ?? []));
    }

    // ---------------------------------------------------------------------
    // Shared time helpers
    // ---------------------------------------------------------------------

    /** True when today's weekday is listed (an empty list means every day). */
    public function dayApplies(array $days, CarbonImmutable $now): bool
    {
        if ($days === []) {
            return true;
        }

        $today = self::DAY_KEYS[(int) $now->dayOfWeek];

        return in_array($today, array_map('strtolower', $days), true);
    }

    /**
     * True when the current time falls inside the window.
     *
     * Windows that cross midnight (start after end, e.g. 22:00–04:00) are
     * handled explicitly.
     */
    public function timeApplies(?string $start, ?string $end, CarbonImmutable $now): bool
    {
        $startMinutes = $this->minutes($start);
        $endMinutes = $this->minutes($end);

        if ($startMinutes === null || $endMinutes === null) {
            return false;
        }

        $current = $now->hour * 60 + $now->minute;

        // A window such as 16:00–19:00.
        if ($startMinutes <= $endMinutes) {
            return $current >= $startMinutes && $current <= $endMinutes;
        }

        // A window that crosses midnight, such as 22:00–04:00.
        return $current >= $startMinutes || $current <= $endMinutes;
    }

    /** Convert "H:i" to minutes past midnight, or null when malformed. */
    protected function minutes(?string $time): ?int
    {
        if ($time === null || ! preg_match('/^([0-2]?\d):([0-5]\d)$/', trim($time), $matches)) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];

        if ($hours > 23) {
            return null;
        }

        return $hours * 60 + $minutes;
    }

    /** Parse a stored timestamp in local time; null when absent or invalid. */
    protected function parseDateTime(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $this->timezone());
        } catch (Throwable) {
            return null;
        }
    }

    /** True when the moment is outside effective_from..effective_to. */
    protected function isOutsideEffectiveDates(array $record, CarbonImmutable $now): bool
    {
        $from = $this->parseDateTime($record['effective_from'] ?? null);
        $to = $this->parseDateTime($record['effective_to'] ?? null);

        // Date-only values such as 2026-12-31 should include the whole day.
        if ($to !== null && $record['effective_to'] !== null && strlen((string) $record['effective_to']) === 10) {
            $to = $to->endOfDay();
        }

        if ($from !== null && $now->lessThan($from)) {
            return true;
        }

        return $to !== null && $now->greaterThan($to);
    }
}
