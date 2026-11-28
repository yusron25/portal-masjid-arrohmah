<?php

/**
 * Deploy hook untuk GitHub Actions (.github/workflows/deploy.yml).
 *
 * Dipanggil sekali setelah upload FTP selesai, lalu menjalankan:
 *   1. php artisan migrate --force
 *   2. php artisan optimize:clear
 *   3. php artisan optimize
 *
 * Keamanan:
 *   - Hanya menerima POST dengan header "X-Deploy-Token".
 *   - Token dicocokkan dengan DEPLOY_TOKEN di file .env server (tidak pernah ada di repo).
 *   - Selama DEPLOY_TOKEN belum diisi (atau < 32 karakter), hook menolak semua request.
 */

declare(strict_types=1);

ob_start();

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function deployFail(int $status, string $message): never
{
    http_response_code($status);
    echo $message, "\n";
    exit;
}

function deployEnvValue(string $envFile, string $key): ?string
{
    if (! is_readable($envFile)) {
        return null;
    }

    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*'.preg_quote($key, '/').'\s*=\s*(.*?)\s*$/', $line, $match)) {
            return trim($match[1], '"\'');
        }
    }

    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    deployFail(405, 'Method not allowed.');
}

$basePath = dirname(__DIR__);

if (! is_file($basePath.'/artisan')) {
    deployFail(500, 'Folder Laravel tidak ditemukan.');
}

$expectedToken = deployEnvValue($basePath.'/.env', 'DEPLOY_TOKEN') ?? '';

if (strlen($expectedToken) < 32) {
    deployFail(503, 'Deploy hook belum aktif: isi DEPLOY_TOKEN (minimal 32 karakter) di .env server.');
}

if (! hash_equals($expectedToken, (string) ($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? ''))) {
    deployFail(403, 'Token tidak valid.');
}

@set_time_limit(300);
ignore_user_abort(true);

// Cache dari deploy sebelumnya bisa berisi config/route lama — buang sebelum Laravel dibooting.
foreach (['config.php', 'routes-v7.php', 'events.php'] as $cacheFile) {
    if (is_file($basePath.'/bootstrap/cache/'.$cacheFile)) {
        @unlink($basePath.'/bootstrap/cache/'.$cacheFile);
    }
}

if (function_exists('opcache_reset')) {
    @opcache_reset();
}

$commit = substr(preg_replace('/[^0-9a-f]/i', '', (string) ($_POST['commit'] ?? '')), 0, 12);
echo 'Deploy hook '.date('Y-m-d H:i:s T').($commit !== '' ? " (commit {$commit})" : '')."\n";
echo 'PHP '.PHP_VERSION."\n\n";

try {
    require $basePath.'/vendor/autoload.php';

    $app = require $basePath.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
} catch (Throwable $e) {
    deployFail(500, 'Gagal bootstrap Laravel: '.$e->getMessage());
}

$steps = [
    ['migrate', ['--force' => true]],
    ['optimize:clear', []],
    ['optimize', []],
];

foreach ($steps as [$command, $parameters]) {
    echo "\$ php artisan {$command}".(isset($parameters['--force']) ? ' --force' : '')."\n";

    $output = new Symfony\Component\Console\Output\BufferedOutput;

    try {
        $exitCode = $kernel->call($command, $parameters, $output);
    } catch (Throwable $e) {
        echo $output->fetch();
        deployFail(500, get_class($e).': '.$e->getMessage()."\n\nGAGAL di langkah: {$command}");
    }

    echo rtrim($output->fetch()), "\n\n";

    if ($exitCode !== 0) {
        deployFail(500, "GAGAL di langkah: {$command} (exit code {$exitCode})");
    }
}

echo "Deploy selesai.\n";
