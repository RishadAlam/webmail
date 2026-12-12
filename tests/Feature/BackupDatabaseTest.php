<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackupDatabaseTest extends TestCase
{
    private string $storage;

    private string $bin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/webmail-backup-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage.'/framework');
        $this->bin = $this->storage.'/bin';
        File::ensureDirectoryExists($this->bin);
        $this->app->useStoragePath($this->storage);
        config([
            'database.connections.backup_fixture' => ['driver' => 'mysql', 'host' => 'db.internal', 'port' => 3307,
                'database' => 'webmail_fixture', 'username' => 'backup_user', 'password' => 'fictional "secret" \\ value'],
            'webmail.backup_keep' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function fakeDump(string $body, int $exit = 0): void
    {
        $script = $this->bin.'/mysqldump';
        file_put_contents($script, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$(dirname \"\$0\")/args\"\n"
            ."cat \"\$(echo \"\$1\" | sed 's/^--defaults-extra-file=//')\" > \"\$(dirname \"\$0\")/options\"\n"
            ."printf '%s' ".escapeshellarg($body)."\nexit {$exit}\n");
        chmod($script, 0755);
        config(['webmail.mysqldump' => $script]);
    }

    private function runBackup(): int
    {
        $default = config('database.default');
        config(['database.default' => 'backup_fixture']);
        try {
            return $this->withoutMockingConsoleOutput()->artisan('webmail:backup');
        } finally {
            config(['database.default' => $default]);
        }
    }

    /** @return list<string> */
    private function backups(): array
    {
        return array_map('basename', glob($this->storage.'/app/private/backups/webmail-*') ?: []);
    }

    public function test_a_mysql_backup_is_compressed_private_and_keeps_the_password_off_the_command_line(): void
    {
        $this->fakeDump("CREATE TABLE fixture (id int);\n-- Dump completed on 2026-12-12 10:00:00\n");

        $this->assertSame(0, $this->runBackup());

        $files = $this->backups();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.sql.gz', $files[0]);
        $path = $this->storage.'/app/private/backups/'.$files[0];
        $this->assertStringContainsString('CREATE TABLE fixture', gzdecode((string) file_get_contents($path)));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $args = (string) file_get_contents($this->bin.'/args');
        $this->assertStringNotContainsString('secret', $args);
        $this->assertStringContainsString('--single-transaction', $args);
        $this->assertStringContainsString('webmail_fixture', $args);
        $options = (string) file_get_contents($this->bin.'/options');
        $this->assertStringContainsString('password="fictional \\"secret\\" \\\\ value"', $options);
        $this->assertStringContainsString('host="db.internal"', $options);
        $this->assertSame([], glob($this->storage.'/framework/dump*') ?: []);
    }

    public function test_a_cut_short_or_failed_dump_leaves_no_backup_file(): void
    {
        $this->fakeDump("CREATE TABLE fixture (id int);\n");
        $this->assertSame(1, $this->runBackup());
        $this->assertSame([], $this->backups());

        $this->fakeDump("-- Dump completed\n", 2);
        $this->assertSame(1, $this->runBackup());
        $this->assertSame([], $this->backups());
        $this->assertSame([], glob($this->storage.'/framework/dump*') ?: []);
    }

    public function test_only_the_newest_backups_are_kept(): void
    {
        $directory = $this->storage.'/app/private/backups';
        File::ensureDirectoryExists($directory);
        foreach (['20260101-000000', '20260102-000000', '20260103-000000'] as $stamp) {
            file_put_contents("{$directory}/webmail-{$stamp}.sql.gz", 'old');
        }
        file_put_contents("{$directory}/unrelated.txt", 'keep');
        $this->fakeDump("-- Dump completed\n");

        $this->assertSame(0, $this->runBackup());

        $files = $this->backups();
        sort($files);
        $this->assertCount(2, $files);
        $this->assertSame('webmail-20260103-000000.sql.gz', $files[0]);
        $this->assertFileExists("{$directory}/unrelated.txt");
    }

    public function test_old_backups_are_removed_to_stay_within_the_size_cap_but_the_newest_stays(): void
    {
        $directory = $this->storage.'/app/private/backups';
        File::ensureDirectoryExists($directory);
        file_put_contents("{$directory}/webmail-20260101-000000.sql.gz", str_repeat('a', 950));
        file_put_contents("{$directory}/webmail-20260102-000000.sql.gz", str_repeat('b', 950));
        config(['webmail.backup_keep' => 14, 'webmail.backup_max_bytes' => 1000]);
        $this->fakeDump("CREATE TABLE fixture (id int);\n-- Dump completed\n");

        $this->assertSame(0, $this->runBackup());

        $files = $this->backups();
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('webmail-2026', $files[0]);
        $this->assertNotContains('webmail-20260102-000000.sql.gz', $files);

        config(['webmail.backup_max_bytes' => 1]);
        $this->assertSame(0, $this->runBackup());
        $this->assertCount(1, $this->backups());
    }

    public function test_a_sqlite_database_is_copied_consistently(): void
    {
        if (config('database.connections.'.config('database.default').'.driver') !== 'sqlite') {
            $this->markTestSkipped('Runs when the test database is SQLite.');
        }

        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('webmail:backup'));

        $files = $this->backups();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.sqlite.gz', $files[0]);
        $copy = gzdecode((string) file_get_contents($this->storage.'/app/private/backups/'.$files[0]));
        $this->assertStringStartsWith('SQLite format 3', (string) $copy);
    }
}
