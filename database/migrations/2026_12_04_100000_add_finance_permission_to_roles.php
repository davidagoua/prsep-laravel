<?php

use App\Enums\Permission;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Droit « Voir les finances » : créé et donné aux rôles qui voyaient déjà le suivi financier
 * (coordination, directeur exécutif, lecteur), pour que les bases existantes gardent le même comportement.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new RoleSeeder)->run();
    }

    public function down(): void
    {
        PermissionModel::where('name', Permission::VoirFinances->value)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
