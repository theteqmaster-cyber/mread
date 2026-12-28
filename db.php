<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'db.php') {
    require_once('/var/www/html/ci_guard.php');
}

/**
 * db.php — Cannai • mRead Knowledge Retrieval, Grounded JSON Schema Builder,
 * and Persistent Chat/Quiz SQLite Engine.
 */

require_once '/var/www/html/reader/bridge_core.php';

define('MREAD_DIR', __DIR__);
define('MREAD_DATA_DIR', MREAD_DIR . '/data');
define('MREAD_COURSES_DIR', MREAD_DATA_DIR . '/courses');
define('MREAD_CATALOG_FILE', MREAD_DATA_DIR . '/catalog.json');
define('MREAD_DB_FILE', MREAD_DATA_DIR . '/mread.db');
define('MREAD_INDEXER_PY', MREAD_DIR . '/indexer.py');

define('MREAD_DEFAULT_MODEL', 'qwen/qwen3.8-27b');

function getMReadModels(): array {
    return [
        [
            'id'               => 'qwen/qwen3.8-27b',
            'label'            => 'Qwen 3.8 27B • Fast Structured Study',
            'badge'            => '27B',
            'context_window'   => 131072,
            'reasoning_effort' => null,
        ],
        [
            'id'               => 'openai/gpt-oss-120b',
            'label'            => 'GPT-OSS 120B • Deep Reasoning',
            'badge'            => '120B',
            'context_window'   => 131072,
            'reasoning_effort' => 'low',
        ],
        [
            'id'               => 'openai/gpt-oss-20b',
            'label'            => 'GPT-OSS 20B • Instant Turbo',
            'badge'            => '20B',
            'context_window'   => 131072,
            'reasoning_effort' => 'low',
        ],
    ];
}

function normalizeMReadModel(?string $requested): array {
    $models = getMReadModels();
    foreach ($models as $m) {
        if ($m['id'] === $requested) {
            return $m;
        }
    }
    return $models[0];
}

/**
 * Load GROQ_API_KEY securely from environment or workspace .env files.
 */
function loadMReadGroqKey(): string {
    $envKey = trim((string)(getenv('GROQ_API_KEY') ?: ''));
    if ($envKey !== '') {
        return $envKey;
    }
    $candidates = [
        '/var/www/html/okum/.env',
        '/home/mphatic/.env',
        MREAD_DIR . '/.env',
    ];
    foreach ($candidates as $path) {
        if (!is_file($path) || !is_readable($path)) continue;
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
            [$k, $v] = explode('=', $line, 2);
            if (trim($k) === 'GROQ_API_KEY') {
                $val = trim(trim($v), "\"'");
                if ($val !== '') {
                    return $val;
                }
            }
        }
    }
    return '';
}

function mreadSubstr(string $text, int $maxLen): string {
    if ($maxLen <= 0 || $text === '') return '';
    if (function_exists('mb_substr')) {
        return (string)mb_substr($text, 0, $maxLen, 'UTF-8');
    }
    $slice = substr($text, 0, $maxLen * 4);
    if (preg_match('/^.{0,' . $maxLen . '}/us', $slice, $m)) {
        return $m[0];
    }
    return substr($text, 0, $maxLen);
}

function getMReadDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    if (!is_dir(MREAD_DATA_DIR)) {
        @mkdir(MREAD_DATA_DIR, 0777, true);
        @chmod(MREAD_DATA_DIR, 0777);
    }

    $isNew = !file_exists(MREAD_DB_FILE);
    $pdo = new PDO('sqlite:' . MREAD_DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sessions (
            id TEXT PRIMARY KEY,
            title TEXT NOT NULL,
            course_filter TEXT DEFAULT '__ALL__',
            course_label TEXT DEFAULT 'All Courses',
            model TEXT DEFAULT 'qwen/qwen3.8-27b',
            pinned INTEGER DEFAULT 0,
            last_mode TEXT DEFAULT 'chat',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id TEXT NOT NULL,
            role TEXT NOT NULL,
            content TEXT NOT NULL,
            msg_type TEXT DEFAULT 'chat',
            course_filter TEXT DEFAULT '__ALL__',
            citations_json TEXT DEFAULT '[]',
            images_json TEXT DEFAULT '[]',
            quiz_json TEXT DEFAULT '',
            retrieved_schema_json TEXT DEFAULT '',
            model TEXT DEFAULT '',
            latency_ms INTEGER DEFAULT 0,
            created_at TEXT NOT NULL
        )
    ");

    // Safe additive migration for existing mread.db files (preserves all chats & quizzes)
    try {
        $cols = $pdo->query("PRAGMA table_info(messages)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('images_json', $cols, true)) {
            $pdo->exec("ALTER TABLE messages ADD COLUMN images_json TEXT DEFAULT '[]'");
        }
    } catch (Throwable $e) {}

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS quiz_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id TEXT NOT NULL,
            message_id INTEGER DEFAULT 0,
            course_filter TEXT NOT NULL,
            course_label TEXT NOT NULL,
            topic TEXT DEFAULT '',
            questions_json TEXT NOT NULL,
            user_answers_json TEXT DEFAULT '[]',
            score INTEGER DEFAULT 0,
            total INTEGER DEFAULT 5,
            submitted_at TEXT DEFAULT '',
            created_at TEXT NOT NULL
        )
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mread_msg_session ON messages(session_id, id ASC)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mread_sess_updated ON sessions(pinned DESC, updated_at DESC)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mread_sess_course ON sessions(course_filter)");

    if ($isNew) {
        @chmod(MREAD_DB_FILE, 0666);
    }
    return $pdo;
}

function runMReadIndexer(bool $force = false): array {
    $cmd = '/usr/bin/python3 ' . escapeshellarg(MREAD_INDEXER_PY) . ($force ? ' --force' : '');
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Failed to start indexer process'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    if ($exit !== 0 || !$stdout) {
        return [
            'ok'    => false,
            'error' => trim($stderr ?: 'Indexer returned non-zero status ' . $exit)
        ];
    }
    $decoded = @json_decode($stdout, true);
    return is_array($decoded) ? $decoded : ['ok' => false, 'error' => 'Invalid JSON from indexer'];
}

function loadMReadCatalog(bool $autoBuildIfMissing = true): array {
    if (!is_file(MREAD_CATALOG_FILE) && $autoBuildIfMissing) {
        runMReadIndexer(false);
    }
    if (!is_file(MREAD_CATALOG_FILE)) {
        return [
            'schema_version'   => 1,
            'generated_at'     => null,
            'bridge_signature' => '',
            'total_docs'       => 0,
            'text_docs'        => 0,
            'total_chunks'     => 0,
            'total_courses'    => 0,
            'courses'          => [],
            'docs'             => [],
        ];
    }
    $raw = @file_get_contents(MREAD_CATALOG_FILE);
    $data = $raw ? @json_decode($raw, true) : null;
    return is_array($data) ? $data : [
        'total_docs'    => 0,
        'text_docs'     => 0,
        'total_chunks'  => 0,
        'total_courses' => 0,
        'courses'       => [],
        'docs'          => [],
    ];
}

function loadCourseJsonBySlug(string $slug): ?array {
    $safeSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
    if ($safeSlug === '') return null;
    $path = MREAD_COURSES_DIR . '/' . $safeSlug . '.json';
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    $data = $raw ? @json_decode($raw, true) : null;
    return is_array($data) ? $data : null;
}

function resolveCourseFilterSlug(array $catalog, string $courseFilter): ?array {
    $trimmed = trim($courseFilter);
    if ($trimmed === '' || $trimmed === '__ALL__' || strtolower($trimmed) === 'all') {
        return null;
    }
    $lower = strtolower($trimmed);
    $normCode = strtoupper(preg_replace('/\s+/', ' ', $trimmed));
    foreach (($catalog['courses'] ?? []) as $c) {
        if (
            strtolower((string)$c['slug']) === $lower ||
            strtolower((string)$c['course']) === $lower ||
            (!empty($c['course_code']) && strtoupper((string)$c['course_code']) === $normCode)
        ) {
            return $c;
        }
    }
    // Fallback: match via bridge_core canonical resolver (supports legacy course strings / underscored slugs)
    $resolved = resolveCanonicalCourse(str_replace('_', ' ', $trimmed));
    foreach (($catalog['courses'] ?? []) as $c) {
        if (($c['slug'] ?? '') === $resolved['course_key']) {
            return $c;
        }
    }
    return null;
}

