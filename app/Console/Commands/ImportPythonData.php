<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * Copy the data of the earlier Python system into this database.
 * The Python system keeps its data either in a SQLite file or in a MySQL database; both can be read.
 */
class ImportPythonData extends Command
{
    protected $signature = 'tpm:import
        {file? : Path to the old tpm_matrix.db (when the Python system uses SQLite)}
        {--mysql : Read from the MySQL database of the Python system instead (set OLD_DB_HOST, OLD_DB_PORT, OLD_DB_DATABASE, OLD_DB_USERNAME, OLD_DB_PASSWORD)}
        {--fresh : Empty the tables first}';

    protected $description = 'Import people, skills, assessments and training from the Python system (SQLite file or MySQL database)';

    public function handle(): int
    {
        $mysql = (bool) $this->option('mysql');
        try {
            if ($mysql) {
                $from = config('tpm.old_db');
                $old = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $from['host'], $from['port'], $from['database']),
                    (string) $from['username'], (string) $from['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            } else {
                $file = (string) $this->argument('file');
                if (! is_file($file)) {
                    $this->error($file === '' ? 'Give the path of the old tpm_matrix.db, or use --mysql.' : "File not found: $file");

                    return self::FAILURE;
                }
                $old = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            }
        } catch (\PDOException $e) {
            $this->error('The old database could not be opened: '.$e->getMessage());

            return self::FAILURE;
        }
        $has = fn (string $table) => (bool) ($mysql
            ? $old->query('select count(*) from information_schema.tables where table_schema = database() and table_name = '.$old->quote($table))->fetchColumn()
            : $old->query("select count(*) from sqlite_master where type='table' and name=".$old->quote($table))->fetchColumn());
        $q = $mysql ? '`' : '"';
        $tables = [
            ...(require database_path('migrations/2026_12_14_000000_create_tpm_tables.php'))::TABLES,
            ...(require database_path('migrations/2026_12_14_000100_create_excluded_competencies_table.php'))::TABLES,
        ];

        Schema::disableForeignKeyConstraints();
        DB::transaction(function () use ($old, $tables, $has, $q) {
            if ($this->option('fresh')) {
                foreach (array_reverse($tables) as $table) {
                    DB::table($table)->delete();
                }
            }
            foreach ($tables as $table) {
                if (! $has($table)) {
                    $this->line("  $table: not in the old database, skipped");

                    continue;
                }
                $columns = Schema::getColumnListing($table);
                $rows = $old->query("select * from $q$table$q")->fetchAll(PDO::FETCH_ASSOC);
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table($table)->insertOrIgnore(array_map(
                        fn ($row) => array_intersect_key($row, array_flip($columns)), $chunk
                    ));
                }
                $this->line(sprintf('  %-26s %d rows', $table, count($rows)));
            }
        });
        Schema::enableForeignKeyConstraints();
        $this->info('Import finished.');

        return self::SUCCESS;
    }
}
