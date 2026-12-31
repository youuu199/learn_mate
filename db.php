<?php
// Load .env from project root without overwriting real environment variables.
(static function (): void {
    $envPath = __DIR__ . '/.env';
    if (!is_readable($envPath)) {
        return;
    }
    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $eqPos));
        $val = trim(substr($line, $eqPos + 1));
        if ($key === '') {
            continue;
        }
        if (
            strlen($val) >= 2 &&
            (($val[0] === '"' && $val[-1] === '"') || ($val[0] === "'" && $val[-1] === "'"))
        ) {
            $val = substr($val, 1, -1);
        }
        if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
            putenv("{$key}={$val}");
            $_ENV[$key] = $val;
        }
    }
})();

$host = getenv('DB_HOST');
$host = ($host !== false && $host !== '') ? $host : 'localhost';

$dbname = getenv('DB_NAME');
$dbname = ($dbname !== false && $dbname !== '') ? $dbname : 'learnmate';

$username = getenv('DB_USER');
$username = ($username !== false && $username !== '') ? $username : 'root';

$password = getenv('DB_PASS');
$password = ($password !== false) ? $password : '';

try {
    $pdo = new PDO(
        "mysql:host={$host};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
    }
    exit('Database connection error. Please try again later.');
}
