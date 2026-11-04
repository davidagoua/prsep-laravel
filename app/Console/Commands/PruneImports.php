<?php

namespace App\Console\Commands;

use App\Models\PtbaImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Nettoyage des imports du PTBA : les analyses jamais validées sont annulées et leurs fichiers
 * supprimés ; pour les imports terminés, seule l'analyse intermédiaire (JSON) est supprimée,
 * le fichier Excel d'origine reste dans l'historique. Les fichiers de suivi des DRF abandonnés sont supprimés.
 */
class PruneImports extends Command
{
    protected $signature = 'sigpro:purger-imports {--days=2 : Âge minimal, en jours, d\'une analyse abandonnée}';

    protected $description = 'Annule les analyses d\'import abandonnées et supprime les fichiers intermédiaires';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $before = now()->subDays((int) $this->option('days'));

        $abandoned = PtbaImport::where('status', PtbaImport::ANALYSED)->where('updated_at', '<', $before)->get();
        foreach ($abandoned as $import) {
            $disk->delete([$import->path, $import->parsedPath()]);
            $import->update(['status' => PtbaImport::CANCELLED]);
        }

        $finished = PtbaImport::whereIn('status', [PtbaImport::DONE, PtbaImport::FAILED])->where('updated_at', '<', $before)->get();
        $finished->each(fn (PtbaImport $import) => $disk->delete($import->parsedPath()));

        // Suivis des DRF analysés mais jamais validés (l'assistant supprime le fichier à l'import ou à l'abandon).
        $drfFiles = collect($disk->files('imports'))
            ->filter(fn ($file) => str_starts_with(basename($file), 'drf-') && $disk->lastModified($file) < $before->getTimestamp());
        $disk->delete($drfFiles->all());

        $this->info("{$abandoned->count()} analyse(s) abandonnée(s) annulée(s), {$finished->count()} import(s) terminé(s) allégé(s), {$drfFiles->count()} suivi(s) des DRF supprimé(s).");

        return self::SUCCESS;
    }
}