function tokenizeMReadQuery(string $text): array {
    static $stops = [
        'the' => 1, 'and' => 1, 'for' => 1, 'that' => 1, 'this' => 1, 'with' => 1,
        'from' => 1, 'are' => 1, 'was' => 1, 'were' => 1, 'have' => 1, 'has' => 1,
        'what' => 1, 'when' => 1, 'where' => 1, 'which' => 1, 'who' => 1, 'how' => 1,
        'why' => 1, 'can' => 1, 'will' => 1, 'would' => 1, 'could' => 1, 'should' => 1,
        'into' => 1, 'about' => 1, 'explain' => 1, 'tell' => 1, 'give' => 1, 'make' => 1,
        'please' => 1, 'help' => 1, 'notes' => 1, 'docs' => 1, 'course' => 1, 'based' => 1,
        'using' => 1, 'quiz' => 1, 'questions' => 1, 'summarize' => 1, 'summary' => 1,
    ];
    preg_match_all('/[a-z0-9][a-z0-9_-]{1,32}/i', strtolower($text), $m);
    $terms = [];
    foreach (($m[0] ?? []) as $tok) {
        if (!isset($stops[$tok]) && strlen($tok) >= 2) {
            $terms[$tok] = true;
        }
    }
    return array_keys($terms);
}

/**
 * Retrieve structured, sanitized JSON context grounded in iLearn courses/docs for a prompt or quiz.
 */
