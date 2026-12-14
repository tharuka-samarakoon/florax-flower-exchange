<?php
// Railway resolves service references in the app's environment, not in PHP.
function dbSetting(string $key, string $fallback = ''): string {
    $value = getenv($key);
    return $value === false || $value === '' ? $fallback : $value;
}

function databaseSettings(): array {
    $railway = (bool)(getenv('RAILWAY_PROJECT_ID') || getenv('RAILWAY_ENVIRONMENT_ID'));
    $url = parse_url(dbSetting('MYSQL_URL')) ?: [];
    $host = dbSetting('FLORAX_DB_HOST', dbSetting('MYSQLHOST', $url['host'] ?? ($railway ? 'mysql.railway.internal' : '127.0.0.1')));
    $local = !$railway && in_array($host, ['127.0.0.1','localhost','::1'], true);
    $port = dbSetting('FLORAX_DB_PORT', dbSetting('MYSQLPORT', $url['port'] ?? ($local ? '3308' : '3306')));
    $db = dbSetting('FLORAX_DB_NAME', dbSetting('MYSQLDATABASE', rawurldecode(ltrim($url['path'] ?? '', '/')) ?: 'flower_exchange'));
    $user = dbSetting('FLORAX_DB_USER', dbSetting('MYSQLUSER', rawurldecode($url['user'] ?? 'root')));
    $pass = dbSetting('FLORAX_DB_PASS', dbSetting('MYSQLPASSWORD', dbSetting('MYSQL_ROOT_PASSWORD', rawurldecode($url['pass'] ?? ''))));
    if ($railway && $pass === '') throw new RuntimeException('DB_PASSWORD_MISSING');
    foreach ([$host,$port,$db,$user,$pass] as $value) {
        if (str_starts_with($value, '$' . '{{')) throw new RuntimeException('DB_REFERENCE_UNRESOLVED');
    }
    if (!preg_match('/^[a-zA-Z0-9_.:-]+$/D', $host) || !ctype_digit($port) || $port < 1 || $port > 65535
        || !preg_match('/^[a-zA-Z0-9_-]+$/D', $db)) throw new RuntimeException('DB_CONFIG_INVALID');
    $ports = $local ? array_unique([$port, '3306','3308']) : [$port];
    return [$host,$ports,$db,$user,$pass];
}

function dbIssue(Throwable $error): string {
    if (preg_match('/^DB_[A-Z_]+$/D', $error->getMessage())) return $error->getMessage();
    $number = (int)($error->errorInfo[1] ?? $error->getCode());
    error_log('FloraX MySQL error code ' . $number);
    return match ($number) {
        1045, 1698 => 'DB_AUTH_FAILED',
        1044, 1142, 1227 => 'DB_PERMISSION_DENIED',
        1049 => 'DB_UNKNOWN_DATABASE',
        2002, 2003, 2005 => str_contains($error->getMessage(), 'getaddrinfo') || $number === 2005
            ? 'DB_HOST_UNRESOLVED' : 'DB_UNREACHABLE',
        2006, 2013 => 'DB_CONNECTION_LOST',
        1054, 1146 => 'DB_SCHEMA_INCOMPLETE',
        default => 'DB_QUERY_FAILED'
    };
}

function db(): PDO {
    static $connection = null;
    if ($connection) return $connection;
    if (!extension_loaded('pdo_mysql')) throw new RuntimeException('DB_DRIVER_MISSING');
    [$host,$ports,$db,$user,$pass] = databaseSettings();
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ];
    foreach ($ports as $port) {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $options);
            break;
        } catch (PDOException $error) {
            if (!in_array((int)($error->errorInfo[1] ?? 0), [2002,2003], true) || $port === end($ports)) throw $error;
        }
    }
    try {
        $pdo->exec("USE `$db`");
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) !== 1049 || $db !== 'flower_exchange') throw $error;
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$db`");
    }
    if (!$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn()) {
        initializeEmptyDatabase($pdo);
    }
    return $connection = $pdo;
}

// An existing but empty Railway database also needs setup. Never replay reset statements.
function initializeEmptyDatabase(PDO $pdo): void {
    if (!$pdo->query("SELECT GET_LOCK('florax_init', 8)")->fetchColumn()) {
        throw new RuntimeException('DB_SETUP_BUSY');
    }
    try {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('users', $tables, true)) return;
        if ($tables) throw new RuntimeException('DB_SCHEMA_INCOMPLETE');
        $sql = file_get_contents(__DIR__ . '/database/flower_exchange.sql');
        $start = strpos($sql, 'CREATE TABLE users(');
        if ($start === false) throw new RuntimeException('DB_SETUP_INVALID');
        $schema = preg_replace('/^--.*$/m', '', substr($sql, $start));
        $statements = array_filter(array_map('trim', explode(';', $schema)));
        foreach ($statements as $statement) {
            if (!preg_match('/^(CREATE TABLE|INSERT INTO) [a-z_]+\(/', $statement)) {
                throw new RuntimeException('DB_SETUP_INVALID');
            }
        }
        foreach ($statements as $statement) {
            if (!$pdo->inTransaction() && str_starts_with($statement, 'INSERT INTO')) $pdo->beginTransaction();
            $pdo->exec($statement);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('florax_init')")->fetchColumn();
    }
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function require_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        echo json_encode(['ok'=>false,'message'=>'Security token expired. Refresh the page and try again.']);
        exit;
    }
}
?>
