<?php

namespace App\Services\Backup;

use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class GoogleDriveBackupService
{
    public function upload(string $database, string $file): void
    {
        $folder = config('backup.remote').':'.config('backup.folder').'/'.$database;
        $target = $folder.'/'.basename($file);
        $this->run(['mkdir', $folder]);
        $this->run(['copyto', $file, $target, '--immutable', '--checksum', '--drive-stop-on-upload-limit']);
        Log::channel('backup')->info('Upload completed', ['target' => $target]);

        $metadata = json_decode($this->run(['lsjson', $target, '--stat', '--hash']), true, flags: JSON_THROW_ON_ERROR);
        if (($metadata['Size'] ?? null) !== filesize($file)) {
            throw new DomainException('Remote size mismatch.');
        }
        $md5 = $metadata['Hashes']['md5'] ?? null;
        if ($md5) {
            if (! hash_equals(md5_file($file), strtolower($md5))) {
                throw new DomainException('Remote MD5 mismatch.');
            }
        } else {
            $download = config('backup.directory').'/temporary/'.bin2hex(random_bytes(12)).'.download';
            try {
                $this->run(['copyto', $target, $download]);
                if (! hash_equals(hash_file('sha256', $file), hash_file('sha256', $download))) {
                    throw new DomainException('Downloaded SHA-256 mismatch.');
                }
            } finally {
                if (is_file($download)) {
                    unlink($download);
                }
            }
        }
        Log::channel('backup')->info('Remote verified', [
            'target' => $target, 'bytes' => filesize($file), 'method' => $md5 ? 'MD5' : 'SHA-256 download',
        ]);
    }

    private function run(array $arguments): string
    {
        $config = config('backup.rclone_config');
        $result = Process::timeout(config('backup.timeout'))->run([
            config('backup.rclone'), ...$arguments, ...$config ? ['--config', $config] : [],
            '--retries', (string) config('backup.attempts'),
            '--retries-sleep', '5s', '--low-level-retries', '3', '--ask-password=false',
        ]);
        if (! $result->successful()) {
            $error = $result->errorOutput();
            $reason = match (true) {
                (bool) preg_match('/storageQuotaExceeded|quota exceeded|insufficient storage|upload limit/i', $error) => 'Drive quota exceeded',
                (bool) preg_match('/invalid_grant|oauth|token|unauthorized|invalid_client/i', $error) => 'OAuth failed, reconnect remote',
                (bool) preg_match('/immutable/i', $error) => 'Remote file conflict',
                default => 'Check Rclone, remote and network',
            };

            throw new DomainException("Rclone {$arguments[0]} failed ({$result->exitCode()}): ".$reason);
        }

        return $result->output();
    }
}
