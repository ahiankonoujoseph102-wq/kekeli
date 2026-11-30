<?php

namespace App\Console\Commands;

use App\Support\DatabaseBackup;
use Illuminate\Console\Command;

/**
 * Remet une sauvegarde de Kekeli sur un nouvel hébergement (Hostinger, par exemple) : lancer d'abord
 * « php artisan migrate », puis cette commande avec l'archive de la base (et, si on l'a, celle des fichiers).
 */
class RestoreKekeli extends Command
{
    protected $signature = 'kekeli:restaurer {base : archive ZIP de la base} {fichiers? : archive ZIP des fichiers} {--force : sans question}';

    protected $description = 'Remet une sauvegarde de Kekeli (base et fichiers) sur cet hébergement.';

    public function handle(DatabaseBackup $backup): int
    {
        if (! is_file((string) $this->argument('base'))) {
            $this->error('Archive de la base introuvable : '.$this->argument('base'));

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Les tables de cette base seront remplacées par la sauvegarde. Continuer ?')) {
            return self::FAILURE;
        }
        $restored = $backup->restore((string) $this->argument('base'), $this->argument('fichiers') ? (string) $this->argument('fichiers') : null);
        foreach ($restored as $table => $count) {
            $this->line($table.' : '.$count);
        }
        $this->info('Sauvegarde remise en place : '.array_sum($restored).' enregistrements dans '.count($restored).' tables.');

        return self::SUCCESS;
    }
}
