<?php

use App\Finance\FinanceException;
use App\Imports\Drf\DrfTrackingAnalyzer;
use App\Imports\Drf\DrfTrackingImporter;
use App\Support\CurrentExercice;
use Flux\Flux;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Title('Import du suivi des DRF')] class extends Component {
    use WithFileUploads;

    public $file;

    /** Fichier téléversé, conservé entre l'analyse et l'import. */
    public ?string $path = null;

    public ?string $originalName = null;

    /** @var list<array{level: string, row: ?int, message: string}> */
    public array $issues = [];

    public array $drfs = [];

    public array $summary = [];

    /** @var array<string, string> date de chaque nouvelle DRF */
    public array $dates = [];

    public ?array $result = null;

    public function mount(): void
    {
        $this->authorize('manage-finance');
    }

    #[Computed]
    public function exercice()
    {
        return app(CurrentExercice::class)->get();
    }

    public function analyze(DrfTrackingAnalyzer $analyzer): void
    {
        $this->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:'.config('ptba_import.max_size')],
        ], ['file.mimes' => 'Le fichier doit être un classeur Excel (.xlsx).'], ['file' => 'fichier']);

        $this->originalName = $this->file->getClientOriginalName();
        $this->path = $this->file->storeAs('imports', 'drf-'.Str::uuid().'.xlsx', 'local');
        $this->reset('file', 'result');

        $tracking = $analyzer->analyze(Storage::disk('local')->path($this->path), $this->exercice);
        $this->issues = collect($tracking->issues)->sortBy(fn ($i) => $i['level'] === 'error' ? 0 : 1)->values()->all();
        $this->drfs = array_values($tracking->drfs);
        $this->summary = $tracking->summary();
        $this->dates = array_map(fn () => '', $tracking->newDrfs());
    }

    public function confirm(DrfTrackingAnalyzer $analyzer, DrfTrackingImporter $importer): void
    {
        abort_unless($this->path && Storage::disk('local')->exists($this->path), 404);
        $this->validate(
            collect($this->dates)->mapWithKeys(fn ($v, $key) => ["dates.{$key}" => ['required', 'date']])->all(),
            ['dates.*.required' => 'Date requise.'],
        );

        // Nouvelle analyse : SIGPRO a pu changer depuis l'aperçu.
        $tracking = $analyzer->analyze(Storage::disk('local')->path($this->path), $this->exercice);

        try {
            $this->result = $importer->import($tracking, $this->exercice, auth()->user(), $this->dates);
        } catch (FinanceException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        $this->discard();
        Flux::toast('Suivi des DRF importé.', variant: 'success');
    }

    public function cancel(): void
    {
        $this->discard();
        $this->reset('result');
    }

    private function discard(): void
    {
        if ($this->path) {
            Storage::disk('local')->delete($this->path);
        }
        $this->reset('path', 'originalName', 'issues', 'drfs', 'summary', 'dates');
    }
}; ?>

@php
    $fmt = fn ($n) => number_format((int) $n, 0, ',', ' ');
    $errors_count = collect($issues)->where('level', 'error')->count();
@endphp

