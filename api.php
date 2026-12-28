<?php
require_once('/var/www/html/ci_guard.php');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/pic_get.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? $_POST['action'] ?? 'bootstrap';

function readJsonBody(): array {
    $raw = file_get_contents('php://input');
    $decoded = $raw ? @json_decode($raw, true) : [];
    return is_array($decoded) ? $decoded : [];
}

function sendJsonResponse(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function emitSseEvent(array $payload): void {
    echo 'data: ' . json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    if (ob_get_level() > 0) @ob_flush();
    flush();
}

function callGroqSync(string $apiKey, array $payload): array {
    $jsonBody = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $cmd = [
        '/usr/bin/curl', '-4', '-sS', '--max-time', '45',
        '-X', 'POST', 'https://api.groq.com/openai/v1/chat/completions',
        '-H', 'Authorization: Bearer ' . $apiKey,
        '-H', 'Content-Type: application/json',
        '-d', '@-'
    ];
    $proc = @proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Unable to spawn curl for Groq'];
    }
    fwrite($pipes[0], $jsonBody);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    if ($exit !== 0 || !$stdout) {
        return ['ok' => false, 'error' => trim($stderr ?: 'Network error contacting Groq API')];
    }
    $decoded = @json_decode($stdout, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'Invalid JSON returned from Groq API'];
    }
    if (!empty($decoded['error']['message'])) {
        return ['ok' => false, 'error' => (string)$decoded['error']['message']];
    }
    $content = (string)($decoded['choices'][0]['message']['content'] ?? '');
    if ($content === '') {
        return ['ok' => false, 'error' => 'Groq returned empty completion'];
    }
    return ['ok' => true, 'content' => $content, 'raw' => $decoded];
}

function streamGroqSse(string $apiKey, array $payload): array {
    $jsonBody = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $cmd = [
        '/usr/bin/curl', '-4', '-N', '-sS', '--max-time', '120',
        '-X', 'POST', 'https://api.groq.com/openai/v1/chat/completions',
        '-H', 'Authorization: Bearer ' . $apiKey,
        '-H', 'Content-Type: application/json',
        '-H', 'Accept: text/event-stream',
        '-d', '@-'
    ];
    $proc = @proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'content' => '', 'error' => 'Failed to start Groq stream'];
    }
    fwrite($pipes[0], $jsonBody);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], true);

    $fullContent = '';
    $rawErrorBuf = '';
    $errMsg = '';

    while (!feof($pipes[1])) {
        if (connection_aborted()) break;
        $line = fgets($pipes[1]);
        if ($line === false) break;
        $trimmed = trim($line);
        if ($trimmed === '') continue;

        if ($trimmed[0] === '{') {
            $rawErrorBuf .= $trimmed;
            continue;
        }
        if ($trimmed === 'data: [DONE]') {
            break;
        }
        if (strpos($trimmed, 'data: ') === 0) {
            $chunk = @json_decode(substr($trimmed, 6), true);
            if (is_array($chunk)) {
                if (!empty($chunk['error']['message'])) {
                    $errMsg = (string)$chunk['error']['message'];
                    break;
                }
                $delta = $chunk['choices'][0]['delta']['content'] ?? '';
                if ($delta !== '') {
                    $fullContent .= $delta;
                    emitSseEvent(['type' => 'delta', 'text' => $delta]);
                }
            }
        }
    }

    if ($rawErrorBuf !== '' && $fullContent === '' && $errMsg === '') {
        $errJson = @json_decode($rawErrorBuf, true);
        if (!empty($errJson['error']['message'])) {
            $errMsg = (string)$errJson['error']['message'];
        } else {
            $errMsg = substr($rawErrorBuf, 0, 240);
        }
    }

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    if ($errMsg === '' && $fullContent === '' && trim($stderr) !== '') {
        $errMsg = trim($stderr);
    }

    return [
        'ok'      => ($errMsg === '' && $fullContent !== ''),
        'content' => $fullContent,
        'error'   => $errMsg,
    ];
}

function isGroqRateLimitError(string $err): bool {
    $low = strtolower($err);
    return strpos($low, 'rate limit') !== false || strpos($low, 'rate_limit') !== false || strpos($low, 'tokens per minute') !== false;
}

function getFallbackModelOrder(string $primaryId): array {
    $all = getMReadModels();
    $ordered = [];
    foreach ($all as $m) {
        if ($m['id'] === $primaryId) {
            $ordered[] = $m;
            break;
        }
    }
    foreach ($all as $m) {
        if ($m['id'] !== $primaryId) {
            $ordered[] = $m;
        }
    }
    return $ordered;
}

