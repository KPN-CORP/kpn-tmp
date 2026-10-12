<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three schema guarantees the assessment + its IDP plans rely on:
 *
 *  - **One assessment per employee per year.** The code always upserted on
 *    (employee_id, period), but nothing stopped two concurrent saves from both
 *    inserting. A duplicate would also double the plans it creates.
 *  - **`proposed_grade` fits a grade.** It was string(10) while the request,
 *    the import and `matrix_grades.grade` all allow 25.
 *  - **An assessment that has plans cannot be deleted.** The link was
 *    nullOnDelete, and a plan whose link is cleared reads as the employee's own
 *    (`IndividualDevelopmentPlan::scopeOwn`) while still carrying its approval
 *    stamp. Nothing deletes assessments today; this keeps it that way safely.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('competency_assessments')
            ->select('employee_id', 'period')
            ->groupBy('employee_id', 'period')
            ->havingRaw('COUNT(*) > 1')
            ->limit(5)
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'competency_assessments has more than one row for the same employee + period '
                .'(e.g. '.$duplicates->map(fn ($d) => "{$d->employee_id}/{$d->period}")->implode(', ')
                .'). Merge them before running this migration.',
            );
        }

        Schema::table('competency_assessments', function (Blueprint $table) {
            $table->string('proposed_grade', 25)->nullable()->change();
            $table->unique(['employee_id', 'period'], 'competency_assessments_employee_period_unique');
        });

        Schema::table('individual_development_plans', function (Blueprint $table) {
            $table->dropForeign('idp_competency_assessment_fk');
            $table->foreign('competency_assessment_id', 'idp_competency_assessment_fk')
                ->references('id')->on('competency_assessments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('individual_development_plans', function (Blueprint $table) {
            $table->dropForeign('idp_competency_assessment_fk');
            $table->foreign('competency_assessment_id', 'idp_competency_assessment_fk')
                ->references('id')->on('competency_assessments')->nullOnDelete();
        });

        Schema::table('competency_assessments', function (Blueprint $table) {
            $table->dropUnique('competency_assessments_employee_period_unique');
            // Values longer than 10 would be cut; the local data's longest grade is 2.
            $table->string('proposed_grade', 10)->nullable()->change();
        });
    }
};
