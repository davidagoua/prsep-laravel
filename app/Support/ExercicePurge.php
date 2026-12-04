<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\Exercice;
use App\Models\Report;
use App\Models\Tdr;
use App\Models\User;
use App\Notifications\ReportNotification;
use App\Notifications\TdrNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Suppression de toutes les données d'un exercice : activités du PTBA et budget, TDR, rapports,
 * engagements, paiements, imports, avec leurs fichiers, historiques et notifications.
 *
 * Sont conservés : l'exercice lui-même et ses périodes (on peut réimporter), la hiérarchie du PTBA
 * (pluriannuelle), les référentiels, les directions, les comptes et le parc automobile.
 * Les reports d'engagements avec les autres exercices sont défaits proprement.
 */
class ExercicePurge
{
    /** @return array<string, int> nombre d'éléments par nature, pour la confirmation */
    public function preview(Exercice $exercice): array
    {
        $activities = Activity::where('exercice_id', $exercice->id)->select('id');
        $payments = DB::table('payments')->where(fn ($q) => $q->where('exercice_id', $exercice->id)->orWhereIn('activity_id', $activities));

        return [
            'activities' => (clone $activities)->count(),
            'budget_lines' => DB::table('budget_lines')->where('exercice_id', $exercice->id)->count(),
            'tdrs' => Tdr::whereIn('activity_id', $activities)->count(),
            'reports' => Report::where('exercice_id', $exercice->id)->count(),
            'engagements' => DB::table('engagements')->where(fn ($q) => $q->where('exercice_id', $exercice->id)->orWhereIn('activity_id', $activities))->count(),
            'payments' => (clone $payments)->count(),
            'drfs' => $this->orphanedDrfs((clone $payments)->whereNotNull('drf_id')->distinct()->pluck('drf_id'), $payments)->count(),
            'imports' => DB::table('ptba_imports')->where('exercice_id', $exercice->id)->count(),
        ];
    }

    /** @return array<string, int> */
    public function run(Exercice $exercice, User $by): array
    {
        $counts = $this->preview($exercice);
        $files = collect();

        DB::transaction(function () use ($exercice, &$files) {
            $activityIds = Activity::where('exercice_id', $exercice->id)->pluck('id');
            $tdrIds = Tdr::whereIn('activity_id', $activityIds)->pluck('id');
            $reportIds = Report::where('exercice_id', $exercice->id)->pluck('id');

            $files = $this->files($exercice, $tdrIds, $reportIds);

            $engagements = DB::table('engagements')->where(fn ($q) => $q->where('exercice_id', $exercice->id)->orWhereIn('activity_id', $activityIds));
            $engagementIds = (clone $engagements)->pluck('id');

            // Engagements reportés depuis un exercice antérieur : la part reportée revient à l'engagement d'origine.
            (clone $engagements)->whereNotNull('carried_from_id')->whereNotIn('carried_from_id', $engagementIds)->get(['carried_from_id', 'amount'])
                ->each(fn ($e) => DB::table('engagements')->where('id', $e->carried_from_id)
                    ->update(['carried_amount' => DB::raw('CASE WHEN carried_amount > '.(int) $e->amount.' THEN carried_amount - '.(int) $e->amount.' ELSE 0 END')]));

            // Paiements, puis les DRF qui ne portaient que des paiements de cet exercice.
            $payments = DB::table('payments')->where(fn ($q) => $q->where('exercice_id', $exercice->id)->orWhereIn('activity_id', $activityIds));
            $drfIds = (clone $payments)->whereNotNull('drf_id')->distinct()->pluck('drf_id');
            $orphanedDrfs = $this->orphanedDrfs($drfIds, $payments);
            $payments->delete();
            DB::table('drfs')->whereIn('id', $orphanedDrfs)->delete();

            // Engagements d'un exercice ultérieur reportés depuis celui-ci : ils deviennent des engagements ordinaires.
            DB::table('engagements')->whereIn('carried_from_id', $engagementIds)->update(['carried_from_id' => null]);
            DB::table('engagements')->whereIn('id', $engagementIds)->delete();
            DB::table('budget_lines')->where('exercice_id', $exercice->id)->orWhereIn('activity_id', $activityIds)->delete();

            DB::table('workflow_transitions')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', (new Tdr)->getMorphClass())->whereIn('subject_id', $tdrIds))
                ->orWhere(fn ($q) => $q->where('subject_type', (new Report)->getMorphClass())->whereIn('subject_id', $reportIds)))
                ->delete();
            $this->deleteNotifications($tdrIds, $reportIds);

            // Documents, destinataires et TDR suivent par suppression en cascade.
            DB::table('tdrs')->whereIn('id', $tdrIds)->delete();
            DB::table('reports')->whereIn('id', $reportIds)->delete();
            DB::table('report_obligations')->where('exercice_id', $exercice->id)->delete();
            DB::table('ptba_imports')->where('exercice_id', $exercice->id)->delete();
            DB::table('activities')->whereIn('id', $activityIds)->delete();
        });

        // Fichiers supprimés une fois la base validée : un échec ne laisse pas de données sans leurs fichiers.
        $files->groupBy('disk')->each(fn (Collection $items, string $disk) => Storage::disk($disk)->delete($items->pluck('path')->all()));

        Log::warning('Données d\'exercice supprimées', ['exercice' => $exercice->label, 'par' => $by->email, 'éléments' => $counts]);

        return $counts;
    }

    /** DRF dont tous les paiements font partie de la sélection. */
    private function orphanedDrfs(Collection $drfIds, $payments): Collection
    {
        if ($drfIds->isEmpty()) {
            return collect();
        }
        $selected = (clone $payments)->pluck('id');

        return $drfIds->reject(fn ($id) => DB::table('payments')->where('drf_id', $id)->whereNotIn('id', $selected)->exists())->values();
    }

    /** @return Collection<int, array{disk: string, path: string}> */
    private function files(Exercice $exercice, Collection $tdrIds, Collection $reportIds): Collection
    {
        $documents = DB::table('tdr_documents')->whereIn('tdr_id', $tdrIds)->get(['disk', 'path'])
            ->concat(DB::table('report_documents')->whereIn('report_id', $reportIds)->get(['disk', 'path']))
            ->map(fn ($d) => ['disk' => $d->disk, 'path' => $d->path]);

        $imports = DB::table('ptba_imports')->where('exercice_id', $exercice->id)->get(['id', 'path'])
            ->flatMap(fn ($i) => [['disk' => 'local', 'path' => $i->path], ['disk' => 'local', 'path' => "imports/ptba-{$i->id}.json"]]);

        return $documents->concat($imports)->filter(fn ($f) => $f['path']);
    }

    private function deleteNotifications(Collection $tdrIds, Collection $reportIds): void
    {
        $tdrs = $tdrIds->flip();
        $reports = $reportIds->flip();

        DB::table('notifications')->whereIn('type', [TdrNotification::class, ReportNotification::class])->orderBy('id')
            ->chunk(500, function ($rows) use ($tdrs, $reports) {
                $ids = $rows->filter(function ($row) use ($tdrs, $reports) {
                    $data = json_decode($row->data, true) ?? [];

                    return isset($data['tdr_id'], $tdrs[$data['tdr_id']]) || isset($data['report_id'], $reports[$data['report_id']]);
                })->pluck('id');
                DB::table('notifications')->whereIn('id', $ids)->delete();
            });
    }
}
