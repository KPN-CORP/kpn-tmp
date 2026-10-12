<?php

namespace App\Models;

use Database\Factories\CompetencyAssessmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CompetencyAssessment extends Model
{
    /** @use HasFactory<CompetencyAssessmentFactory> */
    use HasFactory;

    protected $connection = 'mysql';

    protected $table = 'competency_assessments';

    protected $fillable = [
        'employee_id',
        'assessment_date',
        'matrix_grade',
        'proposed_grade',
        // The grade's verdict cut-offs as they stood when this was saved.
        'recommended_min',
        'need_development_min',
        'priority_for_development',
        'period',
        'synergized_team_score',
        'integrity_score',
        'growth_score',
        'adaptive_score',
        'passion_score',
        'manage_planning_score',
        'decision_making_score',
        'relationship_building_score',
        'developing_others_score',
    ];

    protected $casts = [
        'assessment_date' => 'date',
    ];

    /**
     * The competencies of the proposed grade's Matrix Grade, each with the
     * level reached and the level expected. Empty on an assessment made before
     * the matrix existed — that one only carries the nine legacy columns.
     */
    public function scores(): HasMany
    {
        return $this->hasMany(CompetencyAssessmentScore::class)->orderBy('id');
    }

    /**
     * Human competency label => score-column prefix. Legacy: the nine fixed
     * columns only old assessments carry.
     */
    public static function getCompetencyMap(): array
    {
        return [
            'Synergized Team' => 'synergized_team',
            'Integrity for All Action' => 'integrity',
            'Growth for Co-Prosperity' => 'growth',
            'Adaptive to Change' => 'adaptive',
            'Passion for Excellence' => 'passion',
            'Manage and Planning' => 'manage_planning',
            'Decision Making' => 'decision_making',
            'Relationship Building' => 'relationship_building',
            'Developing Others' => 'developing_others',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }
}
