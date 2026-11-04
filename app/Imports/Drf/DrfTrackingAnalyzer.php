<?php

namespace App\Imports\Drf;

use App\Imports\Ptba\Readers\LegacyProjetReader;
use App\Imports\Ptba\Spreadsheet;
use App\Models\Activity;
use App\Models\Drf;
use App\Models\Engagement;
use App\Models\Exercice;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lecture et contrôle d'un fichier de suivi des DRF : le PTBA projet au format historique,
 * complété des colonnes « Montant Engagé », « Montant en DRF2à6 », « DRF7 »… « DRF18 ».
 *
 * Les activités sont reconnues avec le lecteur du PTBA projet (mêmes clés qu'à l'import du PTBA) ;
 * les lignes « T » sous une activité (contrats du personnel…) donnent chacune un engagement.
 */
class DrfTrackingAnalyzer
{
    private const STRUCTURE = ['c', 's/c', 'v'];

    public function __construct(private readonly LegacyProjetReader $ptbaReader) {}

    public function analyze(string $path, Exercice $exercice): DrfTracking
    {
        $tracking = new DrfTracking;
        $ptba = $this->ptbaReader->read($path, $exercice->year);

        foreach (collect($ptba->issues)->where('level', 'error') as $issue) {
            $tracking->error($issue['row'], $issue['message']);
        }
        $activityAtRow = collect($ptba->activities)->mapWithKeys(fn ($a) => [$a['row'] => $a])->all();

        $this->read($path, $activityAtRow, $tracking);
        if ($tracking->hasErrors()) {
            return $tracking;
        }

        $this->check($tracking);
        $this->match($tracking, $exercice);

        return $tracking;
    }

    /** @param  array<int, array>  $activityAtRow  activités du PTBA, par numéro de ligne */
    private function read(string $path, array $activityAtRow, DrfTracking $tracking): void
    {
        $map = null;
        $current = null;
        $declared = null;
        $rows = [];

        foreach (Spreadsheet::rows($path) as ['sheet' => $sheet, 'row' => $row, 'cells' => $cells]) {
            if ($map === null) {
                $map = $this->headerMap($cells, $sheet, $tracking);

                continue;
            }
            if ($sheet !== $map['sheet']) {
                break;
            }

            $type = Spreadsheet::norm($cells[0] ?? '');
            $label = Spreadsheet::text($cells[$map['label']] ?? null);
            if ($label === null) {
                continue;
            }
            $amounts = $this->amounts($cells, $map);

            if (Str::startsWith(Spreadsheet::norm($label), 'total')) {
                $declared ??= $amounts;

                continue;
            }

            if (isset($activityAtRow[$row])) {
                $current = $activityAtRow[$row];
                $rows[] = ['activity' => $current, 'row' => $row, 'label' => null, 'task' => false] + $amounts;
            } elseif (in_array($type, self::STRUCTURE, true) || str_starts_with($type, 'ild')) {
                $current = null;
            } elseif ($type === 't' && $current) {
                $rows[] = ['activity' => $current, 'row' => $row, 'label' => $label, 'task' => true] + $amounts;
            } elseif ($amounts['engaged'] > 0 || array_sum($amounts['payments']) > 0) {
                $tracking->warning($row, "« {$label} » porte des montants mais n'est pas reconnue comme une activité : ligne ignorée.");
            }
        }

        if ($map === null) {
            $tracking->error(null, 'Ligne d\'en-tête « Composantes /Activités » introuvable.');

            return;
        }
        if (! isset($map['engaged']) || $map['drfs'] === []) {
            $tracking->error(null, 'Ce fichier n\'est pas un suivi des DRF : colonnes « Montant Engagé » et « DRF… » introuvables.');

            return;
        }

        $this->collect($rows, $map, $declared, $tracking);
    }

