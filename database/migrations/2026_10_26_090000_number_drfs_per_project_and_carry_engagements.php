<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Les DRF sont numérotées en continu sur toute la durée du projet (DRF 1, 2, 3…), indépendamment
 *   des exercices ; une DRF historique peut couvrir une plage (« DRF 2 à 6 »).
 * - Un engagement non soldé peut être reporté sur l'exercice suivant : l'engagement d'origine garde
 *   la part reportée (carried_amount), le nouvel engagement pointe vers lui (carried_from_id).
 * - Les engagements repris d'un fichier de suivi portent une clé de rapprochement (import_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drfs', function (Blueprint $table) {
            $table->unsignedInteger('sequence')->nullable();
            $table->unsignedInteger('number_to')->nullable();
        });

        // Numéros existants (« DRF-2025-01 »…) remplacés par l'ordre chronologique.
        DB::table('drfs')->orderBy('date')->orderBy('id')->pluck('id')
            ->each(fn ($id, $i) => DB::table('drfs')->where('id', $id)->update(['sequence' => $i + 1]));

        Schema::table('drfs', function (Blueprint $table) {
            $table->dropUnique(['exercice_id', 'number']);
            $table->dropConstrainedForeignId('exercice_id');
        });
        Schema::table('drfs', function (Blueprint $table) {
            $table->dropColumn('number');
        });
        Schema::table('drfs', function (Blueprint $table) {
            $table->renameColumn('sequence', 'number');
        });
        Schema::table('drfs', function (Blueprint $table) {
            $table->unique('number');
        });

        Schema::table('engagements', function (Blueprint $table) {
            $table->foreignId('carried_from_id')->nullable()->after('exercice_id')->constrained('engagements')->restrictOnDelete();
            $table->unsignedBigInteger('carried_amount')->default(0)->after('amount');
            $table->string('import_key', 64)->nullable();
            $table->unique(['activity_id', 'import_key']);
        });
    }

    public function down(): void
    {
        Schema::table('engagements', function (Blueprint $table) {
            $table->dropUnique(['activity_id', 'import_key']);
            $table->dropConstrainedForeignId('carried_from_id');
            $table->dropColumn(['carried_amount', 'import_key']);
        });

        Schema::table('drfs', function (Blueprint $table) {
            $table->dropUnique(['number']);
        });
        Schema::table('drfs', function (Blueprint $table) {
            $table->renameColumn('number', 'sequence');
        });
        Schema::table('drfs', function (Blueprint $table) {
            $table->string('number', 50)->nullable();
            $table->foreignId('exercice_id')->nullable()->constrained()->restrictOnDelete();
        });
        DB::table('drfs')->update(['number' => DB::raw("'DRF-' || sequence")]);
        Schema::table('drfs', function (Blueprint $table) {
            $table->dropColumn(['sequence', 'number_to']);
            $table->unique(['exercice_id', 'number']);
        });
    }
};
