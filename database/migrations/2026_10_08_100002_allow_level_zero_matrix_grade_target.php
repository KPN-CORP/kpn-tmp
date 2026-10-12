<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A matrix-grade target may be level 0: the competency is listed for the
     * grade, but no rung is expected yet. Every rung on a ladder is numbered
     * from 1, so level 0 has no row to point at — it is stored as null, and the
     * wire carries it as 0.
     */
    public function up(): void
    {
        Schema::table('matrix_grade_competencies', function (Blueprint $table) {
            $table->unsignedBigInteger('target_proficiency_level_id')->nullable()->change();
        });
    }

    /**
     * A level-0 target has no rung to fall back to, so it cannot survive the
     * column becoming required again; those rows are removed.
     */
    public function down(): void
    {
        DB::table('matrix_grade_competencies')->whereNull('target_proficiency_level_id')->delete();

        Schema::table('matrix_grade_competencies', function (Blueprint $table) {
            $table->unsignedBigInteger('target_proficiency_level_id')->nullable(false)->change();
        });
    }
};
