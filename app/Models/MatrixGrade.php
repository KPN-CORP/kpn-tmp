<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One cell of the competency matrix: a period (year) and a corporate grade —
 * optionally narrowed to one business unit and/or one position — holding the competencies expected at that grade and the target proficiency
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
    protected $fillable = ['period', 'grade', 'business_unit', 'position', 'recommended_min', 'need_development_min'];

    protected $casts = [
        'period' => 'integer',
        'recommended_min' => 'integer',
        'need_development_min' => 'integer',
    ];

    /**
     * Blank = every business unit. Stored as '' (so the unique index holds),
     * read and written as null.
     */
    protected function businessUnit(): Attribute
    {
        return self::blankAsNull();
    }

    /** Blank = every position (`employees.designation_name`); see businessUnit(). */
    protected function position(): Attribute
    {
        return self::blankAsNull();
    }

    private static function blankAsNull(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null || $value === '' ? null : $value,
            set: fn (?string $value) => trim((string) $value),
        );
    }

    /**
     * Exactly this period + grade + scope (null = "all"), as the unique index
     * sees it.
     */
    public function scopeForScope(Builder $query, int $period, string $grade, ?string $businessUnit, ?string $position): Builder
    {
        return $query->where('period', $period)
            ->where('grade', $grade)
            ->where('business_unit', trim((string) $businessUnit))
            ->where('position', trim((string) $position));
    }

    /**
     * The matrix grades that apply to an employee of this business unit and
     * position: their own unit or "all", their own position or "all". Ordered
     * most specific first — unit + position, then position only, then unit
     * only, then the grade-wide one — so `first()` per period + grade is the
     * one to score against.
     */
    public function scopeApplicableTo(Builder $query, ?string $businessUnit, ?string $position): Builder
    {
        $businessUnit = trim((string) $businessUnit);
        $position = trim((string) $position);

        return $query
            ->whereIn('business_unit', array_unique(['', $businessUnit]))
            ->whereIn('position', array_unique(['', $position]))
            ->orderByRaw("(position <> '') * 2 + (business_unit <> '') desc");
    }

    /** The targets, in the order they were added on the form. */
    public function competencies(): HasMany
    {
        return $this->hasMany(MatrixGradeCompetency::class)->orderBy('id');
    }
}
