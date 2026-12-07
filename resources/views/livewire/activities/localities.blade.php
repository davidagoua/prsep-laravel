<?php

use App\Models\Activity;
use App\Models\Locality;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component {
    #[Locked]
    public int $activityId;

    public string $search = '';

    // Nouvelle localité
    public string $name = '';
    public string $drena = '';
    public string $sous_prefecture = '';
    public $latitude = '';
    public $longitude = '';

    #[Computed]
    public function activity(): Activity
    {
        return Activity::with('exercice')->findOrFail($this->activityId);
    }

    #[Computed]
    public function localities()
    {
        return $this->activity->localities()->get();
    }

    /** Localités existantes correspondant à la recherche, hors celles déjà rattachées. */
    #[Computed]
    public function results()
    {
        if (mb_strlen(trim($this->search)) < 2) {
            return collect();
        }

        return Locality::search($this->search)
            ->whereNotIn('id', $this->localities->modelKeys())
            ->orderBy('name')->limit(10)->get();
    }

    /** DRENA déjà saisies, proposées à la création. */
    #[Computed]
    public function drenas()
    {
        return Locality::whereNotNull('drena')->distinct()->orderBy('drena')->pluck('drena');
    }

    public function open(): void
    {
        $this->authorize('editLocalities', $this->activity);
        $this->resetForm();
        Flux::modal('activity-locality')->show();
    }

    public function attach(int $id): void
    {
        $this->authorize('editLocalities', $this->activity);
        $locality = Locality::findOrFail($id);
        $this->activity->localities()->syncWithoutDetaching([$locality->id => ['added_by' => auth()->id()]]);

        $this->done("Localité « {$locality->name} » ajoutée.");
    }

    public function create(): void
    {
        $this->authorize('editLocalities', $this->activity);
        $data = $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'drena' => ['nullable', 'string', 'max:150'],
            'sous_prefecture' => ['nullable', 'string', 'max:150'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ], attributes: ['name' => 'nom', 'sous_prefecture' => 'sous-préfecture']);

        $data = array_map(fn ($v) => is_string($v) ? (trim(preg_replace('/\s+/', ' ', $v)) ?: null) : $v, $data);

        // Une localité déjà connue (même nom, DRENA et sous-préfecture) est réutilisée.
        $locality = Locality::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])
            ->where(fn ($q) => $data['drena'] ? $q->whereRaw('lower(drena) = ?', [mb_strtolower($data['drena'])]) : $q->whereNull('drena'))
            ->where(fn ($q) => $data['sous_prefecture'] ? $q->whereRaw('lower(sous_prefecture) = ?', [mb_strtolower($data['sous_prefecture'])]) : $q->whereNull('sous_prefecture'))
            ->first();
        if ($locality) {
            if (! $locality->hasCoordinates() && $data['latitude'] !== null) {
                $locality->update(['latitude' => $data['latitude'], 'longitude' => $data['longitude']]);
            }
        } else {
            $locality = Locality::create($data);
        }

        $this->activity->localities()->syncWithoutDetaching([$locality->id => ['added_by' => auth()->id()]]);
        $this->done("Localité « {$locality->name} » ajoutée.");
    }

    public function detach(int $id): void
    {
        $this->authorize('editLocalities', $this->activity);
        $this->activity->localities()->detach($id);
        unset($this->localities);
        Flux::toast('Localité retirée de l\'activité.', variant: 'success');
    }

    private function done(string $message): void
    {
        Flux::modal('activity-locality')->close();
        Flux::toast($message, variant: 'success');
        $this->resetForm();
        unset($this->localities, $this->drenas);
    }

    private function resetForm(): void
    {
        $this->reset('search', 'name', 'drena', 'sous_prefecture', 'latitude', 'longitude');
        $this->resetValidation();
    }
}; ?>

