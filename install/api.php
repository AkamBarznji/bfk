<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

const LICENSE_VERIFY_URL = 'https://codingest.com/api/verify-varient-license';
const LICENSE_CONNECT_TIMEOUT = 10;
const LICENSE_REQUEST_TIMEOUT = 20;
const ENV_FILE_PATH = __DIR__ . '/../.env';

/*
 * Helper Functions
 */
function sendResponse(string $status, string $message = '', array $data = []): never
{
    echo json_encode(
        ['status' => $status, 'message' => $message, 'data' => $data],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

function currentUrl(array $server): string
{
    $http = 'http';
    if (isset($server['HTTPS']) && $server['HTTPS'] !== 'off') {
        $http = 'https';
    }
    $host = $server['HTTP_HOST'] ?? '';
    $requestUri = $server['REQUEST_URI'] ?? '';
    return $http . '://' . htmlentities($host) . '/' . htmlentities($requestUri);
}

function normalizeLicenseKey(string $licenseKey): string
{
    return preg_replace('/\s+/', '', trim($licenseKey)) ?? '';
}

function getEnvValue(string $content, string $key): string
{
    $pattern = '/^[\t ]*' . preg_quote($key, '/') . '[\t ]*=[\t ]*(.*?)[\t ]*$/m';

    if (!preg_match($pattern, $content, $matches)) {
        return '';
    }

    $value = trim((string)$matches[1]);

    if ($value === '') {
        return '';
    }

    $first = $value[0];
    $last = $value[strlen($value) - 1];

    if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
        $value = substr($value, 1, -1);

        if ($first === '"') {
            $value = str_replace(['\\"', '\\\\'], ['"', '\\'], $value);
        }
    }

    return trim($value);
}

function getExistingLicenseFromEnv(): array
{
    $envPath = ENV_FILE_PATH;

    if (!is_file($envPath) || !is_readable($envPath)) {
        return [
            'configured' => false,
            'purchase_code' => '',
            'license_key' => ''
        ];
    }

    $content = file_get_contents($envPath);

    if ($content === false) {
        return [
            'configured' => false,
            'purchase_code' => '',
            'license_key' => ''
        ];
    }

    $purchaseCode = getEnvValue($content, 'PURCHASE_CODE');
    $licenseKey = normalizeLicenseKey(getEnvValue($content, 'LICENSE_KEY'));

    return [
        'configured' => $purchaseCode !== '' && $licenseKey !== '',
        'purchase_code' => $purchaseCode,
        'license_key' => $licenseKey
    ];
}

function getCurrentDomain(): string
{
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));

    if ($host === '') {
        return '';
    }

    // Remove the port without breaking an IPv6 host enclosed in brackets.
    if (str_starts_with($host, '[')) {
        $end = strpos($host, ']');
        if ($end !== false) {
            $host = substr($host, 1, $end - 1);
        }
    } else {
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
    }

    $host = strtolower(rtrim(trim($host), '.'));

    // Convert internationalized domains to ASCII when Intl is available.
    if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP) && function_exists('idn_to_ascii')) {
        $asciiHost = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($asciiHost !== false) {
            $host = strtolower($asciiHost);
        }
    }

    return $host;
}

function isLocalEnvironment(): bool
{
    $remoteAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $domain = getCurrentDomain();

    if (in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
        return true;
    }

    return in_array($domain, ['localhost', '127.0.0.1', '::1'], true)
        || str_ends_with($domain, '.localhost');
}

function getLicenseDomainCandidates(): array
{
    $domain = getCurrentDomain();

    if ($domain === '') {
        return [];
    }

    $domains = [$domain];

    // www.example.com and example.com should normally represent the same installation.
    if (str_starts_with($domain, 'www.') && strlen($domain) > 4) {
        $domains[] = substr($domain, 4);
    }

    return array_values(array_unique($domains));
}

function parseHttpStatusCode(array $headers): int
{
    foreach ($headers as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', (string)$header, $matches)) {
            return (int)$matches[1];
        }
    }

    return 0;
}

