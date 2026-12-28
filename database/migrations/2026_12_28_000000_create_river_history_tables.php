<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('river_gauges', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('station_code', 100);
            $table->string('name');
            $table->string('river');
            $table->json('snapshot')->nullable();
            $table->dateTime('last_observed_at')->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'station_code']);
        });

        Schema::create('river_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('river_gauge_id')->constrained()->cascadeOnDelete();
            $table->dateTime('observed_at');
            $table->double('level_cm')->nullable();
            $table->double('flow_cms')->nullable();
            $table->string('datum');
            $table->string('level_kind', 32);
            $table->timestamps();
            $table->unique(['river_gauge_id', 'observed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('river_observations');
        Schema::dropIfExists('river_gauges');
    }
};
