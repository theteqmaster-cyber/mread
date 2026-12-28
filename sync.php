<?php
/**
 * sync.php — Asynchronous Mobile Sync Bridge for Cannai • mRead Android APK.
 *
 * Allows the autonomous mRead Android app to:
 *  1. Pull delta updates of iLearn course JSONs & Exam Radar whenever connected to Gateway LAN.
 *  2. Perform two-way, conflict-safe chat & quiz history merges with desktop mRead SQLite.
 *
 * Authentication: Constant-time X-MRead-Sync-Token (stored in data/sync_token.txt).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/pic_get.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-MRead-Sync-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

define('MREAD_SYNC_TOKEN_FILE', MREAD_DATA_DIR . '/sync_token.txt');

function mreadSyncJson(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ensureMReadSyncToken(): string {
    if (!is_dir(MREAD_DATA_DIR)) {
        @mkdir(MREAD_DATA_DIR, 0777, true);
    }
    if (is_file(MREAD_SYNC_TOKEN_FILE) && is_readable(MREAD_SYNC_TOKEN_FILE)) {
        $tok = trim((string)@file_get_contents(MREAD_SYNC_TOKEN_FILE));
        if (strlen($tok) >= 24) {
            return $tok;
        }
    }
    $tok = 'mread_' . bin2hex(random_bytes(20));
    @file_put_contents(MREAD_SYNC_TOKEN_FILE, $tok . "\n");
    @chmod(MREAD_SYNC_TOKEN_FILE, 0644);
    return $tok;
}

function authenticateSyncRequest(): void {
    $expected = ensureMReadSyncToken();
    $provided = '';
    if (!empty($_SERVER['HTTP_X_MREAD_SYNC_TOKEN'])) {
        $provided = trim((string)$_SERVER['HTTP_X_MREAD_SYNC_TOKEN']);
    } elseif (!empty($_GET['token'])) {
        $provided = trim((string)$_GET['token']);
    }
    if ($provided === '' || !hash_equals($expected, $provided)) {
        mreadSyncJson(['ok' => false, 'error' => 'Unauthorized sync token'], 401);
    }
}

authenticateSyncRequest();

$action = trim((string)($_GET['action'] ?? 'ping'));

if ($action === 'ping') {
    $catalog = loadMReadCatalog(true);
    mreadSyncJson([
        'ok'               => true,
        'service'          => 'mread-gateway-sync',
        'server_time'      => date('c'),
        'generated_at'     => $catalog['generated_at'] ?? null,
        'bridge_signature' => $catalog['bridge_signature'] ?? '',
        'total_docs'       => (int)($catalog['total_docs'] ?? 0),
        'total_chunks'     => (int)($catalog['total_chunks'] ?? 0),
        'total_courses'    => (int)($catalog['total_courses'] ?? 0),
    ]);
}

if ($action === 'manifest') {
    if (!empty($_GET['reindex'])) {
        runMReadIndexer(false);
    }
    $catalog = loadMReadCatalog(true);
    $courseMap = [];
    foreach (($catalog['courses'] ?? []) as $c) {
        $slug = (string)($c['slug'] ?? '');
        if ($slug === '') continue;
        $path = MREAD_COURSES_DIR . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $slug) . '.json';
        $sha = is_file($path) ? sha1_file($path) : '';
        $size = is_file($path) ? filesize($path) : 0;
        $courseMap[$slug] = [
            'slug'              => $slug,
            'course'            => (string)($c['course'] ?? $slug),
            'sha1'              => $sha,
            'size'              => (int)$size,
            'doc_count'         => (int)($c['doc_count'] ?? 0),
            'chunk_count'       => (int)($c['chunk_count'] ?? 0),
            'exam_radar_active' => !empty($c['exam_radar_active']),
        ];
    }
    mreadSyncJson([
        'ok'               => true,
        'server_time'      => date('c'),
        'generated_at'     => $catalog['generated_at'] ?? null,
        'bridge_signature' => $catalog['bridge_signature'] ?? '',
        'catalog_sha1'     => is_file(MREAD_CATALOG_FILE) ? sha1_file(MREAD_CATALOG_FILE) : '',
        'total_docs'       => (int)($catalog['total_docs'] ?? 0),
        'total_chunks'     => (int)($catalog['total_chunks'] ?? 0),
        'total_courses'    => (int)($catalog['total_courses'] ?? 0),
        'courses'          => $courseMap,
    ]);
}

if ($action === 'catalog') {
    $catalog = loadMReadCatalog(true);
    mreadSyncJson([
        'ok'      => true,
        'catalog' => $catalog,
    ]);
}

if ($action === 'course') {
    $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['slug'] ?? ''));
    if ($slug === '') {
        mreadSyncJson(['ok' => false, 'error' => 'Missing course slug'], 400);
    }
    $data = loadCourseJsonBySlug($slug);
    if ($data === null) {
        mreadSyncJson(['ok' => false, 'error' => 'Course not found'], 404);
    }
    mreadSyncJson([
        'ok'     => true,
        'slug'   => $slug,
        'course' => $data,
    ]);
}

if ($action === 'history_sync') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];

    $pdo = getMReadDB();
    $incomingSessions = is_array($body['sessions'] ?? null) ? $body['sessions'] : [];
    $pushedSessions = 0;
    $pushedMessages = 0;

    $pdo->beginTransaction();
    try {
        foreach ($incomingSessions as $sess) {
            if (!is_array($sess)) continue;
            $sid = trim((string)($sess['id'] ?? ''));
            if ($sid === '' || strlen($sid) > 80) continue;

            $title = trim((string)($sess['title'] ?? 'Study Session')) ?: 'Study Session';
            $courseFilter = trim((string)($sess['course_filter'] ?? '__ALL__')) ?: '__ALL__';
            $courseLabel = trim((string)($sess['course_label'] ?? 'All Courses')) ?: 'All Courses';
            $model = trim((string)($sess['model'] ?? MREAD_DEFAULT_MODEL)) ?: MREAD_DEFAULT_MODEL;
            $pinned = !empty($sess['pinned']) ? 1 : 0;
            $lastMode = trim((string)($sess['last_mode'] ?? 'chat')) ?: 'chat';
            $createdAt = trim((string)($sess['created_at'] ?? date('c'))) ?: date('c');
            $updatedAt = trim((string)($sess['updated_at'] ?? $createdAt)) ?: $createdAt;

            $chk = $pdo->prepare("SELECT * FROM sessions WHERE id = ? LIMIT 1");
            $chk->execute([$sid]);
            $existing = $chk->fetch();

            if (!$existing) {
                $pdo->prepare("
                    INSERT INTO sessions (id, title, course_filter, course_label, model, pinned, last_mode, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$sid, $title, $courseFilter, $courseLabel, $model, $pinned, $lastMode, $createdAt, $updatedAt]);
                $pushedSessions++;
            } else {
                $mergedPinned = max((int)$existing['pinned'], $pinned);
                if (strcmp($updatedAt, (string)$existing['updated_at']) > 0) {
                    $pdo->prepare("
                        UPDATE sessions
                        SET title = ?, course_filter = ?, course_label = ?, model = ?, pinned = ?, last_mode = ?, updated_at = ?
                        WHERE id = ?
                    ")->execute([$title, $courseFilter, $courseLabel, $model, $mergedPinned, $lastMode, $updatedAt, $sid]);
                } elseif ($mergedPinned !== (int)$existing['pinned']) {
                    $pdo->prepare("UPDATE sessions SET pinned = ? WHERE id = ?")->execute([$mergedPinned, $sid]);
                }
            }

            // Build dedupe fingerprint set for existing messages in this session
            $mStmt = $pdo->prepare("SELECT role, msg_type, content, created_at FROM messages WHERE session_id = ?");
            $mStmt->execute([$sid]);
            $existingFingerprints = [];
            foreach ($mStmt->fetchAll() as $em) {
                $fp = sha1($em['role'] . '|' . $em['msg_type'] . '|' . trim((string)$em['content']));
                $existingFingerprints[$fp] = true;
            }

            $incomingMsgs = is_array($sess['messages'] ?? null) ? $sess['messages'] : [];
            foreach ($incomingMsgs as $im) {
                if (!is_array($im)) continue;
                $role = ($im['role'] ?? '') === 'user' ? 'user' : 'assistant';
                $msgType = trim((string)($im['msg_type'] ?? 'chat')) ?: 'chat';
                $content = (string)($im['content'] ?? '');
                if (trim($content) === '' && empty($im['quiz'])) continue;

                $fp = sha1($role . '|' . $msgType . '|' . trim($content));
                if (isset($existingFingerprints[$fp])) continue;

                $citationsJson = json_encode(is_array($im['citations'] ?? null) ? $im['citations'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $imagesJson = json_encode(is_array($im['images'] ?? null) ? $im['images'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $quizJson = !empty($im['quiz']) ? json_encode($im['quiz'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
                $msgModel = trim((string)($im['model'] ?? $model));
                $latencyMs = (int)($im['latency_ms'] ?? 0);
                $msgCreated = trim((string)($im['created_at'] ?? $updatedAt)) ?: $updatedAt;

                $pdo->prepare("
                    INSERT INTO messages (session_id, role, content, msg_type, course_filter, citations_json, images_json, quiz_json, retrieved_schema_json, model, latency_ms, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, ?)
                ")->execute([$sid, $role, $content, $msgType, $courseFilter, $citationsJson, $imagesJson, $quizJson, $msgModel, $latencyMs, $msgCreated]);
                $existingFingerprints[$fp] = true;
                $pushedMessages++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        mreadSyncJson(['ok' => false, 'error' => 'History merge failed: ' . $e->getMessage()], 500);
    }

    // Export recent 60 Gateway sessions + messages back to mobile so desktop <-> phone stay unified
    $sessRows = $pdo->query("
        SELECT * FROM sessions
        ORDER BY pinned DESC, updated_at DESC
        LIMIT 60
    ")->fetchAll();

    $outSessions = [];
    $msgQ = $pdo->prepare("
        SELECT id, role, content, msg_type, course_filter, citations_json, images_json, quiz_json, model, latency_ms, created_at
        FROM messages
        WHERE session_id = ?
        ORDER BY id ASC
    ");
    foreach ($sessRows as $sr) {
        $msgQ->execute([$sr['id']]);
        $msgs = [];
        foreach ($msgQ->fetchAll() as $mr) {
            $msgs[] = [
                'id'         => (int)$mr['id'],
                'role'       => (string)$mr['role'],
                'content'    => (string)$mr['content'],
                'msg_type'   => (string)$mr['msg_type'],
                'citations'  => $mr['citations_json'] ? (@json_decode($mr['citations_json'], true) ?: []) : [],
                'images'     => !empty($mr['images_json']) ? (@json_decode($mr['images_json'], true) ?: []) : [],
                'quiz'       => $mr['quiz_json'] ? (@json_decode($mr['quiz_json'], true) ?: null) : null,
                'model'      => (string)$mr['model'],
                'latency_ms' => (int)$mr['latency_ms'],
                'created_at' => (string)$mr['created_at'],
            ];
        }
        $outSessions[] = [
            'id'            => (string)$sr['id'],
            'title'         => (string)$sr['title'],
            'course_filter' => (string)$sr['course_filter'],
            'course_label'  => (string)$sr['course_label'],
            'model'         => (string)$sr['model'],
            'pinned'        => (int)$sr['pinned'] === 1,
            'last_mode'     => (string)$sr['last_mode'],
            'created_at'    => (string)$sr['created_at'],
            'updated_at'    => (string)$sr['updated_at'],
            'messages'      => $msgs,
        ];
    }

    mreadSyncJson([
        'ok'              => true,
        'server_time'     => date('c'),
        'pushed_sessions' => $pushedSessions,
        'pushed_messages' => $pushedMessages,
        'sessions'        => $outSessions,
    ]);
}

if ($action === 'pic_get') {
    $raw = file_get_contents('php://input');
    $body = $raw ? @json_decode($raw, true) : $_POST;
    if (!is_array($body)) $body = [];
    $prompt = trim((string)($body['prompt'] ?? $_GET['prompt'] ?? ''));
    $courseFilter = trim((string)($body['course_filter'] ?? $_GET['course_filter'] ?? '__ALL__'));
    $mode = trim((string)($body['mode'] ?? $_GET['mode'] ?? 'auto'));
    $citations = is_array($body['citations'] ?? null) ? $body['citations'] : [];

    if ($prompt === '') {
        mreadSyncJson(['ok' => true, 'skipped' => true, 'visual_query' => '', 'images' => []]);
    }

    $catalog = loadMReadCatalog(false);
    if (empty($citations)) {
        $ret = retrieveGroundedContext($catalog, $courseFilter, $prompt, [], 4, 1);
        $citations = $ret['citations'] ?? [];
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
    $serveBase = $scheme . '://' . $host . '/mread/pic_serve.php';

    $res = mreadPicGet($catalog, $prompt, $courseFilter, $citations, $mode, 2, $serveBase);
    mreadSyncJson([
        'ok'           => true,
        'skipped'      => !empty($res['skipped']),
        'visual_query' => (string)($res['visual_query'] ?? ''),
        'images'       => $res['images'] ?? [],
    ]);
}

mreadSyncJson(['ok' => false, 'error' => 'Unknown sync action'], 400);