function requestLicenseServerWithCurl(string $url, bool $forceIpv4 = false): array
{
    $curl = curl_init();

    if ($curl === false) {
        return ['success' => false, 'http_code' => 0, 'body' => '', 'error' => 'Could not initialize cURL.'];
    }

    $options = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_CONNECTTIMEOUT => LICENSE_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT => LICENSE_REQUEST_TIMEOUT,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Varient-Installer/3.1.1',
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Cache-Control: no-cache',
            'Connection: close'
        ]
    ];

    if ($forceIpv4 && defined('CURL_IPRESOLVE_V4')) {
        $options[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
    }

    curl_setopt_array($curl, $options);

    $body = curl_exec($curl);
    $error = curl_error($curl);
    $errorNumber = curl_errno($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    curl_close($curl);

    if ($body === false || $errorNumber !== CURLE_OK) {
        return [
            'success' => false,
            'http_code' => $httpCode,
            'body' => '',
            'error' => $error !== '' ? $error : 'Unknown cURL error.'
        ];
    }

    return [
        'success' => true,
        'http_code' => $httpCode,
        'body' => (string)$body,
        'error' => ''
    ];
}

function requestLicenseServerWithStream(string $url): array
{
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return [
            'success' => false,
            'http_code' => 0,
            'body' => '',
            'error' => 'Neither cURL nor allow_url_fopen is available for outgoing HTTPS requests.'
        ];
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => LICENSE_REQUEST_TIMEOUT,
            'ignore_errors' => true,
            'header' => implode("\r\n", [
                'Accept: application/json',
                'Cache-Control: no-cache',
                'Connection: close',
                'User-Agent: Varient-Installer/3.1.1'
            ]) . "\r\n"
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true
        ]
    ]);

    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $httpCode = parseHttpStatusCode(is_array($headers) ? $headers : []);

    if ($body === false) {
        return [
            'success' => false,
            'http_code' => $httpCode,
            'body' => '',
            'error' => 'The server could not open an HTTPS connection to the license server.'
        ];
    }

    return [
        'success' => true,
        'http_code' => $httpCode,
        'body' => (string)$body,
        'error' => ''
    ];
}

function requestLicenseServer(string $licenseKey, string $domain): array
{
    $query = http_build_query(
        ['license_code' => $licenseKey, 'domain' => $domain],
        '',
        '&',
        PHP_QUERY_RFC3986
    );

    $url = LICENSE_VERIFY_URL . '?' . $query;

    if (function_exists('curl_init')) {
        $response = requestLicenseServerWithCurl($url);
        if ($response['success']) {
            return $response;
        }

        // Some shared hosts have broken or unavailable IPv6 routing. Retry once over IPv4.
        $ipv4Response = requestLicenseServerWithCurl($url, true);
        if ($ipv4Response['success']) {
            return $ipv4Response;
        }

        // A few hosting environments have a cURL CA/network configuration problem
        // while PHP streams still work correctly, so use them as a final fallback.
        $streamResponse = requestLicenseServerWithStream($url);
        if ($streamResponse['success']) {
            return $streamResponse;
        }

        return $response;
    }

    return requestLicenseServerWithStream($url);
}

