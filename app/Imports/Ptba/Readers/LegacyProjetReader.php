<?php

namespace App\Imports\Ptba\Readers;

use App\Imports\Ptba\ParsedPtba;
use App\Imports\Ptba\Spreadsheet;
use Illuminate\Support\Str;

/**
 * Format historique du PTBA projet (fichier « PforR ») : la colonne A indique le niveau
 * (C, S/C, ILD n, V pour un volet hors ILD, A activité, T tâche) ; les activités sans type
 * sont les lignes portant un libellé et une catégorie ou un coût. Un bloc de coûts par année.
 *
 * Le fichier de suivi (« Suivi PTB », « Programmation 2027 ») répartit son en-tête sur plusieurs lignes
 * (statut, responsable, dates et mois au-dessus de la ligne « Composantes / Activités ») et porte un statut :
 * les activités abandonnées ne sont pas reprises. Les achevées le sont (paiements et DRF s'y rattachent).
 */
class LegacyProjetReader
{
    public function read(string $path, int $year): ParsedPtba
    {
        $parsed = new ParsedPtba('projet', 'legacy_projet');

        $map = null;
        $component = $subcomponent = $indicator = $activity = null;
        $counters = ['c' => 0, 'sc' => 0, 'v' => 0];
        $withTasks = [];
        $above = [];
        $abandoned = 0;

        foreach (Spreadsheet::rows($path) as ['sheet' => $sheet, 'row' => $row, 'cells' => $cells]) {
            if ($map === null) {
                $map = $this->headerMap($cells, $year, $parsed, $sheet, $row, $above[$sheet] ?? []);
                $above[$sheet][] = $cells;

                continue;
            }
            if ($sheet !== $map['sheet']) {
                break;
            }

            $type = Spreadsheet::norm($cells[0] ?? '');
            if (is_numeric($type)) {
                $type = ''; // calcul ou note laissé dans la colonne du niveau
            }
            $label = Spreadsheet::text($cells[$map['label']] ?? null);
            if ($label === null || Str::startsWith(Spreadsheet::norm($label), 'total')) {
                continue;
            }

            switch (true) {
                case $type === 'c':
                    $counters['c']++;
                    $counters['sc'] = 0;
                    $component = $parsed->node('project_component', 'C'.$counters['c'], $this->stripPrefix($label, 'composante'), null, $this->declared($cells, $map), $sheet, $row);
                    $subcomponent = $indicator = $activity = null;
                    break;

                case $type === 's/c':
                    if (! $component) {
                        $component = $parsed->node('project_component', 'C1', 'Composante', sheet: $sheet, row: $row);
                        $counters['c'] = 1;
                    }
                    $counters['sc']++;
                    $code = 'C'.$counters['c'].'.'.$counters['sc'];
                    $subcomponent = $parsed->node('project_subcomponent', $code, $label, $component, ['sigle' => 'S/C '.$code] + $this->declared($cells, $map), $sheet, $row);
                    $indicator = $activity = null;
                    break;

                case preg_match('/^ild\s*(\d+)/', $type, $m) === 1:
                    if (! $subcomponent) {
                        $parsed->error($sheet, $row, "Indicateur « {$label} » sans sous-composante (ligne S/C manquante au-dessus).");
                        break;
                    }
                    $indicator = $parsed->node('project_indicator', 'ILD '.$m[1], $label, $subcomponent, ['type' => 'ILD'] + $this->declared($cells, $map), $sheet, $row);
                    $activity = null;
                    break;

                case $type === 'v':
                    if (! $subcomponent) {
                        $parsed->error($sheet, $row, "Volet « {$label} » sans sous-composante (ligne S/C manquante au-dessus).");
                        break;
                    }
                    $counters['v']++;
                    $indicator = $parsed->node('project_indicator', 'HI '.$counters['v'], $label, $subcomponent, ['type' => 'HORS_ILD'] + $this->declared($cells, $map), $sheet, $row);
                    $activity = null;
                    break;

                case $type === 't':
                    if ($activity === false) {
                        break; // tâche d'une activité non reprise
                    }
                    if (! $activity) {
                        $parsed->warning($sheet, $row, "Tâche « {$label} » sans activité au-dessus : ignorée.");
                        break;
                    }
                    if (! isset($withTasks[$activity])) {
                        // Les tâches détaillent le coût de l'activité : elles remplacent sa ligne globale.
                        $withTasks[$activity] = true;
                        $parsed->activities[$activity]['lines'] = [];
                    }
                    $this->costLine($parsed, $activity, $cells, $map, $label, $row);
                    break;

                case $type === 'a' || $type === '':
                    if (! $this->looksLikeActivity($cells, $map)) {
                        break; // intertitre sans coût ni catégorie
                    }
                    if (str_starts_with(Spreadsheet::norm($cells[$map['status'] ?? -1] ?? ''), 'abandon')) {
                        $abandoned++;
                        $activity = false;
                        break;
                    }
                    if (! $indicator) {
                        if (! $subcomponent) {
                            $parsed->error($sheet, $row, "Activité « {$label} » placée avant toute sous-composante.");
                            break;
                        }
                        $counters['v']++;
                        $indicator = $parsed->node('project_indicator', 'HI '.$counters['v'], $parsed->nodes[$subcomponent]['label'], $subcomponent, ['type' => 'HORS_ILD'], $sheet, $row);
                        $parsed->warning($sheet, $row, 'Activités directement sous une sous-composante : regroupées dans un indicateur hors ILD.');
                    }

                    $activity = $parsed->activity([
                        'code' => null,
                        'label' => $label,
                        'parent' => $indicator,
                        'parent_activity' => null,
                        'direction' => Spreadsheet::text($cells[$map['direction'] ?? -1] ?? null),
                        'category' => Spreadsheet::text($cells[$map['category'] ?? -1] ?? null),
                        'procurement_method' => Spreadsheet::text($cells[$map['procurement'] ?? -1] ?? null),
                        'ugp' => Spreadsheet::text($cells[$map['ugp'] ?? -1] ?? null),
                        'starts_on' => Spreadsheet::date($cells[$map['starts_on'] ?? -1] ?? null),
                        'ends_on' => Spreadsheet::date($cells[$map['ends_on'] ?? -1] ?? null),
                        'months' => $this->months($cells, $map),
                        'ild_reference' => str_starts_with($parsed->nodes[$indicator]['code'], 'ILD') ? $parsed->nodes[$indicator]['code'] : null,
                    ], $sheet, $row);
                    $this->costLine($parsed, $activity, $cells, $map, null, $row);
                    break;
            }
        }

        if ($map === null) {
            $parsed->error(null, null, 'Ligne d\'en-tête « Composantes / Activités » introuvable.');
        }
        if ($abandoned) {
            $parsed->warning($map['sheet'] ?? null, null, "{$abandoned} activité(s) abandonnée(s) : non reprises.");
        }

        return $parsed;
    }

