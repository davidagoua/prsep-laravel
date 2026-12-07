<?php

use App\Enums\TdrState;
use App\Enums\Volet;
use App\Models\Activity;
use App\Models\Direction;
use App\Models\User;
use App\Support\CurrentExercice;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Activités')] class extends Component {
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $volet = '';

    #[Url]
    public string $direction = '';

    #[Url]
    public string $tdr = '';

    public string $label = '';
    public string $code = '';
    public string $newVolet = 'projet';
    public ?string $newDirection = null;
    public string $starts_on = '';
    public string $ends_on = '';

    /** Sélection pour les actions groupées (administrateur) : identifiants, ou tout le filtre. */
    public array $selected = [];
    public bool $selectAll = false;
    public ?string $targetDirection = null;

    public function updated($property): void
    {
        if (in_array($property, ['search', 'volet', 'direction', 'tdr'], true)) {
            $this->resetPage();
            $this->clearSelection();
        }
        if (str_starts_with($property, 'selected')) {
            $this->selectAll = false;
        }
    }

    #[Computed]
    public function activities()
    {
        return $this->filtered()->with(['direction', 'tdr.currentStep'])->paginate(25);
    }

    /** Activités visibles de l'exercice, filtres appliqués. */
    private function filtered()
    {
        $user = auth()->user();

        return Activity::query()
            ->visibleTo($user)
            ->where('exercice_id', app(CurrentExercice::class)->id())
            ->when($this->search, fn ($q) => $q->where(fn ($q) => $q
                ->whereLike('label', "%{$this->search}%")
                ->orWhereLike('code', "%{$this->search}%")))
            ->when($this->volet, fn ($q) => $q->where('volet', $this->volet))
            ->when($this->direction && $user->seesAllDirections(), fn ($q) => $q->where('direction_id', $this->direction))
            ->when($this->tdr === 'none', fn ($q) => $q->whereDoesntHave('tdrs', fn ($q) => $q->where('state', '!=', TdrState::Abandoned)))
            ->when($this->tdr && $this->tdr !== 'none', fn ($q) => $q->whereHas('tdrs', fn ($q) => $q->where('state', $this->tdr)))
            ->orderBy('code')
            ->orderBy('id');
    }

    /** Identifiants visés par une action groupée. */
    private function targetIds()
    {
        return $this->selectAll
            ? $this->filtered()->pluck('id')
            : $this->filtered()->whereIn('id', array_map('intval', $this->selected))->pluck('id');
    }

    #[Computed]
    public function selectionCount(): int
    {
        return $this->selectAll ? $this->activities->total() : count($this->selected);
    }

    /** Activités sélectionnées dont un TDR est en cours de validation. */
    #[Computed]
    public function selectionInReview(): int
    {
        return Activity::whereIn('id', $this->targetIds())
            ->whereHas('tdrs', fn ($q) => $q->whereIn('state', [TdrState::InReview, TdrState::ChangesRequested]))->count();
    }

    public function selectAllMatching(): void
    {
        $this->authorize('manage-activities');
        $this->selectAll = true;
    }

    public function clearSelection(): void
    {
        $this->reset('selected', 'selectAll');
    }

    public function confirmAssign(): void
    {
        $this->authorize('manage-activities');
        $this->reset('targetDirection');
        $this->resetValidation();
        unset($this->selectionInReview);
        Flux::modal('activities-assign')->show();
    }

    public function assignDirection(): void
    {
        $this->authorize('manage-activities');
        $this->validate(['targetDirection' => ['required', 'exists:directions,id']], attributes: ['targetDirection' => 'direction']);
        $direction = Direction::findOrFail($this->targetDirection);
        $ids = $this->targetIds();

        \Illuminate\Support\Facades\DB::transaction(function () use ($ids, $direction) {
            // Le point focal d'une autre direction n'est plus celui de l'activité.
            Activity::whereIn('id', $ids)
                ->whereNotNull('focal_user_id')
                ->whereNotIn('focal_user_id', User::where('direction_id', $direction->id)->select('id'))
                ->update(['focal_user_id' => null]);
            Activity::whereIn('id', $ids)->update(['direction_id' => $direction->id]);
        });

        \Illuminate\Support\Facades\Log::info('Activités réaffectées', ['direction' => $direction->code, 'activités' => $ids->count(), 'par' => auth()->user()->email]);
        Flux::modal('activities-assign')->close();
        Flux::toast("{$ids->count()} activité(s) assignée(s) à {$direction->code}.", variant: 'success');
        $this->clearSelection();
        unset($this->activities);
    }

    #[Computed]
    public function directions()
    {
        return Direction::active()->orderBy('code')->get(['id', 'code']);
    }

    public function create(): void
    {
        $this->authorize('create', Activity::class);
        $this->reset('label', 'code', 'newVolet', 'newDirection', 'starts_on', 'ends_on');
        $this->resetValidation();
        Flux::modal('activity-form')->show();
    }

    public function save(): void
    {
        $this->authorize('create', Activity::class);
        $user = auth()->user();
        $exercice = app(CurrentExercice::class)->get();

        $validated = $this->validate([
            'label' => ['required', 'string', 'max:1000'],
            'code' => ['nullable', 'string', 'max:50'],
            'newVolet' => ['required', \Illuminate\Validation\Rule::enum(Volet::class)],
            'newDirection' => [$user->isAdmin() ? 'required' : 'nullable', 'nullable', 'exists:directions,id'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ], attributes: ['label' => 'libellé', 'newVolet' => 'volet', 'newDirection' => 'direction', 'starts_on' => 'début', 'ends_on' => 'fin']);

        $activity = Activity::create([
            'label' => $validated['label'],
            'code' => $validated['code'] ?: null,
            'volet' => $validated['newVolet'],
            // Un point focal crée toujours dans sa propre direction.
            'direction_id' => $user->isAdmin() ? $validated['newDirection'] : $user->direction_id,
            'focal_user_id' => $user->isAdmin() ? null : $user->id,
            'exercice_id' => $exercice->id,
            'starts_on' => $validated['starts_on'] ?: null,
            'ends_on' => $validated['ends_on'] ?: null,
        ]);

        Flux::modal('activity-form')->close();
        $this->redirectRoute('activities.show', $activity, navigate: true);
    }
}; ?>

