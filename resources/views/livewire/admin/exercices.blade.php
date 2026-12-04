<?php

use App\Enums\ExerciceStatus;
use App\Livewire\Concerns\AdminOnly;
use App\Models\Exercice;
use App\Support\ExercicePurge;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Exercices')] class extends Component
{
    use AdminOnly;

    public ?int $editingId = null;

    public ?int $year = null;

    public string $label = '';

    public string $starts_on = '';

    public string $ends_on = '';

    public ?int $budget_total = null;

    public ?int $showingPeriodesOf = null;

    public ?int $purgingId = null;

    public string $purge_password = '';

    #[Computed]
    public function exercices()
    {
        return Exercice::query()->withCount('periodes')->orderByDesc('year')->get();
    }

    #[Computed]
    public function periodes()
    {
        return $this->showingPeriodesOf
            ? Exercice::find($this->showingPeriodesOf)?->periodes->groupBy(fn ($p) => $p->type->value)
            : collect();
    }

    public function create(): void
    {
        $this->resetForm();
        $next = (Exercice::max('year') ?? now()->year - 1) + 1;
        $this->fillYear($next);
        Flux::modal('exercice-form')->show();
    }

    public function edit(Exercice $exercice): void
    {
        $this->resetForm();
        $this->editingId = $exercice->id;
        $this->year = $exercice->year;
        $this->label = $exercice->label;
        $this->starts_on = $exercice->starts_on->toDateString();
        $this->ends_on = $exercice->ends_on->toDateString();
        $this->budget_total = $exercice->budget_total ?: null;
        Flux::modal('exercice-form')->show();
    }

    /** Pré-remplit libellé et dates quand l'année change (création uniquement). */
    public function updatedYear($value): void
    {
        if (! $this->editingId && is_numeric($value)) {
            $this->fillYear((int) $value);
        }
    }

    public function save(): void
    {
        $validated = $this->validate([
            'year' => ['required', 'integer', 'between:2000,2100', Rule::unique('exercices', 'year')->ignore($this->editingId)],
            'label' => ['required', 'string', 'max:255'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
            'budget_total' => ['nullable', 'integer', 'min:0'],
        ], attributes: [
            'year' => 'année', 'label' => 'libellé', 'starts_on' => 'date de début',
            'ends_on' => 'date de fin', 'budget_total' => 'budget total',
        ]);
        $validated['budget_total'] = (int) ($validated['budget_total'] ?? 0);

        DB::transaction(function () use ($validated) {
            if ($this->editingId) {
                $exercice = Exercice::findOrFail($this->editingId);
                $datesChanged = $exercice->starts_on->toDateString() !== $validated['starts_on']
                    || $exercice->ends_on->toDateString() !== $validated['ends_on'];
                $exercice->update($validated);

                // Les périodes ne portent encore aucune donnée : on peut les régénérer.
                if ($datesChanged) {
                    $exercice->periodes()->delete();
                }
            } else {
                $exercice = Exercice::create($validated + ['status' => ExerciceStatus::EnPreparation]);
            }

            $exercice->generatePeriodes();
        });

        Flux::modal('exercice-form')->close();
        Flux::toast($this->editingId ? 'Exercice mis à jour.' : 'Exercice créé avec ses périodes.', variant: 'success');
        $this->resetForm();
    }

    public function makeCurrent(Exercice $exercice): void
    {
        if ($exercice->status === ExerciceStatus::Clos) {
            Flux::toast('Un exercice clos ne peut pas devenir l\'exercice en cours.', variant: 'danger');

            return;
        }

        $exercice->makeCurrent();
        if ($exercice->status === ExerciceStatus::EnPreparation) {
            $exercice->update(['status' => ExerciceStatus::Ouvert]);
        }
        Flux::toast("{$exercice->label} est désormais l'exercice en cours.", variant: 'success');
    }

    public function setStatus(Exercice $exercice, string $status): void
    {
        $status = ExerciceStatus::from($status);

        if ($status === ExerciceStatus::Clos && $exercice->is_current) {
            Flux::toast('Désignez d\'abord un autre exercice en cours avant de clore celui-ci.', variant: 'danger');

            return;
        }

        $exercice->update(['status' => $status]);
        Flux::toast("{$exercice->label} : {$status->label()}.", variant: 'success');
    }

    public function showPeriodes(int $id): void
    {
        $this->showingPeriodesOf = $id;
        Flux::modal('exercice-periodes')->show();
    }

    private function fillYear(int $year): void
    {
        $this->year = $year;
        $this->label = "Exercice {$year}";
        $this->starts_on = "{$year}-01-01";
        $this->ends_on = "{$year}-12-31";
    }

    public function confirmPurge(Exercice $exercice): void
    {
        $this->purgingId = $exercice->id;
        $this->purge_password = '';
        $this->resetErrorBag();
        unset($this->purgePreview);
        Flux::modal('exercice-purge')->show();
    }

    /** @return array{exercice: Exercice, counts: array<string, int>}|null */
    #[Computed]
    public function purgePreview(): ?array
    {
        $exercice = $this->purgingId ? Exercice::find($this->purgingId) : null;

        return $exercice ? ['exercice' => $exercice, 'counts' => app(ExercicePurge::class)->preview($exercice)] : null;
    }

    /** Suppression définitive des données de l'exercice, après vérification du mot de passe de l'administrateur. */
    public function purge(ExercicePurge $purge): void
    {
        $key = 'purge-exercice:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['purge_password' => 'Trop de tentatives. Réessayez dans '.RateLimiter::availableIn($key).' secondes.']);
        }
        RateLimiter::hit($key, 300);

        $this->validate(['purge_password' => ['required', 'current_password']], attributes: ['purge_password' => 'mot de passe']);
        RateLimiter::clear($key);

        $exercice = Exercice::findOrFail($this->purgingId);
        $counts = $purge->run($exercice, auth()->user());

        Flux::modal('exercice-purge')->close();
        Flux::toast("Données de l'{$exercice->label} supprimées : {$counts['activities']} activité(s), {$counts['tdrs']} TDR, {$counts['reports']} rapport(s).", variant: 'success');
        $this->reset('purgingId', 'purge_password');
        unset($this->purgePreview);
    }

    private function resetForm(): void
    {
        $this->reset('editingId', 'year', 'label', 'starts_on', 'ends_on', 'budget_total');
        $this->resetValidation();
    }
}; ?>

