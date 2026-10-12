<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An IDP plan can now be created by a competency assessment: a competency
     * that came out as an Area of Development is turned into one plan (or one
     * per chosen key behavior of its target level) by the assessor.
     *
     * Such a plan is a different animal from the ones the employee writes:
     *  - it is **approved on creation** (`planning_approved_at` stamped) — the
     *    assessor's layers do not need to sign off what the assessor set;
     *  - it is **outside the employee's plan set**: it never takes part in the
     *    planning approval, never withdraws it, and is never submitted;
     *  - the employee cannot edit or delete it; only its result is filed, and
     *    the result walks the approval chain like any other. (Holders of
     *    `edit_assessment_idp` may change it until its result is submitted.)
     *
     * `competency_assessment_id` is what marks it. The key behavior is kept as an
     * id (provenance) and as its name at the time (`key_behavior`) — the ladder
     * may later be edited, and the plan must keep saying what it was about.
     *
     * Both FKs were created null-on-delete. The assessment link is restrict
     * since `..._harden_competency_assessments`, and a key behavior a plan
     * develops cannot be removed from its ladder (CompetencyMasterRules).
     */
    public function up(): void
    {
        Schema::table('individual_development_plans', function (Blueprint $table) {
            $table->foreignId('competency_assessment_id')->nullable()->after('employee_id')
                ->constrained('competency_assessments', 'id', 'idp_competency_assessment_fk')->nullOnDelete();
            $table->foreignId('key_behavior_id')->nullable()->after('competency_name')
                ->constrained('competency_key_behaviors', 'id', 'idp_key_behavior_fk')->nullOnDelete();
            $table->text('key_behavior')->nullable()->after('key_behavior_id');
        });
    }

    public function down(): void
    {
        Schema::table('individual_development_plans', function (Blueprint $table) {
            $table->dropForeign('idp_competency_assessment_fk');
            $table->dropForeign('idp_key_behavior_fk');
            $table->dropColumn(['competency_assessment_id', 'key_behavior_id', 'key_behavior']);
        });
    }
};
