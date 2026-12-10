<?php

namespace App\Models;

use Database\Factories\IndividualDevelopmentPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class IndividualDevelopmentPlan extends Model
{
    /** @use HasFactory<IndividualDevelopmentPlanFactory> */
    use HasFactory;

    protected $connection = 'mysql';

    protected $table = 'individual_development_plans';

    protected $fillable = [
        'employee_id',
        // Set when a competency assessment created this plan (see
        // isFromAssessment()); the key behavior it develops, as an id and as
        // its name at the time.
        'competency_assessment_id',
        'key_behavior_id',
        'key_behavior',
        'development_model_id',
        'competency_type',
        'competency_name',
        'review_tools',
        'development_program',
        'expected_outcome',
        'target',
        'uom',
        'time_frame_start',
        'time_frame_end',
        'realization_date',
        'achievement',
        'result_evidence',
        'planning_approved_at',
    ];

    protected $casts = [
        // Float, not `decimal:2`: that cast returns a string, so a target of 3
        // would reach the wire as "3.00" and read back as "3.00 Times".
        'target' => 'float',
        'achievement' => 'float',
        'time_frame_start' => 'date',
        'time_frame_end' => 'date',
        'realization_date' => 'date',
        'planning_approved_at' => 'datetime',
    ];

    /**
     * The planning fields — what the PLANNING stage approves. Changing any of
     * them un-approves the row (and sends its set back for re-approval);
     * `realization_date` / `result_evidence` belong to the result stage and are
     * deliberately not in here.
     */
    public const PLANNING_FIELDS = [
        'development_model_id',
        'competency_type',
        'competency_name',
        'review_tools',
        'development_program',
        'expected_outcome',
        'target',
        'uom',
        'time_frame_start',
        'time_frame_end',
    ];

    public function developmentModel(): BelongsTo
    {
        return $this->belongsTo(DevelopmentModel::class, 'development_model_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    /**
     * This row's current result-stage approval — the latest round, since a
     * resubmitted result opens a new one (null until submitted).
     */
    public function resultApproval(): HasOne
    {
        return $this->hasOne(IdpApproval::class, 'individual_development_plan_id')
            ->where('stage', IdpApproval::STAGE_RESULT)
            ->latestOfMany('id');
    }

    /**
     * Whether this row was part of an approved planning set — which is what
     * opens its result stage. Cleared whenever a planning field changes.
     */
    public function isPlanningApproved(): bool
    {
        return filled($this->planning_approved_at);
    }

    /**
     * Created by a competency assessment for an Area of Development: approved
     * on creation, outside the employee's own plan set (never submitted, never
     * withdrawn), and not editable or deletable — only its result is filed.
     */
    public function isFromAssessment(): bool
    {
        return $this->competency_assessment_id !== null;
    }

    /**
     * An assessment plan carries only the model and program the assessor
     * picked; the employee fills in the target, unit and time frame. Until they
     * do, no result can be filed against it.
     */
    public function needsEmployeeDetails(): bool
    {
        return $this->isFromAssessment()
            && ($this->target === null || blank($this->uom) || $this->time_frame_start === null);
    }

    /** The employee — not the assessor — sets this plan's target and time frame. */
    public function employeeSetsDetails(): bool
    {
        return $this->isFromAssessment();
    }

    /** The employee's own plans — the set that goes through planning approval. */
    public function scopeOwn($query)
    {
        return $query->whereNull('competency_assessment_id');
    }

    /**
     * The result has been filled in and is ready to be submitted for approval.
     */
    public function isRealized(): bool
    {
        return filled($this->realization_date) && filled($this->result_evidence);
    }
}
