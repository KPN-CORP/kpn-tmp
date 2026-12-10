<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One competency of a {@see CompetencyAssessment}: the level the employee
 * reached and the level the proposed grade's matrix expected, both rungs of the
 * competency's own ladder (null = level 0). The target is a snapshot of the
 * matrix at the time of the assessment. `description` is the assessor's
 * written account of the score — required in the form when it is off target
 * (Strength above, Area of Development below).
 */
class CompetencyAssessmentScore extends Model
{
    protected $connection = 'mysql';

    protected $table = 'competency_assessment_scores';

    protected $fillable = [
        'competency_assessment_id',
        'competency_id',
        'target_proficiency_level_id',
        'achieved_proficiency_level_id',
        'description',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(CompetencyAssessment::class, 'competency_assessment_id');
    }

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }

    public function targetLevel(): BelongsTo
    {
        return $this->belongsTo(CompetencyProficiencyLevel::class, 'target_proficiency_level_id');
    }

    public function achievedLevel(): BelongsTo
    {
        return $this->belongsTo(CompetencyProficiencyLevel::class, 'achieved_proficiency_level_id');
    }
}
