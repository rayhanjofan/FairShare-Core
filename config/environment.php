<?php
declare(strict_types=1);

/**
 * FairShare's single environment source.
 * Process/platform environment variables (e.g. Render) take priority, with data/.env as local fallback.
 * Parsing is separated so local tests can exercise it with fixture contents.
 */
function fairshare_env_path(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . '.env';
}

/** @return array<string, string> */
function fairshare_parse_env_contents(string $contents): array
{
    $values = [];
    foreach (preg_split('/\r\n|\n|\r/', $contents) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        if ($key !== '') {
            $values[$key] = trim(trim($value), " \t\n\r\0\x0B\"'");
        }
    }
    return $values;
}

/** Read a configuration key from process environment first, falling back to data/.env. */
function fairshare_env(string $key, string $default = ''): string
{
    $envValue = getenv($key);
    if (is_string($envValue) && $envValue !== '') {
        return $envValue;
    }
    if (isset($_ENV[$key]) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }
    if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return $_SERVER[$key];
    }

    static $values = null;
    if (!is_array($values)) {
        $path = fairshare_env_path();
        $contents = is_file($path) ? file_get_contents($path) : false;
        $values = is_string($contents) ? fairshare_parse_env_contents($contents) : [];
    }
    return $values[$key] ?? $default;
}

/** Resolve database settings without opening a connection (also usable by tests). */
function fairshare_db_settings(?callable $env = null): array
{
    $env ??= 'fairshare_env';
    $database = trim($env('DB_DATABASE'));
    if ($database === '') {
        $database = trim($env('DB_NAME'));
    }

    $sslmode = strtolower(trim($env('DB_SSLMODE', 'require')));

    return [
        'host' => $env('DB_HOST'),
        'port' => $env('DB_PORT', '5432'),
        'database' => $database !== '' ? $database : 'postgres',
        'user' => $env('DB_USER'),
        'password' => $env('DB_PASSWORD'),
        'sslmode' => $sslmode !== '' ? $sslmode : 'require',
    ];
}
