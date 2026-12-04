<?php

use App\Http\Controllers\DocumentEditorController;
use App\Http\Controllers\FinanceExportController;
use App\Http\Controllers\MapFeatureInfoController;
use App\Http\Controllers\PtbaFileController;
use App\Http\Controllers\ReportDocumentController;
use App\Http\Controllers\SwitchExerciceController;
use App\Http\Controllers\TdrDocumentController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::redirect('/', '/accueil')->name('home');

Route::middleware(['auth'])->group(function () {
    Volt::route('accueil', 'dashboard')->name('dashboard');

    Route::post('exercice', SwitchExerciceController::class)->name('exercice.switch');

    Volt::route('a-traiter', 'inbox')->name('inbox');
    Volt::route('tableau-de-bord', 'pilotage')->middleware('can:view-pilotage')->name('pilotage');
    Volt::route('activites', 'activities.index')->name('activities.index');
    Volt::route('activites/{activity}', 'activities.show')->name('activities.show');
    Volt::route('validations', 'validations')->name('validations');
    Route::get('tdr/documents/{document}', TdrDocumentController::class)->name('tdr-documents.show');

    Route::get('documents/{fileId}/editeur', DocumentEditorController::class)->name('documents.editor');

    Volt::route('carte', 'map')->name('map');

    Route::middleware('can:view-fleet')->prefix('parc')->name('fleet.')->group(function () {
        Volt::route('/', 'fleet.index')->name('index');
        Volt::route('sorties', 'fleet.trips')->name('trips');
        Volt::route('vehicules/{vehicle}', 'fleet.vehicle')->name('vehicle');
    });
    Route::get('carte/objets', MapFeatureInfoController::class)->middleware('throttle:60,1')->name('map.feature-info');

    Volt::route('rapports', 'reports.index')->name('reports.index');
    Volt::route('rapports/periode', 'reports.period')->name('reports.period');
    Volt::route('rapports/{report}', 'reports.show')->name('reports.show');
    Route::get('rapports/documents/{document}', ReportDocumentController::class)->name('report-documents.show');

    Volt::route('activites-arborescence', 'activities.tree')->name('activities.tree');
    Volt::route('ptba/import', 'ptba.import')->middleware('can:import-ptba')->name('ptba.import');
    Route::get('ptba/modele/{volet}', [PtbaFileController::class, 'template'])->name('ptba.template');
    Route::get('ptba/import/{import}/anomalies', [PtbaFileController::class, 'report'])->name('ptba.report');

    Route::middleware('can:view-finance')->prefix('suivi-financier')->name('finance.')->group(function () {
        Volt::route('/', 'finance.index')->name('index');
        Volt::route('drf', 'finance.drf')->name('drf');
        Volt::route('drf/import', 'finance.drf-import')->name('drf-import');
        Route::get('export', [FinanceExportController::class, 'tree'])->name('export');
        Route::get('drf/{drf}/export', [FinanceExportController::class, 'drf'])->name('drf.export');
    });

    Route::redirect('settings', 'settings/profile');
    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');

    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Volt::route('utilisateurs', 'admin.users')->name('users');
        Volt::route('directions', 'admin.directions')->name('directions');
        Volt::route('exercices', 'admin.exercices')->name('exercices');
        Volt::route('circuits', 'admin.circuits')->name('circuits');
        Volt::route('roles', 'admin.roles')->name('roles');
    });
});

require __DIR__.'/auth.php';
