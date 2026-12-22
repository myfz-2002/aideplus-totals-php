<?php
// 统计核心库，兼容 PHP 5.3 ~ PHP 8.x

if (!function_exists('stats_hash_equals')) {
    function stats_hash_equals($known, $user) {
        if (function_exists('hash_equals')) {
            return hash_equals($known, $user);
        }
        if (!is_string($known) || !is_string($user) || strlen($known) !== strlen($user)) {
            return false;
        }
        $diff = 0;
        $len = strlen($known);
        for ($i = 0; $i < $len; $i++) {
            $diff |= ord($known[$i]) ^ ord($user[$i]);
        }
        return $diff === 0;
    }
}

if (!function_exists('stats_set_http_code')) {
    function stats_set_http_code($code) {
        if (function_exists('http_response_code')) {
            http_response_code($code);
        } else {
            $messages = array(
                200 => 'OK', 400 => 'Bad Request', 403 => 'Forbidden',
                404 => 'Not Found', 405 => 'Method Not Allowed', 500 => 'Internal Server Error'
            );
            $text = isset($messages[$code]) ? $messages[$code] : 'Error';
            header('HTTP/1.1 ' . (int)$code . ' ' . $text);
        }
    }
}

if (!function_exists('stats_random_bytes')) {
    function stats_random_bytes($length) {
        if (function_exists('random_bytes')) {
            return random_bytes($length);
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes($length, $strong);
            if ($bytes !== false && strlen($bytes) === $length) {
                return $bytes;
            }
        }
        // 最后兜底，仍然避免使用固定 IV
        $bytes = '';
        for ($i = 0; $i < $length; $i++) {
            $bytes .= chr(mt_rand(0, 255));
        }
        return $bytes;
    }
}

function stats_config() {
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
        if (isset($config['timezone'])) {
            date_default_timezone_set($config['timezone']);
        }
    }
    return $config;
}

