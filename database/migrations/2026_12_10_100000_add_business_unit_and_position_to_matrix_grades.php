<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A matrix grade can be narrowed to one business unit and/or one position
     * (`employees.designation_name`). The competency assessment then scores an
     * employee against the most specific matrix for their proposed grade that
     * matches their own unit and position (see MatrixGrade::scopeApplicableTo).
     *
     * Blank means "every unit" / "every position", and is stored as '' rather
     * than NULL: MySQL lets any number of NULLs through a unique index, so NULL
     * would allow two "all / all" rows for the same period + grade. Every
     * existing row becomes "all / all", which is what it meant before.
     */
    public function up(): void
    {
        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->string('business_unit', 100)->default('')->after('grade');
            $table->string('position', 255)->default('')->after('business_unit');
        });

        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->dropUnique(['period', 'grade']);
            $table->unique(['period', 'grade', 'business_unit', 'position'], 'matrix_grades_scope_unique');
        });
    }

    public function down(): void
    {
        // Only the "all / all" row of a period + grade fits the old shape; the
        // scoped ones are dropped (their targets cascade).
        DB::table('matrix_grades')->where('business_unit', '!=', '')->orWhere('position', '!=', '')->delete();

        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->dropUnique('matrix_grades_scope_unique');
            $table->unique(['period', 'grade']);
        });

        Schema::table('matrix_grades', function (Blueprint $table) {
            $table->dropColumn(['business_unit', 'position']);
        });
    }
};
