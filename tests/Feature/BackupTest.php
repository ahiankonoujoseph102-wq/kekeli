<?php

namespace Tests\Feature;

use App\Console\Commands\BackupKekeli;
use App\Mail\KekeliMail;
use App\Models\KnowledgeChunk;
use App\Models\Project;
use App\Models\ProjectPhoto;
use App\Models\User;
use App\Support\DatabaseBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Sauvegarde de Kekeli avant le départ de Laravel Cloud (30 novembre 2026) : la base et les fichiers en archives,
 * envoyées à l'administrateur, et remises en place sur un nouvel hébergement sans rien perdre.
 */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_backup_saves_every_table_and_file_and_is_put_back_identically(): void
    {
        Storage::fake(ProjectPhoto::disk());
        $user = User::factory()->create(['country' => 'TG', 'name' => 'Ama Kodjo']);
        $project = $user->projects()->create(['name' => 'Boutique']);
        $message = $project->messages()->create(['role' => 'user', 'content' => 'Bonjour']);
        $run = $project->agentRuns()->create(['message_id' => $message->id]);
        $message->forceFill(['agent_run_id' => $run->id])->save();
        $space = $user->knowledgeSpaces()->create(['name' => 'Entreprise']);
        $document = $space->documents()->create(['user_id' => $user->id, 'name' => 'tarifs.pdf', 'format' => 'pdf', 'size' => 4, 'path' => 'connaissances/a.pdf', 'hash' => str_repeat('a', 64), 'status' => 'ready']);
        $document->chunks()->create(['knowledge_space_id' => $space->id, 'position' => 0, 'content' => 'Pagne wax : 8 000 FCFA.']);
        Storage::disk(ProjectPhoto::disk())->put('connaissances/a.pdf', '%PDF-essai');

        $backup = app(DatabaseBackup::class)->create();
        Storage::disk(ProjectPhoto::disk())->assertExists($backup['base']);
        $this->assertSame(1, $backup['tables']['users']);
        $this->assertArrayNotHasKey('sessions', $backup['tables']);
        $this->assertArrayNotHasKey('migrations', $backup['tables']);
        $this->assertSame(1, $backup['files_count']);

        // Une nouvelle base vide, comme sur le nouvel hébergement, puis la remise en place.
        $base = tempnam(sys_get_temp_dir(), 'base');
        $files = tempnam(sys_get_temp_dir(), 'fichiers');
        file_put_contents($base, Storage::disk(ProjectPhoto::disk())->get($backup['base']));
        file_put_contents($files, Storage::disk(ProjectPhoto::disk())->get($backup['files']));
        foreach (['knowledge_chunks', 'knowledge_documents', 'knowledge_spaces'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('messages')->update(['agent_run_id' => null]);
        foreach (['agent_runs', 'messages', 'projects', 'users'] as $table) {
            DB::table($table)->delete();
        }
        Storage::disk(ProjectPhoto::disk())->delete('connaissances/a.pdf');

        $this->assertSame(0, Artisan::call('kekeli:restaurer', ['base' => $base, 'fichiers' => $files, '--force' => true]));
        $this->assertSame('Ama Kodjo', User::sole()->name);
        $this->assertSame($run->id, Project::sole()->messages()->sole()->agent_run_id);
        $this->assertSame('Pagne wax : 8 000 FCFA.', KnowledgeChunk::sole()->content, 'le texte chiffré se relit avec la même APP_KEY');
        $this->assertSame('%PDF-essai', Storage::disk(ProjectPhoto::disk())->get('connaissances/a.pdf'));
        // Après la remise en place, un nouvel enregistrement reçoit un numéro libre.
        $this->assertNotNull($user->fresh()->knowledgeSpaces()->sole()->documents()->create(['user_id' => $user->id, 'name' => 'b.pdf', 'format' => 'pdf', 'size' => 1, 'path' => 'b', 'hash' => str_repeat('b', 64)])->id);
        @unlink($base);
        @unlink($files);
    }

    public function test_the_administrator_receives_the_backup_and_only_an_administrator_downloads_it(): void
    {
        Storage::fake(ProjectPhoto::disk());
        Mail::fake();
        $admin = User::factory()->create(['is_admin' => true, 'email' => 'admin@exemple.tg']);
        $client = User::factory()->create();

        $this->assertSame(0, Artisan::call('kekeli:sauvegarder', ['--envoyer' => true]));
        Mail::assertSent(KekeliMail::class, fn (KekeliMail $mail) => $mail->hasTo('admin@exemple.tg') && ($mail->file['mime'] ?? null) === 'application/zip');
        $name = basename(collect(Storage::disk(ProjectPhoto::disk())->files(DatabaseBackup::FOLDER))->first(fn ($f) => str_contains($f, '-base-')));

        $this->actingAs($admin)->get(route('admin.backups.download', ['name' => $name]))->assertOk();
        $this->actingAs($client)->get(route('admin.backups.download', ['name' => $name]))->assertForbidden();
        $this->actingAs($admin)->get('/administration/sauvegardes/..%2F.env')->assertNotFound();
    }

    public function test_only_the_last_seven_backups_are_kept(): void
    {
        Storage::fake(ProjectPhoto::disk());
        foreach (range(1, 9) as $day) {
            Storage::disk(ProjectPhoto::disk())->put(DatabaseBackup::FOLDER.sprintf('/kekeli-base-2026-11-%02d-000000.zip', $day), 'x');
        }
        BackupKekeli::prune();
        $left = Storage::disk(ProjectPhoto::disk())->files(DatabaseBackup::FOLDER);
        $this->assertCount(7, $left);
        $this->assertNotContains(DatabaseBackup::FOLDER.'/kekeli-base-2026-11-01-000000.zip', $left);
    }
}
