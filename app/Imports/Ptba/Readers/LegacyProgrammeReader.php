<?php

namespace App\Imports\Ptba\Readers;

use App\Imports\Ptba\ParsedPtba;
use App\Imports\Ptba\Spreadsheet;
use Illuminate\Support\Str;

/**
 * Format historique du PTBA programme : une feuille par sous-domaine de résultats (ou par structure).
 * La colonne A donne le niveau (Domaine ou Volet, Sous-Domaine ou Sous-Volet, Composante, Action, Activité,
 * Sous-Activité, Tâche) ; les mois d'exécution sont cochés d'un « X » ; les lignes de coût suivent les tâches.
 * Un fichier peut porter plusieurs blocs de coûts (« Détail des coûts 2026 », « … 2027 ») et un chronogramme
 * sur plusieurs années : seuls le bloc et les mois de l'exercice importé sont lus.
 * Les feuilles sans en-tête de PTBA (synthèses, équilibre budgétaire) sont ignorées.
 */
class LegacyProgrammeReader
{
    public function read(string $path, int $year): ParsedPtba
    {
        $parsed = new ParsedPtba('programme', 'legacy_programme');
        $sheets = 0;

        $state = null;
        foreach (Spreadsheet::rows($path) as ['sheet' => $sheet, 'row' => $row, 'cells' => $cells]) {
            if (! $state || $state['sheet'] !== $sheet) {
                $this->reportOrphans($parsed, $state);
                $state = ['sheet' => $sheet, 'map' => null, 'header_row' => null, 'domain' => null, 'subdomain' => null,
                    'component' => null, 'action' => null, 'action_direction' => null, 'activity' => null,
                    'sub_activity' => null, 'task' => null, 'indicators' => false];
            }

            if ($state['map'] === null) {
                if ($this->isHeader($cells)) {
                    $state['map'] = $this->headerMap($cells);
                    $state['header_row'] = $row;
                    $sheets++;
                }

                continue;
            }

            // Sous-en-têtes (Unité, Quantité…, trimestres, mois) juste sous l'en-tête principal.
            if ($row <= $state['header_row'] + 3 && $this->completeHeader($state['map'], $cells)) {
                continue;
            }
            if (! isset($state['map']['final'])) {
                $this->finalizeHeader($state['map'], $year, $parsed);
            }

            $this->readRow($parsed, $state, $sheet, $row, $cells);
        }

        $this->reportOrphans($parsed, $state);
        if ($sheets === 0) {
            $parsed->error(null, null, 'Aucune feuille de PTBA programme reconnue (en-tête « Domaines de résultats / Libellé / CHRONOGRAMME »).');
        }
        $parsed->year ??= $year;
        if ($parsed->year !== $year) {
            $parsed->warning(null, null, "Le chronogramme du fichier porte sur {$parsed->year}, l'exercice choisi est {$year}.");
        }

        return $parsed;
    }

    private function reportOrphans(ParsedPtba $parsed, ?array $state): void
    {
        if ($rows = $state['orphans'] ?? []) {
            $parsed->warning($state['sheet'], $rows[0], count($rows).' ligne(s) chiffrée(s) hors de toute activité (aucune ligne « Activité » au-dessus, lignes '
                .implode(', ', array_slice($rows, 0, 8)).(count($rows) > 8 ? '…' : '').') : non importées. Ajoutez les lignes « Activité » dans le fichier ou saisissez-les dans l\'application.');
        }
    }

    private function isHeader(array $cells): bool
    {
        $norms = array_map(fn ($v) => Spreadsheet::norm($v), $cells);

        return str_starts_with($norms[0] ?? '', 'domaine')
            && collect($norms)->contains(fn ($v) => str_starts_with($v, 'structure responsable') || str_starts_with($v, 'libelle'));
    }

