<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TransportationDataProvider;
use Illuminate\Http\Request;

/**
 * Read-only activity log for TOMECO personnel.
 *
 * Shows every recorded administrative write (who changed what, and when),
 * with a free-text filter. Nothing here mutates data.
 */
class AdminHistoryController extends Controller
{
    public function __construct(protected TransportationDataProvider $data) {}

    /** List log entries, optionally narrowed by a case-insensitive search. */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $entries = $this->data->logEntries();

        if ($search !== '') {
            $entries = array_values(array_filter($entries, function (array $entry) use ($search) {
                $haystack = strtolower(implode(' ', [
                    $entry['action'] ?? '',
                    $entry['summary'] ?? '',
                    $entry['actor'] ?? '',
                    $entry['at'] ?? '',
                ]));

                return str_contains($haystack, strtolower($search));
            }));
        }

        return view('admin.history.index', [
            'entries' => $entries,
            'search' => $search,
        ]);
    }
}
