<?php

use App\Http\Controllers\CompetencyAssessmentController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\PerformanceAppraisalController;
use App\Http\Controllers\ResultSummaryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Facecard — the employee list, the profile page, and everything the profile
 * page writes back (nine-box, competency assessment, succession summary). The
 * list and the profile are open to every signed-in user; the writes are gated.
 */

// --- List, exports and bulk PDF ---
Route::prefix('facecard')->name('facecard.')->group(function () {
    // My Account -> Team Facecard: the people this user manages.
    Route::get('/', [EmployeeController::class, 'index'])->name('list');

    // My Account -> My Facecard: their own, with no list in between.
    Route::get('my', [EmployeeController::class, 'mine'])->name('mine');

    Route::get('export', [EmployeeController::class, 'exportExcel'])->name('export');

    // Queued zip of every visible employee's facecard; the page polls status.
    Route::prefix('bulk-download')->name('bulk_')->group(function () {
        Route::post('/', [EmployeeController::class, 'bulkDownload'])->name('download');
        Route::get('status/{jobStatus}', [EmployeeController::class, 'bulkStatus'])->name('status');
        Route::get('file/{jobStatus}', [EmployeeController::class, 'bulkFile'])->name('file');
    });

    // One team member's profile, opened from the team list. A catch-all, so it
    // stays below every static path in this group.
    Route::get('{employeeId}', [EmployeeController::class, 'show'])->name('show');
});

// Administration -> Employee Data -> Facecard: every employee in the user's
// scope. Deliberately NOT under /facecard: the team list lives there, and a
// separate path keeps the two screens (and the sidebar highlight) apart.
Route::prefix('employee-data/facecard')
    ->middleware('permission:view_all_facecard')
    ->name('facecard.all')
    ->group(function () {
        Route::get('/', [EmployeeController::class, 'all']);
        // One employee's profile, opened from that list.
        Route::get('{employeeId}', [EmployeeController::class, 'show'])->name('.show');
    });

// --- Per-employee documents, and the old profile URL ---
// The profile itself is served from /facecard/{id} (team) and
// /employee-data/facecard/{id} (Employee Data), so the URL says which list it
// belongs to. `{employeeId?}` stays last: it only redirects old links.
Route::prefix('employee')->group(function () {
    Route::get('{employeeId}/pdf', [EmployeeController::class, 'downloadPdf'])->name('facecard.download_pdf');

    Route::name('employee.photo.')->group(function () {
        Route::post('{employeeId}/photo', [EmployeeController::class, 'updatePhoto'])->name('update');
        Route::delete('{employeeId}/photo', [EmployeeController::class, 'deletePhoto'])->name('delete');
    });

    // An old link can't say which list it came from, so it goes where that
    // user's Back button used to: Employee Data for whoever may see it, else
    // the team list.
    Route::get('{employeeId?}', fn (Request $request, ?string $employeeId = null) => match (true) {
        ! $employeeId => redirect()->route('facecard.mine'),
        $request->user()->can('view_all_facecard') => redirect()->route('facecard.all.show', $employeeId),
        default => redirect()->route('facecard.show', $employeeId),
    })->name('employee.profile');
});

// --- Nine-box / Performance Appraisal (year-on-year) ---
Route::middleware('permission:input_year_on_year')
    ->prefix('ninebox')->name('ninebox.')->group(function () {
        Route::post('/', [PerformanceAppraisalController::class, 'store'])->name('store');
        Route::put('{appraisal}', [PerformanceAppraisalController::class, 'update'])->name('update');
        Route::delete('/', [PerformanceAppraisalController::class, 'destroy'])->name('destroy');
    });

// --- Competency assessment & succession summary ---
Route::post('competency-assessment', [CompetencyAssessmentController::class, 'store'])
    ->middleware('permission:input_competency_assessment')->name('competency.store');
Route::post('result-summary', [ResultSummaryController::class, 'store'])
    ->middleware('permission:input_successor_position')->name('resultSummary.store');
