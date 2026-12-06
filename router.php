<?php
declare(strict_types=1);

/**
 * Reverhost / PHP built-in server router for FairShare.
 * Replicates Apache .htaccess rules (mod_rewrite, Options -Indexes, FilesMatch, directory denials).
 */

$root = realpath(__DIR__);
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($uriPath) || $uriPath === '') {
    $uriPath = '/';
}
$uriPath = '/' . ltrim(rawurldecode($uriPath), '/');

$deny403 = static function (): bool {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden';
    return true;
};

// 1. Block hidden files/directories (.env, .git, .htaccess, .local-backup, etc.)
$segments = array_values(array_filter(explode('/', $uriPath), static fn(string $s): bool => $s !== ''));
foreach ($segments as $seg) {
    if ($seg === '..' || str_starts_with($seg, '.')) {
        return $deny403();
    }
}

// 2. Replicate config/.htaccess and data/.htaccess (Require all denied)
if ($segments !== [] && in_array(strtolower($segments[0]), ['config', 'data'], true)) {
    return $deny403();
}

// 3. Replicate root .htaccess FilesMatch denials
$basename = $segments !== [] ? $segments[count($segments) - 1] : '';
if ($basename !== '') {
    if (preg_match('/^(users|groups|tasks|telemetry|activity|preferences-.*)\.json$/i', $basename) === 1) {
        return $deny403();
    }
    if (preg_match('/^(\.env|schema\.sql|db\.php|test-db\.php)$/i', $basename) === 1) {
        return $deny403();
    }
    if (preg_match('/\.(pem|key|p12|log|sql|dump|bak)$/i', $basename) === 1) {
        return $deny403();
    }
}

// 4. Replicate .htaccess RewriteRule ^health/?$ health.php [L]
if ($uriPath === '/health' || $uriPath === '/health/') {
    $healthFile = $root . DIRECTORY_SEPARATOR . 'health.php';
    $_SERVER['SCRIPT_FILENAME'] = $healthFile;
    $_SERVER['SCRIPT_NAME'] = '/health.php';
    $_SERVER['PHP_SELF'] = '/health.php';
    require $healthFile;
    return true;
}

// 5. Map root / to index.php
if ($uriPath === '/') {
    $indexFile = $root . DIRECTORY_SEPARATOR . 'index.php';
    $_SERVER['SCRIPT_FILENAME'] = $indexFile;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    require $indexFile;
    return true;
}

// 6. Resolve target path safely inside $root
$candidate = $root . str_replace('/', DIRECTORY_SEPARATOR, $uriPath);
$realTarget = realpath($candidate);

if ($realTarget === false || ($realTarget !== $root && !str_starts_with($realTarget, $root . DIRECTORY_SEPARATOR))) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '404 Not Found';
    return true;
}

// 7. Replicate Options -Indexes (deny directory listing)
if (is_dir($realTarget)) {
    $dirIndex = $realTarget . DIRECTORY_SEPARATOR . 'index.php';
    if (is_file($dirIndex)) {
        $scriptName = rtrim($uriPath, '/') . '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $dirIndex;
        $_SERVER['SCRIPT_NAME'] = $scriptName;
        $_SERVER['PHP_SELF'] = $scriptName;
        chdir($realTarget);
        require $dirIndex;
        return true;
    }
    return $deny403();
}

// 8. Execute PHP files or delegate static files to built-in server
if (is_file($realTarget)) {
    if (strtolower(pathinfo($realTarget, PATHINFO_EXTENSION)) === 'php') {
        $_SERVER['SCRIPT_FILENAME'] = $realTarget;
        $_SERVER['SCRIPT_NAME'] = $uriPath;
        $_SERVER['PHP_SELF'] = $uriPath;
        chdir(dirname($realTarget));
        require $realTarget;
        return true;
    }
    return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo '404 Not Found';
return true;