<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Exercices</flux:heading>
            <flux:text class="mt-1">L'exercice en cours est celui proposé par défaut. Chacun peut consulter un autre exercice depuis le menu.</flux:text>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="create">Nouvel exercice</flux:button>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>Exercice</flux:table.column>
            <flux:table.column>Période</flux:table.column>
            <flux:table.column align="end">Budget (FCFA)</flux:table.column>
            <flux:table.column>Statut</flux:table.column>
            <flux:table.column></flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($this->exercices as $exercice)
                <flux:table.row :key="$exercice->id">
                    <flux:table.cell>
                        <span class="font-medium text-zinc-800 dark:text-white">{{ $exercice->label }}</span>
                        @if ($exercice->is_current)
                            <flux:badge size="sm" color="emerald" class="ms-1">En cours</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell class="whitespace-nowrap">
                        {{ $exercice->starts_on->format('d/m/Y') }} → {{ $exercice->ends_on->format('d/m/Y') }}
                    </flux:table.cell>
                    <flux:table.cell align="end" class="tabular-nums">
                        {{ $exercice->budget_total ? number_format($exercice->budget_total, 0, ',', ' ') : '—' }}
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$exercice->status->color()">{{ $exercice->status->label() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:dropdown align="end">
                            <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="Actions" />
                            <flux:menu>
                                <flux:menu.item icon="pencil-square" wire:click="edit({{ $exercice->id }})">Modifier</flux:menu.item>
                                <flux:menu.item icon="calendar" wire:click="showPeriodes({{ $exercice->id }})">Voir les périodes ({{ $exercice->periodes_count }})</flux:menu.item>
                                @unless ($exercice->is_current || $exercice->status === ExerciceStatus::Clos)
                                    <flux:menu.item icon="star" wire:click="makeCurrent({{ $exercice->id }})">Définir comme exercice en cours</flux:menu.item>
                                @endunless
                                <flux:menu.separator />
                                @if ($exercice->status === ExerciceStatus::Clos)
                                    <flux:menu.item icon="lock-open" wire:click="setStatus({{ $exercice->id }}, 'ouvert')">Rouvrir</flux:menu.item>
                                @else
                                    <flux:menu.item icon="lock-closed" variant="danger"
                                        wire:click="setStatus({{ $exercice->id }}, 'clos')"
                                        wire:confirm="Clore {{ $exercice->label }} ? Les saisies seront bloquées.">Clore l'exercice</flux:menu.item>
                                @endif
                                <flux:menu.item icon="trash" variant="danger" wire:click="confirmPurge({{ $exercice->id }})">Supprimer les données…</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="py-8 text-center">Aucun exercice. Créez le premier pour commencer.</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="exercice-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">{{ $editingId ? 'Modifier l\'exercice' : 'Nouvel exercice' }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model.live.debounce.400ms="year" type="number" label="Année" required />
                <div class="sm:col-span-2">
                    <flux:input wire:model="label" label="Libellé" required />
                </div>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="starts_on" type="date" label="Début" required />
                <flux:input wire:model="ends_on" type="date" label="Fin" required />
            </div>
            <flux:input wire:model="budget_total" type="number" min="0" label="Budget total (FCFA)" description="Facultatif. Sert au calcul du reste à planifier." />

            <flux:text size="sm">Les mois, trimestres et semestres sont générés automatiquement à partir des dates.</flux:text>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Annuler</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Enregistrer</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="exercice-purge" class="w-full max-w-lg">
        @if ($preview = $this->purgePreview)
            @php
                $labels = [
                    'activities' => 'activités du PTBA', 'budget_lines' => 'lignes budgétaires', 'tdrs' => 'TDR (avec documents et historique)',
                    'reports' => 'rapports (avec documents)', 'engagements' => 'engagements', 'payments' => 'paiements',
                    'drfs' => 'DRF ne portant que des paiements de cet exercice', 'imports' => 'imports de PTBA',
                ];
            @endphp
            <form wire:submit="purge" class="space-y-5">
                <div>
                    <flux:heading size="lg">Supprimer les données de l'{{ $preview['exercice']->label }}</flux:heading>
                    <flux:text class="mt-1">Suppression définitive, sans retour possible. L'exercice, ses périodes, la hiérarchie du PTBA, les comptes et le parc sont conservés.</flux:text>
                </div>

                <ul class="space-y-1 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700">
                    @foreach ($labels as $key => $label)
                        <li class="flex justify-between gap-4">
                            <span>{{ ucfirst($label) }}</span>
                            <span class="font-medium tabular-nums">{{ number_format($preview['counts'][$key], 0, ',', ' ') }}</span>
                        </li>
                    @endforeach
                </ul>

                @if ($preview['exercice']->is_current)
                    <flux:callout color="amber" icon="exclamation-triangle" heading="C'est l'exercice en cours : tous les utilisateurs le verront vide." />
                @endif

                <flux:input wire:model="purge_password" type="password" label="Votre mot de passe" description="Pour confirmer, saisissez le mot de passe de votre compte administrateur." autocomplete="current-password" required />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">Annuler</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" icon="trash">Supprimer définitivement</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="exercice-periodes" class="w-full max-w-2xl">
        <flux:heading size="lg">Périodes</flux:heading>
        <div class="mt-4 grid gap-6 sm:grid-cols-2">
            @foreach (['trimestre' => 'Trimestres', 'semestre' => 'Semestres', 'mois' => 'Mois'] as $type => $title)
                @if ($this->periodes->has($type))
                    <div @class(['sm:col-span-2' => $type === 'mois'])>
                        <flux:subheading class="mb-2">{{ $title }}</flux:subheading>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($this->periodes[$type] as $periode)
                                <flux:badge size="sm" :title="$periode->starts_on->format('d/m').' → '.$periode->ends_on->format('d/m')">{{ $periode->label }}</flux:badge>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach
        </div>
    </flux:modal>
</div>
