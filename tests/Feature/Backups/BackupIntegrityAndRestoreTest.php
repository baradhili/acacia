<?php

namespace Tests\Feature\Backups;

use App\Models\BackupArchive;
use App\Models\BackupRestoreTest;
use App\Models\Client;
use App\Models\User;
use App\Services\Backups\ArchiveInventory;
use App\Services\Backups\BackupRunner;
use App\Services\Backups\DiskAccess;
use App\Services\Backups\IntegrityService;
use App\Services\Backups\Restorer;
use App\Services\Backups\RestoreTester;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Config\Config;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Tao heads the engine does not give you for free: archive
 * verification (corrupt + missing detection, head 6), source
 * integrity snapshots with change reports (head 7), the scratch
 * restore test (head 5) and the live restorer's safety-copy/swap/
 * rollback flow (head 8) — plus the encrypted-archive round trip.
 * Destination disks are redirected to temp directories.
 */
class BackupIntegrityAndRestoreTest extends TestCase
{
    use RefreshDatabase;

    protected string $backupPath;

    protected string $publicPath;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);

        $this->backupPath = sys_get_temp_dir().'/erp-backup-verify-'.uniqid();
        $this->publicPath = sys_get_temp_dir().'/erp-public-verify-'.uniqid();
        File::ensureDirectoryExists($this->publicPath);

        // An .env stand-in inside the temp tree: the real one exists on
        // dev machines but a bare CI checkout may not have it. It lives
        // inside the included directory (the real .env sits at the
        // project root, outside the public disk) so it rides along
        // without a second include entry — spatie's verify counts
        // manifest entries against zip entries.
        file_put_contents($this->publicPath.'/.env', "APP_NAME=backup-test\n");

        config([
            'filesystems.disks.backups.root' => $this->backupPath,
            'filesystems.disks.public.root' => $this->publicPath,
            // spatie zips the literal include paths, not the disks, so
            // the redirect has to reach the source list as well.
            'backup.backup.source.files.include' => [$this->publicPath],
            'backup.backup.password' => null,
        ]);

        $this->resetSpatieConfig();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backupPath);
        File::deleteDirectory($this->publicPath);
        File::deleteDirectory(storage_path('app/backup-restore'));

        parent::tearDown();
    }

    protected function runBackup(): BackupArchive
    {
        $result = app(BackupRunner::class)->run(force: true);

        $this->assertSame('ran', $result['status'], $result['error'] ?? '');

        return $result['created'][0];
    }

    /**
     * spatie snapshots config('backup') into a scoped Config instance
     * during boot, so runtime overrides need the binding dropped and
     * re-registered to take effect.
     */
    protected function resetSpatieConfig(): void
    {
        $this->app->forgetInstance(Config::class);
        $this->app->scoped(Config::class, fn () => Config::fromArray(config('backup')));
    }

    protected function zipPath(BackupArchive $archive): string
    {
        $path = Storage::disk($archive->disk)->path($archive->path);
        $this->assertFileExists($path);

        return $path;
    }

    public function test_verify_flags_a_tampered_archive_as_corrupt(): void
    {
        $archive = $this->runBackup();
        $path = $this->zipPath($archive);

        // Flip bytes in the middle of the zip — a silent-rot stand-in.
        $bytes = file_get_contents($path);
        $corrupted = substr($bytes, 0, 200).'X'.substr($bytes, 201);
        file_put_contents($path, $corrupted);

        $counts = app(ArchiveInventory::class)->verify();

        $this->assertSame(1, $counts['corrupt']);
        $this->assertSame(BackupArchive::STATUS_CORRUPT, $archive->refresh()->status);
    }

    public function test_verify_flags_a_deleted_archive_as_missing(): void
    {
        $archive = $this->runBackup();

        unlink($this->zipPath($archive));

        $counts = app(ArchiveInventory::class)->verify();

        $this->assertSame(1, $counts['missing']);
        $this->assertSame(BackupArchive::STATUS_MISSING, $archive->refresh()->status);

        // A copy that comes back (restored volume, reattached disk) is
        // re-hashed and cleared even though its size never changed —
        // recreate it directly; zipPath asserts existence.
        touch(Storage::disk($archive->disk)->path($archive->path));

        app(ArchiveInventory::class)->reconcile();

        $this->assertSame(BackupArchive::STATUS_OK, $archive->refresh()->status);
        $this->assertNotNull($archive->verified_at);
    }

    public function test_integrity_snapshots_report_source_changes(): void
    {
        $integrity = app(IntegrityService::class);

        Storage::disk('public')->put('uploads/a.txt', 'one');
        Client::factory()->count(2)->create();

        $first = $integrity->snapshot();
        $this->assertStringContainsString('first snapshot', $first->summary);

        // A file lands, a file's content changes, and a row is added.
        Storage::disk('public')->put('uploads/b.txt', 'two');
        Storage::disk('public')->put('uploads/a.txt', 'one changed');
        Client::factory()->create();

        $second = $integrity->snapshot();

        $this->assertSame(['uploads/b.txt'], $second->diff['files']['added']);
        $this->assertSame(['uploads/a.txt'], $second->diff['files']['changed']);
        $this->assertSame(2, $second->diff['tables']['clients']['from']);
        $this->assertSame(3, $second->diff['tables']['clients']['to']);
        $this->assertStringContainsString('clients 2→3', $second->summary);
    }

    public function test_a_fresh_backup_passes_the_restore_test(): void
    {
        Client::factory()->count(3)->create();
        Storage::disk('public')->put('uploads/doc.pdf', 'pdf bytes');

        $archive = $this->runBackup();

        $test = app(RestoreTester::class)->test($archive);

        $this->assertSame('passed', $test->status, $test->message);
        $this->assertSame('ok', $test->checks['integrity_check']);
        $this->assertTrue($test->checks['row_counts_match']);
        $this->assertSame($archive->id, $test->backup_archive_id);

        // The scratch database is cleaned up afterwards.
        $this->assertEmpty(glob(storage_path('app/backup-restore/*.sqlite')));
    }

    public function test_the_restore_test_refuses_drivers_it_cannot_scratch(): void
    {
        $archive = $this->runBackup();

        // The scratch database matches the dump's engine; a dialect
        // the tester cannot stand up must fail with an explanation,
        // not die importing foreign SQL.
        config(['backup.backup.source.databases' => ['pgsql']]);

        $test = app(RestoreTester::class)->test($archive);

        $this->assertSame('failed', $test->status);
        $this->assertStringContainsString('pgsql', $test->message);
        $this->assertStringContainsString('dump dialect', $test->message);
    }

    public function test_the_scratch_dialect_resolves_from_the_named_source_connection(): void
    {
        $tester = app(RestoreTester::class);
        $driver = new \ReflectionMethod($tester, 'sourceDriver');
        $driver->setAccessible(true);

        // The backup config holds connection names, which need not
        // spell their driver — and mariadb speaks the MySQL protocol.
        config([
            'backup.backup.source.databases' => ['erp_source'],
            'database.connections.erp_source' => ['driver' => 'mariadb', 'host' => '127.0.0.1'],
        ]);

        $this->assertSame('mysql', $driver->invoke($tester));
    }

    public function test_the_restore_test_fails_cleanly_on_a_corrupt_archive(): void
    {
        $archive = $this->runBackup();

        $bytes = file_get_contents($this->zipPath($archive));
        file_put_contents($this->zipPath($archive), substr($bytes, 0, 50));

        $test = app(RestoreTester::class)->test($archive);

        $this->assertSame('failed', $test->status);
        $this->assertNotSame('', (string) $test->message);
        $this->assertDatabaseCount('backup_restore_tests', 1);
    }

    public function test_a_restore_test_can_be_fired_from_the_admin_page(): void
    {
        $admin = tap(User::factory()->create())->assignRole('admin');
        $this->runBackup();

        $this->actingAs($admin)
            ->post('/backups/test-restore')
            ->assertRedirect(route('backups.index'));

        $this->assertSame('passed', BackupRestoreTest::first()->status);
    }

    public function test_the_restorer_rebuilds_a_database_and_keeps_a_safety_copy(): void
    {
        // A scratch "live" database holding different data from the backup.
        $target = sys_get_temp_dir().'/erp-restore-target-'.uniqid().'.sqlite';
        $pdo = new \PDO('sqlite:'.$target);
        $pdo->exec('CREATE TABLE stale (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO stale (id) VALUES (1)');
        $pdo = null;

        $archive = $this->runBackup();

        try {
            $result = app(Restorer::class)->restore($archive, $target);

            $this->assertSame('sqlite', $result['driver']);
            $this->assertGreaterThan(5, $result['tables']);
            $this->assertFileExists($result['safety_copy']);

            // The rebuilt target carries the backup's tables, not the stale one.
            $check = new \PDO('sqlite:'.$target);
            $tables = $check->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            )->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertNotContains('stale', $tables);
            $this->assertContains('clients', $tables);
            $check = null;
        } finally {
            @unlink($target);
            foreach (glob($target.'.*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }
    }

    public function test_a_restore_round_trips_multiline_values_and_constraints(): void
    {
        $notes = "line one\r\nline 'quoted' two\n\ntrailing";
        Client::factory()->create(['notes' => $notes]);

        $archive = $this->runBackup();
        $this->assertSame('passed', app(RestoreTester::class)->test($archive)->status);

        // The restorer swaps onto an existing file; give it a stale one.
        $target = sys_get_temp_dir().'/erp-roundtrip-'.uniqid().'.sqlite';
        file_put_contents($target, 'not a database');

        try {
            app(Restorer::class)->restore($archive, $target);

            $check = new \PDO('sqlite:'.$target);

            // Multiline text survives byte-for-byte (the dump joins
            // lines with char(10), never raw newlines).
            $restored = $check->query('SELECT notes FROM clients LIMIT 1')->fetchColumn();
            $this->assertSame($notes, $restored);

            // Explicit indexes survive — the singleton guard's unique
            // index still enforces after a restore.
            $indexes = $check->query(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL",
            )->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertContains('backup_settings_singleton_key_unique', $indexes);
            $check = null;
        } finally {
            @unlink($target);
            foreach (glob($target.'.*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }
    }

    public function test_trigger_definitions_round_trip_through_a_restore(): void
    {
        // A trigger body spans lines and carries its own semicolons —
        // the naive line-based importer would shred it.
        DB::statement(
            "CREATE TRIGGER clients_guard BEFORE DELETE ON clients\n"
            ."BEGIN\n"
            ."  SELECT RAISE(ABORT, 'clients are append-only');\n"
            .'END;'
        );

        $archive = $this->runBackup();
        $this->assertSame('passed', app(RestoreTester::class)->test($archive)->status);

        $target = sys_get_temp_dir().'/erp-trigger-'.uniqid().'.sqlite';
        file_put_contents($target, 'stale');

        try {
            app(Restorer::class)->restore($archive, $target);

            $check = new \PDO('sqlite:'.$target);
            $trigger = $check->query(
                "SELECT name FROM sqlite_master WHERE type = 'trigger' AND name = 'clients_guard'",
            )->fetchColumn();
            $this->assertSame('clients_guard', $trigger);
            $check = null;
        } finally {
            @unlink($target);
            foreach (glob($target.'.*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }
    }

    public function test_archives_are_encrypted_when_a_password_is_configured(): void
    {
        config(['backup.backup.password' => 'correct horse battery staple']);
        $this->resetSpatieConfig();

        $archive = $this->runBackup();
        $path = $this->zipPath($archive);

        // Without the password the dump is unreadable; with it, the
        // whole chain — extract, scratch restore, row-count compare —
        // still passes.
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $names = collect(range(0, $zip->numFiles - 1))
            ->map(fn ($i) => (string) $zip->getNameIndex($i))
            ->filter(fn ($n) => str_starts_with($n, 'db-dumps/') && str_ends_with($n, '.sql'));
        $this->assertTrue($names->isNotEmpty(), 'dump member is listed');
        $this->assertFalse((bool) $zip->getFromName($names->first()), 'encrypted member does not decrypt without the password');
        $zip->close();

        $test = app(RestoreTester::class)->test($archive);
        $this->assertSame('passed', $test->status, $test->message);
    }

    /**
     * Pin DiskAccess to a fake open_basedir so the reachability guards
     * fire on hosts whose own ini is unrestricted.
     *
     * @param  list<string>  $allowed
     */
    protected function restrictOpenBasedirTo(array $allowed): void
    {
        $this->app->instance(
            DiskAccess::class,
            new class(implode(PATH_SEPARATOR, $allowed)) extends DiskAccess
            {
                public function __construct(private readonly string $restriction) {}

                protected function openBasedir(): string
                {
                    return $this->restriction;
                }
            },
        );
    }

    public function test_the_restorer_accepts_a_zip_from_anywhere_on_the_filesystem(): void
    {
        Client::factory()->count(2)->create();

        $archive = $this->runBackup();

        // The rescue scenario: the zip lives outside every managed
        // disk — copied off a usb stick, scp'd in mid-disaster.
        $anywhere = sys_get_temp_dir().'/erp-anywhere-'.uniqid();
        File::ensureDirectoryExists($anywhere);
        $rescue = $anywhere.'/rescue.zip';
        copy($this->zipPath($archive), $rescue);

        $target = sys_get_temp_dir().'/erp-anywhere-target-'.uniqid().'.sqlite';
        file_put_contents($target, 'stale');

        try {
            $result = app(Restorer::class)->restore($rescue, $target);

            $this->assertSame('sqlite', $result['driver']);
            $this->assertGreaterThan(5, $result['tables']);
            $this->assertFileExists($result['safety_copy']);

            $check = new \PDO('sqlite:'.$target);
            $this->assertSame(2, (int) $check->query('SELECT COUNT(*) FROM clients')->fetchColumn());
            $check = null;
        } finally {
            File::deleteDirectory($anywhere);
            @unlink($target);
            foreach (glob($target.'.*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }
    }

    public function test_restore_from_a_path_dry_runs_without_force(): void
    {
        $archive = $this->runBackup();
        $path = $this->zipPath($archive);

        $this->artisan('backups:restore', ['--path' => $path])
            ->expectsOutputToContain("Would restore the database from {$path}")
            ->expectsOutputToContain('not inventoried')
            ->assertSuccessful();
    }

    public function test_a_zip_from_anywhere_can_be_restore_tested(): void
    {
        $archive = $this->runBackup();

        $anywhere = sys_get_temp_dir().'/erp-path-test-'.uniqid();
        File::ensureDirectoryExists($anywhere);
        $rescue = $anywhere.'/rescue.zip';
        copy($this->zipPath($archive), $rescue);

        try {
            $this->artisan('backups:test-restore', ['--path' => $rescue])
                ->expectsOutputToContain('PASSED')
                ->assertSuccessful();

            // The recorded row carries the path and no archive link —
            // the verdict rests on the integrity check alone.
            $test = BackupRestoreTest::first();
            $this->assertSame('passed', $test->status, $test->message);
            $this->assertNull($test->backup_archive_id);
            $this->assertSame(realpath($rescue), $test->file);
            $this->assertStringContainsString('no snapshot reference', $test->message);

            $this->assertEmpty(glob(storage_path('app/backup-restore/*.sqlite')));
        } finally {
            File::deleteDirectory($anywhere);
        }
    }

    public function test_an_archive_on_disk_but_missing_from_the_inventory_is_registered_and_tested(): void
    {
        $archive = $this->runBackup();
        $name = $archive->name;

        // The disaster: the inventory was lost with the database it
        // lives in; the zip is still on the destination disk.
        BackupArchive::query()->delete();
        $this->assertDatabaseCount('backup_archives', 0);

        $this->artisan('backups:test-restore', ['--disk' => 'backups', '--file' => $name])
            ->expectsOutputToContain('not in the inventory')
            ->assertSuccessful();

        $registered = BackupArchive::sole();
        $this->assertSame('backups', $registered->disk);
        $this->assertSame($name, $registered->name);
        $this->assertSame(BackupArchive::STATUS_OK, $registered->status);
        $this->assertNotNull($registered->sha256);

        $test = BackupRestoreTest::first();
        $this->assertSame('passed', $test->status, $test->message);
        $this->assertSame($registered->id, $test->backup_archive_id);
    }

    public function test_a_path_directory_lists_the_archives_under_it(): void
    {
        $archive = $this->runBackup();

        // Point at the disk root, not the {backup name}/ folder inside
        // it — the listing looks one level deep, as another instance's
        // backups directory would need.
        $this->artisan('backups:restore', ['--path' => $this->backupPath])
            ->expectsOutputToContain('newest first')
            ->expectsOutputToContain($archive->name)
            ->assertExitCode(Command::INVALID);

        $this->artisan('backups:test-restore', ['--path' => $this->backupPath])
            ->expectsOutputToContain($archive->name)
            ->assertExitCode(Command::INVALID);

        // Nothing restored, nothing tested — no rows beyond the run.
        $this->assertDatabaseCount('backup_restore_tests', 0);
    }

    public function test_a_path_directory_with_no_archives_says_so(): void
    {
        $empty = sys_get_temp_dir().'/erp-empty-backups-'.uniqid();
        File::ensureDirectoryExists($empty);

        try {
            $this->artisan('backups:restore', ['--path' => $empty])
                ->expectsOutputToContain('holds no backup zips')
                ->assertExitCode(Command::INVALID);
        } finally {
            File::deleteDirectory($empty);
        }
    }

    public function test_restore_refuses_a_path_that_does_not_exist(): void
    {
        $this->artisan('backups:restore', ['--path' => '/no/such/rescue.zip'])
            ->expectsOutputToContain('No backup archive or directory exists at /no/such/rescue.zip')
            ->assertFailed();
    }

    public function test_restore_refuses_a_path_outside_open_basedir(): void
    {
        $blocked = sys_get_temp_dir().'/erp-blocked-'.uniqid();
        File::ensureDirectoryExists($blocked);
        file_put_contents($blocked.'/rescue.zip', 'zip bytes');

        $this->restrictOpenBasedirTo(['/var/www/erp']);

        try {
            $this->artisan('backups:restore', ['--path' => $blocked.'/rescue.zip'])
                ->expectsOutputToContain('open_basedir restriction')
                ->assertFailed();
        } finally {
            File::deleteDirectory($blocked);
        }
    }

    public function test_restore_rejects_path_and_file_together(): void
    {
        $this->artisan('backups:restore', ['--path' => '/tmp/a.zip', '--file' => 'b.zip'])
            ->expectsOutputToContain('not both')
            ->assertExitCode(Command::INVALID);
    }

    public function test_the_disk_fallback_only_reads_destination_disks(): void
    {
        // 'public' is a configured disk but not a backup destination.
        $this->artisan('backups:restore', ['--disk' => 'public', '--file' => 'x.zip'])
            ->expectsOutputToContain('not a backup destination disk')
            ->assertFailed();

        $this->artisan('backups:restore', ['--disk' => 'nowhere', '--file' => 'x.zip'])
            ->expectsOutputToContain('not configured in filesystems.disks')
            ->assertFailed();
    }

    public function test_the_disk_fallback_reports_a_file_no_destination_disk_holds(): void
    {
        $this->artisan('backups:restore', ['--disk' => 'backups', '--file' => 'never-created.zip'])
            ->expectsOutputToContain('no destination disk holds')
            ->assertFailed();
    }
}
