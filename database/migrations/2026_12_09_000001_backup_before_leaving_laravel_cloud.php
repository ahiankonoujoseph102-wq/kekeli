<?php

use App\Mail\Emails;
use App\Support\DatabaseBackup;
use Illuminate\Database\Migrations\Migration;

/*
 * Départ de Laravel Cloud (décision du porteur du projet du 30 novembre 2026, Hostinger prévu) : au déploiement de
 * cette version, Kekeli se sauvegarde tout seul (base et fichiers) et envoie la sauvegarde par e-mail aux
 * administrateurs, avant que les applications soient supprimées. Rien n'est jamais bloqué : en cas d'échec, le
 * déploiement continue et l'erreur est notée dans le journal.
 */
return new class extends Migration
{
    /** Hors transaction : l'e-mail part dans la file d'attente et lit l'archive déjà rangée. */
    public $withinTransaction = false;

    public function up(): void
    {
        if (app()->runningUnitTests() || ! app()->environment('production')) {
            return;
        }

        try {
            app(Emails::class)->backup(app(DatabaseBackup::class)->create());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function down(): void
    {
        // Rien à défaire : la sauvegarde reste sur le disque des sauvegardes.
    }
};
