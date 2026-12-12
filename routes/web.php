<?php

/*
 * Web routes.
 *
 * Two audiences share the app:
 *  - commuters: public landing, planner page + JSON API, route directory;
 *  - TOMECO staff: /admin pages behind the admin.auth middleware, with
 *    admin.role guarding sensitive actions such as publishing.
 */

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminDataController;
use App\Http\Controllers\Admin\AdminFareController;
use App\Http\Controllers\Admin\AdminHistoryController;
use App\Http\Controllers\Admin\AdminLandmarkController;
use App\Http\Controllers\Admin\AdminMapController;
use App\Http\Controllers\Admin\AdminMapEditorController;
use App\Http\Controllers\Admin\AdminRerouteController;
use App\Http\Controllers\Admin\AdminRestrictionController;
use App\Http\Controllers\Admin\AdminRouteController;
use App\Http\Controllers\Admin\AdminScheduleController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\PlannerController;
use App\Http\Controllers\PublicRouteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Commuter interface (no account, no stored search history)
|--------------------------------------------------------------------------
*/

Route::get('/', [LandingController::class, 'index'])->name('landing');
Route::get('/plan', [PlannerController::class, 'index'])->name('planner');

Route::get('/routes', [PublicRouteController::class, 'index'])->name('routes.index');
Route::get('/routes/{code}', [PublicRouteController::class, 'show'])->name('routes.show');

Route::get('/api/landmarks', [PlannerController::class, 'landmarks'])->name('api.landmarks');
Route::post('/api/journeys', [PlannerController::class, 'journeys'])->name('api.journeys');

/*
|--------------------------------------------------------------------------
| TOMECO administrative interface
|--------------------------------------------------------------------------
*/

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('login', [AdminAuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AdminAuthController::class, 'login'])->name('login.attempt');
    Route::post('logout', [AdminAuthController::class, 'logout'])->name('logout');

    Route::middleware('admin.auth')->group(function () {
        Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

        Route::resource('routes', AdminRouteController::class)
            ->parameters(['routes' => 'route'])
            ->except(['show', 'destroy']);

        // The old Map routes page is now part of Route management. Keep the URL
        // as a redirect so existing bookmarks and links continue to work.
        Route::get('map', fn () => redirect()->route('admin.routes.index', array_filter([
            'vehicle' => request()->query('vehicle'),
        ])))->name('map.index');

        Route::get('routes/{route}/editor', [AdminMapEditorController::class, 'edit'])->name('routes.editor');
        Route::post('routes/{route}/geometry', [AdminMapEditorController::class, 'save'])->name('routes.geometry');
        Route::post('routes/{route}/variants', [AdminMapEditorController::class, 'storeVariant'])->name('routes.variants.store');
        Route::post('routes/{route}/variants/{variant}/duplicate', [AdminMapEditorController::class, 'duplicateVariant'])->name('routes.variants.duplicate');
        Route::post('routes/{route}/status', [AdminRouteController::class, 'changeStatus'])
            ->middleware('admin.role:administrator,tomeco_publisher')
            ->name('routes.status');

        Route::get('routes/{route}/export', [AdminDataController::class, 'exportRoute'])->name('routes.export');
        Route::post('routes/{route}/import', [AdminDataController::class, 'importRoute'])->name('routes.import');

        Route::post('snapping/match', [AdminMapEditorController::class, 'snap'])->name('snapping.match');

        Route::resource('landmarks', AdminLandmarkController::class)
            ->parameters(['landmarks' => 'landmark'])
            ->except(['show', 'create', 'edit']);

        Route::resource('fares', AdminFareController::class)
            ->parameters(['fares' => 'fare'])
            ->except(['show', 'create', 'edit']);

        Route::resource('schedules', AdminScheduleController::class)
            ->parameters(['schedules' => 'schedule'])
            ->except(['show', 'create', 'edit']);

        Route::resource('restrictions', AdminRestrictionController::class)
            ->parameters(['restrictions' => 'restriction'])
            ->except(['show', 'create', 'edit']);

        Route::resource('reroutes', AdminRerouteController::class)
            ->parameters(['reroutes' => 'reroute'])
            ->except(['show', 'create', 'edit']);

        Route::post('reroutes/{reroute}/status', [AdminRerouteController::class, 'changeStatus'])
            ->name('reroutes.status');

        Route::get('history', [AdminHistoryController::class, 'index'])->name('history.index');
        Route::get('data', [AdminDataController::class, 'index'])->name('data.index');
    });
});
