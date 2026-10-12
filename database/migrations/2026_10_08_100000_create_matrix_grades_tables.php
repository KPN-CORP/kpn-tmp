<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The competency matrix per grade: for one period and one corporate grade,
     * which competencies an employee at that grade is expected to hold, and at
     * which rung of each competency's own proficiency ladder.
     *
     * It replaces the hard-coded shape of `matrix_grade_configs` (nine fixed
     * `*_min` columns, one per legacy competency) with rows that point at the
     * competency masters, so adding a competency to the matrix is data, not a
     * migration. That old table is left in place; only the demo seeders still
     * read it.
     *
     * - `matrix_grades` is the header — one row per (period, grade).
     * - `matrix_grade_competencies` holds its targets — one per competency.
     *
     * The competency type is not stored: a competency is always filed under
     * exactly one type, so storing it again could only drift. The form uses it
     * to narrow the competency picker and the list shows it through the
     * competency.
     *
     * `period` is a year, the same shape Master Training's period has. `grade`
     * is the raw corporate `employees.job_level` string, like the grades a
     * development program or an implementation is scoped to.
     *
     * Both FKs into the masters restrict on delete; the screens refuse those
     * deletes with a readable message first (IdpMasterService::deletionBlocker,
     * CompetencyMasterRules::removalBlocker).
     */
    public function up(): void
    {
        Schema::create('matrix_grades', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('period');
            $table->string('grade', 25);
            $table->timestamps();

            $table->unique(['period', 'grade']);
        });

        Schema::create('matrix_grade_competencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matrix_grade_id')->constrained('matrix_grades')->cascadeOnDelete();
            $table->foreignId('competency_id')->constrained('competencies')->restrictOnDelete();
            $table->foreignId('target_proficiency_level_id')
                ->constrained('competency_proficiency_levels')->restrictOnDelete();
            $table->timestamps();

            // One target per competency inside a grade.
            $table->unique(['matrix_grade_id', 'competency_id'], 'matrix_grade_competency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matrix_grade_competencies');
        Schema::dropIfExists('matrix_grades');
    }
};
