<?php

use App\Services\Backup\DatabaseBackupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->root = storage_path('framework/testing/backup-'.bin2hex(random_bytes(8)));
    config([
        'backup.directory' => $this->root,
        'backup.delete_local' => true,
        'backup.mysqldump' => 'mysqldump',
        'backup.rclone' => 'rclone',
        'logging.channels.backup' => ['driver' => 'single', 'path' => $this->root.'/test.log'],
        'database.connections.backup_test' => [
            'driver' => 'mysql', 'host' => 'localhost', 'username' => 'tester',
            'database' => 'test-shop', 'password' => 'sensitive-test-string',
        ],
    ]);
    $pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('database', fn () => 'test-shop');
    DB::connection('backup_test')->setPdo($pdo);
    DB::setDefaultConnection('backup_test');

    $this->failure = null;
    $this->dumpHelp = 'mysqldump  Ver 9.7.0';
    $this->uploads = [];
    Process::fake(function ($process) {
        $args = $process->command;
        if ($args[0] === 'mysqldump') {
            if (in_array('--help', $args)) {
                return $this->dumpHelp;
            }
            $file = Str::after($args[count($args) - 2], '--result-file=');
            file_put_contents($file, "CREATE TABLE sample (id INT);\n-- Dump completed on 2026-12-17 02:00:01\n");

            return $this->failure === 'dump' ? 1 : 0;
        }
        if ($args[1] === 'copyto') {
            if (str_ends_with($args[3], '.download')) {
                copy(end($this->uploads), $args[3]);

                return 0;
            }
            $this->uploads[] = $args[2];
            if (in_array($this->failure, ['invalid_grant', 'storageQuotaExceeded'])) {
                return Process::result(errorOutput: $this->failure.' private-response', exitCode: 1);
            }
        }
        if ($args[1] === 'lsjson') {
            $file = end($this->uploads);

            return json_encode([
                'Size' => filesize($file) + (int) ($this->failure === 'size'),
                'Hashes' => $this->failure === 'no-md5' ? [] : ['md5' => $this->failure === 'checksum' ? 'wrong' : md5_file($file)],
            ]);
        }

        return 0;
    });
});

afterEach(function () {
    DB::setDefaultConnection('sqlite');
    File::deleteDirectory($this->root);
});

it('keeps failed uploads private and retries them with the next full backup', function (string $failure) {
    $this->failure = $failure;
    $this->artisan('db:backup')->assertFailed();
    $file = $this->uploads[0];
    expect(is_file($file))->toBeTrue()
        ->and(gzdecode(file_get_contents($file)))->toContain('CREATE TABLE')
        ->and(glob($this->root.'/temporary/*'))->toBeEmpty()
        ->and(file_get_contents($this->root.'/test.log'))->not->toContain('private-response', 'sensitive-test-string');

    $this->travel(2)->seconds();
    $this->failure = null;
    $this->artisan('db:backup')->assertSuccessful();
    expect($this->uploads)->toHaveCount(3)
        ->and(glob($this->root.'/pending/*'))->toBeEmpty();
    Process::assertNotRan(fn ($process) => str_contains(implode(' ', $process->command), 'sensitive-test-string'));
})->with(['invalid_grant', 'storageQuotaExceeded', 'checksum', 'size']);

it('uses compatible dump flags and the configured Rclone file', function (string $help, bool $mysql) {
    $this->dumpHelp = $help;
    config(['backup.rclone_config' => '/private/rclone.conf']);
    $this->artisan('db:backup')->assertSuccessful();
    Process::assertRan(fn ($process) => $process->command[0] === 'mysqldump'
        && in_array('--routines', $process->command, true)
        && in_array('--set-gtid-purged=OFF', $process->command, true) === $mysql);
    Process::assertRan(fn ($process) => $process->command[1] === 'lsjson'
        && in_array('/private/rclone.conf', $process->command, true));
})->with([
    ['mysqldump  Ver 9.7.0', true],
    ['mariadb-dump  Ver 10.19 Distrib 10.11.19-MariaDB, for debian-linux-gnu', false],
    ['mysqldump  Ver 10.19 Distrib 10.11.19-MariaDB, for debian-linux-gnu', false],
]);

it('discards incomplete dumps without uploading', function () {
    $this->failure = 'dump';
    $this->artisan('db:backup')->assertFailed();
    expect($this->uploads)->toBeEmpty()
        ->and(glob($this->root.'/temporary/*'))->toBeEmpty()
        ->and(glob($this->root.'/pending/*'))->toBeEmpty();
});

it('verifies by download when MD5 is missing and keeps the requested local copy', function () {
    config(['backup.delete_local' => false]);
    $this->failure = 'no-md5';
    $this->artisan('db:backup')->assertSuccessful();
    expect(glob($this->root.'/verified/*.sql.gz'))->toHaveCount(1)
        ->and(glob($this->root.'/temporary/*'))->toBeEmpty()
        ->and(glob($this->root.'/pending/*'))->toBeEmpty();
    Process::assertRan(fn ($process) => str_ends_with($process->command[3] ?? '', '.download'));
});

it('rejects a concurrent manual invocation', function () {
    File::ensureDirectoryExists($this->root);
    $lock = fopen($this->root.'/backup.lock', 'c');
    try {
        expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
        $this->artisan('db:backup')->expectsOutput('Another backup is running.')->assertFailed();
        Process::assertNothingRan();
    } finally {
        fclose($lock);
    }
});

it('rejects truncated gzip streams', function () {
    File::ensureDirectoryExists($this->root);
    $file = $this->root.'/broken.sql.gz';
    file_put_contents($file, substr(gzencode('SELECT 1;'), 0, -2));
    expect(fn () => app(DatabaseBackupService::class)->validate($file))->toThrow(DomainException::class);
});