function verifyRemoteLicense(string $licenseKey): array
{
    $licenseKey = normalizeLicenseKey($licenseKey);

    if ($licenseKey === '') {
        return ['success' => false, 'message' => 'Please enter a license key.', 'purchase_code' => ''];
    }

    if (strlen($licenseKey) > 1024) {
        return ['success' => false, 'message' => 'The license key is invalid.', 'purchase_code' => ''];
    }

    $domains = getLicenseDomainCandidates();
    if (empty($domains)) {
        return ['success' => false, 'message' => 'Could not determine the current domain.', 'purchase_code' => ''];
    }

    foreach ($domains as $domain) {
        $response = requestLicenseServer($licenseKey, $domain);

        if (!$response['success']) {
            return [
                'success' => false,
                'message' => 'Could not connect to the license server. Please make sure your hosting allows outgoing HTTPS connections and try again.',
                'purchase_code' => ''
            ];
        }

        $httpCode = (int)$response['http_code'];

        if ($httpCode === 429) {
            return [
                'success' => false,
                'message' => 'Too many license verification requests. Please wait a moment and try again.',
                'purchase_code' => ''
            ];
        }

        if ($httpCode >= 500) {
            return [
                'success' => false,
                'message' => 'The license server is temporarily unavailable. Please try again shortly.',
                'purchase_code' => ''
            ];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            continue;
        }

        $body = trim((string)$response['body']);
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? $body;
        $decoded = json_decode($body, true);

        if (!is_array($decoded) || !array_key_exists('code', $decoded)) {
            return [
                'success' => false,
                'message' => 'The license server returned an invalid response. Please try again.',
                'purchase_code' => ''
            ];
        }

        $purchaseCode = trim((string)$decoded['code']);

        if ($purchaseCode !== '' && strtolower($purchaseCode) !== 'error') {
            return [
                'success' => true,
                'message' => 'License verified successfully.',
                'purchase_code' => $purchaseCode,
                'domain' => $domain
            ];
        }
    }

    return [
        'success' => false,
        'message' => 'Invalid license key or this license is not registered for the current domain.',
        'purchase_code' => ''
    ];
}

function quoteEnvValue(string $value): string
{
    $value = str_replace(["\r", "\n"], '', $value);
    $value = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    return '"' . $value . '"';
}

function strSlug($str, $separator = 'dash', $lowercase = TRUE) {
    $str = trim($str);
    $replace = ($separator == 'dash') ? '-' : '_';
    $trans = [
        '&\#\d+?;' => '', '&\S+?;' => '', '\s+' => $replace, '[^a-z0-9\-\._]' => '',
        $replace . '+' => $replace, $replace . '$' => $replace, '^' . $replace => $replace, '\.+$' => ''
    ];
    $str = strip_tags($str);
    foreach ($trans as $key => $val) {
        $str = preg_replace("#" . $key . "#i", $val, $str);
    }
    if ($lowercase === TRUE) {
        $str = strtolower($str);
    }
    return trim(stripslashes($str));
}

// Check POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse('error', 'Invalid request method.');
}

$action = $_POST['action'] ?? '';

