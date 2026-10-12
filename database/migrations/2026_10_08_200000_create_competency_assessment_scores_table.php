<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A competency assessment is now scored against the Matrix Grade of the
     * employee's proposed grade (Facecard Settings): one row per competency in
     * that grade's matrix, holding the level the employee reached and the level
     * the matrix expected.
     *
     * The target is a SNAPSHOT taken when the assessment is saved, not a live
     * pointer at the matrix: re-weighting a grade's matrix next year must not
     * rewrite how an assessment already made reads. Re-assessing takes a fresh
     * snapshot.
     *
     * Both levels are rungs of the competency's own ladder; null means level 0
     * (rungs are numbered from 1, so level 0 has no row), the same convention
     * the matrix uses. "Met" is achieved sequence >= target sequence.
     *
     * The nine fixed `*_score` columns on `competency_assessments` stay: the
     * assessments made before this keep them and read as summary-only. They are
     * not written any more.
     */
    public function up(): void
    {
        Schema::create('competency_assessment_scores', function (Blueprint $table) {
            $table->id();
            // Constraint names spelled out: the generated ones exceed MySQL's
            // 64-character identifier limit.
            $table->foreignId('competency_assessment_id')
                ->constrained('competency_assessments', 'id', 'cas_assessment_fk')->cascadeOnDelete();
            $table->foreignId('competency_id')
                ->constrained('competencies', 'id', 'cas_competency_fk')->restrictOnDelete();
            $table->foreignId('target_proficiency_level_id')->nullable()
                ->constrained('competency_proficiency_levels', 'id', 'cas_target_level_fk')->restrictOnDelete();
            $table->foreignId('achieved_proficiency_level_id')->nullable()
                ->constrained('competency_proficiency_levels', 'id', 'cas_achieved_level_fk')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['competency_assessment_id', 'competency_id'], 'assessment_score_competency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competency_assessment_scores');
    }
};
