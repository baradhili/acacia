<?php

namespace App\Console\Commands\Backups;

use App\Services\Backups\ArchiveResolver;
use App\Services\Backups\RestoreTester;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use RuntimeException;

/**
 * Prove a backup restores (Tao head 5): pull the database dump out of
 * an archive, rebuild it into a scratch sqlite database (live data is
 * never touched), run the integrity check and compare row counts
 * against the snapshot taken with that backup. "Would you be
 * comfortable erasing your disk right now?" — this command is how
 * you get to answer yes without finding out the hard way. Sources
 * match backups:restore: an inventoried archive (--disk/--file, with
 * the destination-disk fallback), or a zip anywhere on this
 * filesystem via --path — ad-hoc archives have no snapshot to
 * compare against, so their verdict rests on the integrity check.
 */
class BackupsTestRestore extends Command
{
    protected $signature = 'backups:test-restore
                            {--disk= : Destination disk of the archive to test}
                            {--file= : Archive file name to test (default: newest ok archive)}
                            {--path= : A backup zip anywhere on this filesystem to test}';

    protected $description = 'Restore the newest (or given) backup into a scratch database and verify it';

    public function handle(ArchiveResolver $resolver, RestoreTester $tester): int
    {
        $path = (string) $this->option('path');
        $file = (string) $this->option('file');

        if ($path !== '' && $file !== '') {
            $this->error('Pass either --path or --file, not both.');

            return Command::INVALID;
        }

        $archive = null;
        $zipPath = null;

        if ($path !== '' || $file !== '') {
            try {
                if ($path !== '') {
                    $resolved = $resolver->locatePathOrList($path);

                    if ($resolved['archives'] !== null) {
                        return $this->listPathArchives($resolved['archives']);
                    }

                    $zipPath = $resolved['path'];
                } else {
                    $archive = $resolver->locateDiskFile($this->option('disk'), $file);

                    if ($archive->wasRecentlyCreated) {
                        $this->warn("{$archive->disk}/{$archive->name} was not in the inventory — registered it now with a fresh checksum.");
                    }
                }
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return Command::FAILURE;
            }
        }

        $test = $tester->test($archive, $zipPath);

        $this->line(sprintf(
            '%s on %s (%d ms): %s',
            strtoupper($test->status),
            $zipPath ?? ($archive !== null ? $archive->disk.'/'.$archive->name : $test->disk.'/'.$test->file),
            $test->duration_ms,
            $test->message,
        ));

        return $test->status === 'passed' ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * A `--path` directory: the choices, newest first, and how to
     * pick one — nothing is tested.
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

        $this->line('Re-run with --path=<archive> to test one of them.');

        return Command::INVALID;
    }
}
