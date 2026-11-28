<?php

/**
 * Deploy hook untuk GitHub Actions (.github/workflows/deploy.yml).
 *
 * Workflow meng-upload SATU file, storage/app/deploy/release.zip, lewat FTPS
 * (upload ribuan file satu per satu terlalu lambat), lalu memanggil hook ini untuk:
 *   1. Mengekstrak release.zip ke folder project (menimpa file lama).
 *   2. Menghapus file yang ikut deploy sebelumnya tetapi sudah tidak ada di release
 *      (daftarnya disimpan di storage/app/deploy/manifest.txt).
 *   3. php artisan migrate --force, optimize:clear, optimize.
 *
 * Keamanan:
 *   - Hanya menerima POST dengan header "X-Deploy-Token".
 *   - Token dicocokkan dengan DEPLOY_TOKEN di file .env server (tidak pernah ada di repo).
 *   - Selama DEPLOY_TOKEN belum diisi (atau < 32 karakter), hook menolak semua request.
 *   - Isi zip diperiksa sebelum diekstrak: tidak boleh keluar dari folder project,
 *     dan tidak boleh menyentuh .env, .htaccess root, atau storage/.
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

/**
 * Path relatif dari isi zip yang boleh ditulis atau dihapus oleh deploy.
 */
function deployPathAllowed(string $path): bool
{
    if ($path === '' || $path[0] === '/' || str_contains($path, '\\') || str_contains($path, ':')) {
        return false;
    }

    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
        }
    }

    // Milik server, sama seperti .github/deploy-exclude.txt.
    return ! ($path === '.env'
        || str_starts_with($path, '.env.')
        || $path === '.htaccess'
        || $path === 'storage'
        || str_starts_with($path, 'storage/')
        || $path === 'public/storage'
        || str_starts_with($path, 'public/storage/'));
}

/**
 * Daftar file (bukan folder) di dalam zip.
 *
 * Memakai ZipArchive kalau ekstensi zip aktif; kalau tidak, PharData
 * (bawaan PHP, bisa membaca zip tanpa ekstensi zip).
 *
 * @return list<string>
 */
function deployZipFiles(string $zipFile): array
{
    $files = [];

    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive;

        if ($zip->open($zipFile, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('release.zip rusak atau tidak bisa dibuka.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = (string) $zip->getNameIndex($i);
        }

        $zip->close();
    } else {
        $iterator = new RecursiveIteratorIterator(new PharData($zipFile));

        foreach ($iterator as $entry) {
            $files[] = str_replace('\\', '/', $iterator->getSubPathname());
        }
    }

    $result = [];

    foreach ($files as $name) {
        if (str_ends_with($name, '/')) {
            $name = rtrim($name, '/');

            if (! deployPathAllowed($name)) {
                throw new UnexpectedValueException("Path tidak diizinkan di release.zip: {$name}/");
            }

            continue;
        }

        if (! deployPathAllowed($name)) {
            throw new UnexpectedValueException("Path tidak diizinkan di release.zip: {$name}");
        }

        $result[] = $name;
    }

    return $result;
}

function deployZipExtract(string $zipFile, string $destination): void
{
    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive;

        if ($zip->open($zipFile, ZipArchive::RDONLY) !== true || ! $zip->extractTo($destination)) {
            throw new RuntimeException('Gagal mengekstrak release.zip: '.$zip->getStatusString());
        }

        $zip->close();

        return;
    }

    (new PharData($zipFile))->extractTo($destination, null, true);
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

@set_time_limit(600);
ignore_user_abort(true);

$deployDir = $basePath.'/storage/app/deploy';
$zipFile = $deployDir.'/release.zip';
$manifestFile = $deployDir.'/manifest.txt';

if (! is_file($zipFile)) {
    deployFail(400, 'storage/app/deploy/release.zip tidak ditemukan. Upload FTPS gagal, atau folder FTP bukan public_html?');
}

$lock = fopen($deployDir.'/deploy.lock', 'c');

if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
    deployFail(409, 'Deploy lain sedang berjalan.');
}

$commit = substr(preg_replace('/[^0-9a-f]/i', '', (string) ($_POST['commit'] ?? '')), 0, 12);
echo 'Deploy hook '.date('Y-m-d H:i:s T').($commit !== '' ? " (commit {$commit})" : '')."\n";
echo 'PHP '.PHP_VERSION."\n\n";

// 1. Periksa & ekstrak release.zip.
$startedAt = microtime(true);
$reader = class_exists(ZipArchive::class) ? 'ZipArchive' : 'PharData';

try {
    $files = deployZipFiles($zipFile);
} catch (UnexpectedValueException $e) {
    deployFail(422, $e->getMessage());
} catch (Throwable $e) {
    deployFail(500, 'Gagal membaca release.zip: '.$e->getMessage());
}

foreach (['artisan', 'vendor/autoload.php', 'public/index.php', 'bootstrap/app.php'] as $required) {
    if (! in_array($required, $files, true)) {
        deployFail(422, "release.zip tidak lengkap: {$required} tidak ada.");
    }
}

printf("Ekstrak release.zip (%d file, %.1f MB, %s)\n", count($files), filesize($zipFile) / 1048576, $reader);

try {
    deployZipExtract($zipFile, $basePath);
} catch (Throwable $e) {
    deployFail(500, $e->getMessage());
}

// 2. Hapus file yang ada di deploy sebelumnya tetapi tidak ada lagi di release.
$previous = is_file($manifestFile)
    ? (file($manifestFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
    : [];
$current = array_flip($files);
$deleted = 0;

foreach ($previous as $path) {
    if (isset($current[$path]) || ! deployPathAllowed($path)) {
        continue;
    }

    $fullPath = $basePath.'/'.$path;

    if ((is_file($fullPath) || is_link($fullPath)) && @unlink($fullPath)) {
        $deleted++;
    }

    // Buang folder yang jadi kosong (rmdir gagal sendiri kalau masih ada isinya).
    for ($dir = dirname($path); $dir !== '.' && @rmdir($basePath.'/'.$dir); $dir = dirname($dir)) {
    }
}

file_put_contents($manifestFile, implode("\n", $files)."\n", LOCK_EX);
@unlink($zipFile);

printf(
    "Selesai dalam %.1f detik. File lama dihapus: %d%s\n\n",
    microtime(true) - $startedAt,
    $deleted,
    $previous === [] ? ' (deploy pertama, belum ada manifest)' : ''
);

// Cache dari deploy sebelumnya bisa berisi config/route lama — buang sebelum Laravel dibooting.
foreach (['config.php', 'routes-v7.php', 'events.php'] as $cacheFile) {
    if (is_file($basePath.'/bootstrap/cache/'.$cacheFile)) {
        @unlink($basePath.'/bootstrap/cache/'.$cacheFile);
    }
}

if (function_exists('opcache_reset')) {
    @opcache_reset();
}

// 3. Migrate & optimize dengan kode yang baru diekstrak.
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