<div class="flex flex-col gap-6">
    <div>
        <flux:breadcrumbs class="mb-2">
            <flux:breadcrumbs.item :href="route('finance.index')" wire:navigate>Suivi financier</flux:breadcrumbs.item>
            <flux:breadcrumbs.item :href="route('finance.drf')" wire:navigate>DRF</flux:breadcrumbs.item>
            <flux:breadcrumbs.item>Importer un suivi</flux:breadcrumbs.item>
        </flux:breadcrumbs>
        <flux:heading size="xl" level="1">Importer un suivi des DRF</flux:heading>
        <flux:text class="mt-1">
            Fichier Excel de suivi (PTBA projet avec les colonnes « Montant Engagé », « Montant en DRF2à6 », « DRF7 »…), importé dans l'{{ $this->exercice->label }}.
            Le PTBA de l'exercice doit avoir été importé auparavant. Les DRF déjà présentes dans SIGPRO ne sont pas modifiées : un suivi plus récent n'ajoute que les nouvelles.
        </flux:text>
    </div>

    @if ($result)
        <flux:callout icon="check-circle" color="green" heading="Import terminé">
            <flux:callout.text>
                {{ $result['drfs'] }} DRF créée(s), {{ $result['payments'] }} paiement(s) pour {{ $fmt($result['amount']) }} FCFA ;
                {{ $result['engagements_created'] }} engagement(s) créé(s), {{ $result['engagements_updated'] }} mis à jour.
            </flux:callout.text>
            <x-slot name="actions">
                <flux:button size="sm" :href="route('finance.drf')" wire:navigate>Voir les DRF</flux:button>
                <flux:button size="sm" variant="ghost" :href="route('finance.index')" wire:navigate>Suivi financier</flux:button>
            </x-slot>
        </flux:callout>
    @endif

    @if (! $path)
        <flux:card class="max-w-2xl">
            <form wire:submit="analyze" class="space-y-4">
                <flux:input type="file" wire:model="file" label="Fichier de suivi (.xlsx)" accept=".xlsx" description="20 Mo maximum. Rien n'est enregistré avant votre validation." />
                <div wire:loading wire:target="file" class="text-sm text-zinc-500">Téléversement…</div>
                <div class="flex items-center justify-end gap-3">
                    <span wire:loading wire:target="analyze" class="text-sm text-zinc-500">Analyse du fichier…</span>
                    <flux:button type="submit" variant="primary" icon="magnifying-glass" wire:loading.attr="disabled">Analyser</flux:button>
                </div>
            </form>
        </flux:card>
    @else
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <flux:card>
                <flux:subheading>Fichier</flux:subheading>
                <div class="mt-1 truncate font-medium" title="{{ $originalName }}">{{ $originalName }}</div>
                <flux:text size="sm">{{ $summary['activities'] ?? 0 }} activités · {{ $summary['entries'] ?? 0 }} lignes d'engagement</flux:text>
            </flux:card>
            <flux:card>
                <flux:subheading>Engagé</flux:subheading>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $fmt($summary['engaged'] ?? 0) }}</div>
                <flux:text size="sm">FCFA</flux:text>
            </flux:card>
            <flux:card>
                <flux:subheading>Payé sur les nouvelles DRF</flux:subheading>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $fmt($summary['new_paid'] ?? 0) }}</div>
                <flux:text size="sm">FCFA · {{ $summary['payments'] ?? 0 }} paiements, {{ $summary['drfs'] ?? 0 }} DRF</flux:text>
            </flux:card>
            <flux:card>
                <flux:subheading>Contrôles</flux:subheading>
                <div class="mt-1 flex items-center gap-3 text-2xl font-semibold tabular-nums">
                    <span @class(['text-red-600' => $errors_count, 'text-prseb-green-600' => ! $errors_count])>{{ $errors_count }}</span>
                    <span class="text-base font-normal text-zinc-500">erreur(s)</span>
                    <span class="text-prseb-orange-500">{{ count($issues) - $errors_count }}</span>
                    <span class="text-base font-normal text-zinc-500">avert.</span>
                </div>
            </flux:card>
        </div>

        <div class="grid gap-6 xl:grid-cols-2">
            <flux:card class="space-y-3">
                <flux:heading>DRF du fichier</flux:heading>
                <flux:text size="sm">Indiquez la date de chaque nouvelle DRF : elle sert de date de soumission et de paiement. Les DRF sont créées « soumises » ; marquez-les remboursées ensuite depuis la page DRF.</flux:text>
                <div class="divide-y divide-zinc-100 text-sm dark:divide-zinc-700">
                    @foreach ($drfs as $drf)
                        <div class="flex flex-wrap items-center gap-3 py-2" wire:key="d-{{ $drf['key'] }}">
                            <span class="w-24 font-medium">{{ $drf['name'] }}</span>
                            <span class="flex-1 tabular-nums">{{ $fmt($drf['total']) }} FCFA</span>
                            @if ($drf['existing_id'])
                                <flux:badge size="sm" color="zinc">Déjà dans SIGPRO</flux:badge>
                            @elseif ($drf['total'] > 0)
                                <flux:input type="date" size="sm" wire:model="dates.{{ $drf['key'] }}" class="max-w-40" aria-label="Date de la {{ $drf['name'] }}" />
                            @else
                                <flux:badge size="sm" color="zinc">Vide</flux:badge>
                            @endif
                        </div>
                        @error('dates.'.$drf['key']) <flux:text size="sm" class="text-red-600">{{ $drf['name'] }} : {{ $message }}</flux:text> @enderror
                    @endforeach
                </div>
            </flux:card>

            <flux:card class="space-y-3">
                <flux:heading>Anomalies</flux:heading>
                @if (! $issues)
                    <flux:text>Aucune anomalie.</flux:text>
                @else
                    <ul class="max-h-[32rem] divide-y divide-zinc-100 overflow-y-auto text-sm dark:divide-zinc-700">
                        @foreach ($issues as $issue)
                            <li class="flex gap-2 py-2">
                                <flux:icon :icon="$issue['level'] === 'error' ? 'x-circle' : 'exclamation-triangle'" variant="mini"
                                    class="mt-0.5 size-4 shrink-0 {{ $issue['level'] === 'error' ? 'text-red-500' : 'text-prseb-orange-500' }}" />
                                <div>
                                    @if ($issue['row'])
                                        <span class="text-xs text-zinc-500">ligne {{ $issue['row'] }}</span><br>
                                    @endif
                                    {{ $issue['message'] }}
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </flux:card>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-3">
            @if ($errors_count)
                <flux:text class="text-red-600">Corrigez les erreurs dans le fichier puis analysez-le de nouveau.</flux:text>
            @endif
            <flux:button variant="ghost" wire:click="cancel">Abandonner</flux:button>
            <flux:button variant="primary" icon="check" wire:click="confirm" :disabled="$errors_count > 0"
                wire:confirm="Importer ce suivi dans l'{{ $this->exercice->label }} ?">Valider l'import</flux:button>
        </div>
    @endif
</div>