    private function headerMap(array $cells): array
    {
        $map = ['months' => [], 'month_cols' => [], 'totals' => [], 'blocks' => [], 'years' => [], 'sub' => []];
        foreach ($cells as $index => $value) {
            $norm = Spreadsheet::norm($value);
            if (str_starts_with($norm, 'cout total')) {
                $map['totals'][] = $index;

                continue;
            }
            if (str_starts_with($norm, 'detail des couts') && preg_match('/(\d{4})/', $norm, $m)) {
                $map['blocks'][$index] = (int) $m[1];

                continue;
            }
            if (preg_match('/^chronogramme\s*(\d{4})/', $norm, $m)) {
                $map['years'][] = (int) $m[1];

                continue;
            }
            $field = match (true) {
                str_starts_with($norm, 'libelle') => 'label',
                str_starts_with($norm, 'structure responsable') => 'direction',
                str_starts_with($norm, 'localisation') => 'localisation',
                str_starts_with($norm, 'partenaire') => 'partner',
                str_starts_with($norm, "type d'activite") => 'activity_type',
                str_contains($norm, 'en lien') => 'ild_reference',
                str_starts_with($norm, 'source de financement') => 'funding_source',
                str_starts_with($norm, 'reference dppd programme') => 'ddp_programme',
                str_contains($norm, 'nature de dep') => 'ddp_nature',
                str_starts_with($norm, 'reference dppd action') => 'ddp_action',
                str_starts_with($norm, 'reference dppd activite') => 'ddp_activite',
                str_starts_with($norm, 'nature economique') => 'economic_nature',
                str_contains($norm, 'ligne budget') => 'ddp_ligne',
                $norm === 'ppm' => 'ppm_ref',
                default => null,
            };
            if ($field && ! isset($map[$field])) {
                $map[$field] = $index;
            }
        }
        $map['label'] ??= 1;

        return $map;
    }

    /** Complète la carte avec les sous-en-têtes ; renvoie vrai si la ligne en faisait partie. */
    private function completeHeader(array &$map, array $cells): bool
    {
        $found = false;
        foreach ($cells as $index => $value) {
            $norm = Spreadsheet::norm($value);
            $field = match ($norm) {
                'unite' => 'unit',
                'quantite' => 'quantity',
                'duree' => 'duration',
                'frequence' => 'frequency',
                'cout unitaire' => 'unit_cost',
                default => null,
            };
            if ($field) {
                $map['sub'][$field][] = $index;
                $found = true;
            } elseif (str_starts_with($norm, 'cout total')) {
                $map['totals'][] = $index;
                $found = true;
            } elseif (preg_match('/^(\d{4})-q[1-4]$/', $norm, $m)) {
                $map['years'][] = (int) $m[1];
                $found = true;
            } elseif (strlen($norm) <= 9 && ($month = Spreadsheet::month($value)) && ! str_contains($norm, ' ')) {
                $map['month_cols'][$index] = $month;
                $found = true;
            }
        }

        // Une même ligne peut porter les mois et un niveau (« Domaine de Résultat 1 ») : elle est alors aussi lue.
        return $found && ! preg_match('/^(domaine|sous|resultat|composante|action|activit|tache)/', Spreadsheet::norm($cells[0] ?? ''));
    }

    /**
     * Choisit le bloc de coûts et les mois de l'année importée, une fois les en-têtes de la feuille lus.
     * Sans bloc daté (format d'une seule année), les premières colonnes trouvées sont retenues.
     */
    private function finalizeHeader(array &$map, int $year, ParsedPtba $parsed): void
    {
        $blocks = $map['blocks'];
        ksort($blocks);
        $chosen = null;
        $in = fn (int $index) => true;
        if ($blocks !== []) {
            $chosen = in_array($year, $blocks, true) ? $year : max($blocks);
            $start = array_search($chosen, $blocks, true);
            $end = collect(array_keys($blocks))->first(fn ($i) => $i > $start) ?? PHP_INT_MAX;
            $in = fn (int $index) => $index >= $start && $index < $end;
        }

        foreach (['unit', 'quantity', 'duration', 'frequency', 'unit_cost'] as $field) {
            $map[$field] = collect($map['sub'][$field] ?? [])->first($in);
        }
        $map['total'] = collect($map['totals'])->first($in);

        // Mois dans l'ordre des colonnes : l'année change quand le mois revient en arrière (déc. → janv.).
        $first = $map['years'] !== [] ? min($map['years']) : ($chosen ?? $year);
        $target = $chosen ?? $first;
        ksort($map['month_cols']);
        [$current, $previous] = [$first, 0];
        foreach ($map['month_cols'] as $index => $month) {
            if ($month < $previous) {
                $current++;
            }
            $previous = $month;
            if ($current === $target) {
                $map['months'][$index] = $month;
            }
        }

        $parsed->year ??= $target;
        $map['final'] = true;
    }