    /**
     * @param  list<array<int, mixed>>  $above  lignes situées au-dessus, qui complètent l'en-tête
     */
    private function headerMap(array $cells, int $year, ParsedPtba $parsed, string $sheet, int $row, array $above = []): ?array
    {
        $labelCol = collect($cells)->search(fn ($v) => preg_match('#^composantes\s*/\s*activites#', Spreadsheet::norm($v)) === 1);
        if ($labelCol === false) {
            return null;
        }

        $map = ['sheet' => $sheet, 'label' => $labelCol, 'months' => []];
        $years = [];
        $dates = [];
        // La ligne « Composantes / Activités » d'abord : ses colonnes priment sur celles des lignes du dessus.
        foreach ([$cells, ...array_reverse($above)] as $line) {
            foreach ($line as $index => $value) {
                if ($value instanceof \DateTimeInterface) {
                    $dates[$index] = $value;
                }
                $this->mapColumn($map, $years, $index, $value, $line === $cells);
            }
        }

        if ($years === []) {
            $parsed->error($sheet, $row, 'Aucune colonne « Coût total AAAA » trouvée.');

            return $map;
        }

        $chosen = $years[$year] ?? null;
        if ($chosen === null) {
            $chosen = max(array_keys($years));
            $parsed->warning($sheet, $row, "Pas de coûts pour {$year} dans le fichier : les coûts {$chosen} sont utilisés.");
            $year = $chosen;
            $chosen = $years[$chosen];
        }
        $parsed->year = array_search($chosen, $years, true);
        $map['years'] = array_values($years);

        // Bloc d'une année : coût unitaire, quantité, fréquence, puis coût total.
        $map['total'] = $chosen;
        $map['unit_cost'] = $chosen - 3;
        $map['quantity'] = $chosen - 2;
        $map['frequency'] = $chosen - 1;

        // Échéancier daté (« juil. 2026 … déc. 2027 ») : seuls les mois de l'exercice.
        foreach ($dates as $index => $date) {
            if ((int) $date->format('Y') === $parsed->year && $index > $chosen) {
                $map['months'][$index] = (int) $date->format('n');
            }
        }

        return $map;
    }

