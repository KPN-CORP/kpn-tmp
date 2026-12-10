<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveMatrixGradeRequest;
use App\Models\MatrixGrade;
use App\Services\CorporateScopeService;
use App\Services\Facecard\MatrixGradeSettingService;
use App\Services\Idp\MasterOptionService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Facecard Settings -> Matrix Grade: for each period and corporate grade —
 * optionally narrowed to a business unit and/or a position — the competencies expected at that grade and the target proficiency level of each.
 */
class MatrixGradeController extends Controller
{
    public function __construct(
        private readonly MatrixGradeSettingService $matrix,
        private readonly MasterOptionService $options,
        private readonly CorporateScopeService $corporate,
    ) {}

    public function index(): Response
    {
        // Closures, so the partial reload after a save only rebuilds the list.
        return Inertia::render('FacecardSetting/MatrixGrade', [
            'matrixGrades' => fn () => $this->matrix->list(),
            'competencyTypes' => fn () => $this->options->competencyTypes(),
            'competencies' => fn () => $this->options->competencies(),
            'proficiencyLevels' => fn () => $this->options->proficiencyLevels(),
            'grades' => fn () => $this->corporate->grades(),
            // A cell may be narrowed to one unit and/or one position.
            'businessUnits' => fn () => $this->corporate->businessUnits(),
            'positionsByBusinessUnit' => fn () => $this->corporate->positionsByBusinessUnit(),
        ]);
    }

    public function store(SaveMatrixGradeRequest $request): RedirectResponse
    {
        $this->matrix->save(null, $request->validated());

        return back()->with('success', 'Matrix grade added successfully.');
    }

    public function update(SaveMatrixGradeRequest $request, MatrixGrade $matrixGrade): RedirectResponse
    {
        $this->matrix->save($matrixGrade, $request->validated());

        return back()->with('success', 'Matrix grade updated successfully.');
    }

    public function destroy(MatrixGrade $matrixGrade): RedirectResponse
    {
        $matrixGrade->delete(); // targets cascade

        return back()->with('success', 'Matrix grade deleted successfully.');
    }
}