    private function headerMap(array $cells, string $sheet, DrfTracking $tracking): ?array
    {
        $labelCol = collect($cells)->search(fn ($v) => str_starts_with(Spreadsheet::norm($v), 'composantes /activites'));
        if ($labelCol === false) {
            return null;
        }

        $map = ['sheet' => $sheet, 'label' => $labelCol, 'drfs' => []];
        foreach ($cells as $index => $value) {
            $norm = Spreadsheet::norm($value);
            if (str_starts_with($norm, 'montant engage')) {
                $map['engaged'] = $index;
            } elseif (preg_match('/^(?:montant en )?drf\s*(?:no?\s*)?(\d+)(?:\s*(?:a|-)\s*(\d+))?$/', $norm, $m)) {
                $from = (int) $m[1];
                $to = isset($m[2]) && (int) $m[2] > $from ? (int) $m[2] : null;
                $key = $to ? "{$from}-{$to}" : (string) $from;
                if (isset($map['drfs'][$key])) {
                    $tracking->error(null, "La colonne de la DRF {$key} apparaît deux fois.");
                }
                $map['drfs'][$key] = ['column' => $index, 'number' => $from, 'number_to' => $to];
            }
        }

        foreach ($map['drfs'] as $key => $drf) {
            $tracking->drfs[$key] = [
                'key' => $key,
                'number' => $drf['number'],
                'number_to' => $drf['number_to'],
                'name' => $drf['number_to'] ? "DRF {$drf['number']} à {$drf['number_to']}" : "DRF {$drf['number']}",
                'total' => 0,
                'declared' => null,
                'existing_id' => null,
                'existing_total' => null,
            ];
        }

        return $map;
    }

    /** @return array{engaged: int, payments: array<string, int>} */
    private function amounts(array $cells, array $map): array
    {
        $amount = fn (?int $col) => $col === null ? 0 : (int) round(Spreadsheet::number($cells[$col] ?? null) ?? 0);

        return [
            'engaged' => $amount($map['engaged'] ?? null),
            'payments' => array_filter(array_map(fn ($d) => $amount($d['column']), $map['drfs'])),
        ];
    }

    /** Une entrée par ligne portant des montants ; la ligne d'une activité détaillée en tâches en est le total. */
    private function collect(array $rows, array $map, ?array $declared, DrfTracking $tracking): void
    {
        $withTasks = collect($rows)->where('task', true)
            ->filter(fn ($r) => $r['engaged'] > 0 || $r['payments'] !== [])
            ->pluck('activity.key')->flip();

        $keys = [];
        foreach ($rows as $r) {
            if ($r['engaged'] <= 0 && $r['payments'] === []) {
                continue;
            }
            if (! $r['task'] && isset($withTasks[$r['activity']['key']])) {
                continue;
            }

            $base = $r['task'] ? 'suivi:'.substr(md5(Spreadsheet::norm($r['label'])), 0, 12) : 'suivi:activite';
            $importKey = $base;
            for ($i = 2; isset($keys[$r['activity']['key']][$importKey]); $i++) {
                $importKey = "{$base}#{$i}";
            }
            $keys[$r['activity']['key']][$importKey] = true;

            $tracking->entries[] = [
                'activity' => $r['activity']['key'],
                'activity_label' => $r['activity']['label'],
                'activity_id' => null,
                'row' => $r['row'],
                'label' => $r['label'],
                'import_key' => $importKey,
                'engaged' => $r['engaged'],
                'payments' => $r['payments'],
            ];
        }

        foreach ($tracking->drfs as $key => $drf) {
            $tracking->drfs[$key]['total'] = collect($tracking->entries)->sum(fn ($e) => $e['payments'][$key] ?? 0);
            $tracking->drfs[$key]['declared'] = $declared ? ($declared['payments'][$key] ?? 0) : null;
        }

        if ($declared) {
            $read = collect($tracking->entries)->sum('engaged');
            if (abs($read - $declared['engaged']) > 1) {
                $tracking->warning(null, sprintf('Montant engagé : %s FCFA lus dans le détail, %s FCFA dans la ligne de total.', $this->fcfa($read), $this->fcfa($declared['engaged'])));
            }
            foreach ($tracking->drfs as $drf) {
                if (abs($drf['total'] - $drf['declared']) > 1) {
                    $tracking->warning(null, sprintf('%s : %s FCFA lus dans le détail, %s FCFA dans la ligne de total.', $drf['name'], $this->fcfa($drf['total']), $this->fcfa($drf['declared'])));
                }
            }
        }
    }

    /** Règle de SIGPRO : on ne paie pas plus que ce qui est engagé. */
    private function check(DrfTracking $tracking): void
    {
        foreach ($tracking->entries as $e) {
            $paid = array_sum($e['payments']);
            if ($paid > $e['engaged']) {
                $what = $e['label'] ? "« {$e['label']} » ({$e['activity_label']})" : "« {$e['activity_label']} »";
                $tracking->error($e['row'], sprintf('%s : %s FCFA payés pour %s FCFA engagés. Corrigez le montant engagé ou les paiements.', $what, $this->fcfa($paid), $this->fcfa($e['engaged'])));
            }
        }
    }

