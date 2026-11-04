<?php

use App\Finance\EngagementCarryOver;
use App\Finance\FinanceException;
use App\Models\Exercice;
use App\Support\CurrentExercice;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

/**
 * Report sur l'exercice de travail des engagements non soldés d'un exercice antérieur.
 */
new class extends Component {
    public string $fromId = '';

    public function mount(): void
    {
        $this->authorize('manage-finance');
    }

    #[Computed]
    public function target(): ?Exercice
    {
        return app(CurrentExercice::class)->get();
    }

    #[Computed]
    public function sources()
    {
        return Exercice::where('year', '<', $this->target?->year ?? 0)->orderByDesc('year')->get(['id', 'label', 'year']);
    }

    #[Computed]
    public function preview(): ?array
    {
        $from = $this->fromId ? $this->sources->firstWhere('id', (int) $this->fromId) : null;

        return $from ? app(EngagementCarryOver::class)->preview($from, $this->target) : null;
    }

    public function open(): void
    {
        $this->fromId = (string) ($this->sources->first()?->id ?? '');
        unset($this->preview);
        Flux::modal('carry-over')->show();
    }

    public function updatedFromId(): void
    {
        unset($this->preview);
    }

    public function run(EngagementCarryOver $carryOver): void
    {
        $from = $this->sources->firstWhere('id', (int) $this->fromId);
        abort_unless($from, 404);

        try {
            $result = $carryOver->run($from, $this->target, auth()->user());
        } catch (FinanceException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        Flux::modal('carry-over')->close();
        Flux::toast("{$result['carried']} engagement(s) reporté(s) pour ".number_format($result['amount'], 0, ',', ' ').' FCFA.', variant: 'success');
        $this->dispatch('finance-updated');
        unset($this->preview);
    }
}; ?>

<div>
    <flux:button icon="arrow-uturn-right" wire:click="open" :disabled="$this->sources->isEmpty()">Reporter les engagements</flux:button>

    <flux:modal name="carry-over" class="w-full max-w-2xl">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">Reporter les engagements non soldés</flux:heading>
                <flux:text size="sm" class="mt-1">
                    Le reste à payer de chaque engagement est repris sur l'activité correspondante de l'{{ $this->target?->label }}.
                    Les paiements se font ensuite sur ce nouvel exercice ; l'engagement d'origine en garde la trace.
                </flux:text>
            </div>

            <flux:select wire:model.live="fromId" label="Exercice d'origine">
                @foreach ($this->sources as $source)
                    <flux:select.option :value="$source->id">{{ $source->label }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($p = $this->preview)
                @if ($p['items']->isEmpty())
                    <flux:callout icon="check-circle" color="green">
                        <flux:callout.text>Aucun engagement non soldé à reporter.</flux:callout.text>
                    </flux:callout>
                @else
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:card class="!p-3">
                            <flux:subheading>À reporter</flux:subheading>
                            <div class="text-lg font-semibold tabular-nums">{{ number_format($p['amount'], 0, ',', ' ') }} FCFA</div>
                            <flux:text size="sm">{{ $p['carried'] }} engagement(s)</flux:text>
                        </flux:card>
                        <flux:card @class(['!p-3', 'border-prseb-orange-300' => $p['missing']])>
                            <flux:subheading>Sans activité correspondante</flux:subheading>
                            <div class="text-lg font-semibold tabular-nums">{{ number_format($p['missing_amount'], 0, ',', ' ') }} FCFA</div>
                            <flux:text size="sm">{{ $p['missing'] }} engagement(s), non reportés</flux:text>
                        </flux:card>
                    </div>

                    @if ($p['missing'])
                        <flux:callout icon="exclamation-triangle" color="amber">
                            <flux:callout.text>Ces activités n'existent pas dans le PTBA de l'{{ $this->target?->label }} : importez-le ou créez-les, puis relancez le report.</flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="max-h-72 overflow-y-auto rounded-lg border border-zinc-200 text-sm dark:border-zinc-700">
                        @foreach ($p['items'] as $item)
                            <div class="flex items-center gap-3 border-b border-zinc-100 px-3 py-2 last:border-0 dark:border-zinc-700" wire:key="co-{{ $item['engagement']->id }}">
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate">{{ $item['engagement']->activity->label }}</span>
                                    <span class="text-xs text-zinc-500">{{ $item['engagement']->label ?? $item['engagement']->reference ?? 'Engagement du '.$item['engagement']->engaged_on->format('d/m/Y') }}</span>
                                </span>
                                @unless ($item['target'])
                                    <flux:badge size="sm" color="amber">Activité absente</flux:badge>
                                @endunless
                                <span class="font-medium tabular-nums">{{ number_format($item['remaining'], 0, ',', ' ') }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Annuler</flux:button></flux:modal.close>
                <flux:button variant="primary" wire:click="run" :disabled="! ($this->preview['carried'] ?? 0)"
                    wire:confirm="Reporter ces engagements sur l'{{ $this->target?->label }} ?">Reporter</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
