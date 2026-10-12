<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One cell of the competency matrix: a period (year) and a corporate grade,
 * holding the competencies expected at that grade and the target proficiency
 * level of each. Edited on Facecard Settings -> Matrix Grade.
 *
 * Not to be confused with {@see MatrixGradeConfig}, the legacy nine-column
 * minimum-score table the assessment's matrix grade is still derived from.
 */
class MatrixGrade extends Model
{
    protected $table = 'matrix_grades';

    /**
     * `recommended_min` / `need_development_min`: the verdict cut-offs, as
     * counts of competencies met (see App\Services\Facecard\VerdictRange).
     */
    protected $fillable = ['period', 'grade', 'recommended_min', 'need_development_min'];

    protected $casts = [
        'period' => 'integer',
        'recommended_min' => 'integer',
        'need_development_min' => 'integer',
    ];

    /** The targets, in the order they were added on the form. */
    public function competencies(): HasMany
    {
        return $this->hasMany(MatrixGradeCompetency::class)->orderBy('id');
    }
}
