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

    /** Localité modifiée (nom, rattachement, position) ; null pour un ajout. */
    public ?int $editingId = null;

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

    public function edit(int $id): void
    {
        $this->authorize('editLocalities', $this->activity);
        $locality = $this->localities->firstWhere('id', $id) ?? abort(404);
        $this->resetForm();
        $this->editingId = $locality->id;
        $this->name = $locality->name;
        $this->drena = (string) $locality->drena;
        $this->sous_prefecture = (string) $locality->sous_prefecture;
        $this->latitude = $locality->latitude !== null ? (string) $locality->latitude : '';
        $this->longitude = $locality->longitude !== null ? (string) $locality->longitude : '';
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

        if ($this->editingId) {
            // Localité partagée : la correction vaut pour toutes les activités qui y sont rattachées.
            $locality = $this->localities->firstWhere('id', $this->editingId) ?? abort(404);
            $locality->update($data);
            $this->done("Localité « {$locality->name} » mise à jour.");

            return;
        }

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
        $this->reset('search', 'editingId', 'name', 'drena', 'sous_prefecture', 'latitude', 'longitude');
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
                        <div class="font-medium">
                            @if ($locality->hasCoordinates())
                                <a href="{{ route('map', ['localite' => $locality->id]) }}" wire:navigate class="hover:text-prseb-navy-600 hover:underline dark:hover:text-prseb-navy-300" title="Voir sur la carte">{{ $locality->name }}</a>
                            @else
                                {{ $locality->name }}
                            @endif
                        </div>
                        @if ($locality->place() || $locality->hasCoordinates())
                            <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                {{ $locality->place() }}
                                @if ($locality->hasCoordinates())
                                    {{ $locality->place() ? '·' : '' }}
                                    <span class="tabular-nums">{{ number_format($locality->latitude, 4, '.', '') }}, {{ number_format($locality->longitude, 4, '.', '') }}</span>
                                @endif
                            </div>
                        @endif
                        @if (! $locality->hasCoordinates())
                            <div class="text-xs text-amber-600 dark:text-amber-400">Sans position : absente de la carte.</div>
                        @endif
                    </div>
                    @can('editLocalities', $this->activity)
                        <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="edit({{ $locality->id }})"
                            :title="$locality->hasCoordinates() ? 'Modifier' : 'Placer sur la carte'" :aria-label="'Modifier '.$locality->name" />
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
                    <flux:heading size="lg">{{ $editingId ? 'Modifier la localité' : 'Ajouter une localité d\'exécution' }}</flux:heading>
                    <flux:text class="mt-1">{{ $editingId ? 'La correction s\'applique à toutes les activités rattachées à cette localité.' : 'Choisissez une localité déjà connue ou créez-la.' }}</flux:text>
                </div>

                <div @class(['space-y-2', 'hidden' => $editingId])>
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

                @unless ($editingId)
                    <flux:separator text="ou nouvelle localité" />
                @endunless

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
                    <div x-data="localityPicker($wire)" class="space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <flux:label>Position sur la carte</flux:label>
                            <flux:button size="xs" icon="map-pin" x-on:click="locate()" x-bind:disabled="locating">
                                <span x-text="locating ? 'Localisation…' : 'Ma position actuelle'">Ma position actuelle</span>
                            </flux:button>
                        </div>
                        <div wire:ignore>
                            <div x-ref="map" class="h-56 w-full overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700" role="application" aria-label="Carte : cliquez pour placer la localité"></div>
                        </div>
                        <p x-show="error" x-text="error" class="text-sm text-red-600"></p>
                        <flux:text size="sm">Cliquez sur la carte ou faites glisser le repère. Sans position, la localité n'apparaît pas sur la page Carte.</flux:text>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="latitude" label="Latitude" placeholder="Ex. 7.6899" inputmode="decimal" />
                        <flux:input wire:model="longitude" label="Longitude" placeholder="Ex. -5.0303" inputmode="decimal" />
                    </div>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">Annuler</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary">{{ $editingId ? 'Enregistrer' : 'Créer et ajouter' }}</flux:button>
                    </div>
                </form>
            </div>
        </flux:modal>
    @endcan
</flux:card>