    /** Rapprochement avec les activités du PTBA importé et les DRF déjà enregistrées. */
    private function match(DrfTracking $tracking, Exercice $exercice): void
    {
        $ids = Activity::where('exercice_id', $exercice->id)
            ->whereIn('import_key', collect($tracking->entries)->pluck('activity')->unique())
            ->pluck('id', 'import_key');

        if ($tracking->entries !== [] && $ids->isEmpty()) {
            $tracking->error(null, "Aucune activité de ce fichier n'existe dans le PTBA de l'{$exercice->label} : importez d'abord le PTBA (Activités › Importer le PTBA), avec ce fichier ou le PTBA d'origine.");

            return;
        }

        foreach ($tracking->entries as $i => $e) {
            $tracking->entries[$i]['activity_id'] = $ids[$e['activity']] ?? null;
        }
        $missing = collect($tracking->entries)->whereNull('activity_id')->unique('activity');
        foreach ($missing as $e) {
            $tracking->error($e['row'], "« {$e['activity_label']} » n'existe pas dans le PTBA de l'{$exercice->label} : réimportez le PTBA à jour.");
        }

        $this->matchDrfs($tracking);
        if (! $tracking->hasErrors()) {
            $this->checkAgainstDatabase($tracking, $exercice);
        }
    }

    private function matchDrfs(DrfTracking $tracking): void
    {
        foreach ($tracking->drfs as $key => $drf) {
            $existing = Drf::where('number', $drf['number'])->where('number_to', $drf['number_to'])->withSum('payments', 'amount')->first();

            if ($existing) {
                $tracking->drfs[$key]['existing_id'] = $existing->id;
                $tracking->drfs[$key]['existing_total'] = (int) $existing->payments_sum_amount;
                if (abs((int) $existing->payments_sum_amount - $drf['total']) > 1) {
                    $tracking->warning(null, sprintf('%s déjà enregistrée dans SIGPRO (%s FCFA, %s FCFA dans le fichier) : elle n\'est pas modifiée.', $drf['name'], $this->fcfa((int) $existing->payments_sum_amount), $this->fcfa($drf['total'])));
                }
            } elseif ($drf['total'] > 0 && Drf::numberTaken($drf['number'], $drf['number_to'])) {
                $tracking->error(null, "{$drf['name']} : ce numéro est déjà utilisé par une autre DRF de SIGPRO.");
            }
        }
    }

    /** Un réimport ne peut pas ramener un engagement sous ce qui est déjà payé ou reporté. */
    private function checkAgainstDatabase(DrfTracking $tracking, Exercice $exercice): void
    {
        $new = array_keys($tracking->newDrfs());
        $entries = collect($tracking->entries)->whereNotNull('activity_id');

        $existing = Engagement::whereIn('activity_id', $entries->pluck('activity_id')->unique())
            ->where('exercice_id', $exercice->id)->whereNotNull('import_key')
            ->withSum('payments', 'amount')->get()
            ->keyBy(fn ($e) => $e->activity_id.'|'.$e->import_key);

        foreach ($entries as $e) {
            $current = $existing[$e['activity_id'].'|'.$e['import_key']] ?? null;
            $newPaid = array_sum(array_intersect_key($e['payments'], array_flip($new)));
            $used = $current ? (int) $current->payments_sum_amount + $current->carried_amount : 0;
            if ($used + $newPaid > $e['engaged']) {
                $tracking->error($e['row'], sprintf('« %s » : %s FCFA engagés, mais %s FCFA déjà payés ou reportés dans SIGPRO et %s FCFA de nouvelles DRF.', $e['label'] ?? $e['activity_label'], $this->fcfa($e['engaged']), $this->fcfa($used), $this->fcfa($newPaid)));
            }
        }

        // Au niveau de l'activité, en comptant aussi les engagements et paiements saisis à la main.
        foreach ($entries->groupBy('activity_id') as $activityId => $group) {
            $manualEngaged = (int) Engagement::where('activity_id', $activityId)->where('exercice_id', $exercice->id)->whereNull('import_key')->sum(DB::raw('amount - carried_amount'));
            $replaced = $existing->filter(fn ($e) => $e->activity_id === $activityId)->sum(fn ($e) => $e->carried_amount);
            $engaged = $manualEngaged + $group->sum('engaged') - $replaced;
            $paid = (int) Payment::where('activity_id', $activityId)->where('exercice_id', $exercice->id)->sum('amount')
                + $group->sum(fn ($e) => array_sum(array_intersect_key($e['payments'], array_flip($new))));
            if ($paid > $engaged) {
                $first = $group->first();
                $tracking->error($first['row'], sprintf('« %s » : les paiements (%s FCFA) dépasseraient les engagements de l\'activité (%s FCFA).', $first['activity_label'], $this->fcfa($paid), $this->fcfa($engaged)));
            }
        }
    }

    private function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ');
    }
}