<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Activités</flux:heading>
            <flux:text class="mt-1">
                Activités de l'exercice en cours{{ auth()->user()->seesAllDirections() ? '' : ' pour votre direction' }}.
            </flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('import-ptba')
                <flux:button icon="arrow-up-tray" :href="route('ptba.import')" wire:navigate>Importer le PTBA</flux:button>
            @endcan
            @can('create', App\Models\Activity::class)
                <flux:button variant="primary" icon="plus" wire:click="create">Nouvelle activité</flux:button>
            @endcan
        </div>
    </div>

    <flux:radio.group variant="segmented" size="sm" class="self-start">
        <flux:radio value="liste" label="Liste" checked />
        <flux:radio value="arbre" label="Arborescence" x-on:click="Livewire.navigate('{{ route('activities.tree') }}')" />
    </flux:radio.group>

    <div class="grid gap-3 sm:flex sm:flex-wrap">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" placeholder="Rechercher un code ou un libellé" class="sm:max-w-xs" clearable />
        <flux:select wire:model.live="volet" class="sm:max-w-40">
            <flux:select.option value="">Tous les volets</flux:select.option>
            @foreach (Volet::cases() as $v)
                <flux:select.option :value="$v->value">{{ $v->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        @if (auth()->user()->seesAllDirections())
            <flux:select wire:model.live="direction" class="sm:max-w-48">
                <flux:select.option value="">Toutes les directions</flux:select.option>
                @foreach ($this->directions as $dir)
                    <flux:select.option :value="$dir->id">{{ $dir->code }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
        <flux:select wire:model.live="tdr" class="sm:max-w-48">
            <flux:select.option value="">Tous les TDR</flux:select.option>
            <flux:select.option value="none">Sans TDR</flux:select.option>
            @foreach (TdrState::cases() as $state)
                @continue($state === TdrState::Abandoned)
                <flux:select.option :value="$state->value">{{ $state->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @can('manage-activities')
        @if ($this->selectionCount)
            <div class="flex flex-wrap items-center gap-3 rounded-lg border border-prseb-navy-200 bg-prseb-navy-50 px-4 py-2 text-sm dark:border-prseb-navy-700 dark:bg-prseb-navy-900/40">
                <span class="font-medium">{{ $this->selectionCount }} activité(s) sélectionnée(s)</span>
                @if (! $selectAll && count($selected) >= $this->activities->count() && $this->activities->total() > $this->activities->count())
                    <flux:button size="sm" variant="ghost" wire:click="selectAllMatching">Sélectionner les {{ $this->activities->total() }} activités du filtre</flux:button>
                @endif
                <div class="ms-auto flex gap-2">
                    <flux:button size="sm" variant="primary" icon="building-office-2" wire:click="confirmAssign">Assigner à une direction</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="clearSelection">Désélectionner</flux:button>
                </div>
            </div>
        @endif
    @endcan

    <flux:table :paginate="$this->activities">
        <flux:table.columns>
            @can('manage-activities')
                <flux:table.column class="w-8">
                    <input type="checkbox" aria-label="Sélectionner les activités de la page" class="size-4 accent-[var(--color-prseb-navy-600)]"
                        @checked($selectAll || ($this->activities->isNotEmpty() && count(array_diff($this->activities->pluck('id')->map(fn ($id) => (string) $id)->all(), $selected)) === 0))
                        x-on:change="$wire.set('selected', $event.target.checked ? @js($this->activities->pluck('id')->map(fn ($id) => (string) $id)->values()) : [])" />
                </flux:table.column>
            @endcan
            <flux:table.column>Activité</flux:table.column>
            <flux:table.column>Direction</flux:table.column>
            <flux:table.column class="max-sm:hidden">Période</flux:table.column>
            <flux:table.column>TDR</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($this->activities as $activity)
                <flux:table.row :key="$activity->id">
                    @can('manage-activities')
                        <flux:table.cell>
                            <input type="checkbox" wire:model.live="selected" value="{{ $activity->id }}" class="size-4 accent-[var(--color-prseb-navy-600)]"
                                aria-label="Sélectionner {{ $activity->code ?? $activity->label }}" @if ($selectAll) checked disabled @endif />
                        </flux:table.cell>
                    @endcan
                    <flux:table.cell class="max-w-xl whitespace-normal!">
                        <a href="{{ route('activities.show', $activity) }}" wire:navigate class="group block">
                            <div class="flex items-center gap-2">
                                @if ($activity->code)
                                    <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $activity->code }}</span>
                                @endif
                                <flux:badge size="sm" :color="$activity->volet->color()" variant="outline">{{ $activity->volet->label() }}</flux:badge>
                            </div>
                            <div class="mt-0.5 font-medium text-zinc-800 group-hover:text-prseb-navy-600 group-hover:underline dark:text-white dark:group-hover:text-prseb-navy-300">{{ $activity->label }}</div>
                        </a>
                    </flux:table.cell>
                    <flux:table.cell>{{ $activity->direction?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell class="whitespace-nowrap text-sm max-sm:hidden">
                        @if ($activity->starts_on)
                            {{ $activity->starts_on->translatedFormat('M Y') }} → {{ $activity->ends_on?->translatedFormat('M Y') ?? '…' }}
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell><x-tdr.state :tdr="$activity->tdr" /></flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="py-10 text-center">
                        Aucune activité ne correspond à ces filtres pour cet exercice.
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @can('manage-activities')
        <flux:modal name="activities-assign" class="w-full max-w-md">
            <form wire:submit="assignDirection" class="space-y-5">
                <div>
                    <flux:heading size="lg">Assigner à une direction</flux:heading>
                    <flux:text class="mt-1">{{ $this->selectionCount }} activité(s) passeront sous la direction choisie. Ses points focaux pourront alors les gérer.</flux:text>
                </div>
                <flux:select wire:model="targetDirection" label="Direction" placeholder="Choisir">
                    @foreach ($this->directions as $dir)
                        <flux:select.option :value="$dir->id">{{ $dir->code }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if ($this->selectionInReview)
                    <flux:callout color="amber" icon="exclamation-triangle" :heading="$this->selectionInReview.' activité(s) ont un TDR en cours de validation : le circuit se poursuivra avec la nouvelle direction.'" />
                @endif
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Annuler</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Assigner</flux:button>
                </div>
            </form>
        </flux:modal>
    @endcan

    <flux:modal name="activity-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">Nouvelle activité</flux:heading>
            <flux:text size="sm">Saisie ponctuelle, hors PTBA importé. Pour le PTBA complet, utilisez l'import Excel.</flux:text>
            <flux:textarea wire:model="label" label="Libellé" rows="2" required />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="code" label="Code" placeholder="A1.1.01" />
                <flux:select wire:model="newVolet" label="Volet">
                    @foreach (Volet::cases() as $v)
                        <flux:select.option :value="$v->value">{{ $v->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            @if (auth()->user()->isAdmin())
                <flux:select wire:model="newDirection" label="Direction responsable" placeholder="Choisir">
                    @foreach ($this->directions as $dir)
                        <flux:select.option :value="$dir->id">{{ $dir->code }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="starts_on" type="date" label="Début" />
                <flux:input wire:model="ends_on" type="date" label="Fin" />
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Annuler</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Créer</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
