<?php

namespace App\Support;

use App\Models\ProjectPhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Sauvegarde complète de Kekeli (30 novembre 2026, avant le départ de Laravel Cloud pour Hostinger) : chaque table de
 * la base en JSON (une ligne par enregistrement, lisible par PostgreSQL comme par MySQL), puis tous les fichiers du
 * disque des sauvegardes (photos, documents, versions, base de connaissances). Deux archives ZIP, rangées sur ce disque
 * sous « sauvegardes/ » ; la remise en place (restore()) se fait sur une base neuve, après les migrations.
 *
 * Les colonnes chiffrées (mémoire, passages, jetons, variables secrètes) restent chiffrées : elles ne se relisent
 * qu'avec la même APP_KEY. Aucune clé n'est écrite dans les archives.
 */
class DatabaseBackup
{
    /** Folder of the archives on the disk of the backups. */
    public const FOLDER = 'sauvegardes';

    /** Tables never saved: rebuilt by the migrations, or short-lived (sessions, cache, queue, login codes). */
    public const SKIPPED = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'login_codes'];

    /** Files put in the archive of the files at most (bytes); the others are listed in the manifest. */
    public const FILES_BUDGET = 500 * 1024 * 1024;

    public static function disk(): string
    {
        return ProjectPhoto::disk();
    }

    /**
     * Makes the two archives and stores them. Returns their paths on the disk, their sizes and what they contain.
     *
     * @return array{base: string, base_size: int, files: ?string, files_size: int, tables: array<string, int>, files_count: int, files_skipped: list<string>, date: string}
     */
    public function create(): array
    {
        $stamp = now('Africa/Lome')->format('Y-m-d-His');
        $work = sys_get_temp_dir().'/kekeli-sauvegarde-'.$stamp.'-'.bin2hex(random_bytes(3));
        @mkdir($work, 0700, true);

        try {
            // 1. La base : une table par fichier, un enregistrement JSON par ligne.
            $tables = [];
            $base = new ZipArchive;
            if ($base->open($work.'/base.zip', ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Archive de la base impossible à créer.');
            }
            foreach ($this->tables() as $table) {
                $path = $work.'/'.$table.'.jsonl';
                $handle = fopen($path, 'w');
                $count = 0;
                foreach (DB::table($table)->cursor() as $row) {
                    fwrite($handle, json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
                    $count++;
                }
                fclose($handle);
                $base->addFile($path, 'base/'.$table.'.jsonl');
                $tables[$table] = $count;
            }

            // 2. Les fichiers du disque (sauf les sauvegardes elles-mêmes), dans la limite du budget.
            $storage = Storage::disk(self::disk());
            $filesZip = null;
            $kept = 0;
            $used = 0;
            $skipped = [];
            $all = array_values(array_filter($storage->allFiles(), fn (string $file) => ! str_starts_with($file, self::FOLDER.'/')));
            if ($all !== []) {
                $filesZip = new ZipArchive;
                $filesZip->open($work.'/fichiers.zip', ZipArchive::CREATE);
                foreach ($all as $file) {
                    $size = (int) rescue(fn () => $storage->size($file), 0, report: false);
                    if ($used + $size > self::FILES_BUDGET) {
                        $skipped[] = $file;

                        continue;
                    }
                    $bytes = rescue(fn () => $storage->get($file), null, report: false);
                    if (! is_string($bytes)) {
                        $skipped[] = $file;

                        continue;
                    }
                    $filesZip->addFromString('fichiers/'.$file, $bytes);
                    $used += strlen($bytes);
                    $kept++;
                }
                $filesZip->close();
            }

            $manifest = [
                'application' => 'Kekeli',
                'date' => now('Africa/Lome')->toIso8601String(),
                'base_origine' => DB::connection()->getDriverName(),
                'tables' => $tables,
                'fichiers' => $kept,
                'fichiers_non_inclus' => $skipped,
                'remarque' => 'Remise en place : php artisan migrate puis php artisan kekeli:restaurer <archive de la base> [<archive des fichiers>]. Les colonnes chiffrées se relisent seulement avec la même APP_KEY.',
            ];
            $base->addFromString('manifeste.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $base->close();

            $basePath = self::FOLDER.'/kekeli-base-'.$stamp.'.zip';
            $storage->put($basePath, fopen($work.'/base.zip', 'r'));
            $filesPath = null;
            $filesSize = 0;
            if ($filesZip && is_file($work.'/fichiers.zip')) {
                $filesPath = self::FOLDER.'/kekeli-fichiers-'.$stamp.'.zip';
                $filesSize = (int) filesize($work.'/fichiers.zip');
                $storage->put($filesPath, fopen($work.'/fichiers.zip', 'r'));
            }

            return [
                'base' => $basePath,
                'base_size' => (int) filesize($work.'/base.zip'),
                'files' => $filesPath,
                'files_size' => $filesSize,
                'tables' => $tables,
                'files_count' => $kept,
                'files_skipped' => $skipped,
                'date' => $manifest['date'],
            ];
        } finally {
            foreach (glob($work.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($work);
        }
    }

    /**
     * Puts a backup back into a new database (already migrated) and onto the disk. Tables are filled parents first;
     * existing rows of these tables are replaced.
     *
     * @return array<string, int> rows put back, per table
     */
    public function restore(string $baseZip, ?string $filesZip = null): array
    {
        $zip = new ZipArchive;
        if ($zip->open($baseZip) !== true || $zip->locateName('manifeste.json') === false) {
            throw new RuntimeException('Ce fichier n’est pas une sauvegarde de Kekeli.');
        }
        $saved = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^base/([a-z0-9_]+)\.jsonl$#', $name, $match)) {
                $saved[$match[1]] = $name;
            }
        }
        $present = array_flip($this->tables(withSkipped: true));
        $order = array_values(array_filter($this->orderByParents(array_keys($saved)), fn (string $table) => isset($present[$table])));

        $restored = [];
        // Certaines tables se pointent mutuellement (un message et sa demande à l'agent) : les liens ne sont pas vérifiés
        // pendant la remise en place, puis le sont de nouveau. Les parents passent quand même d'abord.
        $this->checkLinks(false);
        try {
            foreach (array_reverse($order) as $table) {
                DB::table($table)->delete();
            }
            $restored = $this->fill($zip, $saved, $order);
        } finally {
            $this->checkLinks(true);
        }
        $zip->close();

        if ($filesZip !== null) {
            $files = new ZipArchive;
            if ($files->open($filesZip) !== true) {
                throw new RuntimeException('L’archive des fichiers ne s’ouvre pas.');
            }
            $storage = Storage::disk(self::disk());
            for ($i = 0; $i < $files->numFiles; $i++) {
                $name = (string) $files->getNameIndex($i);
                if (str_starts_with($name, 'fichiers/') && ! str_ends_with($name, '/') && ! str_contains($name, '..')) {
                    $storage->put(substr($name, strlen('fichiers/')), (string) $files->getFromIndex($i));
                }
            }
            $files->close();
        }

        return $restored;
    }

    /**
     * @param  array<string, string>  $saved
     * @param  list<string>  $order
     * @return array<string, int>
     */
    private function fill(ZipArchive $zip, array $saved, array $order): array
    {
        $restored = [];
        // Les liens en boucle (vers une table remise plus tard, ou vers la même table) sont d'abord laissés vides, puis
        // remplis une fois toutes les tables remises : aucun lien ne pointe jamais vers une ligne absente.
        $position = array_flip($order);
        $later = [];
        foreach ($order as $table) {
            foreach (rescue(fn () => Schema::getForeignKeys($table), [], report: false) as $key) {
                $parent = (string) $key['foreign_table'];
                if (isset($position[$parent]) && $position[$parent] >= $position[$table] && count($key['columns']) === 1) {
                    $later[$table][] = $key['columns'][0];
                }
            }
        }
        foreach ($order as $table) {
            $stream = $zip->getStream($saved[$table]);
            $columns = array_flip(Schema::getColumnListing($table));
            $batch = [];
            $count = 0;
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    continue;
                }
                $row = array_intersect_key($row, $columns);
                foreach ($later[$table] ?? [] as $column) {
                    if (array_key_exists($column, $row)) {
                        $row[$column] = null;
                    }
                }
                $batch[] = $row;
                if (count($batch) >= 200) {
                    DB::table($table)->insert($batch);
                    $count += count($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                DB::table($table)->insert($batch);
                $count += count($batch);
            }
            fclose($stream);
            $restored[$table] = $count;
            $this->resetSequence($table);
        }

        // Deuxième passage : les liens laissés vides reçoivent leur vraie valeur.
        foreach ($later as $table => $linkColumns) {
            if (! isset($saved[$table]) || ! Schema::hasColumn($table, 'id')) {
                continue;
            }
            $stream = $zip->getStream($saved[$table]);
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (! is_array($row) || ! isset($row['id'])) {
                    continue;
                }
                $values = array_filter(array_intersect_key($row, array_flip($linkColumns)), fn ($value) => $value !== null);
                if ($values !== []) {
                    DB::table($table)->where('id', $row['id'])->update($values);
                }
            }
            fclose($stream);
        }

        return $restored;
    }

    /** Turns the checking of the links between tables off (restore) or back on. */
    private function checkLinks(bool $on): void
    {
        // PostgreSQL : rien à couper (cela demande d'être administrateur de la base, et un refus annulerait la suite) ;
        // le deuxième passage de fill() suffit pour les liens en boucle.
        if (DB::connection()->getDriverName() === 'pgsql') {
            return;
        }
        $on ? Schema::enableForeignKeyConstraints() : Schema::disableForeignKeyConstraints();
    }

    /** @return list<string> */
    private function tables(bool $withSkipped = false): array
    {
        $names = array_map(fn (array $table) => (string) $table['name'], array_filter(Schema::getTables(), function (array $table) {
            $schema = $table['schema'] ?? null;

            return $schema === null || in_array($schema, ['public', 'main', DB::connection()->getDatabaseName()], true);
        }));
        sort($names);

        return array_values(array_filter(array_unique($names), fn (string $name) => $withSkipped || ! in_array($name, self::SKIPPED, true)));
    }

    /**
     * Tables in an order where every table comes after the tables it points to (its parents).
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function orderByParents(array $tables): array
    {
        $parents = [];
        foreach ($tables as $table) {
            $parents[$table] = array_values(array_filter(array_unique(array_map(
                fn (array $key) => (string) $key['foreign_table'],
                rescue(fn () => Schema::getForeignKeys($table), [], report: false)
            )), fn (string $parent) => $parent !== $table && in_array($parent, $tables, true)));
        }
        $ordered = [];
        $visit = function (string $table, array $path = []) use (&$visit, &$ordered, $parents) {
            if (in_array($table, $ordered, true) || in_array($table, $path, true)) {
                return;
            }
            foreach ($parents[$table] ?? [] as $parent) {
                $visit($parent, [...$path, $table]);
            }
            $ordered[] = $table;
        };
        foreach ($tables as $table) {
            $visit($table);
        }

        return $ordered;
    }

    /** PostgreSQL: the counter of an integer « id » continues after the rows put back. */
    private function resetSequence(string $table): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || ! Schema::hasColumn($table, 'id')) {
            return;
        }
        rescue(function () use ($table) {
            $sequence = DB::selectOne('select pg_get_serial_sequence(?, ?) as name', [$table, 'id'])?->name;
            if ($sequence) {
                DB::statement('select setval(?, coalesce((select max(id) from "'.str_replace('"', '', $table).'"), 1))', [$sequence]);
            }
        }, report: false);
    }
}