<flux:card class="space-y-3">
    <div class="flex items-center justify-between gap-2">
        <flux:heading class="flex items-center gap-2"><flux:icon.map-pin class="size-5 text-zinc-400" /> Localités d'exécution</flux:heading>
        @can('editLocalities', $this->activity)
            <flux:button size="sm" icon="plus" wire:click="open">Ajouter</flux:button>
        @endcan
    </div>

    @if ($this->localities->isEmpty())
        <flux:text size="sm">Aucune localité renseignée.</flux:text>
    @else
        <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-700">
            @foreach ($this->localities as $locality)
                <li wire:key="loc-{{ $locality->id }}" class="flex items-start gap-2 py-2">
                    <div class="min-w-0 flex-1">
                        <div class="font-medium">{{ $locality->name }}</div>
                        @if ($locality->place() || $locality->hasCoordinates())
                            <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                {{ $locality->place() }}
                                @if ($locality->hasCoordinates())
                                    {{ $locality->place() ? '·' : '' }}
                                    <a href="https://www.openstreetmap.org/?mlat={{ $locality->latitude }}&mlon={{ $locality->longitude }}#map=13/{{ $locality->latitude }}/{{ $locality->longitude }}"
                                        target="_blank" rel="noopener" class="text-prseb-navy-600 hover:underline dark:text-prseb-navy-300">{{ number_format($locality->latitude, 4, '.', '') }}, {{ number_format($locality->longitude, 4, '.', '') }}</a>
                                @endif
                            </div>
                        @endif
                    </div>
                    @can('editLocalities', $this->activity)
                        <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="detach({{ $locality->id }})"
                            wire:confirm="Retirer « {{ $locality->name }} » des localités de cette activité ?" :aria-label="'Retirer '.$locality->name" />
                    @endcan
                </li>
            @endforeach
        </ul>
    @endif

    @can('editLocalities', $this->activity)
        <flux:modal name="activity-locality" class="w-full max-w-lg">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">Ajouter une localité d'exécution</flux:heading>
                    <flux:text class="mt-1">Choisissez une localité déjà connue ou créez-la.</flux:text>
                </div>

                <div class="space-y-2">
                    <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" placeholder="Rechercher par nom, DRENA ou sous-préfecture…" label="Localité existante" />
                    @if ($this->results->isNotEmpty())
                        <ul class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 text-sm dark:divide-zinc-700 dark:border-zinc-700">
                            @foreach ($this->results as $result)
                                <li wire:key="res-{{ $result->id }}" class="flex items-center gap-2 px-3 py-2">
                                    <div class="min-w-0 flex-1">
                                        <div class="font-medium">{{ $result->name }}</div>
                                        <div class="text-xs text-zinc-500">{{ $result->place() }}</div>
                                    </div>
                                    <flux:button size="xs" wire:click="attach({{ $result->id }})">Ajouter</flux:button>
                                </li>
                            @endforeach
                        </ul>
                    @elseif (mb_strlen(trim($search)) >= 2)
                        <flux:text size="sm">Aucune localité trouvée : créez-la ci-dessous.</flux:text>
                    @endif
                </div>

                <flux:separator text="ou nouvelle localité" />

                <form wire:submit="create" class="space-y-4">
                    <flux:input wire:model="name" label="Nom" placeholder="Ex. Bouaké" required />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="drena" label="DRENA" list="sigpro-drenas" placeholder="Facultatif" />
                        <flux:input wire:model="sous_prefecture" label="Sous-préfecture" placeholder="Facultatif" />
                    </div>
                    <datalist id="sigpro-drenas">
                        @foreach ($this->drenas as $value)
                            <option value="{{ $value }}"></option>
                        @endforeach
                    </datalist>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="latitude" label="Latitude" placeholder="Ex. 7.6899" inputmode="decimal" />
                        <flux:input wire:model="longitude" label="Longitude" placeholder="Ex. -5.0303" inputmode="decimal" />
                    </div>
                    <flux:text size="sm">Coordonnées facultatives, en degrés décimaux.</flux:text>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">Annuler</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary">Créer et ajouter</flux:button>
                    </div>
                </form>
            </div>
        </flux:modal>
    @endcan
</flux:card>
