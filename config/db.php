<?php
declare(strict_types=1);

require_once __DIR__ . '/environment.php';

/** PDO PostgreSQL connection to Supabase. Values are loaded only from data/.env. */
function fairshare_db(): ?PDO
{
    static $connection = false;
    if ($connection instanceof PDO) {
        return $connection;
    }
    if ($connection === null) {
        return null;
    }

    $settings = fairshare_db_settings();
    $host = $settings['host'];
    $port = $settings['port'];
    $dbname = $settings['database'];
    $user = $settings['user'];
    $pass = $settings['password'];
    $sslmode = $settings['sslmode'];

    if (!in_array($sslmode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
        throw new RuntimeException('DB_SSLMODE tidak valid. Gunakan mode SSL PostgreSQL yang didukung.');
    }

    if ($host === '' || $user === '' || $pass === '') {
        $connection = null;
        return null;
    }

    if (!extension_loaded('pdo_pgsql')) {
        throw new RuntimeException('Ekstensi PHP pdo_pgsql belum aktif. Aktifkan ekstensi pada php.ini lalu restart Apache.');
    }

    try {
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslmode};connect_timeout=8";
        $connection = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 8,
        ]);
        return $connection;
    } catch (PDOException $e) {
        $connection = null;
        error_log('FairShare PostgreSQL connection failed: ' . $e->getMessage());
        throw new RuntimeException('Koneksi Supabase gagal. Periksa host, username pooler, password database, jaringan, dan ekstensi pdo_pgsql.');
    }
}

function fairshare_db_status(): string
{
    try {
        return fairshare_db() ? 'connected' : 'not_configured';
    } catch (Throwable $e) {
        return 'error';
    }
}