    private function readRow(ParsedPtba $parsed, array &$s, string $sheet, int $row, array $cells): void
    {
        $head = Spreadsheet::norm($cells[0] ?? '');
        $label = Spreadsheet::text($cells[$s['map']['label'] ?? 1] ?? null);
        $number = preg_match('/(\d+(?:\.\d+)*)/', $head, $m) ? $m[1] : null;
        $sd = $s['subdomain'] ? $parsed->nodes[$s['subdomain']]['code'] : null;

        if (str_starts_with($head, 'sous-total') || str_starts_with($head, 'total')
            || preg_match('/^(sous-)?total/', Spreadsheet::norm($label))) {
            return;
        }
        // Libellé porté par la colonne du niveau (« Volet Transversal : Assurer… »).
        $label ??= trim(Str::after((string) Spreadsheet::text($cells[0] ?? null), ':')) ?: null;

        if (str_starts_with($head, 'domaine') || str_starts_with($head, 'volet')) {
            $s['domain'] = $parsed->node('result_domain', $number ?? 'VT', (string) $label, sheet: $sheet, row: $row);
            $s['subdomain'] = $s['component'] = $s['action'] = $s['activity'] = $s['sub_activity'] = null;

            return;
        }

        if (str_starts_with($head, 'sous-domaine') || str_starts_with($head, 'sous-volet')) {
            if (! $s['domain'] && $number) {
                $s['domain'] = $parsed->node('result_domain', Str::before($number, '.'), 'Domaine '.Str::before($number, '.'), sheet: $sheet, row: $row);
            }
            $code = $number ?? $sheet;
            $declared = $this->declared($cells, $s['map']);
            $existing = $parsed->nodes["result_subdomain:{$code}"] ?? null;
            if ($existing && $existing['sheet'] !== $sheet) {
                if (Spreadsheet::norm($existing['label']) !== Spreadsheet::norm((string) $label)) {
                    // Même numéro sur deux feuilles pour deux sous-domaines différents (« 2.1 » Premiers apprentissages / Évaluation).
                    $code .= '-F'.(preg_match('/^\s*(\d+)/', $sheet, $m) ? $m[1] : count($parsed->nodes));
                } elseif ($declared['declared_total'] !== null) {
                    // Un même sous-domaine réparti sur plusieurs feuilles : les totaux s'additionnent.
                    $declared['declared_total'] += $existing['extra']['declared_total'] ?? 0;
                }
            }
            $s['subdomain'] = $parsed->node('result_subdomain', $code, (string) $label, $s['domain'], $declared, $sheet, $row);
            $s['component'] = $s['action'] = $s['activity'] = $s['sub_activity'] = null;

            return;
        }

        if (str_starts_with($head, 'resultat attendu')) {
            if ($s['subdomain']) {
                $parsed->nodes[$s['subdomain']]['extra']['expected_result'] = trim(Str::after((string) Spreadsheet::text($cells[0]), ':')) ?: null;
                $s['indicators'] = true;
            }

            return;
        }

        if (preg_match('/^composante/', $head)) {
            $s['indicators'] = false;
            $sd = $this->ensureSubdomain($parsed, $s, $sheet, $row);
            $s['component'] = $parsed->node('programme_component', "{$sd}-C".($number ?? '?'), (string) $label, $s['subdomain'], $this->declared($cells, $s['map']), $sheet, $row);
            $s['action'] = $s['activity'] = $s['sub_activity'] = null;

            return;
        }

        if ($s['indicators']) {
            // Lignes d'indicateurs du cadre de résultats : libellé, base, cible.
            $text = Spreadsheet::text($cells[2] ?? null);
            if ($text && $s['subdomain']) {
                $parsed->nodes[$s['subdomain']]['extra']['indicators'][] = [
                    'label' => $text,
                    'baseline' => Spreadsheet::text($cells[3] ?? null),
                    'target' => Spreadsheet::text($cells[4] ?? null),
                ];
            }

            return;
        }

        if (str_starts_with($head, 'action')) {
            if (! $s['component']) {
                $sd = $this->ensureSubdomain($parsed, $s, $sheet, $row);
                $s['component'] = $parsed->node('programme_component', "{$sd}-C0", 'Composante non précisée', $s['subdomain'], sheet: $sheet, row: $row);
                $parsed->warning($sheet, $row, "Action « {$label} » sans composante au-dessus : rattachée à une composante « non précisée », à reclasser.");
            }
            $s['action'] = $parsed->node('programme_action', "{$sd}-A".($number ?? '?'), (string) $label, $s['component'], $this->declared($cells, $s['map']), $sheet, $row);
            $s['action_direction'] = $this->value($cells, $s['map'], 'direction');
            $s['activity'] = $s['sub_activity'] = $s['task'] = null;

            return;
        }

        $isSub = str_starts_with($head, 'sous-activit');
        if ($isSub || str_starts_with($head, 'activit')) {
            if (! $s['action']) {
                $sd = $this->ensureSubdomain($parsed, $s, $sheet, $row);
                $s['component'] ??= $parsed->node('programme_component', "{$sd}-C0", 'Composante non précisée', $s['subdomain'], sheet: $sheet, row: $row);
                $s['action'] = $parsed->node('programme_action', "{$sd}-A0", 'Action non précisée', $s['component'], sheet: $sheet, row: $row);
                $parsed->warning($sheet, $row, "Activité « {$label} » sans action au-dessus : rattachée à une action « non précisée », à reclasser.");
            }
            if (! $label) {
                $parsed->warning($sheet, $row, 'Activité sans libellé : ignorée.');

                return;
            }

            $parentActivity = $isSub ? $s['activity'] : null;
            $key = $parsed->activity([
                'code' => "{$sd}-".($number ?? $row),
                'label' => $label,
                'parent' => $s['action'],
                'parent_activity' => $parentActivity,
                'direction' => $this->value($cells, $s['map'], 'direction') ?? $s['action_direction'],
                'localisation' => $this->value($cells, $s['map'], 'localisation'),
                'partner' => $this->value($cells, $s['map'], 'partner'),
                'activity_type' => $this->value($cells, $s['map'], 'activity_type'),
                'ild_reference' => $this->value($cells, $s['map'], 'ild_reference'),
                'funding_source' => $this->value($cells, $s['map'], 'funding_source'),
                'ddp_programme' => $this->value($cells, $s['map'], 'ddp_programme'),
                'ddp_nature' => $this->value($cells, $s['map'], 'ddp_nature'),
                'ddp_action' => $this->value($cells, $s['map'], 'ddp_action'),
                'ddp_activite' => $this->value($cells, $s['map'], 'ddp_activite'),
                'ddp_ligne' => $this->value($cells, $s['map'], 'ddp_ligne'),
                'ppm_ref' => $this->value($cells, $s['map'], 'ppm_ref'),
                'months' => $this->months($cells, $s['map']),
                'starts_on' => null,
                'ends_on' => null,
            ], $sheet, $row);

            if ($isSub) {
                $s['sub_activity'] = $key;
            } else {
                $s['activity'] = $key;
                $s['sub_activity'] = null;
            }
            $s['task'] = null;

            // Coût détaillé sur la ligne même de l'activité (sous-activité sans tâche) ; des tâches le remplacent.
            if ((Spreadsheet::number($cells[$s['map']['unit_cost'] ?? -1] ?? null) ?? 0) > 0) {
                if ($this->costLine($parsed, $key, $cells, $s['map'], $label, $row)) {
                    $s['own_line'][$key] = $row;
                }
            }

            return;
        }

        $target = $s['sub_activity'] ?? $s['activity'];

        if (str_starts_with($head, 'tache')) {
            $s['task'] = trim(($number ? "Tâche {$number} : " : '').$label);
            if ($target) {
                $this->detailLine($parsed, $s, $target, $cells, $s['task'], $row);
            }

            return;
        }

        // TVA ajoutée sous les tâches : une ligne de coût à part entière.
        if (str_starts_with($head, 'tva') && $target) {
            $this->detailLine($parsed, $s, $target, $cells, (string) Spreadsheet::text($cells[0]), $row);

            return;
        }

        // Ligne de coût rattachée à la tâche précédente (ex. un axe géographique, une TVA).
        if ($head === '' && $target && $label) {
            $this->detailLine($parsed, $s, $target, $cells, $s['task'] ? "{$s['task']} — {$label}" : $label, $row);
        } elseif ($head === '' && $label && (Spreadsheet::number($cells[$s['map']['total'] ?? -1] ?? null) ?? 0) > 0) {
            // Ligne chiffrée sans « Activité » au-dessus : rien à quoi la rattacher.
            $s['orphans'][] = $row;
        }
    }

