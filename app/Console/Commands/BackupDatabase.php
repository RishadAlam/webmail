<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class BackupDatabase extends Command
{
    protected $signature = 'webmail:backup';

    protected $description = 'Write a compressed database backup to storage/app/private/backups and keep the newest copies';

    private const PREFIX = 'webmail-';

    public function handle(): int
    {
        $directory = storage_path('app/private/backups');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}");

            return self::FAILURE;
        }
        $connection = config('database.default');
        $driver = config("database.connections.{$connection}.driver");
        $extension = $driver === 'sqlite' ? '.sqlite.gz' : '.sql.gz';
        $target = $directory.'/'.self::PREFIX.now()->utc()->format('Ymd-His').$extension;
        $partial = $target.'.partial';

        try {
            match ($driver) {
                'mysql', 'mariadb' => $this->dumpMysql((array) config("database.connections.{$connection}"), $partial),
                'sqlite' => $this->dumpSqlite($partial),
                default => throw new \RuntimeException("Backups of {$driver} databases use the provider's own backup tools."),
            };
            chmod($partial, 0600);
            rename($partial, $target);
        } catch (\Throwable $error) {
            @unlink($partial);
            $this->error('Backup failed: '.$error->getMessage());

            return self::FAILURE;
        }

        $this->info('Backup written: '.basename($target).' ('.number_format((int) filesize($target)).' bytes)');
        $this->prune($directory, max(1, min(60, (int) config('webmail.backup_keep'))), max(0, (int) config('webmail.backup_max_bytes')));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function dumpMysql(array $config, string $partial): void
    {
        // The password goes in a private options file, never on the command line where `ps` shows it.
        $options = tempnam(storage_path('framework'), 'dump');
        if ($options === false) {
            throw new \RuntimeException('Cannot create a private options file in storage/framework');
        }
        chmod($options, 0600);
        $client = ['user' => $config['username'] ?? '', 'password' => $config['password'] ?? ''];
        if (! empty($config['unix_socket'])) {
            $client['socket'] = $config['unix_socket'];
        } else {
            $client += ['host' => $config['host'] ?? '127.0.0.1', 'port' => $config['port'] ?? 3306];
        }
        file_put_contents($options, "[client]\n".implode('', array_map(
            fn ($key, $value) => $key.'="'.addcslashes((string) $value, '"\\')."\"\n",
            array_keys($client),
            $client,
        )));

        $gzip = null;
        $tail = '';
        try {
            $gzip = $this->open($partial, true);
            $process = new Process([
                (string) config('webmail.mysqldump'), '--defaults-extra-file='.$options,
                '--single-transaction', '--quick', '--no-tablespaces', '--skip-lock-tables',
                '--default-character-set=utf8mb4', (string) ($config['database'] ?? ''),
            ]);
            $process->setTimeout(1800);
            $process->run(function (string $type, string $output) use ($gzip, &$tail) {
                if ($type === Process::OUT) {
                    gzwrite($gzip, $output);
                    $tail = substr($tail.$output, -200);
                }
            });
        } finally {
            if ($gzip !== null) {
                gzclose($gzip);
            }
            @unlink($options);
        }
        if (! $process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'mysqldump exited with code '.$process->getExitCode());
        }
        // mysqldump writes this line last, so its absence means the dump was cut short.
        if (! str_contains($tail, '-- Dump completed')) {
            throw new \RuntimeException('mysqldump output is incomplete');
        }
    }

    private function dumpSqlite(string $partial): void
    {
        $copy = $partial.'.sqlite';
        try {
            DB::statement('VACUUM INTO ?', [$copy]);
            $gzip = $this->open($partial, true);
            $source = $this->open($copy, false);
            while (! feof($source)) {
                gzwrite($gzip, (string) fread($source, 1048576));
            }
            fclose($source);
            gzclose($gzip);
        } finally {
            @unlink($copy);
        }
    }

    /**
     * @return resource
     */
    private function open(string $path, bool $compressed)
    {
        $handle = $compressed ? gzopen($path, 'wb6') : fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open '.basename($path));
        }

        return $handle;
    }

    /**
     * Keeps the newest backups within both the copy count and the total size. Encrypted mail
     * barely compresses, so the size cap is what keeps backups from filling the hosting quota.
     * The newest backup is always kept.
     */
    private function prune(string $directory, int $keep, int $maxBytes): void
    {
        $backups = glob($directory.'/'.self::PREFIX.'*.gz') ?: [];
        rsort($backups);
        $total = 0;
        foreach ($backups as $index => $backup) {
            $total += (int) filesize($backup);
            if ($index === 0 || ($index < $keep && ($maxBytes === 0 || $total <= $maxBytes))) {
                continue;
            }
            unlink($backup);
            $this->line('Removed old backup '.basename($backup));
        }
    }
}
