<?php

namespace App\Console\Commands;

use App\Services\Backup\DatabaseBackupService;
use App\Services\Backup\GoogleDriveBackupService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

class DatabaseBackupCommand extends Command
{
    protected $signature = 'db:backup';

    protected $description = 'Create, upload and verify a full MySQL or MariaDB backup on Google Drive';

    public function handle(DatabaseBackupService $backup, GoogleDriveBackupService $drive): int
    {
        $start = microtime(true);
        $mask = umask(0077);
        $log = Log::channel('backup');
        $root = config('backup.directory');
        $lock = null;
        $ok = false;
        $context = ['pid' => getmypid()];
        try {
            $database = DB::connection()->getDatabaseName();
            if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) || ! preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]*$/D', $database)) {
                throw new DomainException('A valid MySQL or MariaDB database is required.');
            }
            $context['database'] = $database;
            $log->info('Backup started', $context + ['at' => now(config('backup.timezone'))->toIso8601String()]);
            if (! extension_loaded('zlib') || config('backup.timeout') < 1 || config('backup.attempts') < 1
                || ! preg_match('/^[\w-]+$/D', config('backup.remote'))
                || ! preg_match('/^[\w -]+$/D', config('backup.folder'))) {
                throw new DomainException('Invalid backup configuration or zlib unavailable.');
            }

            File::ensureDirectoryExists($root, 0700);
            $lock = fopen($root.'/backup.lock', 'c');
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new DomainException('Another backup is running.');
            }
            foreach (['temporary', 'pending', 'verified'] as $dir) {
                File::ensureDirectoryExists($root.'/'.$dir, 0700);
            }
            $name = $database.'_'.now(config('backup.timezone'))->format('Y-m-d_H-i-s').'.sql.gz';
            $context['file'] = $name;
            $file = $root.'/pending/'.$name;
            if (file_exists($file) || file_exists($root.'/verified/'.$name)) {
                throw new DomainException('Local filename conflict.');
            }
            if (! Process::timeout(15)->run([config('backup.rclone'), 'version'])->successful()) {
                throw new DomainException('Rclone unavailable.');
            }
            $pending = glob($root.'/pending/'.$database.'_????-??-??_??-??-??.sql.gz', GLOB_ERR);
            if ($pending === false) {
                throw new DomainException('Cannot enumerate pending backups.');
            }
            $backup->create($database, $file);
            $ok = true;
            foreach ([$file, ...$pending] as $path) {
                try {
                    if ($path !== $file) {
                        $backup->validate($path);
                    }
                    $drive->upload($database, $path);
                    if (config('backup.delete_local')) {
                        unlink($path);
                    } else {
                        $verified = $root.'/verified/'.basename($path);
                        if (file_exists($verified) || ! rename($path, $verified)) {
                            throw new DomainException('Cannot archive local backup.');
                        }
                    }
                    $this->info('Verified: '.basename($path));
                } catch (Throwable $error) {
                    $ok = false;
                    $this->failure($error, ['file' => basename($path)] + $context);
                }
            }
        } catch (Throwable $error) {
            $ok = false;
            $this->failure($error, $context);
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
            umask($mask);
            $log->info('Backup finished', $context + [
                'success' => $ok,
                'seconds' => round(microtime(true) - $start, 2),
                'at' => now(config('backup.timezone'))->toIso8601String(),
            ]);
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function failure(Throwable $error, array $context): void
    {
        $message = match (true) {
            $error instanceof DomainException => $error->getMessage(),
            $error instanceof ProcessTimedOutException => 'Backup process timed out.',
            default => 'Backup failed. Check database, binaries, permissions and disk space.',
        };
        Log::channel('backup')->error($message, $context + ['exception' => $error::class]);
        $this->error($message);
    }
}