    /**
     * Ligne de détail sous une activité. Si l'activité portait son propre coût, le détail chiffré le remplace ;
     * des tâches sans montant (TDR, désignation…) le laissent en place.
     */
    private function detailLine(ParsedPtba $parsed, array &$s, string $target, array $cells, string $label, int $row): void
    {
        if (! $this->costLine($parsed, $target, $cells, $s['map'], $label, $row) || ! isset($s['own_line'][$target])) {
            return;
        }
        $own = $s['own_line'][$target];
        unset($s['own_line'][$target]);
        $parsed->activities[$target]['lines'] = array_values(array_filter(
            $parsed->activities[$target]['lines'], fn (array $line) => ($line['row'] ?? null) !== $own,
        ));
    }

    /** Ajoute une ligne de coût ; renvoie faux si la ligne n'a pas de montant pour l'année. */
    private function costLine(ParsedPtba $parsed, string $activity, array $cells, array $map, string $label, int $row): bool
    {
        $unitCost = Spreadsheet::number($cells[$map['unit_cost'] ?? -1] ?? null);
        $declared = Spreadsheet::number($cells[$map['total'] ?? -1] ?? null);
        $total = $declared ?? 0;
        // Étape sans coût (élaboration des TDR, transmission…) ou coût total saisi à zéro pour l'année.
        if ((! $unitCost && $total <= 0) || ($declared !== null && $declared <= 0)) {
            return false;
        }

        $quantity = Spreadsheet::number($cells[$map['quantity'] ?? -1] ?? null);
        $duration = Spreadsheet::number($cells[$map['duration'] ?? -1] ?? null);
        $frequency = Spreadsheet::number($cells[$map['frequency'] ?? -1] ?? null);
        $computed = ($unitCost ?? 0) * ($quantity ?? 0) * ($duration ?: 1) * ($frequency ?: 1);
        if (! $unitCost || ! $quantity) {
            [$unitCost, $quantity, $duration, $frequency] = [$total, 1, 1, 1];
        } elseif ($total > 0 && abs($computed - $total) > max(1, $total * 0.01)) {
            // Colonnes détournées (km, litres…) : le coût total saisi fait foi.
            $parsed->warning($parsed->activities[$activity]['sheet'], $row, 'Quantité × durée × fréquence × coût unitaire ne correspond pas au coût total : le coût total ('.number_format($total, 0, ',', ' ').' FCFA) est retenu.');
            [$unitCost, $quantity, $duration, $frequency] = [$total, 1, 1, 1];
        }

        $parsed->line($activity, [
            'label' => Str::limit($label, 500),
            'unit' => Spreadsheet::text($cells[$map['unit'] ?? -1] ?? null),
            'quantity' => $quantity,
            'frequency' => $frequency ?: 1,
            'duration' => $duration ?: 1,
            'unit_cost' => $unitCost,
            'economic_nature' => Spreadsheet::text($cells[$map['economic_nature'] ?? -1] ?? null),
            'row' => $row,
        ]);

        return true;
    }

