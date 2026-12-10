<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assessor's written description of one competency's score — required in
 * the assessment form when the level reached is above (Strength) or below
 * (Area of Development) the target. Nullable: a Meet needs none, and the scores
 * saved before this have none.
 */
return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->table('competency_assessment_scores', function (Blueprint $table) {
            $table->text('description')->nullable()->after('achieved_proficiency_level_id');
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->table('competency_assessment_scores', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