try {
    switch ($action) {
        case 'license':
            $licenseKey = normalizeLicenseKey((string)($_POST['license_key'] ?? ''));

            // If license information has already been added manually to .env,
            // skip remote verification and continue the installation.
            $existingLicense = getExistingLicenseFromEnv();

            if ($existingLicense['configured']) {
                sendResponse('success', 'License information detected in .env.');
            }

            // Local installations do not require remote license verification.
            if (isLocalEnvironment()) {
                sendResponse('success', 'Localhost detected.');
            }

            // Fast-fail for the automatic localhost check.
            if ($licenseKey === 'auto-check') {
                sendResponse('error', 'License verification required.');
            }

            $verification = verifyRemoteLicense($licenseKey);

            if (!$verification['success']) {
                sendResponse('error', $verification['message']);
            }

            // Do not expose the purchase code to the browser. It is fetched again
            // server-side immediately before the final installation is completed.
            sendResponse('success', 'License verified successfully.', [
                'domain' => $verification['domain'] ?? getCurrentDomain()
            ]);
            break;

        case 'check_requirements':
            $results = [];
            $hasError = false;

            // PHP Version
            $phpStatus = version_compare(PHP_VERSION, '8.2.0', '>=');
            $results[] = [
                'name' => 'PHP Version (>= 8.2)',
                'current' => PHP_VERSION,
                'status' => $phpStatus
            ];
            if (!$phpStatus) $hasError = true;

            $extensions = [
                'curl' => 'cURL PHP Extension',
                'fileinfo' => 'Fileinfo PHP Extension',
                'mbstring' => 'Mbstring PHP Extension',
                'intl' => 'intl PHP Extension',
                'gd' => 'GD PHP Extension',
                'exif' => 'Exif PHP Extension'
            ];

            foreach ($extensions as $ext => $label) {
                $status = extension_loaded($ext);
                $results[] = [
                    'name' => $label,
                    'current' => $status ? 'Enabled' : 'Disabled',
                    'status' => $status
                ];
                if (!$status) $hasError = true;
            }

            if ($hasError) {
                sendResponse('error', 'Some system requirements are not met.', $results);
            }
            sendResponse('success', 'All system requirements met.', $results);
            break;

        case 'check_permissions':
            $folders = [
                '../.env',
                '../writable',
                '../uploads/audios',
                '../uploads/blocks',
                '../uploads/event',
                '../uploads/files',
                '../uploads/fonts',
                '../uploads/gallery',
                '../uploads/images',
                '../uploads/logo',
                '../uploads/media',
                '../uploads/profile',
                '../uploads/quiz',
                '../uploads/recipe',
                '../uploads/temp',
                '../uploads/videos'
            ];

            $results = [];
            $allWritable = true;

            foreach ($folders as $path) {
                if ($path === '../.env') {
                    $writable = file_exists(ENV_FILE_PATH)
                        ? is_writable(ENV_FILE_PATH)
                        : is_writable(dirname(ENV_FILE_PATH));
                } else {
                    $writable = is_writable($path);
                }

                $displayName = str_replace('../', '', $path);

                $results[] = [
                    'path' => $displayName,
                    'writable' => $writable
                ];

                if (!$writable) $allWritable = false;
            }

            if (!$allWritable) {
                sendResponse('error', 'Some files/folders are not writable.', $results);
            }
            sendResponse('success', 'Permissions are correct.', $results);
            break;

        case 'test_db':
            $host = $_POST['db_host'] ?? '';
            $name = $_POST['db_name'] ?? '';
            $user = $_POST['db_user'] ?? '';
            $pass = $_POST['db_pass'] ?? '';

            $mysqli = new mysqli($host, $user, $pass, $name);
            if ($mysqli->connect_error) {
                sendResponse('error', 'Connection failed: ' . $mysqli->connect_error);
            }
            $mysqli->close();

            sendResponse('success', 'Database connection successful.');
            break;

        case 'install_db':
            $host = $_POST['db_host'] ?? '';
            $name = $_POST['db_name'] ?? '';
            $user = $_POST['db_user'] ?? '';
            $pass = $_POST['db_pass'] ?? '';

            if (empty($host) || empty($name) || empty($user)) {
                sendResponse('error', 'Database credentials missing.');
            }

            $mysqli = new mysqli($host, $user, $pass, $name);

            if ($mysqli->connect_error) sendResponse('error', 'DB Connection failed.');

            $mysqli->set_charset("utf8");

            $sqlPath = 'config/install_varient.sql';
            if (!file_exists($sqlPath)) {
                sendResponse('error', 'SQL file not found (install_varient.sql). Please upload it.');
            }

            // Check if tables already exist
            $isInstalled = false;
            $checkTable = $mysqli->query("SHOW TABLES LIKE 'users'");
            if ($checkTable && $checkTable->num_rows > 0) {
                $isInstalled = true;
            }

            if (!$isInstalled) {
                $sql = file_get_contents($sqlPath);

                if ($mysqli->multi_query($sql)) {
                    do {
                        if ($result = $mysqli->store_result()) {
                            $result->free();
                        }
                        if ($mysqli->error) {
                            sendResponse('error', 'SQL Import failed at a query: ' . $mysqli->error);
                        }
                    } while ($mysqli->more_results() && $mysqli->next_result());
                } else {
                    sendResponse('error', 'SQL Import failed: ' . $mysqli->error);
                }
            }

            // Write template
            $templatePath = 'config/Database.php';
            if (!file_exists($templatePath)) {
                sendResponse('error', 'Database template file not found.');
            }

            $dbContent = file_get_contents($templatePath);

            $dbContent = str_replace(
                ['{{DB_HOST}}', '{{DB_USER}}', '{{DB_PASS}}', '{{DB_NAME}}'],
                [$host, $user, $pass, $name],
                $dbContent
            );

            $outputPath = '../app/Config/Database.php';
            if (!file_put_contents($outputPath, $dbContent)) {
                sendResponse('error', 'Could not write ../app/Config/Database.php.');
            }

            $mysqli->close();
            sendResponse('success', 'Database installed successfully.');
            break;

        case 'create_admin':
            $host = $_POST['db_host'] ?? '';
            $name = $_POST['db_name'] ?? '';
            $user = $_POST['db_user'] ?? '';
            $pass = $_POST['db_pass'] ?? '';

            if (empty($host) || empty($name) || empty($user)) {
                sendResponse('error', 'Database credentials missing.');
            }

            $username = trim((string)($_POST['admin_username'] ?? ''));
            $email = trim((string)($_POST['admin_email'] ?? ''));
            $password = (string)($_POST['admin_password'] ?? '');
            $timezone = (string)($_POST['timezone'] ?? '');
            $baseUrl = trim((string)($_POST['base_url'] ?? ''));
            $licenseCode = normalizeLicenseKey((string)($_POST['license_key'] ?? ''));

            if ($username === '' || $email === '' || $password === '' || $timezone === '' || $baseUrl === '') {
                sendResponse('error', 'Admin and site settings are incomplete.');
            }

            // If license information has been added manually to .env, use it
            // without remote verification. Otherwise verify the license again
            // on the server before completing the installation.
            $existingLicense = getExistingLicenseFromEnv();

            if ($existingLicense['configured']) {
                $licenseCode = $existingLicense['license_key'];
                $purchaseCode = $existingLicense['purchase_code'];
            } elseif (isLocalEnvironment()) {
                $licenseCode = $licenseCode !== '' ? $licenseCode : 'localhost-license';
                $purchaseCode = '1234';
            } else {
                $verification = verifyRemoteLicense($licenseCode);

                if (!$verification['success']) {
                    sendResponse('error', $verification['message']);
                }

                $purchaseCode = $verification['purchase_code'];
            }

            $mysqli = new mysqli($host, $user, $pass, $name);
            $mysqli->set_charset("utf8mb4");

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $slug = strSlug($username);
            $token = uniqid("", TRUE);
            $token = str_replace(".", "-", $token) . "-" . rand(10000000, 99999999);

            $stmt = $mysqli->prepare("INSERT INTO users 
    (`id`, `username`, `slug`, `email`, `email_status`, `auth_token`, `password`, `role_id`, `status`) 
    VALUES (1, ?, ?, ?, 1, ?, ?, 1, 1)");
            $stmt->bind_param("sssss", $username, $slug, $email, $token, $passwordHash);
            $stmt->execute();

            $stmt2 = $mysqli->prepare("UPDATE config SET timezone= ? WHERE id= 1");
            $stmt2->bind_param("s", $timezone);
            $stmt2->execute();

            $mysqli->close();

            $envContent = "#--------------------------------------------------------------------
# ENVIRONMENT
#--------------------------------------------------------------------
CI_ENVIRONMENT = production

#--------------------------------------------------------------------
# APP
#--------------------------------------------------------------------
app.baseURL = " . quoteEnvValue($baseUrl) . "

#--------------------------------------------------------------------
# LICENSE
#--------------------------------------------------------------------
PURCHASE_CODE = " . quoteEnvValue($purchaseCode) . "
LICENSE_KEY = " . quoteEnvValue($licenseCode) . "

#--------------------------------------------------------------------
# COOKIE
#--------------------------------------------------------------------  
cookie.prefix = 'vr_'";

            if (file_put_contents(ENV_FILE_PATH, $envContent, LOCK_EX) === false) {
                sendResponse('error', 'Could not write .env file.');
            }

            sendResponse('success', 'Installation Completed.');
            break;

        default:
            sendResponse('error', 'Unknown action');
    }

} catch (Throwable $e) {
    sendResponse('error', 'System Error: ' . $e->getMessage());
}
?>