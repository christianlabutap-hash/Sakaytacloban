<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\RouteScheduleService;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CRUD for route schedules (the operating windows variants run inside).
 *
 * Guards against overlapping windows on the same route so a route cannot be
 * considered in service by two variants at once.
 */
class AdminScheduleController extends Controller
{
    /** Schedule day keys accepted by the form. */
    protected const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** Lifecycle statuses a schedule may hold. */
    protected const STATUSES = ['draft', 'for_review', 'verified', 'published', 'archived'];

    public function __construct(
        protected TransportationDataProvider $data,
        protected RouteScheduleService $schedule,
    ) {}

    /** List schedules by start time with route codes and an active flag. */
    public function index()
    {
        $now = $this->schedule->now();
        $routeCodes = [];
        foreach ($this->data->routes() as $route) {
            $routeCodes[$route['id']] = $route['code'];
        }

        $schedules = $this->data->schedules();
        usort($schedules, fn (array $a, array $b) => strcmp((string) ($a['start_time'] ?? ''), (string) ($b['start_time'] ?? '')));

        foreach ($schedules as &$item) {
            $item['_active'] = $this->schedule->scheduleIsActive($item, $now);
            $item['_route_code'] = $routeCodes[$item['route_id'] ?? ''] ?? '—';
        }
        unset($item);

        return view('admin.schedules.index', [
            'schedules' => $schedules,
            'routes' => $this->data->routes(),
            'days' => self::DAYS,
            'statuses' => self::STATUSES,
            'now' => $now,
        ]);
    }

    /** Create a schedule after the overlap check passes. */
    public function store(Request $request)
    {
        $validated = $this->validateSchedule($request);
        $schedules = $this->data->schedules();

        $schedule = [
            'id' => 'sched-'.bin2hex(random_bytes(4)),
            'route_id' => $validated['route_id'],
            'name' => $validated['name'] ?? 'Service window',
            'days' => array_values($validated['days']),
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'effective_from' => $validated['effective_from'] ?? null,
            'effective_to' => $validated['effective_to'] ?? null,
            'status' => $validated['status'],
            'label' => 'Entered by TOMECO personnel',
        ];

        $schedules[] = $schedule;
        $this->data->replace(
            'route_schedules',
            $schedules,
            $request->user()?->email,
            'schedule.created',
            'Created schedule '.$schedule['name'].' for route '.$validated['route_id'].'.'
        );

        return redirect()->route('admin.schedules.index')->with('status', 'Schedule created.');
    }

    /** Update a schedule, ignoring its own window during the overlap check. */
    public function update(Request $request, string $schedule)
    {
        $schedules = $this->data->schedules();
        $index = $this->indexOf($schedules, $schedule);

        abort_if($index === null, 404, 'Schedule not found.');

        $validated = $this->validateSchedule($request, $schedules[$index]);

        $schedules[$index] = array_merge($schedules[$index], [
            'route_id' => $validated['route_id'],
            'name' => $validated['name'] ?? ($schedules[$index]['name'] ?? 'Service window'),
            'days' => array_values($validated['days']),
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'effective_from' => $validated['effective_from'] ?? null,
            'effective_to' => $validated['effective_to'] ?? null,
            'status' => $validated['status'],
        ]);

        $this->data->replace(
            'route_schedules',
            $schedules,
            $request->user()?->email,
            'schedule.updated',
            'Updated schedule '.$schedules[$index]['name'].'.'
        );

        return redirect()->route('admin.schedules.index')->with('status', 'Schedule updated.');
    }

    /** Delete a schedule; a missing record returns an error message. */
    public function destroy(Request $request, string $schedule)
    {
        $schedules = $this->data->schedules();
        $filtered = array_values(array_filter($schedules, fn (array $item) => ($item['id'] ?? null) !== $schedule));

        if (count($filtered) === count($schedules)) {
            return back()->withErrors(['schedule' => 'That schedule no longer exists.']);
        }

        $this->data->replace(
            'route_schedules',
            $filtered,
            $request->user()?->email,
            'schedule.deleted',
            'Deleted schedule '.$schedule.'.'
        );

        return redirect()->route('admin.schedules.index')->with('status', 'Schedule deleted.');
    }

    /**
     * Validate a schedule and reject overlapping windows for the same route.
     *
     * $existing is the record being updated, so it is skipped when checking
     * against the rest of the catalogue.
     */
    protected function validateSchedule(Request $request, ?array $existing = null): array
    {
        $routeIds = array_column($this->data->routes(), 'id');

        $validated = $request->validate([
            'route_id' => ['required', Rule::in($routeIds)],
            'name' => ['nullable', 'string', 'max:120'],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => [Rule::in(self::DAYS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'status' => ['required', Rule::in(self::STATUSES)],
        ]);

        // Warn about overlapping windows for the same route and day so route
        // variants cannot be active twice at the same minute.
        foreach ($this->data->schedules() as $other) {
            if (($other['id'] ?? null) === ($existing['id'] ?? null)) {
                continue;
            }

            if (($other['route_id'] ?? null) !== $validated['route_id']) {
                continue;
            }

            if (array_intersect($other['days'] ?? [], $validated['days']) === []) {
                continue;
            }

            if ($this->windowsOverlap(
                $validated['start_time'],
                $validated['end_time'],
                $other['start_time'] ?? null,
                $other['end_time'] ?? null
            )) {
                throw ValidationException::withMessages([
                    'start_time' => 'These days and times overlap the existing schedule "'.($other['name'] ?? $other['id']).'". Adjust the window so only one variant is active at a time.',
                ]);
            }
        }

        return $validated;
    }

    /**
     * Compare two H:i windows on a minute scale.
     *
     * Equal start and end times are treated as "always on", which overlaps
     * everything; otherwise the windows overlap when each starts before the
     * other ends.
     */
    protected function windowsOverlap(string $startA, string $endA, ?string $startB, ?string $endB): bool
    {
        if ($startB === null || $endB === null) {
            return false;
        }

        $toMinutes = function (string $time): int {
            [$hours, $minutes] = array_map('intval', explode(':', $time));

            return $hours * 60 + $minutes;
        };

        [$aStart, $aEnd] = [$toMinutes($startA), $toMinutes($endA)];
        [$bStart, $bEnd] = [$toMinutes($startB), $toMinutes($endB)];

        // Treat equal start/end as "always on" and compare simply.
        if ($aStart === $aEnd || $bStart === $bEnd) {
            return true;
        }

        return $aStart < $bEnd && $bStart < $aEnd;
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