function createOrUpdateSession(PDO $pdo, ?string $sessionId, string $courseSlug, string $courseLabel, string $model, string $titleHint = ''): array {
    $now = date('c');
    if ($sessionId !== null && $sessionId !== '') {
        $stmt = $pdo->prepare("SELECT * FROM sessions WHERE id = ? LIMIT 1");
        $stmt->execute([$sessionId]);
        $existing = $stmt->fetch();
        if ($existing) {
            $pdo->prepare("
                UPDATE sessions
                SET course_filter = ?, course_label = ?, model = ?, updated_at = ?
                WHERE id = ?
            ")->execute([$courseSlug, $courseLabel, $model, $now, $sessionId]);
            $stmt->execute([$sessionId]);
            return $stmt->fetch();
        }
    }

    $newId = 'sess_' . bin2hex(random_bytes(8));
    $title = trim($titleHint) !== ''
        ? mreadSubstr(preg_replace('/\s+/', ' ', trim($titleHint)), 56)
        : (($courseLabel !== 'All Courses' ? $courseLabel : 'iLearn Study') . ' Session');

    $pdo->prepare("
        INSERT INTO sessions (id, title, course_filter, course_label, model, pinned, last_mode, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, 0, 'chat', ?, ?)
    ")->execute([$newId, $title, $courseSlug, $courseLabel, $model, $now, $now]);

    $stmt = $pdo->prepare("SELECT * FROM sessions WHERE id = ?");
    $stmt->execute([$newId]);
    return $stmt->fetch();
}

function listRecentSessions(PDO $pdo): array {
    $stmt = $pdo->query("
        SELECT s.*,
               (SELECT COUNT(*) FROM messages m WHERE m.session_id = s.id) AS message_count,
               (SELECT COUNT(*) FROM quiz_attempts q WHERE q.session_id = s.id AND q.submitted_at != '') AS completed_quizzes,
               (SELECT q.score || '/' || q.total FROM quiz_attempts q WHERE q.session_id = s.id AND q.submitted_at != '' ORDER BY q.id DESC LIMIT 1) AS last_quiz_score
        FROM sessions s
        ORDER BY s.pinned DESC, s.updated_at DESC
        LIMIT 80
    ");
    return $stmt->fetchAll();
}

function fetchSessionWithMessages(PDO $pdo, string $sessionId): ?array {
    $sStmt = $pdo->prepare("SELECT * FROM sessions WHERE id = ? LIMIT 1");
    $sStmt->execute([$sessionId]);
    $session = $sStmt->fetch();
    if (!$session) return null;

    $mStmt = $pdo->prepare("SELECT * FROM messages WHERE session_id = ? ORDER BY id ASC");
    $mStmt->execute([$sessionId]);
    $msgs = $mStmt->fetchAll();

    foreach ($msgs as &$m) {
        $m['citations'] = $m['citations_json'] ? (@json_decode($m['citations_json'], true) ?: []) : [];
        $m['images'] = !empty($m['images_json']) ? (@json_decode($m['images_json'], true) ?: []) : [];
        $m['quiz'] = $m['quiz_json'] ? (@json_decode($m['quiz_json'], true) ?: null) : null;
        $m['retrieved_schema'] = $m['retrieved_schema_json'] ? (@json_decode($m['retrieved_schema_json'], true) ?: null) : null;
        unset($m['citations_json'], $m['images_json'], $m['quiz_json'], $m['retrieved_schema_json']);
    }
    unset($m);

    return ['session' => $session, 'messages' => $msgs];
}

// ═══════════════════════════════════════════════════════════════════════════
// STREAM CHAT (SSE + JSON Grounded Groq Prompting)
// ═══════════════════════════════════════════════════════════════════════════
if ($action === 'stream_chat') {
    @ini_set('output_buffering', 'off');
    @ini_set('zlib.output_compression', false);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    ob_implicit_flush(true);

    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-store');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');

    $body = readJsonBody();
    $prompt = trim((string)($body['prompt'] ?? ''));
    $sessionId = trim((string)($body['session_id'] ?? ''));
    $courseFilter = trim((string)($body['course_filter'] ?? '__ALL__'));
    $pinnedDocIds = is_array($body['pinned_doc_ids'] ?? null) ? $body['pinned_doc_ids'] : [];
    $modelInfo = normalizeMReadModel($body['model'] ?? MREAD_DEFAULT_MODEL);

    if ($prompt === '') {
        emitSseEvent(['type' => 'error', 'error' => 'Prompt cannot be empty.']);
        exit;
    }

    $apiKey = loadMReadGroqKey();
    if ($apiKey === '') {
        emitSseEvent(['type' => 'error', 'error' => 'GROQ_API_KEY not found in environment or .env.']);
        exit;
    }

    $pdo = getMReadDB();
    $catalog = loadMReadCatalog(true);
    $retrieved = retrieveGroundedContext($catalog, $courseFilter, $prompt, $pinnedDocIds, 6, 2);

    $session = createOrUpdateSession(
        $pdo,
        $sessionId ?: null,
        $retrieved['course_slug'],
        $retrieved['course_label'],
        $modelInfo['id'],
        $prompt
    );
    $sid = (string)$session['id'];

    // Update auto-title cleanly if this is the first user prompt in a generic session
    $msgCount = (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE session_id = " . $pdo->quote($sid))->fetchColumn();
    if ($msgCount === 0) {
        $autoTitle = mreadSubstr(preg_replace('/\s+/', ' ', $prompt), 58);
        $pdo->prepare("UPDATE sessions SET title = ?, last_mode = 'chat' WHERE id = ?")->execute([$autoTitle, $sid]);
        $session['title'] = $autoTitle;
    }

    $now = date('c');
    // Insert user prompt immediately
    $pdo->prepare("
        INSERT INTO messages (session_id, role, content, msg_type, course_filter, model, created_at)
        VALUES (?, 'user', ?, 'chat', ?, ?, ?)
    ")->execute([$sid, $prompt, $retrieved['course_slug'], $modelInfo['id'], $now]);

    // Fetch last 4 prior chat turns cleanly for context within Groq TPM headroom
    $histStmt = $pdo->prepare("
        SELECT role, content
        FROM messages
        WHERE session_id = ? AND msg_type = 'chat'
        ORDER BY id DESC
        LIMIT 5
    ");
    $histStmt->execute([$sid]);
    $histRows = array_reverse($histStmt->fetchAll());
    if (!empty($histRows)) {
        array_pop($histRows);
    }

    $schemaJson = json_encode($retrieved['schema_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $examSteeringRule = !empty($retrieved['exam_radar']['active'])
        ? "5. EXAM-RADAR ALIGNMENT (CRITICAL): `course_exam_radar` in ILEARN_GROUNDED_JSON contains the lecturer's real exam tips, past tests (Test 1 / Test 2), and landed exam question structures for {$retrieved['course_label']}. Actively align your explanation to what the lecturer actually tests (e.g., matching mark-guided depth, worked calculations + PM interpretation, or real test patterns/traps). Never give shallow 2-line answers when the lecturer expects mark-rich explanations.\n6. Always end with a concise `**🎯 Exam Angle:**` (1–2 lines noting how the exam might test this exact topic and a sharp practice follow-up)."
        : "5. End with 1 short suggested next step or follow-up question tailored to the active course when useful.";

    $systemPrompt = implode("\n", [
        "You are Cannai (mRead Edition) — Mphatic's precision iLearn study assistant powered by Groq.",
        "Unlike a generic chatbot, every session is STRICTLY grounded in structured iLearn JSON documents bridged from NoTak StudyVault and Zwanane.",
        "",
        "GROUNDING & EXAM STEERING RULES:",
        "1. Base your answer primarily on `evidence_chunks`, `course_exam_radar`, and `available_docs_overview` in ILEARN_GROUNDED_JSON below.",
        "2. Cite exact document titles inline as [Source: Document Title] whenever referencing concepts, definitions, formulas, lecture notes, past tests, or examples.",
        "3. If multiple documents apply, synthesize across them cleanly with structured headings, numbered points, worked steps, or concise examples.",
        "4. If the retrieved excerpts do NOT contain enough information to answer part of the question, explicitly write: `> Outside indexed {$retrieved['course_label']} docs — general note:` before providing brief helpful context. NEVER claim outside knowledge came from the user's docs.",
        $examSteeringRule,
        "",
        "ILEARN_GROUNDED_JSON:",
        $schemaJson,
    ]);

    $groqMessages = [['role' => 'system', 'content' => $systemPrompt]];
    foreach ($histRows as $hr) {
        $rRole = ($hr['role'] === 'assistant') ? 'assistant' : 'user';
        $rContent = mreadSubstr((string)$hr['content'], 1000);
        if ($rContent !== '') {
            $groqMessages[] = ['role' => $rRole, 'content' => $rContent];
        }
    }
    $groqMessages[] = ['role' => 'user', 'content' => $prompt];

    // Send initial metadata before tokens arrive
    emitSseEvent([
        'type'        => 'meta',
        'session'     => $session,
        'course_slug' => $retrieved['course_slug'],
        'course_label'=> $retrieved['course_label'],
        'model'       => $modelInfo['id'],
        'citations'   => $retrieved['citations'],
        'schema'      => [
            'course_scope'           => $retrieved['schema_payload']['course_scope'],
            'total_docs_in_scope'    => $retrieved['schema_payload']['total_docs_in_scope'],
            'text_docs_in_scope'     => $retrieved['schema_payload']['text_docs_in_scope'],
            'retrieved_chunks_count' => $retrieved['schema_payload']['retrieved_chunks_count'],
            'evidence_chunks'        => $retrieved['schema_payload']['evidence_chunks'],
        ],
    ]);

    $t0 = microtime(true);
    $streamRes = ['ok' => false, 'content' => '', 'error' => 'No models attempted'];
    $usedModelId = $modelInfo['id'];

    foreach (getFallbackModelOrder($modelInfo['id']) as $candModel) {
        $groqPayload = [
            'model'       => $candModel['id'],
            'messages'    => $groqMessages,
            'stream'      => true,
            'temperature' => 0.28,
            'max_tokens'  => 1800,
        ];
        if (!empty($candModel['reasoning_effort'])) {
            $groqPayload['reasoning_effort'] = $candModel['reasoning_effort'];
        }
        $attemptRes = streamGroqSse($apiKey, $groqPayload);
        if ($attemptRes['ok']) {
            $streamRes = $attemptRes;
            $usedModelId = $candModel['id'];
            break;
        }
        $streamRes = $attemptRes;
        if ($attemptRes['content'] === '' && isGroqRateLimitError((string)$attemptRes['error'])) {
            continue;
        }
        break;
    }
    $latencyMs = (int)round((microtime(true) - $t0) * 1000);

    if (!$streamRes['ok']) {
        emitSseEvent([
            'type'  => 'error',
            'error' => $streamRes['error'] ?: 'Streaming response failed.',
        ]);
        exit;
    }

    $assistantText = $streamRes['content'];
    $doneNow = date('c');
    $citationsJson = json_encode($retrieved['citations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $schemaCompactJson = json_encode([
        'course_scope'           => $retrieved['schema_payload']['course_scope'],
        'total_docs_in_scope'    => $retrieved['schema_payload']['total_docs_in_scope'],
        'text_docs_in_scope'     => $retrieved['schema_payload']['text_docs_in_scope'],
        'retrieved_chunks_count' => $retrieved['schema_payload']['retrieved_chunks_count'],
        'evidence_chunks'        => $retrieved['schema_payload']['evidence_chunks'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $insStmt = $pdo->prepare("
        INSERT INTO messages (
            session_id, role, content, msg_type, course_filter,
            citations_json, retrieved_schema_json, model, latency_ms, created_at
        ) VALUES (?, 'assistant', ?, 'chat', ?, ?, ?, ?, ?, ?)
    ");
    $insStmt->execute([
        $sid,
        $assistantText,
        $retrieved['course_slug'],
        $citationsJson,
        $schemaCompactJson,
        $usedModelId,
        $latencyMs,
        $doneNow,
    ]);
    $msgId = (int)$pdo->lastInsertId();

    $pdo->prepare("UPDATE sessions SET updated_at = ?, last_mode = 'chat' WHERE id = ?")->execute([$doneNow, $sid]);

    emitSseEvent([
        'type'       => 'done',
        'message_id' => $msgId,
        'session_id' => $sid,
        'model'      => $usedModelId,
        'latency_ms' => $latencyMs,
        'sessions'   => listRecentSessions($pdo),
    ]);
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════
// QUICK 5-QUESTION QUIZ GENERATOR (`POST action=quiz`)
// ═══════════════════════════════════════════════════════════════════════════
if ($action === 'quiz') {
    $body = readJsonBody();
    $sessionId = trim((string)($body['session_id'] ?? ''));
    $courseFilter = trim((string)($body['course_filter'] ?? '__ALL__'));
    $topic = trim((string)($body['topic'] ?? ''));
    $pinnedDocIds = is_array($body['pinned_doc_ids'] ?? null) ? $body['pinned_doc_ids'] : [];
    $modelInfo = normalizeMReadModel($body['model'] ?? MREAD_DEFAULT_MODEL);

    $apiKey = loadMReadGroqKey();
    if ($apiKey === '') {
        sendJsonResponse(['ok' => false, 'error' => 'GROQ_API_KEY not found in environment or .env.'], 400);
    }

    $catalog = loadMReadCatalog(true);
    $querySeed = $topic !== ''
        ? $topic
        : 'core concepts definitions architecture algorithms methods principles formulas examples';
    $retrieved = retrieveGroundedContext($catalog, $courseFilter, $querySeed, $pinnedDocIds, 6, 2);

    if (empty($retrieved['schema_payload']['evidence_chunks'])) {
        sendJsonResponse([
            'ok'    => false,
            'error' => "No extractable text chunks found under '{$retrieved['course_label']}' (it may contain only images/videos). Pick another course or All Courses."
        ], 400);
    }

    $pdo = getMReadDB();
    $quizTitleHint = "5Q Quiz: {$retrieved['course_label']}" . ($topic !== '' ? " • {$topic}" : '');
    $session = createOrUpdateSession(
        $pdo,
        $sessionId ?: null,
        $retrieved['course_slug'],
        $retrieved['course_label'],
        $modelInfo['id'],
        $quizTitleHint
    );
    $sid = (string)$session['id'];

    $schemaJson = json_encode($retrieved['schema_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $focusNote = $topic !== '' ? "Focus especially on topic: \"{$topic}\"." : "Cover a balanced spread of core concepts across the available documents.";

    $examQuizRule = !empty($retrieved['exam_radar']['active'])
        ? "6. EXAM-RADAR PRIORITY: Use `course_exam_radar` (lecturer tips, Test 1/Test 2, and landed question sets) to steer questions toward real exam traps, calculations, definitions, and scenarios the lecturer is likely to test."
        : "6. Prioritize high-yield exam concepts and distinctions.";

    $quizSystem = implode("\n", [
        "You are Cannai Quiz Engine (mRead Edition). Generate an academic 5-question multiple-choice quiz strictly grounded in ILEARN_GROUNDED_JSON.",
        $focusNote,
        "RULES:",
        "1. Return VALID JSON ONLY matching this exact structure:",
        '{"quiz_title":"string","questions":[{"index":1,"question":"string","options":["opt A","opt B","opt C","opt D"],"correct_index":0,"explanation":"concise 1-2 sentence explanation citing why","source_doc_id":"doc id from evidence_chunks","source_title":"exact doc_title from evidence_chunks"}]}',
        "2. Generate EXACTLY 5 distinct questions (index 1..5). No duplicate questions.",
        "3. Each question must have EXACTLY 4 plausible options and correct_index 0..3.",
        "4. Vary correct_index across questions (do not always put answer at index 0).",
        "5. Every question MUST be directly answerable from the evidence_chunks or course_exam_radar below.",
        $examQuizRule,
        "",
        "ILEARN_GROUNDED_JSON:",
        $schemaJson,
    ]);

    $t0 = microtime(true);
    $res = ['ok' => false, 'error' => 'No models attempted'];
    $usedModelId = $modelInfo['id'];

    foreach (getFallbackModelOrder($modelInfo['id']) as $candModel) {
        $payload = [
            'model'           => $candModel['id'],
            'messages'        => [
                ['role' => 'system', 'content' => $quizSystem],
                ['role' => 'user', 'content' => "Build the 5-question grounded quiz for {$retrieved['course_label']} now."],
            ],
            'response_format' => ['type' => 'json_object'],
            'temperature'     => 0.25,
            'max_tokens'      => 2000,
        ];
        if (!empty($candModel['reasoning_effort'])) {
            $payload['reasoning_effort'] = $candModel['reasoning_effort'];
        }
        $attemptRes = callGroqSync($apiKey, $payload);
        if ($attemptRes['ok']) {
            $res = $attemptRes;
            $usedModelId = $candModel['id'];
            break;
        }
        $res = $attemptRes;
        if (isGroqRateLimitError((string)($attemptRes['error'] ?? ''))) {
            continue;
        }
        break;
    }
    $latencyMs = (int)round((microtime(true) - $t0) * 1000);

    if (!$res['ok']) {
        sendJsonResponse(['ok' => false, 'error' => $res['error'] ?: 'Quiz generation failed'], 502);
    }

    $rawJson = trim($res['content']);
    $rawJson = preg_replace('/^```(?:json)?\s*/i', '', $rawJson);
    $rawJson = preg_replace('/\s*```$/', '', $rawJson);
    $parsed = @json_decode($rawJson, true);
    if (!is_array($parsed) || empty($parsed['questions']) || !is_array($parsed['questions'])) {
        sendJsonResponse(['ok' => false, 'error' => 'Model returned invalid quiz JSON structure. Please retry.'], 502);
    }

    $cleanQuestions = [];
    foreach (array_slice($parsed['questions'], 0, 5) as $idx => $q) {
        $opts = array_values(array_map('strval', array_slice($q['options'] ?? [], 0, 4)));
        while (count($opts) < 4) {
            $opts[] = 'Option ' . (count($opts) + 1);
        }
        $ci = (int)($q['correct_index'] ?? 0);
        if ($ci < 0 || $ci > 3) $ci = 0;

        $srcDocId = (string)($q['source_doc_id'] ?? '');
        $srcTitle = (string)($q['source_title'] ?? '');
        if ($srcTitle === '' && !empty($retrieved['citations'])) {
            $srcDocId = $retrieved['citations'][0]['doc_id'];
            $srcTitle = $retrieved['citations'][0]['title'];
        }

        $cleanQuestions[] = [
            'index'         => $idx + 1,
            'question'      => trim((string)($q['question'] ?? 'Question ' . ($idx + 1))),
            'options'       => $opts,
            'correct_index' => $ci,
            'explanation'   => trim((string)($q['explanation'] ?? '')),
            'source_doc_id' => $srcDocId,
            'source_title'  => $srcTitle,
        ];
    }

    $quizTitle = trim((string)($parsed['quiz_title'] ?? $quizTitleHint)) ?: $quizTitleHint;
    $now = date('c');

    // Insert quiz attempt record first so quiz_json knows attempt_id
    $qStmt = $pdo->prepare("
        INSERT INTO quiz_attempts (
            session_id, message_id, course_filter, course_label, topic,
            questions_json, user_answers_json, score, total, submitted_at, created_at
        ) VALUES (?, 0, ?, ?, ?, ?, '[]', 0, ?, '', ?)
    ");
    $qStmt->execute([
        $sid,
        $retrieved['course_slug'],
        $retrieved['course_label'],
        $topic,
        json_encode($cleanQuestions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        count($cleanQuestions),
        $now,
    ]);
    $attemptId = (int)$pdo->lastInsertId();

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

    $citationsJson = json_encode($retrieved['citations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $quizJsonStr = json_encode($quizPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $schemaCompactJson = json_encode([
        'course_scope'           => $retrieved['schema_payload']['course_scope'],
        'retrieved_chunks_count' => $retrieved['schema_payload']['retrieved_chunks_count'],
        'evidence_chunks'        => $retrieved['schema_payload']['evidence_chunks'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // Record concise user action prompt + interactive quiz message
    $userLabel = $topic !== ''
        ? "Generate a 5-question quiz on **{$topic}** ({$retrieved['course_label']})"
        : "Generate a Quick 5-Question Quiz for **{$retrieved['course_label']}**";

    $pdo->prepare("
        INSERT INTO messages (session_id, role, content, msg_type, course_filter, model, created_at)
        VALUES (?, 'user', ?, 'chat', ?, ?, ?)
    ")->execute([$sid, $userLabel, $retrieved['course_slug'], $modelInfo['id'], $now]);

    $pdo->prepare("
        INSERT INTO messages (
            session_id, role, content, msg_type, course_filter,
            citations_json, quiz_json, retrieved_schema_json, model, latency_ms, created_at
        ) VALUES (?, 'assistant', ?, 'quiz', ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        $sid,
        $quizTitle,
        $retrieved['course_slug'],
        $citationsJson,
        $quizJsonStr,
        $schemaCompactJson,
        $usedModelId,
        $latencyMs,
        $now,
    ]);
    $msgId = (int)$pdo->lastInsertId();

    $pdo->prepare("UPDATE quiz_attempts SET message_id = ? WHERE id = ?")->execute([$msgId, $attemptId]);
    $pdo->prepare("UPDATE sessions SET updated_at = ?, last_mode = 'quiz' WHERE id = ?")->execute([$now, $sid]);

    sendJsonResponse([
        'ok'         => true,
        'session'    => $session,
        'message_id' => $msgId,
        'model'      => $usedModelId,
        'quiz'       => $quizPayload,
        'citations'  => $retrieved['citations'],
        'latency_ms' => $latencyMs,
        'sessions'   => listRecentSessions($pdo),
    ]);
}

// ═══════════════════════════════════════════════════════════════════════════
// SUBMIT & GRADE QUIZ ATTEMPT (`POST action=submit_quiz`)
// ═══════════════════════════════════════════════════════════════════════════
if ($action === 'submit_quiz') {
    $body = readJsonBody();
    $attemptId = (int)($body['attempt_id'] ?? 0);
    $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];

    if ($attemptId <= 0) {
        sendJsonResponse(['ok' => false, 'error' => 'Missing attempt_id'], 400);
    }

    $pdo = getMReadDB();
    $stmt = $pdo->prepare("SELECT * FROM quiz_attempts WHERE id = ? LIMIT 1");
    $stmt->execute([$attemptId]);
    $row = $stmt->fetch();
    if (!$row) {
        sendJsonResponse(['ok' => false, 'error' => 'Quiz attempt not found'], 404);
    }

    $questions = @json_decode($row['questions_json'], true) ?: [];
    $score = 0;
    $normalizedAnswers = [];
    foreach ($questions as $idx => $q) {
        $chosen = isset($answers[$idx]) && $answers[$idx] !== null ? (int)$answers[$idx] : -1;
        $normalizedAnswers[] = $chosen;
        if ($chosen === (int)($q['correct_index'] ?? -99)) {
            $score++;
        }
    }

    $now = date('c');
    $total = count($questions);
    $pdo->prepare("
        UPDATE quiz_attempts
        SET user_answers_json = ?, score = ?, total = ?, submitted_at = ?
        WHERE id = ?
    ")->execute([
        json_encode($normalizedAnswers),
        $score,
        $total,
        $now,
        $attemptId,
    ]);

    if ((int)$row['message_id'] > 0) {
        $mStmt = $pdo->prepare("SELECT quiz_json FROM messages WHERE id = ? LIMIT 1");
        $mStmt->execute([(int)$row['message_id']]);
        $curQuiz = @json_decode((string)$mStmt->fetchColumn(), true);
        if (is_array($curQuiz)) {
            $curQuiz['submitted'] = true;
            $curQuiz['user_answers'] = $normalizedAnswers;
            $curQuiz['score'] = $score;
            $curQuiz['total'] = $total;
            $pdo->prepare("UPDATE messages SET quiz_json = ? WHERE id = ?")->execute([
                json_encode($curQuiz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (int)$row['message_id'],
            ]);
        }
    }

    sendJsonResponse([
        'ok'           => true,
        'attempt_id'   => $attemptId,
        'score'        => $score,
        'total'        => $total,
        'user_answers' => $normalizedAnswers,
        'questions'    => $questions,
    ]);
}

// ═══════════════════════════════════════════════════════════════════════════
// BOOTSTRAP, COURSES, JSON SCHEMA INSPECTOR, SESSIONS & REINDEX
// ═══════════════════════════════════════════════════════════════════════════
$pdo = getMReadDB();

if ($action === 'bootstrap') {
    $catalog = loadMReadCatalog(true);
    $pulse = computeBridgePulse();
    $groqKey = loadMReadGroqKey();
    $needsReindex = !empty($catalog['bridge_signature']) && ($pulse['signature'] ?? '') !== $catalog['bridge_signature'];

    sendJsonResponse([
        'ok'               => true,
        'groq_configured'  => ($groqKey !== ''),
        'models'           => getMReadModels(),
        'default_model'    => MREAD_DEFAULT_MODEL,
        'needs_reindex'    => $needsReindex,
        'catalog_summary'  => [
            'generated_at'  => $catalog['generated_at'] ?? null,
            'total_docs'    => (int)($catalog['total_docs'] ?? 0),
            'text_docs'     => (int)($catalog['text_docs'] ?? 0),
            'total_chunks'  => (int)($catalog['total_chunks'] ?? 0),
            'total_courses' => (int)($catalog['total_courses'] ?? 0),
        ],
        'courses'          => $catalog['courses'] ?? [],
        'sessions'         => listRecentSessions($pdo),
    ]);
}

if ($action === 'course_docs') {
    $catalog = loadMReadCatalog(true);
    $courseFilter = trim((string)($_GET['course'] ?? '__ALL__'));
    $courseInfo = resolveCourseFilterSlug($catalog, $courseFilter);
    $docs = [];
    foreach (($catalog['docs'] ?? []) as $d) {
        if ($courseInfo === null || ($d['course_slug'] ?? '') === $courseInfo['slug']) {
            $docs[] = [
                'id'              => $d['id'],
                'title'           => $d['title'],
                'file_name'       => $d['file_name'],
                'course'          => $d['course'],
                'course_slug'     => $d['course_slug'],
                'source'          => $d['source'],
                'category'        => $d['category'],
                'extension'       => $d['extension'],
                'word_count'      => (int)($d['word_count'] ?? 0),
                'chunk_count'     => (int)($d['chunk_count'] ?? 0),
                'has_text'        => !empty($d['has_text']),
                'keywords'        => $d['keywords'] ?? [],
                'summary_snippet' => $d['summary_snippet'] ?? '',
                'ilearn_url'      => '/reader/?open=' . rawurlencode($d['id']),
            ];
        }
    }
    sendJsonResponse([
        'ok'           => true,
        'course_slug'  => $courseInfo ? $courseInfo['slug'] : '__ALL__',
        'course_label' => $courseInfo ? $courseInfo['course'] : 'All Courses',
        'course_meta'  => $courseInfo,
        'docs'         => array_slice($docs, 0, 250),
        'total_docs'   => count($docs),
    ]);
}

if ($action === 'course_json') {
    $catalog = loadMReadCatalog(true);
    $courseFilter = trim((string)($_GET['course'] ?? '__ALL__'));
    $courseInfo = resolveCourseFilterSlug($catalog, $courseFilter);
    if ($courseInfo === null) {
        sendJsonResponse([
            'ok'   => true,
            'file' => 'data/catalog.json',
            'json' => [
                'schema_version' => $catalog['schema_version'] ?? 1,
                'generated_at'   => $catalog['generated_at'] ?? null,
                'total_docs'     => $catalog['total_docs'] ?? 0,
                'text_docs'      => $catalog['text_docs'] ?? 0,
                'total_chunks'   => $catalog['total_chunks'] ?? 0,
                'total_courses'  => $catalog['total_courses'] ?? 0,
                'courses_sample' => array_slice($catalog['courses'] ?? [], 0, 20),
                'docs_sample'    => array_slice($catalog['docs'] ?? [], 0, 12),
            ],
        ]);
    }
    $cj = loadCourseJsonBySlug($courseInfo['slug']);
    if (!$cj) {
        sendJsonResponse(['ok' => false, 'error' => 'Course JSON not found'], 404);
    }
    $sampleChunks = [];
    foreach (array_slice($cj['chunks'] ?? [], 0, 8) as $ch) {
        $sampleChunks[] = [
            'chunk_id'      => $ch['chunk_id'],
            'doc_title'     => $ch['doc_title'],
            'section_index' => $ch['section_index'],
            'word_count'    => $ch['word_count'],
            'text_preview'  => mreadSubstr((string)$ch['text'], 320),
        ];
    }
    sendJsonResponse([
        'ok'   => true,
        'file' => 'data/courses/' . $courseInfo['slug'] . '.json',
        'json' => [
            'schema_version' => $cj['schema_version'] ?? 1,
            'generated_at'   => $cj['generated_at'] ?? null,
            'course'         => $cj['course'] ?? '',
            'slug'           => $cj['slug'] ?? '',
            'doc_count'      => $cj['doc_count'] ?? 0,
            'text_doc_count' => $cj['text_doc_count'] ?? 0,
            'chunk_count'    => $cj['chunk_count'] ?? 0,
            'total_words'    => $cj['total_words'] ?? 0,
            'top_keywords'   => $cj['top_keywords'] ?? [],
            'docs'           => array_map(fn($d) => array_diff_key($d, ['_cache_sig' => 1]), array_slice($cj['docs'] ?? [], 0, 30)),
            'chunks_sample'  => $sampleChunks,
        ],
    ]);
}

if ($action === 'sessions') {
    sendJsonResponse(['ok' => true, 'sessions' => listRecentSessions($pdo)]);
}

if ($action === 'session') {
    $sid = trim((string)($_GET['id'] ?? ''));
    if ($sid === '') sendJsonResponse(['ok' => false, 'error' => 'Missing session id'], 400);
    $res = fetchSessionWithMessages($pdo, $sid);
    if (!$res) sendJsonResponse(['ok' => false, 'error' => 'Session not found'], 404);
    sendJsonResponse(['ok' => true] + $res);
}

if ($action === 'new_session') {
    $body = readJsonBody();
    $catalog = loadMReadCatalog(false);
    $courseInfo = resolveCourseFilterSlug($catalog, (string)($body['course_filter'] ?? '__ALL__'));
    $modelInfo = normalizeMReadModel($body['model'] ?? MREAD_DEFAULT_MODEL);
    $sess = createOrUpdateSession(
        $pdo,
        null,
        $courseInfo ? (string)$courseInfo['slug'] : '__ALL__',
        $courseInfo ? (string)$courseInfo['course'] : 'All Courses',
        $modelInfo['id'],
        (string)($body['title'] ?? '')
    );
    sendJsonResponse(['ok' => true, 'session' => $sess, 'sessions' => listRecentSessions($pdo)]);
}

if ($action === 'update_session') {
    $body = readJsonBody();
    $sid = trim((string)($body['id'] ?? ''));
    if ($sid === '') sendJsonResponse(['ok' => false, 'error' => 'Missing id'], 400);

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
        $pdo->prepare("UPDATE sessions SET " . implode(', ', $fields) . " WHERE id = ?")->execute($vals);
    }
    sendJsonResponse(['ok' => true, 'sessions' => listRecentSessions($pdo)]);
}

if ($action === 'delete_session') {
    $body = readJsonBody();
    $sid = trim((string)($body['id'] ?? $_GET['id'] ?? ''));
    if ($sid === '') sendJsonResponse(['ok' => false, 'error' => 'Missing id'], 400);
    $pdo->prepare("DELETE FROM quiz_attempts WHERE session_id = ?")->execute([$sid]);
    $pdo->prepare("DELETE FROM messages WHERE session_id = ?")->execute([$sid]);
    $pdo->prepare("DELETE FROM sessions WHERE id = ?")->execute([$sid]);
    sendJsonResponse(['ok' => true, 'sessions' => listRecentSessions($pdo)]);
}

if ($action === 'pic_get') {
    $body = readJsonBody();
    $prompt = trim((string)($body['prompt'] ?? $_GET['prompt'] ?? ''));
    $courseFilter = trim((string)($body['course_filter'] ?? $_GET['course_filter'] ?? '__ALL__'));
    $mode = trim((string)($body['mode'] ?? $_GET['mode'] ?? 'auto'));
    $messageId = (int)($body['message_id'] ?? $_GET['message_id'] ?? 0);
    $citations = is_array($body['citations'] ?? null) ? $body['citations'] : [];

    if ($prompt === '' && $messageId > 0) {
        // Recover prompt from the preceding user message in the same session
        $mRow = $pdo->prepare("SELECT session_id, course_filter, citations_json FROM messages WHERE id = ? LIMIT 1");
        $mRow->execute([$messageId]);
        $mInfo = $mRow->fetch();
        if ($mInfo) {
            if ($courseFilter === '__ALL__' && !empty($mInfo['course_filter'])) {
                $courseFilter = (string)$mInfo['course_filter'];
            }
            if (empty($citations) && !empty($mInfo['citations_json'])) {
                $citations = @json_decode((string)$mInfo['citations_json'], true) ?: [];
            }
            $uRow = $pdo->prepare("SELECT content FROM messages WHERE session_id = ? AND role = 'user' AND id < ? ORDER BY id DESC LIMIT 1");
            $uRow->execute([(string)$mInfo['session_id'], $messageId]);
            $prompt = trim((string)$uRow->fetchColumn());
        }
    }

    if ($prompt === '') {
        sendJsonResponse(['ok' => true, 'skipped' => true, 'visual_query' => '', 'images' => []]);
    }

    $catalog = loadMReadCatalog(false);
    if (empty($citations)) {
        $ret = retrieveGroundedContext($catalog, $courseFilter, $prompt, [], 4, 1);
        $citations = $ret['citations'] ?? [];
    }

    $res = mreadPicGet($catalog, $prompt, $courseFilter, $citations, $mode, 2, '/mread/pic_serve.php');

    if ($messageId > 0 && !empty($res['images'])) {
        try {
            $pdo->prepare("UPDATE messages SET images_json = ? WHERE id = ?")->execute([
                json_encode($res['images'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $messageId,
            ]);
        } catch (Throwable $e) {}
    }

    sendJsonResponse([
        'ok'           => true,
        'skipped'      => !empty($res['skipped']),
        'visual_query' => (string)($res['visual_query'] ?? ''),
        'images'       => $res['images'] ?? [],
        'message_id'   => $messageId,
    ]);
}

if ($action === 'reindex') {
    $body = readJsonBody();
    $force = !empty($body['force']) || !empty($_GET['force']);
    $res = runMReadIndexer($force);
    if (empty($res['ok'])) {
        sendJsonResponse(['ok' => false, 'error' => $res['error'] ?? 'Reindex failed'], 500);
    }
    $catalog = loadMReadCatalog(false);
    sendJsonResponse([
        'ok'              => true,
        'index_result'    => $res,
        'catalog_summary' => [
            'generated_at'  => $catalog['generated_at'] ?? null,
            'total_docs'    => (int)($catalog['total_docs'] ?? 0),
            'text_docs'     => (int)($catalog['text_docs'] ?? 0),
            'total_chunks'  => (int)($catalog['total_chunks'] ?? 0),
            'total_courses' => (int)($catalog['total_courses'] ?? 0),
        ],
        'courses'         => $catalog['courses'] ?? [],
    ]);
}

sendJsonResponse(['ok' => false, 'error' => 'Unknown action: ' . $action], 400);