    /** Reconnaît une colonne d'en-tête ; sur les lignes du dessus, ne remplace pas une colonne déjà trouvée. */
    private function mapColumn(array &$map, array &$years, int $index, mixed $value, bool $main): void
    {
        $norm = Spreadsheet::norm($value);
        $set = function (string $field) use (&$map, $index, $main) {
            if ($main || ! isset($map[$field])) {
                $map[$field] = $index;
            }
        };

        match (true) {
            str_starts_with($norm, 'categorie') => $set('category'),
            $norm === 'unite' => $set('unit'),
            str_starts_with($norm, 'responsable') => $set('direction'),
            str_starts_with($norm, 'procedure') => $set('procurement'),
            str_starts_with($norm, 'suivi ugp') => $set('ugp'),
            str_starts_with($norm, 'debut') => $set('starts_on'),
            str_starts_with($norm, 'echeance') => $set('ends_on'),
            str_starts_with($norm, 'montant engage') => $set('engaged'),
            $norm === 'statut' => $set('status'),
            default => null,
        };
        if (preg_match('/^cout total (\d{4})/', $norm, $m)) {
            $years[(int) $m[1]] ??= $index;
        }
        if ($main && ($month = Spreadsheet::month($value)) && strlen($norm) >= 3 && ! str_contains($norm, ' ')) {
            $map['months'][$index] = $month;
        }
    }

    /** Coût total inscrit dans le fichier pour un niveau, pour contrôle de cohérence. */
    private function declared(array $cells, array $map): array
    {
        return ['declared_total' => isset($map['total']) ? Spreadsheet::number($cells[$map['total']] ?? null) : null];
    }

    /**
     * Une activité a une catégorie, un coût sur l'une des années ou un montant engagé (fichier de suivi) :
     * une activité ajoutée en cours d'exécution n'a parfois que son engagement.
     */
    private function looksLikeActivity(array $cells, array $map): bool
    {
        $positive = fn (?int $col) => $col !== null && (Spreadsheet::number($cells[$col] ?? null) ?? 0) > 0;

        return isset($map['category'], $cells[$map['category']])
            || $positive($map['unit_cost'] ?? null)
            || $positive($map['engaged'] ?? null)
            || collect($map['years'] ?? [$map['total'] ?? null])->contains($positive);
    }

    private function costLine(ParsedPtba $parsed, string $activity, array $cells, array $map, ?string $label, int $row): void
    {
        if (! isset($map['total'])) {
            return;
        }

        $unitCost = Spreadsheet::number($cells[$map['unit_cost']] ?? null);
        $quantity = Spreadsheet::number($cells[$map['quantity']] ?? null);
        $frequency = Spreadsheet::number($cells[$map['frequency']] ?? null);
        $declared = Spreadsheet::number($cells[$map['total']] ?? null);
        $total = $declared ?? 0;

        // Coût total saisi à zéro : rien de programmé sur l'année, quel que soit le détail (fréquence 0…).
        if ((! $unitCost && $total <= 0) || ($declared !== null && $declared <= 0)) {
            return;
        }
        $computed = ($unitCost ?? 0) * ($quantity ?? 0) * ($frequency ?: 1);
        if (! $unitCost || ! $quantity) {
            // Seul le total est renseigné : une ligne forfaitaire.
            [$unitCost, $quantity, $frequency] = [$total, 1, 1];
        } elseif ($total > 0 && abs($computed - $total) > max(1, $total * 0.01)) {
            $parsed->warning($parsed->activities[$activity]['sheet'], $row, 'Coût unitaire × quantité × fréquence ne correspond pas au coût total : le coût total ('.number_format($total, 0, ',', ' ').' FCFA) est retenu.');
            [$unitCost, $quantity, $frequency] = [$total, 1, 1];
        }

        $parsed->line($activity, [
            'label' => $label ?? 'Coût '.$parsed->year,
            'unit' => Spreadsheet::text($cells[$map['unit'] ?? -1] ?? null),
            'quantity' => $quantity,
            'frequency' => $frequency ?: 1,
            'duration' => 1,
            'unit_cost' => $unitCost,
            'economic_nature' => null,
            'row' => $row,
        ]);
    }

    /** @return list<int> mois où un montant est échéancé */
    private function months(array $cells, array $map): array
    {
        $months = [];
        foreach ($map['months'] as $index => $month) {
            if ((Spreadsheet::number($cells[$index] ?? null) ?? 0) > 0) {
                $months[] = $month;
            }
        }

        return array_values(array_unique($months));
    }

    private function stripPrefix(string $label, string $prefix): string
    {
        return Str::of($label)->replaceMatches('/^\s*'.$prefix.'\s*:?\s*/iu', '')->squish()->toString() ?: $label;
    }
}
