<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The global patient list now reads patients live from the patient services,
 * so the synced copies of patients and treatment plans are no longer needed.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::dropIfExists('global_treatment_plans');
        Schema::dropIfExists('global_patients');
    }

    /**
     * Reverse the migrations: recreate both tables empty, with their last structure.
     *
     * @return void
     */
    public function down()
    {
        Schema::create('global_patients', function (Blueprint $table) {
            $table->id();
            $table->integer('patient_id');
            $table->string('gender');
            $table->dateTime('date_of_birth')->nullable();
            $table->string('identity')->nullable();
            $table->foreignId('clinic_id')->nullable()->constrained('clinics')->cascadeOnDelete();
            $table->foreignId('country_id')->constrained('countries')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('location')->default('n/a');
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();
            $table->foreignId('phc_service_id')->nullable()->index()->constrained('phc_services')->cascadeOnDelete();
        });

        Schema::create('global_treatment_plans', function (Blueprint $table) {
            $table->id();
            $table->integer('treatment_id');
            $table->string('name');
            $table->integer('patient_id')->nullable();
            $table->foreignId('country_id')->constrained('countries')->cascadeOnDelete();
            $table->timestamp('start_date')->nullable();
            $table->timestamp('end_date')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->integer('health_condition_id')->nullable();
            $table->integer('health_condition_group_id')->nullable();
        });
    }
};
