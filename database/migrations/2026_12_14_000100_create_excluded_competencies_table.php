<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Skills a supervisor removed from one person's list on the assessment form. */
return new class extends Migration
{
    public const TABLES = ['employee_excluded_competencies'];

    public function up(): void
    {
        if (! Schema::hasTable('employee_excluded_competencies')) {
            Schema::create('employee_excluded_competencies', function (Blueprint $t) {
                $t->string('employee_id', 64);
                $t->string('competency_id', 64);
                $t->timestamp('created_at')->nullable()->useCurrent();
                $t->primary(['employee_id', 'competency_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_excluded_competencies');
    }
};