function stats_db() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $config = stats_config();
    $dir = dirname($config['db_path']);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $pdo = new PDO('sqlite:' . $config['db_path']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS devices (' .
        'device_id TEXT PRIMARY KEY, ' .
        'first_seen INTEGER NOT NULL, ' .
        'last_seen INTEGER NOT NULL, ' .
        'first_version TEXT, ' .
        'last_version TEXT, ' .
        'platform TEXT)'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS daily_active (' .
        'date TEXT NOT NULL, ' .
        'device_id TEXT NOT NULL, ' .
        'version TEXT, ' .
        'PRIMARY KEY(date, device_id))'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS launches (' .
        'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
        'device_id TEXT NOT NULL, ' .
        'version TEXT, ' .
        'event TEXT NOT NULL, ' .
        'ts INTEGER NOT NULL)'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS online (' .
        'device_id TEXT PRIMARY KEY, ' .
        'last_seen INTEGER NOT NULL, ' .
        'version TEXT, ' .
        'session_id TEXT)'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS events (' .
        'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
        'device_id TEXT NOT NULL, ' .
        'name TEXT, ' .
        'label TEXT, ' .
        'value REAL, ' .
        'page TEXT, ' .
        'version TEXT, ' .
        'session_id TEXT, ' .
        'ts INTEGER NOT NULL)'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS version_changes (' .
        'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
        'device_id TEXT NOT NULL, ' .
        'old_version TEXT, ' .
        'new_version TEXT, ' .
        'changed_at INTEGER NOT NULL, ' .
        'direction TEXT)'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS meta (' .
        'k TEXT PRIMARY KEY, ' .
        'v TEXT, ' .
        'updated_at INTEGER)'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_events_name ON events(name)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_events_ts ON events(ts)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_launches_ts ON launches(ts)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_daily_date ON daily_active(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_devices_first ON devices(first_seen)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_version_changes_at ON version_changes(changed_at)');

    return $pdo;
}

function stats_key() {
    $config = stats_config();
    $key = base64_decode($config['app_key_b64']);
    if ($key === false || strlen($key) !== 32) {
        throw new Exception('app_key_b64 must be 32 bytes base64');
    }
    return $key;
}

function stats_mac($prefix, $iv_b64, $data_b64, $key) {
    return hash_hmac('sha256', $prefix . '|' . $iv_b64 . '|' . $data_b64, $key);
}

function stats_encrypt_payload($plain, $key) {
    $iv = stats_random_bytes(16);
    $data = openssl_encrypt($plain, 'AES-256-CBC', $key, 0, $iv);
    if ($data === false) {
        return false;
    }
    $iv_b64 = base64_encode($iv);
    return array('iv' => $iv_b64, 'data' => $data);
}

function stats_decrypt_payload($data_b64, $iv_b64, $key) {
    $iv = base64_decode($iv_b64);
    if ($iv === false || strlen($iv) !== 16) {
        return false;
    }
    return openssl_decrypt($data_b64, 'AES-256-CBC', $key, 0, $iv);
}

function stats_encrypted_response($payload) {
    $key = stats_key();
    $plain = json_encode($payload);
    $enc = stats_encrypt_payload($plain, $key);
    if ($enc === false) {
        stats_set_http_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error' => 'encrypt failed'));
        exit;
    }
    $mac = stats_mac('r', $enc['iv'], $enc['data'], $key);
    return array('iv' => $enc['iv'], 'data' => $enc['data'], 'mac' => $mac);
}

function stats_send_encrypted($payload, $http_code = 200) {
    stats_set_http_code($http_code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(stats_encrypted_response($payload));
    exit;
}

function stats_validate_device_id($id) {
    if (!is_string($id)) return false;
    $id = trim($id);
    if ($id === '' || strtolower($id) === 'unknown' || strtolower($id) === 'null') return false;
    return preg_match('/^[A-Za-z0-9._-]{8,256}$/', $id) === 1;
}

function stats_validate_version($version) {
    if (!is_string($version)) return '';
    $version = trim($version);
    if ($version === '') return '';
    if (preg_match('/^[A-Za-z0-9._+ -]{1,64}$/', $version) !== 1) return '';
    return $version;
}

function stats_http_get($url) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0
        ));
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($data) && $code >= 200 && $code < 300) return $data;
        return '';
    }
    $ctx = stream_context_create(array('http' => array('timeout' => 6, 'user_agent' => 'Mozilla/5.0')));
    $data = @file_get_contents($url, false, $ctx);
    return is_string($data) ? $data : '';
}

function stats_fetch_latest_version($config) {
    $url = isset($config['latest_version_source']) ? trim($config['latest_version_source']) : '';
    if ($url === '') return '';
    $html = stats_http_get($url);
    if ($html === '') return '';

    $repo = '';
    $tag = '';

    // 从 aide.eu.org 页面代码里提取 GitHub 发布链接，例如：
    // https://github.com/AndroidIDE-CN/AIDE-Plus/releases/tag/2.3.5.8-alpha6
    if (preg_match('#https?://github\.com/([^/"\s<>]+/[^/"\s<>]+)/releases/tag/([0-9][0-9A-Za-z._-]*)#i', $html, $m)) {
        $repo = $m[1];
        $tag = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
    }

    // 兼容页面里的 GitHub 下载链接：
    // https://github.com/AndroidIDE-CN/AIDE-Plus/releases/download/2.3.5.8-alpha6/xxx.apk
    if ($tag === '' && preg_match('#https?://github\.com/([^/"\s<>]+/[^/"\s<>]+)/releases/download/([0-9][0-9A-Za-z._-]*)/#i', $html, $m)) {
        $repo = $m[1];
        $tag = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
    }

    // 页面里只有仓库链接时，再向 GitHub 取 latest release
    if ($tag === '' && $repo !== '') {
        $repo = '';
    }
    if ($repo === '' && preg_match('#https?://github\.com/([^/"\s<>]+/[^/"\s<>]+)/releases#i', $html, $m)) {
        $repo = $m[1];
    }
    if ($tag === '' && $repo !== '') {
        $api = 'https://api.github.com/repos/' . $repo . '/releases/latest';
        $json = stats_http_get($api);
        if ($json !== '') {
            $data = json_decode($json, true);
            if (is_array($data) && !empty($data['tag_name'])) {
                $tag = (string)$data['tag_name'];
            }
        }
    }

    if ($tag !== '' && preg_match('/^[0-9][0-9A-Za-z._-]*$/', $tag)) {
        return $tag;
    }

    // 最后才兼容页面直接显示的版本文字
    if (preg_match('/版本\s*<b>\s*([0-9][0-9A-Za-z._-]*)\s*<\/b>/u', $html, $m)) {
        return trim($m[1]);
    }
    return '';
}

function stats_get_latest_version($pdo, $config) {
    $ttl = isset($config['latest_version_ttl']) ? (int)$config['latest_version_ttl'] : 300;
    if ($ttl < 10) $ttl = 10;

    $cached = '';
    $updated = 0;
    try {
        $row = $pdo->query("SELECT v, updated_at FROM meta WHERE k = 'latest_version'")->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $cached = trim((string)$row['v']);
            $updated = (int)$row['updated_at'];
        }
    } catch (Exception $e) {
        $cached = '';
    }

    if ($cached !== '' && (time() - $updated) < $ttl) {
        return $cached;
    }

    $fresh = stats_fetch_latest_version($config);
    if ($fresh !== '' && preg_match('/^[0-9][0-9A-Za-z._-]*$/', $fresh)) {
        $stmt = $pdo->prepare("INSERT OR REPLACE INTO meta (k, v, updated_at) VALUES ('latest_version', ?, ?)");
        $stmt->execute(array($fresh, time()));
        return $fresh;
    }

    if ($cached !== '') return $cached;
    return isset($config['latest_version']) ? trim((string)$config['latest_version']) : '';
}

// 兼容旧调用
function stats_max_version($pdo, $config) {
    return stats_get_latest_version($pdo, $config);
}

function stats_handle_event($payload) {
    $config = stats_config();
    $pdo = stats_db();

    $device_id = isset($payload['device_id']) ? trim((string)$payload['device_id']) : '';
    if (!stats_validate_device_id($device_id)) {
        throw new Exception('invalid device_id');
    }

    $event = isset($payload['event']) ? (string)$payload['event'] : 'heartbeat';
    $allowed = array('start', 'heartbeat', 'stats', 'stop', 'custom');
    if (!in_array($event, $allowed, true)) {
        throw new Exception('invalid event');
    }

    $version = isset($payload['version']) ? stats_validate_version($payload['version']) : '';
    $session_id = isset($payload['session_id']) ? substr((string)$payload['session_id'], 0, 128) : '';
    $platform = isset($payload['platform']) ? substr((string)$payload['platform'], 0, 100) : '';

    $now = time();
    $today = date('Y-m-d', $now);

    if ($event !== 'stop') {
        $stmt = $pdo->prepare('INSERT OR REPLACE INTO online (device_id, last_seen, version, session_id) VALUES (?, ?, ?, ?)');
        $stmt->execute(array($device_id, $now, $version, $session_id));

        $stmt = $pdo->prepare('SELECT last_version FROM devices WHERE device_id = ?');
        $stmt->execute(array($device_id));
        $old_version = $stmt->fetchColumn();

        if ($old_version === false) {
            $stmt = $pdo->prepare('INSERT INTO devices (device_id, first_seen, last_seen, first_version, last_version, platform) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute(array($device_id, $now, $now, $version, $version, $platform));
        } else {
            $stmt = $pdo->prepare('UPDATE devices SET last_seen = ?, last_version = ?, platform = ? WHERE device_id = ?');
            $stmt->execute(array($now, $version, $platform, $device_id));

            if ($version !== '' && $old_version !== null && $old_version !== '' && $version !== $old_version) {
                $direction = version_compare($version, $old_version) < 0 ? 'downgrade' : 'upgrade';
                $stmt = $pdo->prepare('INSERT INTO version_changes (device_id, old_version, new_version, changed_at, direction) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute(array($device_id, $old_version, $version, $now, $direction));
            }
        }

        // 日活 + 版本分布
        $stmt = $pdo->prepare('INSERT OR REPLACE INTO daily_active (date, device_id, version) VALUES (?, ?, ?)');
        $stmt->execute(array($today, $device_id, $version));

        if ($event === 'custom') {
            $name = isset($payload['name']) ? substr((string)$payload['name'], 0, 64) : '';
            $label = isset($payload['label']) ? substr((string)$payload['label'], 0, 128) : '';
            $value = isset($payload['value']) ? (float)$payload['value'] : 0;
            $page = isset($payload['page']) ? substr((string)$payload['page'], 0, 128) : '';
            $stmt = $pdo->prepare('INSERT INTO events (device_id, name, label, value, page, version, session_id, ts) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute(array($device_id, $name, $label, $value, $page, $version, $session_id, $now));
        }

        if ($event === 'start') {
            $stmt = $pdo->prepare('INSERT INTO launches (device_id, version, event, ts) VALUES (?, ?, ?, ?)');
            $stmt->execute(array($device_id, $version, 'start', $now));
        }
    } else {
        $stmt = $pdo->prepare('DELETE FROM online WHERE device_id = ?');
        $stmt->execute(array($device_id));
    }

    // 清理很早之前的在线记录
    $stmt = $pdo->prepare('DELETE FROM online WHERE last_seen < ?');
    $stmt->execute(array($now - 86400));

    return stats_metrics();
}

function stats_handle_batch($payload) {
    if (!isset($payload['events']) || !is_array($payload['events'])) {
        return stats_handle_event($payload);
    }
    $last = array('ok' => true);
    foreach ($payload['events'] as $ev) {
        if (!is_array($ev)) continue;
        if (!isset($ev['device_id'])) {
            $ev['device_id'] = isset($payload['device_id']) ? $payload['device_id'] : '';
        }
        if (!isset($ev['version'])) {
            $ev['version'] = isset($payload['version']) ? $payload['version'] : '';
        }
        if (!isset($ev['session_id'])) {
            $ev['session_id'] = isset($payload['session_id']) ? $payload['session_id'] : '';
        }
        $last = stats_handle_event($ev);
    }
    return $last;
}

function stats_metrics($days_override = null) {
    $config = stats_config();
    $pdo = stats_db();
    $now = time();
    $today = date('Y-m-d', $now);
    $latest = stats_get_latest_version($pdo, $config);
    $days = $days_override !== null ? (int)$days_override : (isset($config['dashboard_days']) ? (int)$config['dashboard_days'] : 30);
    if ($days < 1) $days = 30;
    if ($days > 365) $days = 365;

    $online_window = isset($config['online_window']) ? (int)$config['online_window'] : 300;

    $total_devices = (int)$pdo->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    $total_launches = (int)$pdo->query("SELECT COUNT(*) FROM launches WHERE event = 'start'")->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(DISTINCT device_id) FROM daily_active WHERE date = ?');
    $stmt->execute(array($today));
    $dau_today = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM online WHERE last_seen >= ?');
    $stmt->execute(array($now - $online_window));
    $concurrent = (int)$stmt->fetchColumn();

    $new_version_devices = 0;
    $old_version_devices = 0;
    if ($latest !== '') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM devices WHERE last_version = ?');
        $stmt->execute(array($latest));
        $new_version_devices = (int)$stmt->fetchColumn();
        $old_version_devices = $total_devices - $new_version_devices;
    }

    $custom_events_total = (int)$pdo->query("SELECT COUNT(*) FROM events")->fetchColumn();
    $upgrades_total = (int)$pdo->query("SELECT COUNT(*) FROM version_changes WHERE direction = 'upgrade'")->fetchColumn();
    $downgrades_total = (int)$pdo->query("SELECT COUNT(*) FROM version_changes WHERE direction = 'downgrade'")->fetchColumn();

    $version_rows = $pdo->query('SELECT last_version AS version, COUNT(*) AS c FROM devices WHERE last_version IS NOT NULL AND last_version != "" GROUP BY last_version ORDER BY c DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);

    $trend = array();
    for ($i = $days - 1; $i >= 0; $i--) {
        $day_start = strtotime($today . ' 00:00:00') - $i * 86400;
        $day_end = $day_start + 86400;
        $day = date('Y-m-d', $day_start);

        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT device_id) FROM daily_active WHERE date = ?');
        $stmt->execute(array($day));
        $dau = (int)$stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM launches WHERE event = 'start' AND ts >= ? AND ts < ?");
        $stmt->execute(array($day_start, $day_end));
        $launches = (int)$stmt->fetchColumn();

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM devices WHERE first_seen >= ? AND first_seen < ?');
        $stmt->execute(array($day_start, $day_end));
        $new_devices = (int)$stmt->fetchColumn();

        $new_ver = 0;
        $old_ver = 0;
        if ($latest !== '') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM daily_active WHERE date = ? AND version = ?');
            $stmt->execute(array($day, $latest));
            $new_ver = (int)$stmt->fetchColumn();
            $old_ver = $dau - $new_ver;
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM version_changes WHERE changed_at >= ? AND changed_at < ? AND direction = 'upgrade'");
        $stmt->execute(array($day_start, $day_end));
        $upgrades = (int)$stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM version_changes WHERE changed_at >= ? AND changed_at < ? AND direction = 'downgrade'");
        $stmt->execute(array($day_start, $day_end));
        $downgrades = (int)$stmt->fetchColumn();

        $trend[] = array(
            'date' => $day,
            'dau' => $dau,
            'launches' => $launches,
            'new_devices' => $new_devices,
            'new_version' => $new_ver,
            'old_version' => $old_ver,
            'upgrades' => $upgrades,
            'downgrades' => $downgrades
        );
    }

    return array(
        'ok' => true,
        'server_time' => date('Y-m-d H:i:s', $now),
        'latest_version' => $latest,
        'total_devices' => $total_devices,
        'dau_today' => $dau_today,
        'concurrent' => $concurrent,
        'total_launches' => $total_launches,
        'custom_events_total' => $custom_events_total,
        'new_version_devices' => $new_version_devices,
        'old_version_devices' => $old_version_devices,
        'upgrades_total' => $upgrades_total,
        'downgrades_total' => $downgrades_total,
        'version_distribution' => $version_rows,
        'trend' => $trend
    );
}

function stats_read_request() {
    if (!empty($_POST)) return $_POST;
    $raw = file_get_contents('php://input');
    $out = array();
    if ($raw !== false && $raw !== '') {
        parse_str($raw, $out);
    }
    return $out;
}
