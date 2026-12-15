<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The TPM matrix tables. Same names and columns as the earlier Python system,
 * so an existing database keeps working: tables that are already there are left alone.
 */
return new class extends Migration
{
    public const TABLES = ['positions', 'competencies', 'departments', 'employees', 'position_requirements', 'assessments', 'assessment_scores', 'employee_current_scores', 'training_courses', 'training_records', 'opl_lessons', 'exercises', 'exercise_questions', 'exercise_assignments', 'skill_assignments'];

    public function up(): void
    {
        if (! Schema::hasTable('positions')) {
            Schema::create('positions', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('title', 190);
                $t->string('department', 190);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->unique(['title']);
            });
        }

        if (! Schema::hasTable('competencies')) {
            Schema::create('competencies', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('code', 190);
                $t->string('name', 190);
                $t->string('category', 190);
                $t->text('description')->nullable();
                $t->integer('is_active')->nullable()->default(1);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->integer('sort_order')->default(100);
                $t->primary(['id']);
                $t->unique(['code']);
            });
        }

        if (! Schema::hasTable('departments')) {
            Schema::create('departments', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('name', 190);
                $t->string('code', 12)->nullable();
                $t->string('head', 190)->nullable();
                $t->integer('is_active')->default(1);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->unique(['name']);
            });
        }

        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('employee_number', 190);
                $t->string('full_name', 190);
                $t->string('email', 190)->nullable();
                $t->string('department', 190);
                $t->string('position_id', 64);
                $t->string('supervisor', 190)->nullable();
                $t->string('join_date', 190)->nullable();
                $t->integer('is_active')->nullable()->default(1);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->integer('years_of_experience')->nullable();
                $t->primary(['id']);
                $t->unique(['email']);
                $t->unique(['employee_number']);
                $t->index('position_id');
            });
        }

        if (! Schema::hasTable('position_requirements')) {
            Schema::create('position_requirements', function (Blueprint $t) {
                $t->string('position_id', 64);
                $t->string('competency_id', 64);
                $t->integer('required_rating');
                $t->primary(['position_id', 'competency_id']);
            });
        }

        if (! Schema::hasTable('assessments')) {
            Schema::create('assessments', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('employee_id', 64);
                $t->string('cycle_name', 190);
                $t->string('assessment_date', 190);
                $t->string('assessor_name', 190);
                $t->integer('total_rating');
                $t->integer('max_possible_rating');
                $t->double('overall_percentage');
                $t->text('remarks')->nullable();
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->index('employee_id');
            });
        }

        if (! Schema::hasTable('assessment_scores')) {
            Schema::create('assessment_scores', function (Blueprint $t) {
                $t->string('assessment_id', 64);
                $t->string('competency_id', 64);
                $t->integer('rating');
                $t->integer('percentage');
                $t->primary(['assessment_id', 'competency_id']);
            });
        }

        if (! Schema::hasTable('employee_current_scores')) {
            Schema::create('employee_current_scores', function (Blueprint $t) {
                $t->string('employee_id', 64);
                $t->string('competency_id', 64);
                $t->integer('rating')->default(0);
                $t->integer('percentage')->default(0);
                $t->timestamp('updated_at')->nullable()->useCurrent();
                $t->string('assessment_id', 64)->nullable();
                $t->primary(['employee_id', 'competency_id']);
                $t->index('assessment_id');
            });
        }

        if (! Schema::hasTable('training_courses')) {
            Schema::create('training_courses', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('course_code', 190);
                $t->string('title', 190);
                $t->string('competency_id', 64)->nullable();
                $t->string('department', 190)->nullable();
                $t->string('provider', 190)->nullable();
                $t->integer('duration_hours')->nullable()->default(8);
                $t->integer('is_active')->default(1);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->unique(['course_code']);
                $t->index('competency_id');
            });
        }

        if (! Schema::hasTable('training_records')) {
            Schema::create('training_records', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('employee_id', 64);
                $t->string('title', 190);
                $t->string('provider', 190)->nullable();
                $t->string('completion_date', 190);
                $t->string('status', 190)->nullable()->default('Completed');
                $t->string('reassessment_cycle', 190)->nullable();
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->index('employee_id');
            });
        }

        if (! Schema::hasTable('opl_lessons')) {
            Schema::create('opl_lessons', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('opl_number', 190);
                $t->string('title', 190);
                $t->string('opl_type', 190);
                $t->string('competency_id', 64)->nullable();
                $t->string('department', 190)->nullable();
                $t->string('equipment_name', 190)->nullable();
                $t->string('author_name', 190)->nullable();
                $t->text('summary_points');
                $t->text('safety_precautions')->nullable();
                $t->string('icon', 190)->nullable()->default('📋');
                $t->integer('is_active')->default(1);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->unique(['opl_number']);
                $t->index('competency_id');
            });
        }

        if (! Schema::hasTable('exercises')) {
            Schema::create('exercises', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('title', 190);
                $t->string('competency_id', 64);
                $t->string('kind', 16);
                $t->text('instructions')->nullable();
                $t->integer('pass_mark')->default(80);
                $t->string('created_by', 190)->nullable();
                $t->integer('is_active')->default(1);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->index('competency_id');
            });
        }

        if (! Schema::hasTable('exercise_questions')) {
            Schema::create('exercise_questions', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('exercise_id', 64);
                $t->integer('position');
                $t->text('question');
                $t->text('option_a');
                $t->text('option_b');
                $t->text('option_c')->nullable();
                $t->text('option_d')->nullable();
                $t->string('correct', 1);
                $t->primary(['id']);
                $t->index('exercise_id');
            });
        }

        if (! Schema::hasTable('exercise_assignments')) {
            Schema::create('exercise_assignments', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('exercise_id', 64);
                $t->string('employee_id', 64);
                $t->string('assigned_by', 190)->nullable();
                $t->string('due_date', 10)->nullable();
                $t->string('status', 16)->default('assigned');
                $t->integer('score')->nullable();
                $t->integer('attempts')->default(0);
                $t->string('completed_at', 10)->nullable();
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->index('exercise_id');
                $t->index('employee_id');
            });
        }

        if (! Schema::hasTable('skill_assignments')) {
            Schema::create('skill_assignments', function (Blueprint $t) {
                $t->string('id', 64);
                $t->string('employee_id', 64);
                $t->string('competency_id', 64);
                $t->string('assigned_by', 190)->nullable();
                $t->string('due_date', 10)->nullable();
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['id']);
                $t->index('employee_id');
                $t->index('competency_id');
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
