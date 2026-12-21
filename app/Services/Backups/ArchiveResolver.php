<?php

namespace App\Services\Backups;

use App\Models\BackupArchive;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Resolve what `backups:restore` and `backups:test-restore` should
 * restore from, so both commands share one truth. Two source modes
 * sit in front of the inventory the commands used to be limited to:
 * a `--path` to any zip on the filesystem (the rescue download, the
 * usb stick, another instance's backups directory — a directory
 * lists the archives under it rather than demanding one be named),
 * and a disk fallback for `--disk/--file` — the disaster-recovery
 * case, where the archive sits on a destination disk but the
 * inventory that would index it was lost with the database it lives
 * in. Disk-fallback hits are registered so the restore leaves the
 * inventory describing what it trusted.
 */
class ArchiveResolver
{
    public function __construct(
        protected ArchiveInventory $inventory,
        protected DiskAccess $diskAccess,
    ) {}

    /**
     * A `--path` value that may name a file or a directory. A file
     * validates into `path`: an existing readable zip within the
     * paths PHP's open_basedir restriction allows, canonicalised to
     * an absolute path. A directory returns `archives` instead — the
     * zips directly under it and under its immediate subdirectories
     * (spatie stores archives under the `{backup name}/` prefix, so a
     * backups disk root holds a folder, not files), newest first —
     * so the command can list the choices rather than demand the
     * operator already know one. Relative paths resolve against the
     * cwd the artisan process runs in. The basedir check is a pure
     * string comparison and runs before any stat, so a blocked path
     * fails with the fix-it message instead of PHP's suppression
     * turning it into a misleading "does not exist".
     *
     * @return array{path: ?string, archives: ?list<array{path: string, bytes: int, modified: int}>}
     */
    public function locatePathOrList(string $path): array
    {
        $absolute = str_starts_with($path, DIRECTORY_SEPARATOR)
            ? $path
            : getcwd().DIRECTORY_SEPARATOR.$path;

        if (! $this->diskAccess->isWithinBasedir($absolute)) {
            throw new RuntimeException(
                "{$absolute} is outside the paths PHP's open_basedir restriction allows ({$this->diskAccess->allowedPaths()}) — move the archive inside the allowed paths or adjust the ini.",
            );
        }

        if (is_file($path)) {
            $real = realpath($path);

            if ($real === false) {
                throw new RuntimeException("Could not resolve {$path} to a real path.");
            }

            if (! is_readable($real)) {
                throw new RuntimeException("{$real} is not readable by the PHP process.");
            }

            return ['path' => $real, 'archives' => null];
        }

        if (is_dir($path)) {
            return ['path' => null, 'archives' => $this->dirArchives($path)];
        }

        throw new RuntimeException("No backup archive or directory exists at {$path}.");
    }

    /**
     * The zips one level under a directory (the directory itself and
     * its immediate children), newest first.
     *
     * @return list<array{path: string, bytes: int, modified: int}>
     */
    protected function dirArchives(string $dir): array
    {
        $dir = rtrim($dir, DIRECTORY_SEPARATOR);
        $found = [];

        foreach ([glob($dir.DIRECTORY_SEPARATOR.'*.zip'), glob($dir.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'*.zip')] as $matches) {
            foreach ($matches ?: [] as $zip) {
                $real = realpath($zip);

                if ($real === false) {
                    continue;
                }

                $found[$real] = ['path' => $real, 'bytes' => (int) filesize($real), 'modified' => (int) filemtime($real)];
            }
        }

        usort($found, fn (array $a, array $b) => $b['modified'] <=> $a['modified']);

        return array_values($found);
    }

    /**
     * An archive for `--disk/--file`: the inventory row when one
     * matches (name or full prefixed path), otherwise the first
     * destination disk actually holding the file — spatie stores
     * archives under the `{backup name}/` prefix, so both the bare
     * file name and the prefixed path are tried, and a hit is
     * registered (checksum recorded) before it is returned. Only
     * destination disks are searched: a row on any other disk would
     * read as `missing` at the next reconcile, which only walks
     * destinations.
     */
    public function locateDiskFile(?string $disk, string $file): BackupArchive
    {
        $archive = BackupArchive::query()
            ->where(fn ($query) => $query->where('name', basename($file))->orWhere('path', $file))
            ->when($disk, fn ($query) => $query->where('disk', $disk))
            ->latest('id')
            ->first();

        if ($archive !== null) {
            return $archive;
        }

        $disks = $this->diskAccess->destinationDisks();

        if ($disk !== null) {
            if (config("filesystems.disks.{$disk}") === null) {
                throw new RuntimeException("Disk {$disk} is not configured in filesystems.disks — check the name.");
            }

            if (! in_array($disk, $disks, true)) {
                throw new RuntimeException(sprintf(
                    'Disk %s is not a backup destination disk (%s) — ad-hoc restores only read destination disks.',
                    $disk,
                    $disks === [] ? 'none configured' : implode(', ', $disks),
                ));
            }

            $disks = [$disk];
        }

        $prefix = (string) config('backup.backup.name');
        $unreachable = [];

        foreach ($disks as $diskName) {
            if (! $this->diskAccess->diskIsReachable($diskName)) {
                $unreachable[] = $diskName;

                continue;
            }

            try {
                $storage = Storage::disk($diskName);

                foreach ([$file, $prefix.'/'.$file] as $candidate) {
                    if ($storage->exists($candidate)) {
                        return $this->inventory->register($diskName, $candidate);
                    }
                }
            } catch (Throwable $e) {
                throw new RuntimeException(sprintf(
                    'Could not search disk %s for the archive: %s',
                    $diskName,
                    (string) Str::limit($e->getMessage(), 200),
                ));
            }
        }

        $message = sprintf(
            'No inventoried archive matches that disk/file combination, and no%s destination disk holds %s or %s.',
            $disk !== null ? '' : ' reachable',
            $file,
            $prefix.'/'.$file,
        );

        if ($unreachable !== []) {
            $message .= ' Skipped (outside open_basedir): '.implode(', ', $unreachable).'.';
        }

        throw new RuntimeException($message);
    }
}
