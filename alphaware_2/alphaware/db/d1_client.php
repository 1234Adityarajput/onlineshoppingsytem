<?php
/**
 * Cloudflare D1 HTTP API Client & mysqli Compatibility Layer
 *
 * Connects PHP to Cloudflare D1 using environment variables:
 *   CF_ACCOUNT_ID
 *   CF_D1_DATABASE_ID
 *   CF_API_TOKEN
 */

if (!defined('MYSQLI_ASSOC')) {
    define('MYSQLI_ASSOC', 1);
}
if (!defined('MYSQLI_NUM')) {
    define('MYSQLI_NUM', 2);
}
if (!defined('MYSQLI_BOTH')) {
    define('MYSQLI_BOTH', 3);
}

/**
 * Load environment variables from a .env file if present (for local development).
 */
function d1_load_env_file(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        if (
            (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
            (str_starts_with($val, "'") && str_ends_with($val, "'"))
        ) {
            $val = substr($val, 1, -1);
        }
        if ($key !== '' && getenv($key) === false) {
            putenv("$key=$val");
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
        }
    }
}

class D1Result
{
    /** @var array<int, array<string, mixed>> */
    private array $rows;
    private int $cursor = 0;

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function numRows(): int
    {
        return count($this->rows);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    public function fetchArray(int $mode = MYSQLI_BOTH): ?array
    {
        if ($this->cursor >= count($this->rows)) {
            return null;
        }
        $assoc = $this->rows[$this->cursor++];
        if ($mode === MYSQLI_ASSOC) {
            return $assoc;
        }
        if ($mode === MYSQLI_NUM) {
            return array_values($assoc);
        }
        // MYSQLI_BOTH: combine numeric and associative keys
        return array_merge(array_values($assoc), $assoc);
    }
}

class D1Connection
{
    private string $accountId;
    private string $databaseId;
    private string $apiToken;
    public string $lastError = '';

    public function __construct(string $accountId, string $databaseId, string $apiToken)
    {
        $this->accountId = $accountId;
        $this->databaseId = $databaseId;
        $this->apiToken = $apiToken;
    }

    /**
     * Normalize MySQL-isms in legacy queries for SQLite / Cloudflare D1.
     */
    private function normalizeSql(string $sql): string
    {
        // Quote unquoted `transaction` table name (reserved keyword in SQLite)
        $sql = preg_replace('/\b(FROM|INTO|UPDATE|JOIN)\s+transaction\b/i', '$1 "transaction"', $sql);
        $sql = preg_replace('/\btransaction\./i', '"transaction".', $sql);
        return $sql;
    }

    /**
     * Execute a SQL query against Cloudflare D1 HTTP API.
     *
     * @return D1Result|bool
     */
    public function query(string $sql)
    {
        $this->lastError = '';
        $GLOBALS['__d1_last_error'] = '';

        if ($this->accountId === '' || $this->databaseId === '' || $this->apiToken === '') {
            $this->lastError = 'Cloudflare D1 credentials are not configured (CF_ACCOUNT_ID, CF_D1_DATABASE_ID, CF_API_TOKEN).';
            $GLOBALS['__d1_last_error'] = $this->lastError;
            return false;
        }

        $normalizedSql = $this->normalizeSql($sql);
        $url = sprintf(
            'https://api.cloudflare.com/client/v4/accounts/%s/d1/database/%s/query',
            rawurlencode($this->accountId),
            rawurlencode($this->databaseId)
        );

        $payload = json_encode(['sql' => $normalizedSql], JSON_UNESCAPED_UNICODE);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiToken,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 30,
        ]);

        $response = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $curlErr !== '') {
            $this->lastError = 'D1 HTTP error: ' . $curlErr;
            $GLOBALS['__d1_last_error'] = $this->lastError;
            return false;
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || empty($decoded['success']) || $httpCode >= 400) {
            $errMsg = 'Unknown D1 error';
            if (!empty($decoded['errors'][0]['message'])) {
                $errMsg = $decoded['errors'][0]['message'];
            }
            $this->lastError = "D1 query failed (HTTP $httpCode): $errMsg";
            $GLOBALS['__d1_last_error'] = $this->lastError;
            return false;
        }

        $firstResult = $decoded['result'][0] ?? [];
        $trimmed = ltrim($normalizedSql);
        $isRead = preg_match('/^(SELECT|PRAGMA|WITH|EXPLAIN)\b/i', $trimmed) === 1;

        if ($isRead) {
            $rows = $firstResult['results'] ?? [];
            return new D1Result(is_array($rows) ? $rows : []);
        }

        return true;
    }
}

function d1_create_connection(): D1Connection
{
    // Load .env from project root or app root if running locally
    d1_load_env_file(dirname(__DIR__, 3) . '/.env');
    d1_load_env_file(dirname(__DIR__) . '/.env');

    $accountId = (string) (getenv('CF_ACCOUNT_ID') ?: '');
    $databaseId = (string) (getenv('CF_D1_DATABASE_ID') ?: '');
    $apiToken = (string) (getenv('CF_API_TOKEN') ?: '');

    return new D1Connection($accountId, $databaseId, $apiToken);
}

// Register mysqli_* compatibility functions when PHP's native mysqli extension is not loaded
if (!function_exists('mysqli_connect')) {
    function mysqli_connect($host = null, $user = null, $password = null, $database = null)
    {
        return d1_create_connection();
    }
}

if (!function_exists('mysqli_query')) {
    function mysqli_query($conn, string $query)
    {
        if ($conn instanceof D1Connection) {
            return $conn->query($query);
        }
        return false;
    }
}

if (!function_exists('mysqli_fetch_array')) {
    function mysqli_fetch_array($result, int $mode = MYSQLI_BOTH)
    {
        if ($result instanceof D1Result) {
            return $result->fetchArray($mode);
        }
        return null;
    }
}

if (!function_exists('mysqli_num_rows')) {
    function mysqli_num_rows($result): int
    {
        if ($result instanceof D1Result) {
            return $result->numRows();
        }
        return 0;
    }
}

if (!function_exists('mysqli_error')) {
    function mysqli_error($conn = null): string
    {
        if ($conn instanceof D1Connection) {
            return $conn->lastError;
        }
        return (string) ($GLOBALS['__d1_last_error'] ?? '');
    }
}

if (!function_exists('mysql_error')) {
    function mysql_error($conn = null): string
    {
        return mysqli_error($conn);
    }
}

if (!function_exists('mysql_query')) {
    function mysql_query(string $query, $conn = null)
    {
        if ($conn instanceof D1Connection) {
            return $conn->query($query);
        }
        if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof D1Connection) {
            return $GLOBALS['conn']->query($query);
        }
        return false;
    }
}
