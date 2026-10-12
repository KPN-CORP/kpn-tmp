<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One target inside a {@see MatrixGrade}: a competency and the rung of its own
 * proficiency ladder an employee at that grade is expected to reach. The
 * competency type is read through the competency, never stored.
 */
class MatrixGradeCompetency extends Model
{
    protected $table = 'matrix_grade_competencies';

    protected $fillable = ['matrix_grade_id', 'competency_id', 'target_proficiency_level_id'];

    public function matrixGrade(): BelongsTo
    {
        return $this->belongsTo(MatrixGrade::class);
    }

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }

    public function targetProficiencyLevel(): BelongsTo
    {
        return $this->belongsTo(CompetencyProficiencyLevel::class, 'target_proficiency_level_id');
    }
}