    /**
     * Feuille sans lignes Domaine / Sous-domaine : sous-domaine implicite portant le nom de la feuille.
     * Renvoie le code du sous-domaine courant.
     */
    private function ensureSubdomain(ParsedPtba $parsed, array &$s, string $sheet, int $row): string
    {
        if (! $s['subdomain']) {
            $domain = $parsed->node('result_domain', '0', 'Domaine non précisé', sheet: $sheet, row: $row);
            $code = 'F'.(preg_match('/^\s*(\d+)/', $sheet, $m) ? $m[1] : count($parsed->nodes));
            $s['subdomain'] = $parsed->node('result_subdomain', $code, trim(preg_replace('/^\s*\d+\.?\s*/', '', $sheet)), $domain, sheet: $sheet, row: $row);
            $parsed->warning($sheet, $row, "Feuille sans sous-domaine de résultats : ses activités sont rattachées au sous-domaine « {$sheet} », à reclasser.");
        }

        return $parsed->nodes[$s['subdomain']]['code'];
    }

    /** Coût total inscrit dans le fichier pour un niveau, pour contrôle de cohérence. */
    private function declared(array $cells, array $map): array
    {
        return ['declared_total' => isset($map['total']) ? Spreadsheet::number($cells[$map['total']] ?? null) : null];
    }

    private function value(array $cells, array $map, string $field): ?string
    {
        return isset($map[$field]) ? Spreadsheet::text($cells[$map[$field]] ?? null) : null;
    }

    /** @return list<int> */
    private function months(array $cells, array $map): array
    {
        $months = [];
        foreach ($map['months'] as $index => $month) {
            if (Spreadsheet::norm($cells[$index] ?? '') === 'x') {
                $months[] = $month;
            }
        }

        return array_values(array_unique($months));
    }
}