function retrieveGroundedContext(
    array $catalog,
    string $courseFilter,
    string $query,
    array $pinnedDocIds = [],
    int $maxChunks = 8,
    int $maxPerDoc = 2
): array {
    $courseInfo = resolveCourseFilterSlug($catalog, $courseFilter);
    $isAllCourses = ($courseInfo === null);
    $courseSlug = $courseInfo ? (string)$courseInfo['slug'] : '__ALL__';
    $courseLabel = $courseInfo ? (string)$courseInfo['course'] : 'All Courses';

    $terms = tokenizeMReadQuery($query);
    $pinnedMap = array_flip(array_filter(array_map('strval', $pinnedDocIds)));

    $docsMeta = $catalog['docs'] ?? [];
    $scopeDocs = [];
    $docMetaById = [];
    foreach ($docsMeta as $d) {
        $docMetaById[$d['id']] = $d;
        if ($isAllCourses || ($d['course_slug'] ?? '') === $courseSlug) {
            $scopeDocs[] = $d;
        }
    }

    // Decide which course JSON files to inspect
    $courseJsons = [];
    if (!$isAllCourses) {
        $cj = loadCourseJsonBySlug($courseSlug);
        if ($cj) $courseJsons[] = $cj;
    } else {
        $slugScores = [];
        foreach ($pinnedMap as $pid => $_) {
            if (isset($docMetaById[$pid])) {
                $s = $docMetaById[$pid]['course_slug'];
                $slugScores[$s] = ($slugScores[$s] ?? 0) + 1000;
            }
        }
        foreach (($catalog['courses'] ?? []) as $c) {
            if ((int)($c['chunk_count'] ?? 0) <= 0) continue;
            $s = (string)$c['slug'];
            $score = $slugScores[$s] ?? 0;
            $haystack = strtolower($c['course'] . ' ' . implode(' ', $c['top_keywords'] ?? []));
            foreach ($terms as $t) {
                if (strpos($haystack, $t) !== false) {
                    $score += 25;
                }
            }
            // Also check doc titles & keywords in this course
            foreach ($docsMeta as $d) {
                if (($d['course_slug'] ?? '') !== $s || empty($d['has_text'])) continue;
                $dhay = strtolower(($d['title'] ?? '') . ' ' . implode(' ', $d['keywords'] ?? []));
                foreach ($terms as $t) {
                    if (strpos($dhay, $t) !== false) {
                        $score += 8;
                    }
                }
            }
            $slugScores[$s] = $score + min(5, (int)($c['text_doc_count'] ?? 0));
        }
        arsort($slugScores);
        $topSlugs = array_slice(array_keys($slugScores), 0, 5);
        foreach ($topSlugs as $ts) {
            $cj = loadCourseJsonBySlug($ts);
            if ($cj) $courseJsons[] = $cj;
        }
    }

    // Build scored candidate chunk list
    $scoredChunks = [];
    $queryLower = trim(strtolower($query));
    $cleanPhrase = strlen($queryLower) >= 6 ? $queryLower : '';
    $isExamQuery = (bool)preg_match('/\b(exam|test|test1|test2|inclass|tip|tips|bhuru|mahute|mguni|chilumani|past|paper|likely|marks?|revise|prepare|question|structure|urgent)\b/i', $queryLower);

    $courseExamRadar = null;
    if (!$isAllCourses && !empty($courseJsons[0]['exam_radar']) && is_array($courseJsons[0]['exam_radar'])) {
        $rawRadar = $courseJsons[0]['exam_radar'];
        $compactDocs = [];
        foreach (array_slice($rawRadar['exam_intel_docs'] ?? [], 0, 6) as $ed) {
            $compactDocs[] = [
                'doc_id'      => (string)($ed['doc_id'] ?? ''),
                'title'       => (string)($ed['title'] ?? ''),
                'intel_type'  => (string)($ed['intel_type'] ?? ''),
                'key_excerpt' => mreadSubstr((string)($ed['key_excerpt'] ?? ''), 480),
            ];
        }
        $courseExamRadar = [
            'active'           => !empty($rawRadar['active']),
            'intel_count'      => (int)($rawRadar['intel_count'] ?? count($compactDocs)),
            'focal_directives' => array_slice($rawRadar['focal_directives'] ?? [], 0, 6),
            'exam_intel_docs'  => $compactDocs,
        ];
    }

    foreach ($courseJsons as $cj) {
        $chunks = $cj['chunks'] ?? [];
        foreach ($chunks as $ch) {
            $docId = (string)($ch['doc_id'] ?? '');
            $doc = $docMetaById[$docId] ?? null;
            $titleLower = strtolower((string)($ch['doc_title'] ?? ''));
            $textLower = strtolower((string)($ch['text'] ?? ''));
            $kwStr = $doc ? strtolower(implode(' ', $doc['keywords'] ?? [])) : '';
            $isExamIntel = !empty($ch['is_exam_intel']) || !empty($doc['is_exam_intel']);
            $intelType = (string)($ch['exam_intel_type'] ?? ($doc['exam_intel_type'] ?? ''));

            $score = 0.0;
            if (isset($pinnedMap[$docId])) {
                $score += 200.0;
            }
            if ($cleanPhrase !== '' && strpos($textLower, $cleanPhrase) !== false) {
                $score += 35.0;
            }
            $matchedTerms = 0;
            foreach ($terms as $t) {
                $hitText = substr_count($textLower, $t);
                $hitTitle = strpos($titleLower, $t) !== false ? 1 : 0;
                $hitKw = strpos($kwStr, $t) !== false ? 1 : 0;
                if ($hitText > 0 || $hitTitle > 0 || $hitKw > 0) {
                    $matchedTerms++;
                    $score += min(4, $hitText) * 6.0 + ($hitTitle * 14.0) + ($hitKw * 7.0);
                }
            }
            if ($matchedTerms > 1) {
                $score += ($matchedTerms * $matchedTerms) * 1.8;
            }
            // Exam Intelligence Boost: prioritize lecturer tips, Test 1/2, and exam question banks
            if ($isExamIntel) {
                if ($matchedTerms > 0) {
                    $score = ($score * 1.35) + ($intelType === 'lecturer_tips' ? 14.0 : 9.0);
                } elseif ($isExamQuery) {
                    $score += ($intelType === 'lecturer_tips' ? 28.0 : ($intelType === 'past_test' ? 22.0 : 14.0));
                } else {
                    $score += ($intelType === 'lecturer_tips' ? 3.5 : 1.5);
                }
            }
            // Baseline substance & intro preference so generic prompts ("summarize this course") spread cleanly
            $wc = (int)($ch['word_count'] ?? 0);
            $sec = (int)($ch['section_index'] ?? 0);
            if ($wc >= 40) $score += 1.5;
            if ($sec <= 2) $score += 1.0;

            $ch['_score'] = $score;
            $scoredChunks[] = $ch;
        }
    }

    usort($scoredChunks, function ($a, $b) {
        if ($b['_score'] !== $a['_score']) {
            return $b['_score'] <=> $a['_score'];
        }
        return ($a['section_index'] ?? 0) <=> ($b['section_index'] ?? 0);
    });

    // Enforce per-doc diversity and compact character budget (~9,000 chars) to fit Groq TPM limits cleanly
    $selected = [];
    $perDocCount = [];
    $charBudget = 9000;
    $usedChars = 0;
    $effectiveMaxPerDoc = !empty($pinnedMap) && count($pinnedMap) <= 2 ? max(3, $maxPerDoc) : $maxPerDoc;

    foreach ($scoredChunks as $ch) {
        if (count($selected) >= $maxChunks) break;
        $docId = (string)$ch['doc_id'];
        $cnt = $perDocCount[$docId] ?? 0;
        if ($cnt >= $effectiveMaxPerDoc) continue;
        $txt = (string)($ch['text'] ?? '');
        if ($txt === '') continue;
        if ($usedChars + strlen($txt) > $charBudget && count($selected) >= 3) {
            continue;
        }
        $perDocCount[$docId] = $cnt + 1;
        $usedChars += strlen($txt);
        $selected[] = $ch;
    }

    // Build structured citations + JSON context schema for Groq
    $evidenceChunks = [];
    $citationsByDoc = [];
    foreach ($selected as $idx => $ch) {
        $refNum = $idx + 1;
        $docId = (string)$ch['doc_id'];
        $doc = $docMetaById[$docId] ?? [];
        $evidenceChunks[] = [
            'ref'           => $refNum,
            'doc_id'        => $docId,
            'doc_title'     => (string)$ch['doc_title'],
            'course'        => (string)$ch['course'],
            'source'        => (string)$ch['source'],
            'section_index' => (int)$ch['section_index'],
            'relevance'     => round((float)$ch['_score'], 1),
            'excerpt'       => (string)$ch['text'],
        ];
        if (!isset($citationsByDoc[$docId])) {
            $citationsByDoc[$docId] = [
                'doc_id'     => $docId,
                'title'      => (string)($doc['title'] ?? $ch['doc_title']),
                'file_name'  => (string)($doc['file_name'] ?? ''),
                'course'     => (string)($doc['course'] ?? $ch['course']),
                'source'     => (string)($doc['source'] ?? $ch['source']),
                'category'   => (string)($doc['category'] ?? ''),
                'extension'  => (string)($doc['extension'] ?? ''),
                'snippet'    => mreadSubstr((string)$ch['text'], 220),
                'ilearn_url' => '/reader/?open=' . rawurlencode($docId),
                'chunks_used'=> 1,
            ];
        } else {
            $citationsByDoc[$docId]['chunks_used']++;
        }
    }

    $availSample = [];
    $textDocCount = 0;
    foreach ($scopeDocs as $sd) {
        if (!empty($sd['has_text'])) {
            $textDocCount++;
        }
        if (count($availSample) < 12) {
            $availSample[] = [
                'doc_id'   => $sd['id'],
                'title'    => $sd['title'],
                'category' => $sd['category'],
                'ext'      => $sd['extension'],
                'keywords' => array_slice($sd['keywords'] ?? [], 0, 4),
            ];
        }
    }

    $schemaPayload = [
        'schema_version'          => 'mread.grounded.v2',
        'course_scope'            => $courseLabel,
        'course_slug'             => $courseSlug,
        'total_docs_in_scope'     => count($scopeDocs),
        'text_docs_in_scope'      => $textDocCount,
        'course_exam_radar'       => $courseExamRadar,
        'available_docs_overview' => $availSample,
        'retrieved_chunks_count'  => count($evidenceChunks),
        'evidence_chunks'         => $evidenceChunks,
    ];

    return [
        'course_slug'    => $courseSlug,
        'course_label'   => $courseLabel,
        'exam_radar'     => $courseExamRadar,
        'schema_payload' => $schemaPayload,
        'citations'      => array_values($citationsByDoc),
    ];
}
