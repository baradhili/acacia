<?php

namespace App\Console\Commands\Backups;

use App\Models\BackupArchive;
use App\Services\Backups\ArchiveResolver;
use App\Services\Backups\BackupRunner;
use App\Services\Backups\DiskAccess;
use App\Services\Backups\Restorer;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use RuntimeException;

/**
 * The live restore (Tao head 8) — the destructive one. Always takes a
 * fresh pre-restore backup first, then rebuilds the database from the
 * chosen archive (any retained zip = point-in-time choice), with the
 * Restorer's safety copy and rollback beneath it. Guarded: needs an
 * explicit source — --file on a destination disk (falling back to
 * searching the disks when the inventory has no row, the
 * disaster-recovery case) or --path to a zip anywhere on this
 * filesystem — plus --force, and reminds the operator that web and
 * queue processes must be restarted around a sqlite swap. Selective
 * file restores unpack straight from the zip — see the runbook.
 */
class BackupsRestore extends Command
{
    protected $signature = 'backups:restore
                            {--disk= : Destination disk holding the archive}
                            {--file= : The archive zip to restore from}
                            {--path= : A backup zip anywhere on this filesystem (bypasses the inventory)}
                            {--force : Actually restore (without it, the command only explains)}';

    protected $description = 'Restore the database from a backup archive, taking a safety backup first';

    public function handle(ArchiveResolver $resolver, BackupRunner $runner, Restorer $restorer, DiskAccess $diskAccess): int
    {
        $path = (string) $this->option('path');
        $file = (string) $this->option('file');

        if ($path !== '' && $file !== '') {
            $this->error('Pass either --path or --file, not both.');

            return Command::INVALID;
        }

        if ($path === '' && $file === '') {
            $this->explain();

            return Command::INVALID;
        }

        $zipPath = null;
        $archive = null;

        try {
            if ($path !== '') {
                $resolved = $resolver->locatePathOrList($path);

                if ($resolved['archives'] !== null) {
                    return $this->listPathArchives($resolved['archives']);
                }

                $zipPath = $resolved['path'];
            } else {
                $archive = $resolver->locateDiskFile($this->option('disk'), $file);
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return Command::FAILURE;
        }

        $source = $zipPath ?? $archive->disk.'/'.$archive->name;

        if ($archive !== null) {
            if ($archive->status !== BackupArchive::STATUS_OK) {
                $this->error("Refusing to restore from a {$archive->status} archive (run backups:verify to re-check it).");

                return Command::FAILURE;
            }

            if (! $diskAccess->diskIsReachable($archive->disk)) {
                $root = (string) config("filesystems.disks.{$archive->disk}.root");

                $this->error("Disk {$archive->disk}'s root {$root} is outside the paths PHP's open_basedir restriction allows ({$diskAccess->allowedPaths()}) — fix BACKUP_PATH or the ini before restoring.");

                return Command::FAILURE;
            }

            if ($archive->wasRecentlyCreated) {
                $this->warn("{$archive->disk}/{$archive->name} was not in the inventory — registered it now with a fresh checksum, but nothing has verified this archive before.");
            }
        } else {
            $this->warn("{$zipPath} is not inventoried — backups:verify has never checked its checksum.");
        }

        if (! $this->option('force')) {
            $this->warn("Would restore the database from {$source}.");
            $this->line('A pre-restore backup runs first; the Restorer keeps a safety copy and rolls back on failure.');
            $this->line('Restart web and queue processes after a sqlite restore. Re-run with --force to proceed.');

            return Command::SUCCESS;
        }

        if (! $this->confirm("Restore the database from {$source}? The current state is backed up first")) {
            return Command::SUCCESS;
        }

        $this->info('Taking the pre-restore backup...');
        $pre = $runner->run(force: true);

        if ($pre['status'] !== 'ran') {
            $this->error('The pre-restore backup did not succeed ('.$pre['status'].') — aborting without touching live data.');

            return Command::FAILURE;
        }

        try {
            $result = $restorer->restore($archive ?? $zipPath);

            $this->info(sprintf(
                'Database restored from %s (%d tables, %s driver). Safety copy: %s',
                $source,
                $result['tables'],
                $result['driver'],
                $result['safety_copy'],
            ));
            $this->warn('Restart web and queue processes now, then run `php artisan backups:test-restore`.');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Restore failed: '.$e->getMessage());
            $this->line('The pre-restore backup taken above is intact; the Restorer rolled back where it could.');

            return Command::FAILURE;
        }
    }

    protected function explain(): void
    {
        $this->info('Restores the live database from a backup archive.');

        foreach (BackupArchive::query()->orderByDesc('backed_up_at')->limit(10)->get() as $archive) {
            $this->line(sprintf('  %-12s %s  [%s]', $archive->disk, $archive->name, $archive->status));
        }

        $this->line('Usage: php artisan backups:restore --file=<zip> [--disk=backups] --force');
        $this->line('       php artisan backups:restore --path=/anywhere/on/disk.zip --force');
        $this->line('A --path directory lists the archives under it instead of restoring.');
        $this->line('With no inventory row for --file, the destination disks are searched and a found archive is registered.');
        $this->line('For a dry run without touching anything: php artisan backups:test-restore');
    }

    /**
     * A `--path` directory: the choices, newest first, and how to
     * pick one — nothing is restored.
     *
     * @param  list<array{path: string, bytes: int, modified: int}>  $archives
     */
    protected function listPathArchives(array $archives): int
    {
        if ($archives === []) {
            $this->error('That directory holds no backup zips (looked one level deep).');

            return Command::INVALID;
        }

        $this->info('That path is a directory — the backup archives under it, newest first:');

        foreach (array_slice($archives, 0, 10) as $candidate) {
            $this->line(sprintf(
                '  %s  (%s, %s)',
                $candidate['path'],
                Number::fileSize($candidate['bytes']),
                date('Y-m-d H:i', $candidate['modified']),
            ));
        }

        if (count($archives) > 10) {
            $this->line(sprintf('  … and %d more.', count($archives) - 10));
        }

        $this->line('Re-run with --path=<archive> [--force] to restore one of them.');

        return Command::INVALID;
    }
}
