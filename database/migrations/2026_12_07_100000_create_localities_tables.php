<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Localités d'exécution : référentiel partagé, rattaché aux activités. */
return new class extends Migration
{
    public function up(): void
    {
        // Recherche des localités sans tenir compte des accents (« Bouake » trouve « Bouaké »).
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
        }

        Schema::create('localities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('drena', 150)->nullable();
            $table->string('sous_prefecture', 150)->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->timestamps();

            $table->index('name');
        });

        Schema::create('activity_locality', function (Blueprint $table) {
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('locality_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->primary(['activity_id', 'locality_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_locality');
        Schema::dropIfExists('localities');
    }
};
