<?php

use App\Services\Facecard\VerdictRange;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The verdict of a competency assessment ("Recommended / Need Development /
     * Not Recommended") is now set per Matrix Grade, as counts of competencies
     * met — not a fixed proportion.
     *
     * Two cut-offs rather than three ranges: `recommended_min` and
     * `need_development_min`. The bands are derived from them —
     *   0 … need_development_min-1                 Not Recommended
     *   need_development_min … recommended_min-1   Need Development
     *   recommended_min … competency count         Recommended
     * — so they can never leave a gap or overlap, which typed-in ranges can.
     *
     * The assessment keeps its own copy of both, taken when it is saved, the
     * same way it snapshots its targets: re-setting a grade's ranges must not
     * re-label assessments already made. Null on the assessments made before the
     * Matrix Grade (they have no verdict at all).
     *
     * Backfill: every existing grade and scored assessment gets the cut-offs
     * that reproduce the old proportional rule (≥ 7/9, ≥ 5/9) for its own
     * competency count, so nothing reads differently after this runs.
     */
    public function up(): void
    {
        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->unsignedSmallInteger('recommended_min')->nullable()->after('grade');
            $table->unsignedSmallInteger('need_development_min')->nullable()->after('recommended_min');
        });

        Schema::table('competency_assessments', function (Blueprint $table) {
            $table->unsignedSmallInteger('recommended_min')->nullable()->after('proposed_grade');
            $table->unsignedSmallInteger('need_development_min')->nullable()->after('recommended_min');
        });

        $gradeCounts = DB::table('matrix_grade_competencies')
            ->selectRaw('matrix_grade_id, count(*) as n')
            ->groupBy('matrix_grade_id')
            ->pluck('n', 'matrix_grade_id');

        foreach (DB::table('matrix_grades')->pluck('id') as $id) {
            DB::table('matrix_grades')->where('id', $id)
                ->update(VerdictRange::suggest((int) ($gradeCounts[$id] ?? 0)));
        }

        $assessmentCounts = DB::table('competency_assessment_scores')
            ->selectRaw('competency_assessment_id, count(*) as n')
            ->groupBy('competency_assessment_id')
            ->pluck('n', 'competency_assessment_id');

        foreach ($assessmentCounts as $id => $n) {
            DB::table('competency_assessments')->where('id', $id)
                ->update(VerdictRange::suggest((int) $n));
        }

        // Every grade now has both; the form requires them from here on.
        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->unsignedSmallInteger('recommended_min')->nullable(false)->change();
            $table->unsignedSmallInteger('need_development_min')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('competency_assessments', function (Blueprint $table) {
            $table->dropColumn(['recommended_min', 'need_development_min']);
        });

        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->dropColumn(['recommended_min', 'need_development_min']);
        });
    }
};
