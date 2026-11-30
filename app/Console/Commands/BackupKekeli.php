<?php

namespace App\Console\Commands;

use App\Mail\Emails;
use App\Support\DatabaseBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Sauvegarde complète de Kekeli : la base (une archive) et les fichiers (une autre), rangées sur le disque des
 * sauvegardes ; avec « --envoyer », l'administrateur la reçoit aussi par e-mail. Les 7 dernières sauvegardes sont gardées.
 */
class BackupKekeli extends Command
{
    protected $signature = 'kekeli:sauvegarder {--envoyer : envoyer la sauvegarde par e-mail aux administrateurs}';

    protected $description = 'Sauvegarde la base de données et les fichiers de Kekeli (archives ZIP).';

    /** Sauvegardes gardées de chaque sorte (base, fichiers). */
    public const KEPT = 7;

    public function handle(DatabaseBackup $backup, Emails $emails): int
    {
        $result = $backup->create();
        $this->info('Base : '.$result['base'].' ('.$result['base_size'].' octets, '.count($result['tables']).' tables, '.array_sum($result['tables']).' enregistrements)');
        $this->info('Fichiers : '.($result['files'] ?? 'aucun').' ('.$result['files_count'].' fichiers'.($result['files_skipped'] !== [] ? ', '.count($result['files_skipped']).' trop lourds non inclus' : '').')');

        if ($this->option('envoyer')) {
            $sent = $emails->backup($result);
            $this->info('E-mail préparé pour '.count($sent).' administrateur(s).');
        }
        self::prune();

        return self::SUCCESS;
    }

    /** Only the last sauvegardes of each kind stay on the disk. */
    public static function prune(): void
    {
        $storage = Storage::disk(DatabaseBackup::disk());
        foreach (['base', 'fichiers'] as $kind) {
            $old = collect($storage->files(DatabaseBackup::FOLDER))
                ->filter(fn (string $file) => str_starts_with(basename($file), 'kekeli-'.$kind.'-'))
                ->sort()->values();
            foreach ($old->slice(0, max(0, $old->count() - self::KEPT)) as $file) {
                $storage->delete($file);
            }
        }
    }
}
