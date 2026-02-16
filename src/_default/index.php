<?php
/**
 * All-in-one PHP Stack Inspector
 * --------------------------------
 * Single file to drop inside a container and see:
 * - PHP version, SAPI, extensions
 * - INI files
 * - Opcache, memory, limits
 * - Docker / OS / hostname clues
 * - Web server info
 * - Env vars (with naive secret filter)
 * - Composer presence, git info, etc. when possible
 *
 * ⚠️ À NE PAS UTILISER EN PROD (vraiment).
 */

declare(strict_types=1);

/*----------------- Config minimale -----------------*/

$TITLE = 'PHP Stack Inspector';
$SECRET_PATTERNS = [
    'password', 'passwd', 'pass', 'secret', 'key', 'token', 'apikey', 'api_key',
    'authorization', 'auth', 'cookie', 'jwt', 'ssh', 'private'
];

/*----------------- Helpers -----------------*/

function h(?string $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function yesNo(bool $v): string {
    return $v ? '✅' : '❌';
}

function bytesToHuman($bytes): string {
    if (!is_numeric($bytes)) {
        return (string)$bytes;
    }
    $units = ['B','KB','MB','GB','TB'];
    $bytes = (float)$bytes;
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return sprintf('%.2f&nbsp;%s', $bytes, $units[$i]);
}

function iniBytesToHuman(string $val): string {
    $val = trim($val);
    if ($val === '' || $val === '-1') {
        return $val === '-1' ? 'Illimité (-1)' : 'Non défini';
    }
    $last = strtolower($val[strlen($val)-1]);
    $num = (float)$val;
    switch ($last) {
        case 'g': $num *= 1024;
        case 'm': $num *= 1024;
        case 'k': $num *= 1024;
    }
    return bytesToHuman($num) . " ({$val})";
}

function looksLikeSecretKey(string $name): bool {
    global $SECRET_PATTERNS;
    $n = strtolower($name);
    foreach ($SECRET_PATTERNS as $pat) {
        if (str_contains($n, $pat)) {
            return true;
        }
    }
    return false;
}

function readFileSafe(string $path, int $max = 8192): ?string {
    if (!is_readable($path) || is_dir($path)) {
        return null;
    }
    $c = @file_get_contents($path, false, null, 0, $max);
    return $c === false ? null : trim($c);
}

function shellExecSafe(string $cmd): ?string {
    if (!function_exists('shell_exec')) {
        return null;
    }
    $out = @shell_exec($cmd . ' 2>/dev/null');
    return $out ? trim($out) : null;
}

/*----------------- Service checks helpers -----------------*/

function checkTcp(string $host, int $port, float $timeout = 2.0): array {
    $t0 = microtime(true);
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
    $ms = round((microtime(true) - $t0) * 1000, 1);
    if ($fp) {
        fclose($fp);
        return ['ok' => true, 'ms' => $ms, 'error' => null];
    }
    return ['ok' => false, 'ms' => $ms, 'error' => "$errstr ($errno)"];
}

function checkHttp(string $url, float $timeout = 2.0): array {
    $t0 = microtime(true);
    $ctx = stream_context_create(['http' => [
        'timeout' => $timeout,
        'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $ms = round((microtime(true) - $t0) * 1000, 1);
    $status = null;
    if (isset($http_response_header[0]) && preg_match('{HTTP/\S+\s+(\d+)}', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return ['ok' => $status !== null && $status < 500, 'status' => $status, 'ms' => $ms, 'body' => $body];
}

function checkPdo(): array {
    $host = $_ENV['MARIADB_HOST'] ?? $_SERVER['MARIADB_HOST'] ?? 'db';
    $db   = $_ENV['MARIADB_DATABASE'] ?? $_SERVER['MARIADB_DATABASE'] ?? 'devenv';
    $user = $_ENV['MARIADB_USER'] ?? $_SERVER['MARIADB_USER'] ?? 'root';
    $pass = $_ENV['MARIADB_PASSWORD'] ?? $_SERVER['MARIADB_PASSWORD'] ?? 'rootpass';
    $t0 = microtime(true);
    try {
        $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
            PDO::ATTR_TIMEOUT => 2,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $version = $pdo->query('SELECT VERSION()')->fetchColumn();
        $ms = round((microtime(true) - $t0) * 1000, 1);
        return ['ok' => true, 'ms' => $ms, 'version' => $version, 'error' => null];
    } catch (\Throwable $e) {
        $ms = round((microtime(true) - $t0) * 1000, 1);
        return ['ok' => false, 'ms' => $ms, 'version' => null, 'error' => $e->getMessage()];
    }
}

function statusIcon(bool $ok): string {
    return $ok ? '<span class="status-ok">OK</span>' : '<span class="status-ko">KO</span>';
}

function queryEs(string $url, ?string $postBody = null, float $timeout = 3.0): array {
    $opts = [
        'http' => [
            'timeout' => $timeout,
            'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\n",
        ],
    ];
    if ($postBody !== null) {
        $opts['http']['method'] = 'POST';
        $opts['http']['content'] = $postBody;
    }
    $ctx = stream_context_create($opts);
    $raw = @file_get_contents($url, false, $ctx);
    $status = null;
    if (isset($http_response_header[0]) && preg_match('{HTTP/\S+\s+(\d+)}', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $data = $raw ? json_decode($raw, true) : null;
    return ['status' => $status, 'data' => $data, 'raw' => $raw];
}

/*----------------- Collecte d'infos -----------------*/

$phpVersion      = PHP_VERSION;
$phpSapi         = PHP_SAPI;
$phpOs           = PHP_OS;
$phpInterface    = $_SERVER['SERVER_SOFTWARE'] ?? 'N/A';
$memoryLimit     = ini_get('memory_limit') ?: 'N/A';
$uploadMax       = ini_get('upload_max_filesize') ?: 'N/A';
$postMax         = ini_get('post_max_size') ?: 'N/A';
$maxExec         = ini_get('max_execution_time') ?: 'N/A';
$displayErrors   = ini_get('display_errors') ?: '0';

$loadedExtensions = get_loaded_extensions();
sort($loadedExtensions);

$iniMain     = php_ini_loaded_file();
$iniScanned  = php_ini_scanned_files();

$opcache = function_exists('opcache_get_status')
    ? @opcache_get_status(false) ?: null
    : null;

$env = $_SERVER + $_ENV; // fusion basique

// OS & Docker hints
$osRelease   = readFileSafe('/etc/os-release');
$cgroup      = readFileSafe('/proc/1/cgroup', 4096);
$inDocker    = false;
if ($cgroup && (str_contains($cgroup, 'docker') || str_contains($cgroup, 'kubepods'))) {
    $inDocker = true;
}
if (is_file('/.dockerenv')) {
    $inDocker = true;
}

$hostname    = gethostname() ?: ($_SERVER['HOSTNAME'] ?? 'N/A');
$whoami      = function_exists('get_current_user') ? get_current_user() : 'N/A';

$composer    = shellExecSafe('composer --version');
$gitBranch   = shellExecSafe('git rev-parse --abbrev-ref HEAD');
$gitCommit   = shellExecSafe('git rev-parse --short HEAD');

$documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
$scriptFile   = __FILE__;
$cwd          = getcwd();

/*----------------- Service connectivity checks -----------------*/

$services = [
    'MariaDB'       => ['check' => 'tcp',  'host' => 'db',            'port' => 3306],
    'Elasticsearch' => ['check' => 'http', 'url'  => 'http://elasticsearch:9200'],
    'Kibana'        => ['check' => 'http', 'url'  => 'http://kibana:5601/api/status'],
    'APM Server'    => ['check' => 'http', 'url'  => 'http://apm-server:8200'],
    'Redis'         => ['check' => 'tcp',  'host' => 'redis',         'port' => 6379],
    'RabbitMQ'      => ['check' => 'tcp',  'host' => 'rabbitmq',      'port' => 5672],
    'Mailhog SMTP'  => ['check' => 'tcp',  'host' => 'mailhog',      'port' => 1025],
    'Docker Proxy'  => ['check' => 'http', 'url'  => 'http://docker-socket-proxy:2375/version'],
];

$serviceResults = [];
foreach ($services as $name => $cfg) {
    if ($cfg['check'] === 'tcp') {
        $serviceResults[$name] = checkTcp($cfg['host'], $cfg['port']);
        $serviceResults[$name]['target'] = $cfg['host'] . ':' . $cfg['port'];
    } else {
        $serviceResults[$name] = checkHttp($cfg['url']);
        $serviceResults[$name]['target'] = $cfg['url'];
    }
}

// PDO deep check (MariaDB)
$pdoResult = checkPdo();

/*----------------- Logging pipeline checks -----------------*/

$logDir = '/var/logs/web';
$logDirExists   = is_dir($logDir);
$logDirWritable = $logDirExists && is_writable($logDir);
$logFiles = [];
if ($logDirExists) {
    foreach (glob("$logDir/*.log") as $f) {
        $logFiles[basename($f)] = filesize($f);
    }
}

$phpErrorLog = ini_get('error_log') ?: '(not set)';
$phpErrorLogOk = str_starts_with($phpErrorLog, $logDir);

// Write test via error_log()
$errorLogTestOk = false;
if ($logDirWritable && $phpErrorLogOk) {
    $errMarker = '[inspector-test] ' . date('Y-m-d H:i:s') . ' pid=' . getmypid();
    @error_log($errMarker);
    if (is_readable($phpErrorLog)) {
        $tail = @file_get_contents($phpErrorLog, false, null, max(0, filesize($phpErrorLog) - 512));
        $errorLogTestOk = $tail && str_contains($tail, $errMarker);
    }
}

/*----------------- Pipeline end-to-end test -----------------*/

$esBaseUrl    = 'http://elasticsearch:9200';
$esReachable  = $serviceResults['Elasticsearch']['ok'] ?? false;
$pipelineTest = null;
$esDocCount   = null;
$esRecentDocs = [];

// Always check ES doc count + recent docs if reachable
if ($esReachable) {
    $countRes = queryEs("$esBaseUrl/filebeat-*/_count");
    if ($countRes['data']) {
        $esDocCount = $countRes['data']['count'] ?? null;
    }

    // Fetch 5 most recent docs
    $recentRes = queryEs("$esBaseUrl/filebeat-*/_search", json_encode([
        'size' => 5,
        'sort' => [['@timestamp' => 'desc']],
        '_source' => ['@timestamp', 'message', 'log.file.path', 'json'],
    ]));
    if ($recentRes['data'] && isset($recentRes['data']['hits']['hits'])) {
        $esRecentDocs = $recentRes['data']['hits']['hits'];
    }
}

// Pipeline test: triggered by ?test-pipeline or ?test-pipeline=check&m=MARKER
$testLogFile = "$logDir/pipeline-test.log";
$testAction  = $_GET['test-pipeline'] ?? null;
$testMarker  = $_GET['m'] ?? null;

if ($testAction !== null) {
    $pipelineTest = [
        'marker'   => null,
        'writeOk'  => false,
        'onDisk'   => false,
        'esFound'  => false,
        'esHits'   => 0,
        'esError'  => null,
        'esRaw'    => null,
    ];

    if ($testAction !== 'check' || !$testMarker) {
        // Step 1: Write a new marker
        $testMarker = 'pipeline-test-' . bin2hex(random_bytes(8));
        $logLine = json_encode([
            'timestamp' => date('c'),
            'level'     => 'info',
            'message'   => $testMarker,
            'source'    => 'stack-inspector',
            'pipeline_test' => true,
        ]);
        $pipelineTest['writeOk'] = @file_put_contents($testLogFile, $logLine . "\n", FILE_APPEND | LOCK_EX) !== false;
    } else {
        // Re-check mode: marker already written
        $pipelineTest['writeOk'] = true;
    }

    $pipelineTest['marker'] = $testMarker;

    // Step 2: Verify marker is on disk
    if (is_readable($testLogFile)) {
        $tail = @file_get_contents($testLogFile, false, null, max(0, filesize($testLogFile) - 4096));
        $pipelineTest['onDisk'] = $tail && str_contains($tail, $testMarker);
    }

    // Step 3: Search ES for the marker
    if ($esReachable) {
        $searchRes = queryEs("$esBaseUrl/filebeat-*/_search", json_encode([
            'size' => 1,
            'query' => [
                'bool' => [
                    'should' => [
                        ['match_phrase' => ['message'      => $testMarker]],
                        ['match_phrase' => ['json.message' => $testMarker]],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
        ]));
        if ($searchRes['data']) {
            $pipelineTest['esHits'] = $searchRes['data']['hits']['total']['value'] ?? 0;
            $pipelineTest['esFound'] = $pipelineTest['esHits'] > 0;
        } elseif ($searchRes['status'] === null) {
            $pipelineTest['esError'] = 'ES unreachable';
        } else {
            $pipelineTest['esError'] = 'HTTP ' . $searchRes['status'];
        }
        $pipelineTest['esRaw'] = $searchRes['raw'];
    } else {
        $pipelineTest['esError'] = 'Elasticsearch not reachable';
    }
}

/*----------------- Docker Socket Proxy checks -----------------*/

$dockerProxyUrl = 'http://docker-socket-proxy:2375';
$dockerInfo     = null;
$dockerVersion  = null;
$dockerContainers = [];
$dockerImages     = [];
$dockerNetworks   = [];
$dockerVolumes    = [];
$dockerProxyOk    = false;

$dockerPing = checkHttp("$dockerProxyUrl/version", 2.0);
$dockerProxyOk = $dockerPing['ok'] ?? false;

if ($dockerProxyOk) {
    $infoRes = queryEs("$dockerProxyUrl/info");
    if ($infoRes['data']) {
        $dockerInfo = $infoRes['data'];
    }

    $verRes = queryEs("$dockerProxyUrl/version");
    if ($verRes['data']) {
        $dockerVersion = $verRes['data'];
    }

    $ctRes = queryEs("$dockerProxyUrl/containers/json?all=true");
    if ($ctRes['data'] && is_array($ctRes['data'])) {
        $dockerContainers = $ctRes['data'];
    }

    $imgRes = queryEs("$dockerProxyUrl/images/json");
    if ($imgRes['data'] && is_array($imgRes['data'])) {
        $dockerImages = $imgRes['data'];
    }

    $netRes = queryEs("$dockerProxyUrl/networks");
    if ($netRes['data'] && is_array($netRes['data'])) {
        $dockerNetworks = $netRes['data'];
    }

    $volRes = queryEs("$dockerProxyUrl/volumes");
    if ($volRes['data'] && isset($volRes['data']['Volumes']) && is_array($volRes['data']['Volumes'])) {
        $dockerVolumes = $volRes['data']['Volumes'];
    }
}

/*----------------- Elastic APM checks -----------------*/

$apmExtLoaded    = extension_loaded('elastic_apm');
$apmEnabled      = ini_get('elastic_apm.enabled') ?: 'N/A';
$apmServiceName  = ini_get('elastic_apm.service_name') ?: 'N/A';
$apmServerUrl    = ini_get('elastic_apm.server_url') ?: 'N/A';
$apmEnvironment  = ini_get('elastic_apm.environment') ?: 'N/A';
$apmEnvOverride  = $_ENV['ELASTIC_APM_ENABLED'] ?? $_SERVER['ELASTIC_APM_ENABLED'] ?? null;

// Effective state: env var overrides ini
$apmEffective = false;
if ($apmEnvOverride !== null) {
    $apmEffective = in_array(strtolower($apmEnvOverride), ['true', '1', 'on'], true);
} else {
    $apmEffective = in_array(strtolower((string)$apmEnabled), ['true', '1', 'on'], true);
}

/*----------------- HTML -----------------*/

// Default tab: switch to infra when pipeline test is active
$defaultTab = ($testAction !== null) ? 'infra' : 'php';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title><?= h($TITLE) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fira+Code:wght@400;500&family=Outfit:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
</head>
<body>
<div class="layout">
    <header>
        <div class="title-block">
            <div class="title-pill"><?= __FILE__ ?></div>
            <h1><?= h($TITLE) ?></h1>
            <p class="subtitle">
                Vue synthétique de la stack <strong>PHP / Docker / OS</strong>
            </p>
            <p class="tagline">Ne laisse jamais ce fichier en production.</p>
            <div class="pill-row">
                <div class="pill"><strong>PHP</strong> <?= h($phpVersion) ?></div>
                <div class="pill"><strong>SAPI</strong> <?= h($phpSapi) ?></div>
                <div class="pill"><strong>OS</strong> <?= h($phpOs) ?></div>
                <div class="pill"><strong>Server</strong> <?= h($phpInterface) ?></div>
                <div class="pill"><strong>Docker</strong> <?= $inDocker ? 'Probable' : 'Non détecté' ?></div>
                <div class="pill"><strong>Host</strong> <?= h($hostname) ?></div>
                <div class="pill"><strong>User</strong> <?= h($whoami) ?></div>
                <?php if ($gitBranch): ?>
                    <div class="pill"><strong>Git</strong> <?= h($gitBranch) ?>@<?= h((string)$gitCommit) ?></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="warning">Infos sensibles possibles.<br>Supprime après usage.</div>
    </header>

    <nav class="tabs">
        <button class="tab<?= $defaultTab === 'php' ? ' active' : '' ?>" data-tab="php">PHP Runtime</button>
        <button class="tab<?= $defaultTab === 'system' ? ' active' : '' ?>" data-tab="system">System</button>
        <button class="tab<?= $defaultTab === 'infra' ? ' active' : '' ?>" data-tab="infra">Infrastructure</button>
        <button class="tab<?= $defaultTab === 'docker' ? ' active' : '' ?>" data-tab="docker">Docker</button>
    </nav>

    <main>
        <!-- ==================== PHP Runtime ==================== -->
        <div class="tab-panel<?= $defaultTab === 'php' ? ' active' : '' ?>" id="tab-php">
            <div class="grid-2">
                <div>
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Runtime &amp; Limits</div>
                                <div class="card-sub">Paramètres clés de l'exécution PHP</div>
                            </div>
                            <div class="label">core</div>
                        </div>
                        <table>
                            <tr>
                                <td class="key">PHP Version</td>
                                <td class="val"><?= h($phpVersion) ?></td>
                            </tr>
                            <tr>
                                <td class="key">SAPI</td>
                                <td class="val"><?= h($phpSapi) ?></td>
                            </tr>
                            <tr>
                                <td class="key">Memory limit</td>
                                <td class="val"><?= iniBytesToHuman($memoryLimit) ?></td>
                            </tr>
                            <tr>
                                <td class="key">upload_max_filesize</td>
                                <td class="val"><?= iniBytesToHuman($uploadMax) ?></td>
                            </tr>
                            <tr>
                                <td class="key">post_max_size</td>
                                <td class="val"><?= iniBytesToHuman($postMax) ?></td>
                            </tr>
                            <tr>
                                <td class="key">max_execution_time</td>
                                <td class="val"><?= h((string)$maxExec) ?> s</td>
                            </tr>
                            <tr>
                                <td class="key">display_errors</td>
                                <td class="val"><?= $displayErrors ? 'On ⚠️' : 'Off ✅' ?></td>
                            </tr>
                        </table>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">PHP Extensions</div>
                                <div class="card-sub">Ce qui est réellement chargé</div>
                            </div>
                            <div class="label"><?= count($loadedExtensions) ?> ext</div>
                        </div>
                        <div class="ext-grid">
                            <?php foreach ($loadedExtensions as $ext): ?>
                                <div class="ext-pill">
                                    <?= h($ext) ?>
                                    <?php if (in_array($ext, ['pdo_mysql','mysqli','pgsql','redis','curl','swoole','xdebug','opcache'], true)): ?>
                                        <span>•</span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="hint">
                            <code>•</code> = extensions souvent critiques (db, perf, debug).
                        </div>
                    </div>
                </div>

                <div>
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Opcache &amp; Performance</div>
                                <div class="card-sub">État rapide du cache opcode</div>
                            </div>
                            <div class="label">perf</div>
                        </div>
                        <?php if ($opcache && !empty($opcache['opcache_enabled'])): ?>
                            <table>
                                <tr>
                                    <td class="key">opcache_enabled</td>
                                    <td class="val"><?= yesNo((bool)$opcache['opcache_enabled']) ?></td>
                                </tr>
                                <tr>
                                    <td class="key">memory_usage</td>
                                    <td class="val">
                                        <?= bytesToHuman($opcache['memory_usage']['used_memory'] ?? 0) ?> used /
                                        <?= bytesToHuman($opcache['memory_usage']['free_memory'] ?? 0) ?> free
                                    </td>
                                </tr>
                                <tr>
                                    <td class="key">cached scripts</td>
                                    <td class="val"><?= h((string)($opcache['opcache_statistics']['num_cached_scripts'] ?? 0)) ?></td>
                                </tr>
                                <tr>
                                    <td class="key">hits / misses</td>
                                    <td class="val">
                                        <?= h((string)($opcache['opcache_statistics']['hits'] ?? 0)) ?>
                                        hits /
                                        <?= h((string)($opcache['opcache_statistics']['misses'] ?? 0)) ?> misses
                                    </td>
                                </tr>
                            </table>
                        <?php else: ?>
                            <div class="hint">
                                <?= function_exists('opcache_get_status')
                                    ? "Opcache semble désactivé sur cette stack."
                                    : "Fonction opcache_get_status indisponible sur ce runtime."; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Configuration PHP (INI)</div>
                                <div class="card-sub">Fichiers de configuration chargés</div>
                            </div>
                            <div class="label">ini</div>
                        </div>
                        <table>
                            <tr>
                                <td class="key">php.ini principal</td>
                                <td class="val"><?= h((string)($iniMain ?: 'Non trouvé')) ?></td>
                            </tr>
                            <tr>
                                <td class="key">Scanned ini</td>
                                <td class="val">
                                    <?php if ($iniScanned): ?>
                                        <code><?= h($iniScanned) ?></code>
                                    <?php else: ?>
                                        Aucun ou indisponible
                                    <?php endif; ?>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== System ==================== -->
        <div class="tab-panel<?= $defaultTab === 'system' ? ' active' : '' ?>" id="tab-system">
            <div class="grid-2">
                <div>
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Container / OS Context</div>
                                <div class="card-sub">Indices sur le runtime sous-jacent</div>
                            </div>
                            <div class="label"><?= $inDocker ? 'docker' : 'host' ?></div>
                        </div>
                        <table>
                            <tr>
                                <td class="key">Hostname</td>
                                <td class="val"><?= h($hostname) ?></td>
                            </tr>
                            <tr>
                                <td class="key">User</td>
                                <td class="val"><?= h($whoami) ?></td>
                            </tr>
                            <tr>
                                <td class="key">DOCUMENT_ROOT</td>
                                <td class="val"><?= h((string)$documentRoot) ?></td>
                            </tr>
                            <tr>
                                <td class="key">Script</td>
                                <td class="val"><code><?= h($scriptFile) ?></code></td>
                            </tr>
                            <tr>
                                <td class="key">CWD</td>
                                <td class="val"><code><?= h((string)$cwd) ?></code></td>
                            </tr>
                            <?php if ($composer): ?>
                                <tr>
                                    <td class="key">Composer</td>
                                    <td class="val"><?= h($composer) ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php if ($gitBranch): ?>
                                <tr>
                                    <td class="key">Git</td>
                                    <td class="val">
                                        <?= h($gitBranch) ?>
                                        <?php if ($gitCommit): ?>
                                            <code><?= h($gitCommit) ?></code>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </table>
                        <div class="hint"><strong>/etc/os-release</strong></div>
                        <pre class="small"><?= h($osRelease ?? 'Non disponible') ?></pre>
                        <div class="hint"><strong>/proc/1/cgroup</strong></div>
                        <pre class="small"><?= h($cgroup ?? 'Non disponible') ?></pre>
                    </div>
                </div>

                <div>
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Environment Snapshot</div>
                                <div class="card-sub">Variables (sélectives) serveur &amp; env</div>
                            </div>
                            <div class="label">env</div>
                        </div>
                        <div class="env-scroll">
                            <table>
                                <tr>
                                    <th>Clé</th>
                                    <th>Valeur</th>
                                </tr>
                                <?php
                                ksort($env);
                                $count = 0;
                                foreach ($env as $k => $v):
                                    if (!is_string($k)) continue;
                                    if (looksLikeSecretKey($k)) {
                                        echo '<tr>';
                                            echo '<td class="key">' . h($k) . '</td>';
                                            echo '<td class="val">****</td>';
                                        echo '</tr>';
                                        continue; // skip naïf
                                    }
                                    if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_SLASHES);
                                    $count++;
                                    if ($count > 200) break; // hard cap
                                ?>
                                    <tr>
                                        <td class="key"><?= h($k) ?></td>
                                        <td class="val"><?= h((string)$v) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </table>
                        </div>
                        <div class="hint">
                            Filtrage naïf des clés contenant : <?= h(implode(', ', $SECRET_PATTERNS)) ?>.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== Infrastructure ==================== -->
        <div class="tab-panel<?= $defaultTab === 'infra' ? ' active' : '' ?>" id="tab-infra">

            <!-- Services + APM side by side -->
            <div class="infra-row">
                <div class="card">
                    <div class="card-header">
                        <div>
                            <div class="card-title">Services Connectivity</div>
                            <div class="card-sub">TCP / HTTP checks vers les services de la stack</div>
                        </div>
                        <div class="label">infra</div>
                    </div>
                    <table>
                        <tr><th>Service</th><th>Target</th><th>Status</th><th>Latency</th></tr>
                        <?php foreach ($serviceResults as $name => $r): ?>
                            <tr>
                                <td class="key"><?= h($name) ?></td>
                                <td class="val"><code><?= h($r['target']) ?></code></td>
                                <td class="val"><?= statusIcon($r['ok']) ?><?php if (isset($r['status'])): ?> (<?= $r['status'] ?>)<?php endif; ?></td>
                                <td class="val"><?= $r['ms'] ?>&nbsp;ms</td>
                            </tr>
                        <?php endforeach; ?>
                        <tr>
                            <td class="key">MariaDB (PDO)</td>
                            <td class="val"><code>PDO mysql</code></td>
                            <td class="val">
                                <?= statusIcon($pdoResult['ok']) ?>
                                <?php if ($pdoResult['version']): ?>
                                    <?= h($pdoResult['version']) ?>
                                <?php elseif ($pdoResult['error']): ?>
                                    <span class="status-ko"><?= h(substr($pdoResult['error'], 0, 80)) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="val"><?= $pdoResult['ms'] ?>&nbsp;ms</td>
                        </tr>
                    </table>
                    <div class="hint">
                        Les services en KO sont probablement sur un profil non actif (normal).
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div>
                            <div class="card-title">Elastic APM</div>
                            <div class="card-sub">Agent PHP &rarr; APM Server &rarr; Elasticsearch</div>
                        </div>
                        <div class="label">apm</div>
                    </div>
                    <table>
                        <tr>
                            <td class="key">Extension loaded</td>
                            <td class="val"><?= statusIcon($apmExtLoaded) ?> <?= $apmExtLoaded ? 'elastic_apm' : 'not loaded' ?></td>
                        </tr>
                        <tr>
                            <td class="key">INI enabled</td>
                            <td class="val"><code><?= h((string)$apmEnabled) ?></code></td>
                        </tr>
                        <tr>
                            <td class="key">Env override</td>
                            <td class="val">
                                <?php if ($apmEnvOverride !== null): ?>
                                    <code>ELASTIC_APM_ENABLED=<?= h($apmEnvOverride) ?></code>
                                <?php else: ?>
                                    <span class="status-ko">(not set)</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td class="key">Effective state</td>
                            <td class="val">
                                <?php if ($apmEffective): ?>
                                    <span class="status-ok">ACTIVE</span>
                                <?php else: ?>
                                    <span class="status-warn">INACTIVE</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td class="key">service_name</td>
                            <td class="val"><code><?= h($apmServiceName) ?></code></td>
                        </tr>
                        <tr>
                            <td class="key">server_url</td>
                            <td class="val"><code><?= h($apmServerUrl) ?></code></td>
                        </tr>
                        <tr>
                            <td class="key">environment</td>
                            <td class="val"><code><?= h($apmEnvironment) ?></code></td>
                        </tr>
                        <tr>
                            <td class="key">APM Server reachable</td>
                            <td class="val">
                                <?= statusIcon($serviceResults['APM Server']['ok'] ?? false) ?>
                                <?php if (isset($serviceResults['APM Server']['ms'])): ?>
                                    <?= $serviceResults['APM Server']['ms'] ?>&nbsp;ms
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td class="key">ES reachable</td>
                            <td class="val">
                                <?= statusIcon($serviceResults['Elasticsearch']['ok'] ?? false) ?>
                                <?php if (isset($serviceResults['Elasticsearch']['ms'])): ?>
                                    <?= $serviceResults['Elasticsearch']['ms'] ?>&nbsp;ms
                                <?php endif; ?>
                            </td>
                        </tr>
                    </table>
                    <?php if (!$apmExtLoaded): ?>
                        <div class="hint">
                            L'extension elastic_apm n'est pas chargée. Vérifier le Dockerfile (elastic_apm.ini).
                        </div>
                    <?php elseif (!$apmEffective): ?>
                        <div class="hint">
                            APM inactif. Activer avec <code>ELASTIC_APM_ENABLED=true</code> dans .env (profil observability).
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Logging Pipeline: full width -->
            <div class="infra-bottom">
                <div class="card">
                    <div class="card-header">
                        <div>
                            <div class="card-title">Logging Pipeline</div>
                            <div class="card-sub">PHP &rarr; <code>/var/logs/web/*.log</code> &rarr; Filebeat &rarr; Elasticsearch</div>
                        </div>
                        <div class="label">logs</div>
                    </div>

                    <div class="infra-row">
                        <div>
                            <table>
                                <tr><th colspan="2">Local (web container)</th></tr>
                                <tr>
                                    <td class="key">Log directory</td>
                                    <td class="val"><?= statusIcon($logDirExists && $logDirWritable) ?> <code><?= h($logDir) ?></code> <?= $logDirWritable ? '(writable)' : '(NOT writable)' ?></td>
                                </tr>
                                <tr>
                                    <td class="key">PHP error_log</td>
                                    <td class="val">
                                        <?= statusIcon($phpErrorLogOk) ?>
                                        <code><?= h($phpErrorLog) ?></code>
                                    </td>
                                </tr>
                                <tr>
                                    <td class="key">error_log() write test</td>
                                    <td class="val"><?= statusIcon($errorLogTestOk) ?></td>
                                </tr>
                            </table>

                            <?php if ($logFiles): ?>
                                <table>
                                    <tr><th>Log files</th><th>Size</th></tr>
                                    <?php foreach ($logFiles as $fname => $size): ?>
                                        <tr>
                                            <td class="key"><?= h($fname) ?></td>
                                            <td class="val"><?= bytesToHuman($size) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            <?php endif; ?>
                        </div>

                        <div>
                            <table>
                                <tr><th colspan="2">Elasticsearch (filebeat-* index)</th></tr>
                                <tr>
                                    <td class="key">ES reachable</td>
                                    <td class="val"><?= statusIcon($esReachable) ?></td>
                                </tr>
                                <?php if ($esReachable): ?>
                                    <tr>
                                        <td class="key">Documents in filebeat-*</td>
                                        <td class="val"><?= $esDocCount !== null ? number_format($esDocCount) : '<span class="status-ko">index not found</span>' ?></td>
                                    </tr>
                                <?php endif; ?>
                            </table>

                            <?php if ($esRecentDocs): ?>
                                <div class="hint"><strong>5 derniers documents :</strong></div>
                                <table>
                                    <tr><th>Timestamp</th><th>Source</th><th>Message (extrait)</th></tr>
                                    <?php foreach ($esRecentDocs as $doc):
                                        $src = $doc['_source'] ?? [];
                                        $ts  = $src['@timestamp'] ?? '';
                                        $msg = $src['json']['message'] ?? $src['message'] ?? '';
                                        $logPath = $src['log']['file']['path'] ?? '';
                                    ?>
                                        <tr>
                                            <td class="val" style="white-space:nowrap;"><?= h(substr($ts, 0, 19)) ?></td>
                                            <td class="val"><code><?= h(basename($logPath)) ?></code></td>
                                            <td class="val"><?= h(mb_substr((string)$msg, 0, 120)) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Pipeline end-to-end test -->
                    <div class="pipeline-test">
                        <div class="pipeline-actions">
                            <strong>Pipeline End-to-End Test</strong>
                            <a href="?test-pipeline" class="btn btn--accent">Lancer le test</a>
                            <?php if ($pipelineTest && $pipelineTest['marker']): ?>
                                <a href="?test-pipeline=check&m=<?= urlencode($pipelineTest['marker']) ?>" class="btn btn--alt">Re-checker dans ES</a>
                            <?php endif; ?>
                        </div>

                        <?php if ($pipelineTest): ?>
                            <table>
                                <tr><th>Step</th><th>Status</th><th>Detail</th></tr>
                                <tr>
                                    <td class="key">1. Write JSON to log</td>
                                    <td class="val"><?= statusIcon($pipelineTest['writeOk']) ?></td>
                                    <td class="val"><code><?= h($testLogFile) ?></code></td>
                                </tr>
                                <tr>
                                    <td class="key">2. Marker on disk</td>
                                    <td class="val"><?= statusIcon($pipelineTest['onDisk']) ?></td>
                                    <td class="val"><code><?= h($pipelineTest['marker']) ?></code></td>
                                </tr>
                                <tr>
                                    <td class="key">3. Filebeat &rarr; ES</td>
                                    <td class="val">
                                        <?php if ($pipelineTest['esFound']): ?>
                                            <?= statusIcon(true) ?>
                                        <?php elseif ($pipelineTest['esError']): ?>
                                            <?= statusIcon(false) ?>
                                        <?php else: ?>
                                            <span class="status-warn">NOT YET</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="val">
                                        <?php if ($pipelineTest['esFound']): ?>
                                            <?= $pipelineTest['esHits'] ?> hit(s) in filebeat-*
                                        <?php elseif ($pipelineTest['esError']): ?>
                                            <?= h($pipelineTest['esError']) ?>
                                        <?php else: ?>
                                            0 hits &mdash; Filebeat met ~5s pour indexer. Cliquer "Re-checker dans ES".
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>

                            <?php
                            // Summary
                            $allGreen = $pipelineTest['writeOk'] && $pipelineTest['onDisk'] && $pipelineTest['esFound'];
                            $diskOkEsNo = $pipelineTest['writeOk'] && $pipelineTest['onDisk'] && !$pipelineTest['esFound'] && !$pipelineTest['esError'];
                            ?>
                            <div class="hint">
                                <?php if ($allGreen): ?>
                                    <span class="status-ok">Pipeline OK</span> &mdash; Les logs transitent de PHP jusqu'à Elasticsearch. Vérifier l'index pattern <code>filebeat-*</code> dans Kibana.
                                <?php elseif ($diskOkEsNo): ?>
                                    <span class="status-warn">EN ATTENTE</span> &mdash; Le log est écrit sur disque. Filebeat n'a pas encore indexé (délai normal ~5s). Cliquer "Re-checker dans ES".
                                <?php elseif (!$pipelineTest['writeOk']): ?>
                                    <span class="status-ko">WRITE FAILED</span> &mdash; Impossible d'écrire dans <code><?= h($testLogFile) ?></code>. Vérifier les permissions du dossier <code>/var/logs/web</code>.
                                <?php elseif ($pipelineTest['esError']): ?>
                                    <span class="status-ko">ES ERROR</span> &mdash; Écriture OK mais ES inaccessible. Vérifier que le profil <code>observability</code> est actif.
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="hint">
                                Cliquer "Lancer le test" pour écrire un marker JSON dans les logs et vérifier qu'il arrive dans Elasticsearch via Filebeat.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        </div>

        <!-- ==================== Docker ==================== -->
        <div class="tab-panel<?= $defaultTab === 'docker' ? ' active' : '' ?>" id="tab-docker">

            <?php if (!$dockerProxyOk): ?>
                <div class="card">
                    <div class="card-header">
                        <div>
                            <div class="card-title">Docker Socket Proxy</div>
                            <div class="card-sub">Connexion via <code><?= h($dockerProxyUrl) ?></code></div>
                        </div>
                        <div class="label">proxy</div>
                    </div>
                    <div class="hint">
                        <?= statusIcon(false) ?> Le <strong>docker-socket-proxy</strong> n'est pas joignable.
                        Vérifier que le profil <code>tools</code> est actif :
                        <code>docker compose --profile tools up -d</code>
                    </div>
                </div>
            <?php else: ?>

                <!-- Docker info + version -->
                <div class="infra-row">
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Docker Engine</div>
                                <div class="card-sub">Infos du daemon via le socket proxy</div>
                            </div>
                            <div class="label">engine</div>
                        </div>
                        <table>
                            <?php if ($dockerVersion): ?>
                                <tr>
                                    <td class="key">Docker Version</td>
                                    <td class="val"><?= h($dockerVersion['Version'] ?? 'N/A') ?></td>
                                </tr>
                                <tr>
                                    <td class="key">API Version</td>
                                    <td class="val"><?= h($dockerVersion['ApiVersion'] ?? 'N/A') ?></td>
                                </tr>
                                <tr>
                                    <td class="key">OS / Arch</td>
                                    <td class="val"><?= h(($dockerVersion['Os'] ?? '') . '/' . ($dockerVersion['Arch'] ?? '')) ?></td>
                                </tr>
                                <tr>
                                    <td class="key">Go Version</td>
                                    <td class="val"><?= h($dockerVersion['GoVersion'] ?? 'N/A') ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php if ($dockerInfo): ?>
                                <tr>
                                    <td class="key">Containers</td>
                                    <td class="val">
                                        <?= (int)($dockerInfo['ContainersRunning'] ?? 0) ?> running /
                                        <?= (int)($dockerInfo['ContainersStopped'] ?? 0) ?> stopped /
                                        <?= (int)($dockerInfo['ContainersPaused'] ?? 0) ?> paused
                                    </td>
                                </tr>
                                <tr>
                                    <td class="key">Images</td>
                                    <td class="val"><?= (int)($dockerInfo['Images'] ?? 0) ?></td>
                                </tr>
                                <tr>
                                    <td class="key">Server Name</td>
                                    <td class="val"><?= h($dockerInfo['Name'] ?? 'N/A') ?></td>
                                </tr>
                                <tr>
                                    <td class="key">Kernel</td>
                                    <td class="val"><?= h($dockerInfo['KernelVersion'] ?? 'N/A') ?></td>
                                </tr>
                                <tr>
                                    <td class="key">OS Type</td>
                                    <td class="val"><?= h($dockerInfo['OSType'] ?? 'N/A') ?></td>
                                </tr>
                                <tr>
                                    <td class="key">Total Memory</td>
                                    <td class="val"><?= isset($dockerInfo['MemTotal']) ? bytesToHuman($dockerInfo['MemTotal']) : 'N/A' ?></td>
                                </tr>
                                <tr>
                                    <td class="key">CPUs</td>
                                    <td class="val"><?= (int)($dockerInfo['NCPU'] ?? 0) ?></td>
                                </tr>
                                <tr>
                                    <td class="key">Storage Driver</td>
                                    <td class="val"><?= h($dockerInfo['Driver'] ?? 'N/A') ?></td>
                                </tr>
                            <?php endif; ?>
                        </table>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Socket Proxy</div>
                                <div class="card-sub">Permissions &amp; latence</div>
                            </div>
                            <div class="label">proxy</div>
                        </div>
                        <table>
                            <tr>
                                <td class="key">Proxy URL</td>
                                <td class="val"><code><?= h($dockerProxyUrl) ?></code></td>
                            </tr>
                            <tr>
                                <td class="key">Status</td>
                                <td class="val"><?= statusIcon(true) ?> Connected</td>
                            </tr>
                            <tr>
                                <td class="key">Latency</td>
                                <td class="val"><?= $dockerPing['ms'] ?>&nbsp;ms</td>
                            </tr>
                        </table>
                        <div class="hint">
                            Ce proxy (<code>tecnativa/docker-socket-proxy</code>) expose l'API Docker en lecture seule.
                            Les opérations d'écriture (POST/DELETE) sont désactivées par défaut.
                        </div>
                    </div>
                </div>

                <!-- Containers -->
                <div class="infra-bottom">
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Containers</div>
                                <div class="card-sub"><?= count($dockerContainers) ?> container(s) (all states)</div>
                            </div>
                            <div class="label">containers</div>
                        </div>
                        <?php if ($dockerContainers): ?>
                            <div class="env-scroll">
                                <table>
                                    <tr><th>Name</th><th>Image</th><th>State</th><th>Status</th><th>Ports</th></tr>
                                    <?php foreach ($dockerContainers as $ct):
                                        $name = ltrim(($ct['Names'][0] ?? ''), '/');
                                        $state = $ct['State'] ?? '';
                                        $stateOk = $state === 'running';
                                        $ports = [];
                                        foreach (($ct['Ports'] ?? []) as $p) {
                                            $pub = isset($p['PublicPort']) ? ($p['IP'] ?? '') . ':' . $p['PublicPort'] . '->' : '';
                                            $ports[] = $pub . ($p['PrivatePort'] ?? '') . '/' . ($p['Type'] ?? '');
                                        }
                                    ?>
                                        <tr>
                                            <td class="key"><?= h($name) ?></td>
                                            <td class="val"><code><?= h($ct['Image'] ?? '') ?></code></td>
                                            <td class="val"><?= statusIcon($stateOk) ?> <?= h($state) ?></td>
                                            <td class="val"><?= h($ct['Status'] ?? '') ?></td>
                                            <td class="val"><code><?= h(implode(', ', $ports)) ?></code></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="hint">Aucun container trouvé.</div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Images + Networks + Volumes -->
                <div class="infra-row">
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <div class="card-title">Images</div>
                                <div class="card-sub"><?= count($dockerImages) ?> image(s)</div>
                            </div>
                            <div class="label">images</div>
                        </div>
                        <?php if ($dockerImages): ?>
                            <div class="env-scroll">
                                <table>
                                    <tr><th>Repository:Tag</th><th>Size</th><th>Created</th></tr>
                                    <?php foreach ($dockerImages as $img):
                                        $tags = $img['RepoTags'] ?? ['<none>'];
                                        $size = $img['Size'] ?? 0;
                                        $created = isset($img['Created']) ? date('Y-m-d H:i', (int)$img['Created']) : '';
                                    ?>
                                        <tr>
                                            <td class="val"><code><?= h(implode(', ', $tags)) ?></code></td>
                                            <td class="val"><?= bytesToHuman($size) ?></td>
                                            <td class="val"><?= h($created) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="hint">Aucune image trouvée.</div>
                        <?php endif; ?>
                    </div>

                    <div>
                        <div class="card">
                            <div class="card-header">
                                <div>
                                    <div class="card-title">Networks</div>
                                    <div class="card-sub"><?= count($dockerNetworks) ?> network(s)</div>
                                </div>
                                <div class="label">networks</div>
                            </div>
                            <?php if ($dockerNetworks): ?>
                                <table>
                                    <tr><th>Name</th><th>Driver</th><th>Scope</th></tr>
                                    <?php foreach ($dockerNetworks as $net): ?>
                                        <tr>
                                            <td class="key"><?= h($net['Name'] ?? '') ?></td>
                                            <td class="val"><?= h($net['Driver'] ?? '') ?></td>
                                            <td class="val"><?= h($net['Scope'] ?? '') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            <?php else: ?>
                                <div class="hint">Aucun network trouvé.</div>
                            <?php endif; ?>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <div>
                                    <div class="card-title">Volumes</div>
                                    <div class="card-sub"><?= count($dockerVolumes) ?> volume(s)</div>
                                </div>
                                <div class="label">volumes</div>
                            </div>
                            <?php if ($dockerVolumes): ?>
                                <table>
                                    <tr><th>Name</th><th>Driver</th></tr>
                                    <?php foreach ($dockerVolumes as $vol): ?>
                                        <tr>
                                            <td class="key"><?= h($vol['Name'] ?? '') ?></td>
                                            <td class="val"><?= h($vol['Driver'] ?? '') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            <?php else: ?>
                                <div class="hint">Aucun volume trouvé.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

            <?php endif; ?>

        </div>
    </main>
</div>
<script>
(function() {
    var tabs = document.querySelectorAll('.tab');
    var panels = document.querySelectorAll('.tab-panel');

    function activate(id) {
        tabs.forEach(function(t) { t.classList.toggle('active', t.dataset.tab === id); });
        panels.forEach(function(p) { p.classList.toggle('active', p.id === 'tab-' + id); });
    }

    tabs.forEach(function(t) {
        t.addEventListener('click', function() {
            activate(t.dataset.tab);
            history.replaceState(null, '', '#' + t.dataset.tab);
        });
    });

    // Respect URL hash (e.g. #system, #infra)
    var hash = location.hash.slice(1);
    if (hash && document.getElementById('tab-' + hash)) {
        activate(hash);
    }
})();
</script>
</body>
</html>
