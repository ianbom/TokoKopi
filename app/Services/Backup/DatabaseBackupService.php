<?php

namespace App\Services\Backup;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Pdo\Mysql;

class DatabaseBackupService
{
    public function create(string $database, string $target): void
    {
        $connection = DB::connection();
        $config = $connection->getConfig();
        if ($connection->selectOne('SELECT DATABASE() AS db', [], false)->db !== $database) {
            throw new DomainException('Unexpected source database.');
        }

        $dump = config('backup.mysqldump');
        $help = Process::timeout(15)->run([$dump, '--no-defaults', '--help']);
        $mariaDb = (bool) preg_match('/^(?:mariadb-dump|mysqldump)\s+Ver .*MariaDB/i', $help->output());
        if (! $help->successful() || (! $mariaDb && ! preg_match('/mysqldump\s+Ver (?:8|9)\./i', $help->output()))) {
            throw new DomainException('MySQL mysqldump 8.x/9.x or MariaDB mariadb-dump required.');
        }

        $options = [
            'user' => $config['username'],
            'password' => $config['password'] ?? '',
            'host' => $config['host'],
            'port' => $config['port'] ?? 3306,
        ];
        if (! empty($config['unix_socket'])) {
            $options['socket'] = $config['unix_socket'];
        }
        $ca = $config['options'][PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA] ?? null;
        if ($ca) {
            $options['ssl-ca'] = $ca;
            if ($mariaDb) {
                $options['ssl-verify-server-cert'] = '1';
            } else {
                $options['ssl-mode'] = 'VERIFY_CA';
            }
        }

        $contents = "[client]\n";
        foreach ($options as $key => $value) {
            $contents .= $key.'="'.addcslashes((string) $value, "\\\"\n\r\t")."\"\n";
        }

        $base = config('backup.directory').'/temporary/'.bin2hex(random_bytes(12));
        $credentials = $base.'.cnf';
        $sql = $base.'.sql.part';
        $part = $base.'.sql.gz.part';
        try {
            try {
                if (file_put_contents($credentials, $contents) !== strlen($contents)) {
                    throw new DomainException('Cannot write MySQL options.');
                }
                $result = Process::timeout(config('backup.timeout'))->run([
                    $dump, '--defaults-file='.$credentials,
                    ...str_contains($help->output(), '--no-login-paths') ? ['--no-login-paths'] : [],
                    '--single-transaction', '--quick', '--routines', '--triggers', '--events',
                    '--hex-blob', '--no-tablespaces',
                    ...$mariaDb ? [] : ['--set-gtid-purged=OFF'],
                    '--default-character-set=utf8mb4', '--result-file='.$sql, $database,
                ]);
            } finally {
                if (is_file($credentials)) {
                    unlink($credentials);
                }
            }

            if (! $result->successful() || ! is_file($sql) || ! filesize($sql)) {
                throw new DomainException('MySQL dump failed. Check privileges, disk and connection.');
            }
            $input = fopen($sql, 'rb');
            try {
                fseek($input, max(0, filesize($sql) - 256));
                if (! preg_match('/^-- Dump completed on .+\s*\z/m', stream_get_contents($input))) {
                    throw new DomainException('Incomplete SQL dump.');
                }
                rewind($input);
                Log::channel('backup')->info('Dump completed', ['sql_bytes' => filesize($sql)]);
                $output = gzopen($part, 'wb6');
                try {
                    while (! feof($input)) {
                        $chunk = fread($input, 65536);
                        if ($chunk === false || gzwrite($output, $chunk) !== strlen($chunk)) {
                            throw new DomainException('Compression failed.');
                        }
                    }
                } finally {
                    gzclose($output);
                }
            } finally {
                fclose($input);
            }

            if ($this->validate($part) !== hash_file('sha256', $sql)) {
                throw new DomainException('SQL checksum mismatch.');
            }
            if (file_exists($target) || ! rename($part, $target)) {
                throw new DomainException('Cannot publish backup safely.');
            }
            Log::channel('backup')->info('Gzip verified', ['bytes' => filesize($target)]);
        } finally {
            foreach ([$sql, $part] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function validate(string $path): string
    {
        $input = fopen($path, 'rb');
        $gzip = inflate_init(ZLIB_ENCODING_GZIP);
        $hash = hash_init('sha256');
        try {
            while (! feof($input)) {
                $chunk = fread($input, 8192);
                if ($chunk === '') {
                    break;
                }
                $data = $chunk === false ? false : @inflate_add($gzip, $chunk);
                if ($data === false) {
                    throw new DomainException('Invalid gzip data.');
                }
                hash_update($hash, $data);
                if (inflate_get_status($gzip) === ZLIB_STREAM_END) {
                    break;
                }
            }
            if (inflate_get_status($gzip) !== ZLIB_STREAM_END || inflate_get_read_len($gzip) !== filesize($path)) {
                throw new DomainException('Incomplete gzip or unexpected trailing bytes.');
            }

            return hash_final($hash);
        } finally {
            fclose($input);
        }
    }
}
