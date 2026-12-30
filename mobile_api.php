<?php
/**
 * mobile_api.php — Dedicated Local-Only LAN API for Cannai • mRead (used by Master Pi & LAN clients).
 *
 * Strictly Local-Network Only + One-Time Password Pairing (256-bit token in mread_mobile.db),
 * matching the exact security model of mspot/mobile_api.php, reader/mobile_api.php, and mflix/mobile_api.php.
 *
 * Actions:
 *   - beacon   : LAN discovery & course/index count
 *   - pair     : One-time Gateway password pairing -> permanent device_token
 *   - courses  : List available mRead courses / scopes
 *   - ask      : Grounded BM25 + Groq study answer with inline source citations (JSON)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/pic_get.php';
require_once '/var/www/html/mobile_cloud_guard.php';
require_once '/var/www/html/gateway_qr_lib.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-MRead-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!isStrictLocalLanClient() && !isCloudflareTunnelRequest()) {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'mRead LAN API denies public IPs outside local Wi-Fi.']);
    exit;
}

function mreadMobileJson(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function getMReadMobileDb(): PDO {
    if (!is_dir(MREAD_DATA_DIR)) {
        @mkdir(MREAD_DATA_DIR, 0777, true);
    }
    $pdo = new PDO('sqlite:' . MREAD_DATA_DIR . '/mread_mobile.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA busy_timeout = 12000');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS paired_devices (
            device_id TEXT PRIMARY KEY,
            device_name TEXT NOT NULL,
            device_model TEXT DEFAULT '',
            token_hash TEXT NOT NULL,
            last_ip TEXT DEFAULT '',
            paired_at TEXT NOT NULL,
            last_seen_at TEXT NOT NULL
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mread_paired_token ON paired_devices(token_hash)");
    return $pdo;
}

function getMReadMasterPassword(): string {
    if (function_exists('gwQrMasterPassword')) {
        $pw = gwQrMasterPassword();
        if ($pw !== '') return $pw;
    }
    $envVal = getenv('GATEWAY_MASTER_PASSWORD');
    if (is_string($envVal) && trim($envVal) !== '') {
        return trim($envVal);
    }
    foreach (['/etc/mphatic-gateway.env', '/home/mphatic/.config/mphatic-gateway/gateway.env', '/var/www/html/.env'] as $envPath) {
        if (!is_readable($envPath)) continue;
        foreach ((array)@file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (strpos($line, 'GATEWAY_MASTER_PASSWORD=') === 0) {
                $val = trim(substr($line, strlen('GATEWAY_MASTER_PASSWORD=')), " \t\n\r\0\x0B\"'");
                if ($val !== '') return $val;
            }
        }
    }
    $guardPath = '/var/www/html/ci_guard.php';
    if (is_readable($guardPath)) {
        $src = (string)@file_get_contents($guardPath);
        if (preg_match('/\$MASTER_PASSWORD\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $src, $m)) {
            return $m[1];
        }
    }
    return '';
}

function verifyMReadToken(PDO $pdo): ?array {
    $raw = trim((string)($_SERVER['HTTP_X_MREAD_TOKEN'] ?? $_GET['token'] ?? $_POST['token'] ?? ''));
    if (strlen($raw) < 32) return null;
    $stmt = $pdo->prepare("SELECT * FROM paired_devices WHERE token_hash = ? LIMIT 1");
    $stmt->execute([hash('sha256', $raw)]);
    $dev = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$dev) return null;
    $now = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    try {
        if (($dev['last_ip'] ?? '') !== $ip || (strtotime($now) - strtotime((string)($dev['last_seen_at'] ?? ''))) > 30) {
            $pdo->prepare("UPDATE paired_devices SET last_ip = ?, last_seen_at = ? WHERE device_id = ?")
                ->execute([$ip, $now, $dev['device_id']]);
        }
    } catch (Throwable $e) {
        // Non-fatal telemetry update
    }
    return $dev;
}

function callGroqGrounded(string $apiKey, array $payload): array {
    $jsonBody = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $cmd = [
        '/usr/bin/curl', '-4', '-sS', '--max-time', '45',
        '-X', 'POST', 'https://api.groq.com/openai/v1/chat/completions',
        '-H', 'Authorization: Bearer ' . $apiKey,
        '-H', 'Content-Type: application/json',
        '-d', '@-'
    ];
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Unable to launch Groq request'];
    }
    fwrite($pipes[0], $jsonBody);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 || !$stdout) {
        return ['ok' => false, 'error' => trim($stderr ?: 'Network error contacting Groq API')];
    }
    $dec = @json_decode($stdout, true);
    if (!is_array($dec)) {
        return ['ok' => false, 'error' => 'Invalid JSON from Groq API'];
    }
    if (!empty($dec['error']['message'])) {
        return ['ok' => false, 'error' => (string)$dec['error']['message']];
    }
    $content = (string)($dec['choices'][0]['message']['content'] ?? '');
    if ($content === '') {
        return ['ok' => false, 'error' => 'Empty AI completion'];
    }
    return ['ok' => true, 'content' => $content];
}

$pdo = getMReadMobileDb();
$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'beacon'));

if ($action === 'beacon' || $action === 'ping') {
    $dev = verifyMReadToken($pdo);
    $catalog = loadMReadCatalog(false);
    $net = gwQrDetectNetwork(false, false);
    mreadMobileJson([
        'ok'           => true,
        'service'      => 'MREAD_GATEWAY_V1',
        'lan_ip'       => $net['lan_ip'],
        'wifi_ssid'    => $net['ssid'],
        'hostname'     => $net['hostname'],
        'token_valid'  => ($dev !== null),
        'total_docs'   => (int)($catalog['total_docs'] ?? 0),
        'total_chunks' => (int)($catalog['total_chunks'] ?? 0),
        'courses'      => count($catalog['courses'] ?? []),
        'server_time'  => time(),
    ]);
}

if ($action === 'qr_pair') {
    enforcePairingLocalOnly();
    $raw = @file_get_contents('php://input');
    $json = is_string($raw) && trim($raw) !== '' ? @json_decode($raw, true) : [];
    $input = is_array($json) ? array_merge($_GET, $_POST, $json) : array_merge($_GET, $_POST);
    $ticket = trim((string)($input['ticket'] ?? $input['q'] ?? ''));

    if (!gwQrVerifyTicket('mread', $ticket)) {
        mreadMobileJson(['ok' => false, 'error' => 'QR ticket expired or invalid. Refresh QR on mRead PC and scan again.'], 401);
    }

    // Retrieve or initialize the shared sync_token.txt used by sync.php
    $syncTokenFile = MREAD_DATA_DIR . '/sync_token.txt';
    $syncToken = '';
    if (is_file($syncTokenFile) && is_readable($syncTokenFile)) {
        $syncToken = trim((string)@file_get_contents($syncTokenFile));
    }
    if (strlen($syncToken) < 24) {
        if (!is_dir(MREAD_DATA_DIR)) {
            @mkdir(MREAD_DATA_DIR, 0777, true);
        }
        $syncToken = 'mread_' . bin2hex(random_bytes(20));
        @file_put_contents($syncTokenFile, $syncToken . "\n");
        @chmod($syncTokenFile, 0644);
    }

    $deviceId = trim((string)($input['device_id'] ?? '')) ?: ('mread_apk_' . bin2hex(random_bytes(6)));
    $deviceName = trim((string)($input['device_name'] ?? 'mRead Android'));
    $deviceModel = trim((string)($input['device_model'] ?? 'Android'));
    $rawToken = bin2hex(random_bytes(32));
    $now = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    try {
        $pdo->prepare("
            INSERT INTO paired_devices (device_id, device_name, device_model, token_hash, last_ip, paired_at, last_seen_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(device_id) DO UPDATE SET
                device_name = excluded.device_name,
                device_model = excluded.device_model,
                token_hash = excluded.token_hash,
                last_ip = excluded.last_ip,
                last_seen_at = excluded.last_seen_at
        ")->execute([$deviceId, $deviceName, $deviceModel, hash('sha256', $rawToken), $ip, $now, $now]);
    } catch (Throwable $e) {
        // Non-fatal: Android mRead authenticates via sync_token.txt on sync.php
    }

    $net = gwQrDetectNetwork(false, false);
    $lanIp = $net['lan_ip'];
    $catalog = loadMReadCatalog(false);

    mreadMobileJson([
        'ok'           => true,
        'service'      => 'MREAD_GATEWAY_V1',
        'device_id'    => $deviceId,
        'device_token' => $rawToken,
        'sync_token'   => $syncToken,
        'sync_url'     => 'http://' . $lanIp . '/mread/sync.php',
        'lan_ip'       => $lanIp,
        'wifi_ssid'    => $net['ssid'],
        'total_docs'   => (int)($catalog['total_docs'] ?? 0),
        'total_chunks' => (int)($catalog['total_chunks'] ?? 0),
        'courses'      => count($catalog['courses'] ?? []),
    ]);
}

if ($action === 'pair') {
    enforcePairingLocalOnly();
    $raw = file_get_contents('php://input');
    $json = $raw ? @json_decode($raw, true) : [];
    $input = is_array($json) ? array_merge($_POST, $json) : $_POST;
    $password = trim((string)($input['password'] ?? ''));
    if ($password === '' || !hash_equals(getMReadMasterPassword(), $password)) {
        mreadMobileJson(['ok' => false, 'error' => 'Invalid Gateway password.'], 401);
    }
    $deviceId = trim((string)($input['device_id'] ?? 'master_pi4_headless'));
    $deviceName = trim((string)($input['device_name'] ?? 'Master Pi 4'));
    $deviceModel = trim((string)($input['device_model'] ?? 'Raspberry Pi 4B'));
    $rawToken = bin2hex(random_bytes(32));
    $now = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    try {
        $pdo->prepare("
            INSERT INTO paired_devices (device_id, device_name, device_model, token_hash, last_ip, paired_at, last_seen_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(device_id) DO UPDATE SET
                device_name = excluded.device_name,
                device_model = excluded.device_model,
                token_hash = excluded.token_hash,
                last_ip = excluded.last_ip,
                last_seen_at = excluded.last_seen_at
        ")->execute([$deviceId, $deviceName, $deviceModel, hash('sha256', $rawToken), $ip, $now, $now]);
    } catch (Throwable $e) {
        // Non-fatal: Android mRead authenticates via sync_token.txt on sync.php
    }

    mreadMobileJson([
        'ok'           => true,
        'service'      => 'MREAD_GATEWAY_V1',
        'device_id'    => $deviceId,
        'device_token' => $rawToken,
    ]);
}

$device = verifyMReadToken($pdo);
if ($device === null) {
    mreadMobileJson(['ok' => false, 'error' => 'Device not paired with mRead.'], 401);
}

function mreadMobileCreateOrUpdateSession(PDO $mPdo, ?string $sessionId, string $courseSlug, string $courseLabel, string $model, string $titleHint = ''): array {
    $now = date('c');
    if ($sessionId !== null && $sessionId !== '') {
        $stmt = $mPdo->prepare("SELECT * FROM sessions WHERE id = ? LIMIT 1");
        $stmt->execute([$sessionId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $newTitle = $existing['title'];
            if (trim($titleHint) !== '' && preg_match('/Session$/i', (string)$existing['title'])) {
                $newTitle = mreadSubstr(preg_replace('/\s+/', ' ', trim($titleHint)), 56);
            }
            $mPdo->prepare("
                UPDATE sessions
                SET title = ?, course_filter = ?, course_label = ?, model = ?, updated_at = ?
                WHERE id = ?
            ")->execute([$newTitle, $courseSlug, $courseLabel, $model, $now, $sessionId]);
            $stmt->execute([$sessionId]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        }
    }

    $newId = 'sess_' . bin2hex(random_bytes(8));
    $title = trim($titleHint) !== ''
        ? mreadSubstr(preg_replace('/\s+/', ' ', trim($titleHint)), 56)
        : (($courseLabel !== 'All Courses' ? $courseLabel : 'iLearn Study') . ' Session');

    $mPdo->prepare("
        INSERT INTO sessions (id, title, course_filter, course_label, model, pinned, last_mode, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, 0, 'chat', ?, ?)
    ")->execute([$newId, $title, $courseSlug, $courseLabel, $model, $now, $now]);

    $stmt = $mPdo->prepare("SELECT * FROM sessions WHERE id = ? LIMIT 1");
    $stmt->execute([$newId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function mreadMobileListSessions(PDO $mPdo): array {
    $stmt = $mPdo->query("
        SELECT s.*,
               (SELECT COUNT(*) FROM messages m WHERE m.session_id = s.id) AS message_count,
               (SELECT COUNT(*) FROM quiz_attempts q WHERE q.session_id = s.id AND q.submitted_at != '') AS completed_quizzes,
               (SELECT q.score || '/' || q.total FROM quiz_attempts q WHERE q.session_id = s.id AND q.submitted_at != '' ORDER BY q.id DESC LIMIT 1) AS last_quiz_score
        FROM sessions s
        ORDER BY s.pinned DESC, s.updated_at DESC
        LIMIT 80
    ");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function mreadMobileFetchSession(PDO $mPdo, string $sessionId): ?array {
    $sStmt = $mPdo->prepare("SELECT * FROM sessions WHERE id = ? LIMIT 1");
    $sStmt->execute([$sessionId]);
    $session = $sStmt->fetch(PDO::FETCH_ASSOC);
    if (!$session) return null;

    $mStmt = $mPdo->prepare("SELECT id, session_id, role, content, msg_type, course_filter, citations_json, images_json, quiz_json, model, latency_ms, created_at FROM messages WHERE session_id = ? ORDER BY id ASC");
    $mStmt->execute([$sessionId]);
    $msgs = $mStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($msgs as &$m) {
        $m['citations'] = $m['citations_json'] ? (@json_decode($m['citations_json'], true) ?: []) : [];
        $m['images'] = !empty($m['images_json']) ? (@json_decode($m['images_json'], true) ?: []) : [];
        $m['quiz'] = !empty($m['quiz_json']) ? (@json_decode($m['quiz_json'], true) ?: null) : null;
        unset($m['citations_json'], $m['images_json'], $m['quiz_json']);
    }
    unset($m);
    return ['session' => $session, 'messages' => $msgs];
}

if ($action === 'courses') {
    $catalog = loadMReadCatalog(false);
    $courses = [];
    foreach (($catalog['courses'] ?? []) as $c) {
        $slug = (string)($c['slug'] ?? '');
        $label = trim((string)($c['course'] ?? $c['label'] ?? $c['name'] ?? ''));
        if ($label === '' && $slug !== '') {
            $label = ucwords(str_replace('_', ' ', $slug));
        }
        $courses[] = [
            'slug'        => $slug,
            'label'       => $label,
            'course'      => $label,
            'course_code' => (string)($c['course_code'] ?? ''),
            'doc_count'   => (int)($c['doc_count'] ?? 0),
        ];
    }
    mreadMobileJson([
        'ok'         => true,
        'total_docs' => (int)($catalog['total_docs'] ?? 0),
        'courses'    => $courses,
    ]);
}

if ($action === 'sessions') {
    $mPdo = getMReadDB();
    mreadMobileJson([
        'ok'       => true,
        'sessions' => mreadMobileListSessions($mPdo),
    ]);
}

if ($action === 'session') {
    $sid = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
    if ($sid === '') {
        mreadMobileJson(['ok' => false, 'error' => 'Missing session id.'], 400);
    }
    $mPdo = getMReadDB();
    $res = mreadMobileFetchSession($mPdo, $sid);
    if (!$res) {
        mreadMobileJson(['ok' => false, 'error' => 'Session not found.'], 404);
    }
    mreadMobileJson(['ok' => true] + $res);
}

if ($action === 'new_session') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $mPdo = getMReadDB();
    $catalog = loadMReadCatalog(false);
    $courseInfo = resolveCourseFilterSlug($catalog, (string)($body['course_filter'] ?? '__ALL__'));
    $modelInfo = normalizeMReadModel($body['model'] ?? MREAD_DEFAULT_MODEL);
    $sess = mreadMobileCreateOrUpdateSession(
        $mPdo,
        null,
        $courseInfo ? (string)$courseInfo['slug'] : '__ALL__',
        $courseInfo ? (string)$courseInfo['course'] : 'All Courses',
        $modelInfo['id'],
        (string)($body['title'] ?? '')
    );
    mreadMobileJson([
        'ok'       => true,
        'session'  => $sess,
        'sessions' => mreadMobileListSessions($mPdo),
    ]);
}

if ($action === 'delete_session') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $sid = trim((string)($body['id'] ?? $_GET['id'] ?? ''));
    if ($sid === '') {
        mreadMobileJson(['ok' => false, 'error' => 'Missing session id.'], 400);
    }
    $mPdo = getMReadDB();
    $mPdo->prepare("DELETE FROM quiz_attempts WHERE session_id = ?")->execute([$sid]);
    $mPdo->prepare("DELETE FROM messages WHERE session_id = ?")->execute([$sid]);
    $mPdo->prepare("DELETE FROM sessions WHERE id = ?")->execute([$sid]);
    mreadMobileJson([
        'ok'       => true,
        'sessions' => mreadMobileListSessions($mPdo),
    ]);
}

if ($action === 'update_session') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $sid = trim((string)($body['id'] ?? $_GET['id'] ?? ''));
    if ($sid === '') {
        mreadMobileJson(['ok' => false, 'error' => 'Missing session id.'], 400);
    }
    $mPdo = getMReadDB();
    $fields = [];
    $vals = [];
    if (isset($body['title'])) {
        $fields[] = 'title = ?';
        $vals[] = mreadSubstr(trim((string)$body['title']), 80) ?: 'Untitled Session';
    }
    if (isset($body['pinned'])) {
        $fields[] = 'pinned = ?';
        $vals[] = ((int)$body['pinned']) ? 1 : 0;
    }
    if (isset($body['course_filter'])) {
        $catalog = loadMReadCatalog(false);
        $courseInfo = resolveCourseFilterSlug($catalog, (string)$body['course_filter']);
        $fields[] = 'course_filter = ?';
        $vals[] = $courseInfo ? (string)$courseInfo['slug'] : '__ALL__';
        $fields[] = 'course_label = ?';
        $vals[] = $courseInfo ? (string)$courseInfo['course'] : 'All Courses';
    }
    if (!empty($fields)) {
        $fields[] = 'updated_at = ?';
        $vals[] = date('c');
        $vals[] = $sid;
        $mPdo->prepare("UPDATE sessions SET " . implode(', ', $fields) . " WHERE id = ?")->execute($vals);
    }
    mreadMobileJson([
        'ok'       => true,
        'sessions' => mreadMobileListSessions($mPdo),
    ]);
}

if ($action === 'pic_get') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $prompt = trim((string)($body['prompt'] ?? $_GET['prompt'] ?? ''));
    $courseFilter = trim((string)($body['course_filter'] ?? $_GET['course_filter'] ?? '__ALL__'));
    $mode = trim((string)($body['mode'] ?? $_GET['mode'] ?? 'auto'));
    $messageId = (int)($body['message_id'] ?? $_GET['message_id'] ?? 0);
    $citations = is_array($body['citations'] ?? null) ? $body['citations'] : [];
    $mPdo = getMReadDB();

    if ($prompt === '' && $messageId > 0) {
        $mRow = $mPdo->prepare("SELECT session_id, course_filter, citations_json FROM messages WHERE id = ? LIMIT 1");
        $mRow->execute([$messageId]);
        $mInfo = $mRow->fetch(PDO::FETCH_ASSOC);
        if ($mInfo) {
            if ($courseFilter === '__ALL__' && !empty($mInfo['course_filter'])) {
                $courseFilter = (string)$mInfo['course_filter'];
            }
            if (empty($citations) && !empty($mInfo['citations_json'])) {
                $citations = @json_decode((string)$mInfo['citations_json'], true) ?: [];
            }
            $uRow = $mPdo->prepare("SELECT content FROM messages WHERE session_id = ? AND role = 'user' AND id < ? ORDER BY id DESC LIMIT 1");
            $uRow->execute([(string)$mInfo['session_id'], $messageId]);
            $prompt = trim((string)$uRow->fetchColumn());
        }
    }
    if ($prompt === '') {
        mreadMobileJson(['ok' => true, 'skipped' => true, 'visual_query' => '', 'images' => []]);
    }
    $catalog = loadMReadCatalog(false);
    if (empty($citations)) {
        $ret = retrieveGroundedContext($catalog, $courseFilter, $prompt, [], 4, 1);
        $citations = $ret['citations'] ?? [];
    }
    $res = mreadPicGet($catalog, $prompt, $courseFilter, $citations, $mode, 2, '/mread/pic_serve.php');
    if ($messageId > 0 && !empty($res['images'])) {
        try {
            $mPdo->prepare("UPDATE messages SET images_json = ? WHERE id = ?")->execute([
                json_encode($res['images'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $messageId,
            ]);
        } catch (Throwable $e) {}
    }
    mreadMobileJson([
        'ok'           => true,
        'skipped'      => !empty($res['skipped']),
        'visual_query' => (string)($res['visual_query'] ?? ''),
        'images'       => $res['images'] ?? [],
    ]);
}

if ($action === 'quiz') {
    $t0 = microtime(true);
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $courseFilter = trim((string)($body['course_filter'] ?? '__ALL__'));
    $sessionId = trim((string)($body['session_id'] ?? ''));
    $topic = trim((string)($body['topic'] ?? ''));

    $apiKey = loadMReadGroqKey();
    if ($apiKey === '') {
        mreadMobileJson(['ok' => false, 'error' => 'GROQ_API_KEY not configured on Gateway.'], 500);
    }

    $mPdo = getMReadDB();
    $catalog = loadMReadCatalog(false);
    $querySeed = $topic !== '' ? $topic : 'core concepts definitions exam questions mechanisms comparison';
    $retrieved = retrieveGroundedContext($catalog, $courseFilter, $querySeed, [], 6, 2);
    $modelInfo = normalizeMReadModel($body['model'] ?? MREAD_DEFAULT_MODEL);
    $schemaJson = json_encode($retrieved['schema_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $quizTitleHint = "5Q Quiz: {$retrieved['course_label']}" . ($topic !== '' ? " • {$topic}" : '');
    $session = mreadMobileCreateOrUpdateSession(
        $mPdo,
        $sessionId !== '' ? $sessionId : null,
        $retrieved['course_slug'],
        $retrieved['course_label'],
        $modelInfo['id'],
        $quizTitleHint
    );
    $activeSid = (string)$session['id'];

    $quizSystem = implode("\n", [
        "You are Cannai Quiz Engine (mRead Edition). Generate an academic 5-question multiple-choice quiz strictly grounded in ILEARN_GROUNDED_JSON.",
        "Return ONLY valid JSON (no markdown fences) with this exact shape:",
        '{"quiz_title":"string","questions":[{"index":1,"question":"string","options":["opt A","opt B","opt C","opt D"],"correct_index":0,"explanation":"concise 1-2 sentence explanation citing why","source_doc_id":"doc id from evidence_chunks","source_title":"exact doc_title from evidence_chunks"}]}',
        "Rules: exactly 5 questions, each with 4 distinct options, correct_index in 0..3, strictly factual from the notes.",
        "",
        "ILEARN_GROUNDED_JSON:",
        $schemaJson,
    ]);

    $modelsToTry = [$modelInfo];
    foreach (getMReadModels() as $m) {
        if ($m['id'] !== $modelInfo['id']) $modelsToTry[] = $m;
    }

    $res = ['ok' => false, 'error' => 'Quiz generation failed'];
    $usedModel = $modelInfo['id'];
    foreach ($modelsToTry as $cand) {
        $res = callGroqGrounded($apiKey, [
            'model'           => $cand['id'],
            'messages'        => [
                ['role' => 'system', 'content' => $quizSystem],
                ['role' => 'user', 'content' => "Build the 5-question grounded quiz for {$retrieved['course_label']}" . ($topic !== '' ? " focusing on {$topic}" : '') . " now."],
            ],
            'temperature'     => 0.25,
            'max_tokens'      => 1800,
            'response_format' => ['type' => 'json_object'],
        ]);
        if ($res['ok']) {
            $usedModel = $cand['id'];
            break;
        }
        $errLow = strtolower((string)($res['error'] ?? ''));
        if (strpos($errLow, 'rate') === false && strpos($errLow, 'limit') === false && strpos($errLow, 'tokens') === false) {
            break;
        }
    }

    if (!$res['ok']) {
        mreadMobileJson(['ok' => false, 'error' => $res['error'] ?? 'Quiz error'], 502);
    }

    $rawJson = trim((string)$res['content']);
    $rawJson = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $rawJson);
    $parsed = @json_decode($rawJson, true);
    if (!is_array($parsed) || empty($parsed['questions']) || !is_array($parsed['questions'])) {
        mreadMobileJson(['ok' => false, 'error' => 'Model returned invalid quiz JSON. Please retry.'], 502);
    }

    $cleanQuestions = [];
    foreach (array_slice($parsed['questions'], 0, 5) as $idx => $q) {
        if (!is_array($q)) continue;
        $opts = array_values(array_map('strval', is_array($q['options'] ?? null) ? array_slice($q['options'], 0, 4) : []));
        while (count($opts) < 4) $opts[] = 'Option ' . (count($opts) + 1);
        $ci = max(0, min(3, (int)($q['correct_index'] ?? 0)));
        $cleanQuestions[] = [
            'index'         => $idx + 1,
            'question'      => trim((string)($q['question'] ?? 'Question ' . ($idx + 1))),
            'options'       => $opts,
            'correct_index' => $ci,
            'explanation'   => trim((string)($q['explanation'] ?? '')),
            'source_doc_id' => (string)($q['source_doc_id'] ?? ''),
            'source_title'  => (string)($q['source_title'] ?? ''),
        ];
    }
    if (empty($cleanQuestions)) {
        mreadMobileJson(['ok' => false, 'error' => 'Empty quiz returned.'], 502);
    }

    $latencyMs = (int)round((microtime(true) - $t0) * 1000);
    $quizTitle = trim((string)($parsed['quiz_title'] ?? $quizTitleHint)) ?: $quizTitleHint;
    $nowIso = date('c');

    $qStmt = $mPdo->prepare("
        INSERT INTO quiz_attempts (
            session_id, message_id, course_filter, course_label, topic,
            questions_json, user_answers_json, score, total, submitted_at, created_at
        ) VALUES (?, 0, ?, ?, ?, ?, '[]', 0, ?, '', ?)
    ");
    $qStmt->execute([
        $activeSid,
        $retrieved['course_slug'],
        $retrieved['course_label'],
        $topic,
        json_encode($cleanQuestions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        count($cleanQuestions),
        $nowIso,
    ]);
    $attemptId = (int)$mPdo->lastInsertId();

    $quizPayload = [
        'attempt_id'   => $attemptId,
        'quiz_title'   => $quizTitle,
        'course_label' => $retrieved['course_label'],
        'topic'        => $topic,
        'questions'    => $cleanQuestions,
        'submitted'    => false,
        'user_answers' => [],
        'score'        => 0,
        'total'        => count($cleanQuestions),
    ];

    $citeJson = json_encode($retrieved['citations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $quizJsonStr = json_encode($quizPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $userLabel = $topic !== ''
        ? "Generate a 5-question quiz on **{$topic}** ({$retrieved['course_label']})"
        : "Generate a Quick 5-Question Quiz for **{$retrieved['course_label']}**";

    $mPdo->prepare("
        INSERT INTO messages (session_id, role, content, msg_type, course_filter, citations_json, quiz_json, retrieved_schema_json, model, latency_ms, created_at)
        VALUES (?, 'user', ?, 'chat', ?, '[]', '', '', ?, 0, ?)
    ")->execute([$activeSid, $userLabel, $retrieved['course_slug'], $usedModel, $nowIso]);

    $mPdo->prepare("
        INSERT INTO messages (session_id, role, content, msg_type, course_filter, citations_json, quiz_json, retrieved_schema_json, model, latency_ms, created_at)
        VALUES (?, 'assistant', ?, 'quiz', ?, ?, ?, '', ?, ?, ?)
    ")->execute([$activeSid, $quizTitle, $retrieved['course_slug'], $citeJson, $quizJsonStr, $usedModel, $latencyMs, $nowIso]);
    $msgId = (int)$mPdo->lastInsertId();

    $mPdo->prepare("UPDATE quiz_attempts SET message_id = ? WHERE id = ?")->execute([$msgId, $attemptId]);
    $mPdo->prepare("UPDATE sessions SET updated_at = ?, last_mode = 'quiz' WHERE id = ?")->execute([$nowIso, $activeSid]);

    mreadMobileJson([
        'ok'         => true,
        'session_id' => $activeSid,
        'session'    => $session,
        'message_id' => $msgId,
        'model'      => $usedModel,
        'quiz'       => $quizPayload,
        'citations'  => $retrieved['citations'],
        'latency_ms' => $latencyMs,
        'sessions'   => mreadMobileListSessions($mPdo),
    ]);
}

if ($action === 'submit_quiz') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $attemptId = (int)($body['attempt_id'] ?? 0);
    $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
    if ($attemptId <= 0) {
        mreadMobileJson(['ok' => false, 'error' => 'Missing attempt_id'], 400);
    }
    $mPdo = getMReadDB();
    $stmt = $mPdo->prepare("SELECT * FROM quiz_attempts WHERE id = ? LIMIT 1");
    $stmt->execute([$attemptId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        mreadMobileJson(['ok' => false, 'error' => 'Quiz attempt not found'], 404);
    }
    $questions = @json_decode((string)$row['questions_json'], true) ?: [];
    $score = 0;
    $normalizedAnswers = [];
    foreach ($questions as $idx => $q) {
        $chosen = isset($answers[$idx]) && $answers[$idx] !== null ? (int)$answers[$idx] : -1;
        $normalizedAnswers[] = $chosen;
        if ($chosen === (int)($q['correct_index'] ?? -99)) {
            $score++;
        }
    }
    $nowIso = date('c');
    $total = count($questions);
    $mPdo->prepare("UPDATE quiz_attempts SET user_answers_json = ?, score = ?, total = ?, submitted_at = ? WHERE id = ?")
         ->execute([json_encode($normalizedAnswers), $score, $total, $nowIso, $attemptId]);
    if ((int)$row['message_id'] > 0) {
        $mStmt = $mPdo->prepare("SELECT quiz_json FROM messages WHERE id = ? LIMIT 1");
        $mStmt->execute([(int)$row['message_id']]);
        $curQuiz = @json_decode((string)$mStmt->fetchColumn(), true);
        if (is_array($curQuiz)) {
            $curQuiz['submitted'] = true;
            $curQuiz['user_answers'] = $normalizedAnswers;
            $curQuiz['score'] = $score;
            $curQuiz['total'] = $total;
            $mPdo->prepare("UPDATE messages SET quiz_json = ? WHERE id = ?")->execute([
                json_encode($curQuiz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (int)$row['message_id'],
            ]);
        }
    }
    mreadMobileJson([
        'ok'           => true,
        'attempt_id'   => $attemptId,
        'score'        => $score,
        'total'        => $total,
        'user_answers' => $normalizedAnswers,
        'questions'    => $questions,
        'sessions'     => mreadMobileListSessions($mPdo),
    ]);
}

if ($action === 'ask') {
    $t0 = microtime(true);
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $prompt = trim((string)($body['prompt'] ?? ''));
    $courseFilter = trim((string)($body['course_filter'] ?? '__ALL__'));
    $sessionId = trim((string)($body['session_id'] ?? ''));
    $history = is_array($body['history'] ?? null) ? $body['history'] : [];

    if ($prompt === '') {
        mreadMobileJson(['ok' => false, 'error' => 'Prompt cannot be empty.'], 400);
    }

    $apiKey = loadMReadGroqKey();
    if ($apiKey === '') {
        mreadMobileJson(['ok' => false, 'error' => 'GROQ_API_KEY not configured on Gateway.'], 500);
    }

    $mPdo = getMReadDB();
    $catalog = loadMReadCatalog(false);
    $retrieved = retrieveGroundedContext($catalog, $courseFilter, $prompt, [], 6, 2);
    $modelInfo = normalizeMReadModel($body['model'] ?? MREAD_DEFAULT_MODEL);
    $schemaJson = json_encode($retrieved['schema_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $session = mreadMobileCreateOrUpdateSession(
        $mPdo,
        $sessionId !== '' ? $sessionId : null,
        $retrieved['course_slug'],
        $retrieved['course_label'],
        $modelInfo['id'],
        $prompt
    );
    $activeSid = (string)$session['id'];

    // Load authoritative recent messages from persistent SQLite session if available
    $dbHistStmt = $mPdo->prepare("SELECT role, content FROM messages WHERE session_id = ? ORDER BY id DESC LIMIT 6");
    $dbHistStmt->execute([$activeSid]);
    $dbHistRows = array_reverse($dbHistStmt->fetchAll(PDO::FETCH_ASSOC));
    $effectiveHistory = !empty($dbHistRows) ? $dbHistRows : array_slice($history, -6);

    $systemPrompt = implode("\n", [
        "You are Cannai's mRead — Mphatic's strictly grounded iLearn study assistant.",
        "1. Base your answer primarily on `evidence_chunks`, `course_exam_radar`, and `available_docs_overview` in ILEARN_GROUNDED_JSON below.",
        "2. Cite exact document titles inline as [Source: Document Title].",
        "3. Keep explanations clear, structured, and exam-useful without filler.",
        "4. If indexed docs do not cover part of the question, note briefly: `> Outside indexed docs:`.",
        "",
        "ILEARN_GROUNDED_JSON:",
        $schemaJson,
    ]);

    $messages = [['role' => 'system', 'content' => $systemPrompt]];
    foreach ($effectiveHistory as $h) {
        if (!is_array($h)) continue;
        $role = (($h['role'] ?? '') === 'assistant') ? 'assistant' : 'user';
        $txt = mreadSubstr((string)($h['content'] ?? ''), 900);
        if ($txt !== '') {
            $messages[] = ['role' => $role, 'content' => $txt];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $prompt];

    // Automatic model fallback if primary hits Groq rate limit
    $modelsToTry = [$modelInfo];
    foreach (getMReadModels() as $m) {
        if ($m['id'] !== $modelInfo['id']) $modelsToTry[] = $m;
    }

    $res = ['ok' => false, 'error' => 'AI error'];
    $usedModel = $modelInfo['id'];
    foreach ($modelsToTry as $cand) {
        $res = callGroqGrounded($apiKey, [
            'model'       => $cand['id'],
            'messages'    => $messages,
            'temperature' => 0.25,
            'max_tokens'  => 1400,
        ]);
        if ($res['ok']) {
            $usedModel = $cand['id'];
            break;
        }
        $errLow = strtolower((string)($res['error'] ?? ''));
        if (strpos($errLow, 'rate') === false && strpos($errLow, 'limit') === false && strpos($errLow, 'tokens') === false) {
            break;
        }
    }

    if (!$res['ok']) {
        mreadMobileJson(['ok' => false, 'error' => $res['error'] ?? 'AI error'], 502);
    }

    $latencyMs = (int)round((microtime(true) - $t0) * 1000);
    $nowIso = date('c');
    $citeJson = json_encode($retrieved['citations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $picsMode = trim((string)($body['pics_mode'] ?? 'auto'));
    $images = [];
    if ($picsMode !== 'off') {
        try {
            $picRes = mreadPicGet($catalog, $prompt, $retrieved['course_slug'], $retrieved['citations'], $picsMode, 2, '/mread/pic_serve.php');
            if (!empty($picRes['images'])) {
                $images = $picRes['images'];
            }
        } catch (Throwable $e) {
            $images = [];
        }
    }
    $imagesJson = json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $ins = $mPdo->prepare("
        INSERT INTO messages (session_id, role, content, msg_type, course_filter, citations_json, images_json, quiz_json, retrieved_schema_json, model, latency_ms, created_at)
        VALUES (?, ?, ?, 'chat', ?, ?, ?, '', '', ?, ?, ?)
    ");
    $ins->execute([$activeSid, 'user', $prompt, $retrieved['course_slug'], '[]', '[]', $usedModel, 0, $nowIso]);
    $ins->execute([$activeSid, 'assistant', $res['content'], $retrieved['course_slug'], $citeJson, $imagesJson, $usedModel, $latencyMs, $nowIso]);
    $assistantMsgId = (int)$mPdo->lastInsertId();
    $mPdo->prepare("UPDATE sessions SET updated_at = ?, model = ?, course_filter = ?, course_label = ? WHERE id = ?")
         ->execute([$nowIso, $usedModel, $retrieved['course_slug'], $retrieved['course_label'], $activeSid]);

    mreadMobileJson([
        'ok'           => true,
        'session_id'   => $activeSid,
        'message_id'   => $assistantMsgId,
        'session'      => $session,
        'sessions'     => mreadMobileListSessions($mPdo),
        'answer'       => $res['content'],
        'course_slug'  => $retrieved['course_slug'],
        'course_label' => $retrieved['course_label'],
        'model'        => $usedModel,
        'latency_ms'   => $latencyMs,
        'citations'    => $retrieved['citations'],
        'images'       => $images,
    ]);
}

mreadMobileJson(['ok' => false, 'error' => 'Unknown action: ' . $action], 400);

