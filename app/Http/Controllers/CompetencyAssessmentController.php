<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCompetencyAssessmentRequest;
use App\Services\Facecard\AssessmentPlanService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;

class CompetencyAssessmentController extends Controller
{
    public function __construct(private readonly AssessmentPlanService $plans) {}

    /**
     * Create or update the assessment for an employee + period (year), scored
     * against the proposed grade's Matrix Grade, together with the IDP plans
     * for its Areas of Development — new ones, and re-planned ones when the
     * form edits them. Scope and every rule are checked by the request.
     */
    public function store(StoreCompetencyAssessmentRequest $request): RedirectResponse
    {
        try {
            $tally = $this->plans->saveWithPlans(
                (string) $request->input('employee_id'),
                $request->assessmentDate(),
                (string) $request->input('proposed_grade'),
                $request->input('priority_for_development'),
                $request->matrix(),
                $request->scores(),
                $request->newPlans(),
                $request->replans(),
                $request->descriptions(),
            );
        } catch (UniqueConstraintViolationException) {
            // Someone created this year's assessment at the same moment.
            return back()->withErrors([
                'scores' => 'This assessment was just saved by someone else. Close the form, reload and try again.',
            ]);
        }

        return back()->with('success', $this->message($tally));
    }

    /** @param  array{created: int, updated: int, removed: int}  $tally */
    private function message(array $tally): string
    {
        $parts = array_filter([
            $tally['created'] ? "{$tally['created']} development plan(s) added to the IDP" : null,
            $tally['updated'] ? "{$tally['updated']} updated" : null,
            $tally['removed'] ? "{$tally['removed']} removed" : null,
        ]);

        return $parts === []
            ? 'Competency assessment saved successfully.'
            : 'Competency assessment saved. '.ucfirst(implode(', ', $parts)).'.';
    }
}
