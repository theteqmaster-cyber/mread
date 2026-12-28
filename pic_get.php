<?php
/**
 * pic_get.php — Strictly Internal Visual Engine for Cannai • mRead.
 *
 * Returns up to 2 crisp, locally cached visual references sourced ONLY from our own systems
 * (zero web image scraping — Wikipedia / Openverse / Google CSE image fetching disabled):
 *
 *   Tier 0 : NServer / StudyVault Media Bucket (`/home/mphatic/StudyVault/mread_media/Images/`
 *            + `media_bucket.db` metadata/tags/votes) — instant offline-first lookup!
 *   Tier 1A: Existing iLearn Bridge images across NoTak StudyVault, Zwanane, Okum & gnresearch
 *            (generic timestamped screenshots filtered out).
 *   Tier 1B: Smart Lecturer PDF Slide rendered via `pdftoppm` — skips assignment/exam cover
 *            sheets and requires real diagram/topic relevance before returning a slide.
 *
 * If no genuinely relevant internal visual exists yet, returns `images: []` cleanly rather
 * than showing irrelevant web screenshots or blank assignment covers.
 *
 * All served images are validated & cached under `/var/www/html/mread/data/pic_cache/`
 * and served via `/mread/pic_serve.php?f=...` with ZERO UI changes to mRead or NServer.
 */

require_once __DIR__ . '/db.php';
if (is_file('/var/www/html/nserver/bucket_lib.php')) {
    require_once '/var/www/html/nserver/bucket_lib.php';
}

define('MREAD_PIC_CACHE_DIR', MREAD_DATA_DIR . '/pic_cache');

function mreadEnsurePicCacheDir(): string {
    if (!is_dir(MREAD_PIC_CACHE_DIR)) {
        @mkdir(MREAD_PIC_CACHE_DIR, 0777, true);
        @chmod(MREAD_PIC_CACHE_DIR, 0777);
    }
    return MREAD_PIC_CACHE_DIR;
}

/**
 * Decide whether a prompt warrants automatic visual cards in `auto` mode.
 */
function mreadShouldAutoFetchPics(string $prompt, string $mode = 'auto'): bool {
    $m = strtolower(trim($mode));
    if ($m === 'off' || $m === 'none' || $m === '0') return false;
    if ($m === 'always' || $m === 'on' || $m === 'force' || $m === '1') return true;

    $clean = trim((string)preg_replace('/\s+/', ' ', strtolower($prompt)));
    if (strlen($clean) < 4) return false;

    $trivial = [
        'hi', 'hey', 'hello', 'yo', 'sup', 'hie', 'ok', 'okay', 'thanks',
        'thank you', 'thx', 'cool', 'nice', 'great', 'yes', 'no', 'bye',
        'good morning', 'good afternoon', 'good evening', 'how are you',
        'continue', 'go on', 'next', 'more', 'got it', 'understood',
    ];
    if (in_array($clean, $trivial, true)) return false;

    $terms = tokenizeMReadQuery($prompt);
    return count($terms) >= 1;
}

/**
 * Clean a conversational study prompt into a crisp visual search phrase.
 */
function mreadBuildVisualQuery(string $prompt, string $courseLabel = ''): string {
    $q = trim($prompt);
    $q = (string)preg_replace('/[`*#\[\](){}"\']+/', ' ', $q);
    $q = (string)preg_replace(
        '/^(?:can you |could you |please |hey cannai |cannai )?(?:explain|what is|what are|how does|how do|how to|describe|define|show me|give me|tell me about|summarize|compare|illustrate|diagram of|picture of|image of|pic of|notes on|help me understand)\b\s*/i',
        '',
        $q
    );
    $q = (string)preg_replace('/\b(?:in my notes|from my notes|based on my docs|for the exam|in simple terms|step by step|please)\b/i', ' ', $q);
    $q = trim((string)preg_replace('/\s+/', ' ', $q));
    $q = trim($q, " \t\n\r\0\x0B?!.,;:");

    $words = preg_split('/\s+/', $q) ?: [];
    if (count($words) > 7) {
        $words = array_slice($words, 0, 7);
    }
    $clean = trim(implode(' ', $words));
    if ($clean === '') {
        $clean = implode(' ', array_slice(tokenizeMReadQuery($prompt), 0, 5));
    }

    if ($clean !== '' && str_word_count($clean) === 1 && $courseLabel !== '' && $courseLabel !== 'All Courses') {
        $domainHint = trim((string)preg_replace('/^[A-Z]{2,5}\s*\d{3,5}\s*[—\-:]*\s*/i', '', $courseLabel));
        $domainWords = array_slice(preg_split('/\s+/', $domainHint) ?: [], 0, 2);
        if (!empty($domainWords)) {
            $clean .= ' ' . implode(' ', $domainWords);
        }
    }

    return $clean;
}

function mreadDetectImageExtFromBytes(string $bytes): ?string {
    if (strlen($bytes) < 512) return null;
    $head = substr($bytes, 0, 16);
    if (substr($head, 0, 8) === "\x89PNG\r\n\x1a\n") return 'png';
    if (substr($head, 0, 3) === "\xFF\xD8\xFF") return 'jpg';
    if (substr($head, 0, 4) === 'GIF8') return 'gif';
    if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') return 'webp';
    return null;
}

/**
 * Copy/cache an internal local image file (PNG/JPG/WEBP/GIF) into data/pic_cache/.
 */
function mreadCacheLocalImageFile(string $srcPath, string $docId): ?string {
    if (!is_file($srcPath) || !is_readable($srcPath)) return null;
    $size = @filesize($srcPath);
    if (!$size || $size < 1024 || $size > 20 * 1024 * 1024) return null;

    $cacheDir = mreadEnsurePicCacheDir();
    $sig = substr(sha1($docId . '|' . $srcPath . '|' . @filemtime($srcPath)), 0, 20);
    foreach (['jpg', 'png', 'webp', 'gif'] as $e) {
        $cand = $cacheDir . '/int_' . $sig . '.' . $e;
        if (is_file($cand) && filesize($cand) > 1000) {
            return basename($cand);
        }
    }

    $head = (string)@file_get_contents($srcPath, false, null, 0, 1024);
    $ext = mreadDetectImageExtFromBytes($head);
    if ($ext === null) {
        $rawExt = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION));
        $ext = ($rawExt === 'jpeg') ? 'jpg' : (in_array($rawExt, ['png', 'jpg', 'webp', 'gif'], true) ? $rawExt : 'jpg');
    }

    $fileName = 'int_' . $sig . '.' . $ext;
    $dest = $cacheDir . '/' . $fileName;
    if (@copy($srcPath, $dest)) {
        @chmod($dest, 0666);
        return $fileName;
    }
    return null;
}

/**
 * Filter out non-visual generic timestamp filenames (e.g., "20261214_153120.jpg", "Screenshot from...").
 */
function mreadIsGenericImageFilename(string $fileName): bool {
    $low = strtolower(pathinfo($fileName, PATHINFO_FILENAME));
    if (preg_match('/^(screenshot|img|dsc|pxl|vid|photo|image|capture|whatsapp)[_\-\s]*\d/', $low)) {
        return true;
    }
    if (preg_match('/^\d{8}[_\-]\d{6}/', $low)) {
        return true;
    }
    return false;
}

/**
 * Detect assignment/exam instruction sheets that make poor study diagrams.
 */
function mreadIsAssignmentOrCoverPage(string $title, string $pageText, int $pNum, int $totalPages): bool {
    $tLow = strtolower($title);
    if (preg_match('/\b(assignment|theory assignment|practical assignment|coursework|exam paper|past paper|test paper|cover sheet|marking guide|rubric|course outline|syllabus)\b/i', $tLow)) {
        return true;
    }

    $pLow = strtolower($pageText);
    $assignSignals = 0;
    foreach ([
        'instructions', 'due date', 'submission', 'answer all questions',
        'question 1', 'total marks', 'ai-based plagiarism', 'plagiarism',
        'include references', 'faculty of applied sciences',
    ] as $marker) {
        if (strpos($pLow, $marker) !== false) $assignSignals++;
    }
    if ($assignSignals >= 2) {
        return true;
    }
    // Reject bare title/cover page 1 when inner content exists (even on 2-page PDFs!)
    if ($pNum === 1 && $totalPages >= 2 && strlen(trim($pLow)) < 380) {
        return true;
    }
    return false;
}

/**
 * Tier 0: NServer / StudyVault Media Bucket (`StudyVault/mread_media/Images/`).
 */
function mreadFetchBucketPics(
    string $courseLabel,
    array $queryTerms,
    int $maxItems = 2,
    string $serveBaseUrl = '/mread/pic_serve.php'
): array {
    if (!function_exists('nserverBucketSearch') || empty($queryTerms)) {
        return [];
    }

    $hits = nserverBucketSearch($queryTerms, $courseLabel, $maxItems);
    $results = [];
    foreach ($hits as $row) {
        $absPath = (string)($row['abs_path'] ?? '');
        $assetId = (string)($row['id'] ?? '');
        if ($absPath === '' || $assetId === '') continue;

        $cached = mreadCacheLocalImageFile($absPath, $assetId);
        if (!$cached) continue;

        $courseCode = trim((string)($row['course_code'] ?? ''));
        $results[] = [
            'id'          => 'pic_' . substr(sha1($cached), 0, 12),
            'url'         => $serveBaseUrl . '?f=' . rawurlencode($cached),
            'cache_file'  => $cached,
            'asset_id'    => $assetId,
            'title'       => (string)($row['title'] ?? 'Study Visual'),
            'caption'     => 'NServer Bucket' . ($courseCode !== '' ? " • {$courseCode}" : ''),
            'source_type' => 'nserver_bucket',
            'badge'       => 'NServer Bucket',
            'open_url'    => '/nserver/bucket_api.php?action=get_asset&id=' . rawurlencode($assetId),
        ];
    }
    return $results;
}

/**
 * Find the most relevant diagram/visual page of a cited PDF and render it via `pdftoppm`.
 * Strictly skips assignment sheets, instruction covers, and low-relevance pages.
 */
function mreadRenderBestPdfSlide(string $pdfPath, string $docId, string $docTitle, array $queryTerms): ?array {
    if (!is_file($pdfPath) || !is_readable($pdfPath)) return null;
    if (!is_executable('/usr/bin/pdftoppm') || !is_executable('/usr/bin/pdftotext')) return null;

    // Early reject if filename/title is clearly an assignment or exam paper
    if (mreadIsAssignmentOrCoverPage($docTitle, '', 1, 1)) {
        return null;
    }

    $cmd = ['/usr/bin/pdftotext', '-l', '60', '-enc', 'UTF-8', $pdfPath, '-'];
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return null;
    fclose($pipes[0]);
    $txt = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    if (!is_string($txt) || trim($txt) === '') return null;

    $pages = explode("\f", $txt);
    while (!empty($pages) && trim((string)end($pages)) === '') {
        array_pop($pages);
    }
    $totalPages = max(1, count($pages));

    $bestPage = 0;
    $bestScore = 0.0;

    foreach ($pages as $idx => $pageText) {
        $pNum = $idx + 1;
        $low = strtolower($pageText);
        $len = strlen(trim($low));
        if ($len < 25) continue;
        if (mreadIsAssignmentOrCoverPage($docTitle, $pageText, $pNum, $totalPages)) continue;

        $score = 0.0;
        $distinctHits = 0;
        foreach ($queryTerms as $t) {
            $cnt = substr_count($low, $t);
            if ($cnt > 0) {
                $distinctHits++;
                $score += min(4, $cnt) * 5.0;
            }
        }
        if ($distinctHits === 0) continue;

        if ($distinctHits > 1) {
            $score += $distinctHits * $distinctHits * 2.5;
        }
        $hasVisualCue = (bool)preg_match(
            '/\b(figure|fig\.|diagram|architecture|flowchart|tree|graph|uml|er\s*diagram|workflow|lifecycle|stack|pipeline|block|widget\s*tree|sequence|topology|schema|table)\b/i',
            $low
        );
        if ($hasVisualCue) {
            $score += 10.0;
        }
        if ($pNum === 1 && $totalPages >= 2) {
            $score -= 6.0;
        }
        if ($len >= 40 && $len <= 1100) {
            $score += 2.5;
        }

        // Strict relevance gate: require either a visual cue + term hit OR >=2 distinct term hits
        if (!$hasVisualCue && $distinctHits < 2) {
            continue;
        }

        if ($score > $bestScore) {
            $bestScore = $score;
            $bestPage = $pNum;
        }
    }

    if ($bestPage <= 0 || $bestScore < 14.0) {
        return null;
    }

    $cacheDir = mreadEnsurePicCacheDir();
    $sig = substr(sha1($docId . '|' . $pdfPath . '|' . @filemtime($pdfPath) . '|p' . $bestPage), 0, 20);
    $fileName = 'pdf_' . $sig . '_p' . $bestPage . '.png';
    $destPng = $cacheDir . '/' . $fileName;

    if (!is_file($destPng) || filesize($destPng) < 2000) {
        $prefix = $cacheDir . '/pdf_' . $sig . '_p' . $bestPage;
        $cmd = [
            '/usr/bin/pdftoppm', '-png', '-r', '125',
            '-f', (string)$bestPage, '-l', (string)$bestPage,
            '-singlefile', $pdfPath, $prefix,
        ];
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return null;
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        if (!is_file($destPng) || filesize($destPng) < 2000) {
            return null;
        }
        @chmod($destPng, 0666);
    }

    return [
        'cache_file'  => $fileName,
        'page'        => $bestPage,
        'total_pages' => $totalPages,
    ];
}

/**
 * Tier 1: Internal iLearn Bridge images + smart cited course PDF slides.
 */
function mreadFetchInternalPics(
    array $catalog,
    string $courseSlug,
    array $queryTerms,
    array $citations,
    int $maxInternal = 2,
    string $serveBaseUrl = '/mread/pic_serve.php'
): array {
    $results = [];
    $usedDocIds = [];

    // 1A. Direct iLearn Bridge image documents matching the query strongly
    $imageExts = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
    $imgCandidates = [];
    foreach (($catalog['docs'] ?? []) as $d) {
        $ext = strtolower((string)($d['extension'] ?? ''));
        if (!in_array($ext, $imageExts, true)) continue;

        $fname = (string)($d['file_name'] ?? '');
        $title = (string)($d['title'] ?? '');
        if (mreadIsGenericImageFilename($fname) && strlen(trim($title)) < 12) continue;

        $inCourse = ($courseSlug === '__ALL__' || ($d['course_slug'] ?? '') === $courseSlug);
        $hay = strtolower($title . ' ' . $fname . ' ' . implode(' ', $d['keywords'] ?? []));
        $score = 0;
        $hits = 0;
        foreach ($queryTerms as $t) {
            if (strpos($hay, $t) !== false) {
                $hits++;
                $score += 12;
            }
        }
        if ($hits === 0) continue;
        if ($inCourse) $score += 10;
        $imgCandidates[] = ['score' => $score, 'hits' => $hits, 'doc' => $d];
    }
    usort($imgCandidates, fn($a, $b) => $b['score'] <=> $a['score']);

    foreach (array_slice($imgCandidates, 0, 5) as $cand) {
        if (count($results) >= $maxInternal) break;
        if ($cand['score'] < 22) break;
        $d = $cand['doc'];
        $resolved = resolveUnifiedItem((string)$d['id'], (string)($d['source'] ?? ''));
        if (!$resolved || empty($resolved['path'])) continue;
        $cached = mreadCacheLocalImageFile((string)$resolved['path'], (string)$d['id']);
        if (!$cached) continue;

        $usedDocIds[(string)$d['id']] = true;
        $results[] = [
            'id'          => 'pic_' . substr(sha1($cached), 0, 12),
            'url'         => $serveBaseUrl . '?f=' . rawurlencode($cached),
            'cache_file'  => $cached,
            'title'       => (string)($d['title'] ?? 'Course Image'),
            'caption'     => 'iLearn Bridge • ' . (string)($d['course'] ?? 'Vault'),
            'source_type' => 'ilearn_image',
            'badge'       => 'iLearn Image',
            'open_url'    => '/reader/?open=' . rawurlencode((string)$d['id']),
            'doc_id'      => (string)$d['id'],
        ];
    }

    // 1B. Render the best matching diagram/visual slide from cited lecture PDFs
    if (count($results) < $maxInternal && !empty($citations)) {
        foreach ($citations as $c) {
            if (count($results) >= $maxInternal) break;
            $docId = (string)($c['doc_id'] ?? '');
            if ($docId === '' || isset($usedDocIds[$docId])) continue;
            $ext = strtolower((string)($c['extension'] ?? ''));
            if ($ext !== 'pdf') continue;

            $resolved = resolveUnifiedItem($docId, (string)($c['source'] ?? ''));
            if (!$resolved || empty($resolved['path'])) continue;

            $title = (string)($c['title'] ?? 'Course Slide');
            $slide = mreadRenderBestPdfSlide((string)$resolved['path'], $docId, $title, $queryTerms);
            if (!$slide) continue;

            $usedDocIds[$docId] = true;
            $pNum = (int)$slide['page'];
            $pTot = (int)$slide['total_pages'];
            $results[] = [
                'id'          => 'pic_' . substr(sha1($slide['cache_file']), 0, 12),
                'url'         => $serveBaseUrl . '?f=' . rawurlencode($slide['cache_file']),
                'cache_file'  => $slide['cache_file'],
                'title'       => $title,
                'caption'     => "Slide p.{$pNum}" . ($pTot > 1 ? "/{$pTot}" : '') . " • {$title}",
                'source_type' => 'pdf_slide',
                'badge'       => "Course Slide p.{$pNum}",
                'open_url'    => '/reader/?open=' . rawurlencode($docId),
                'doc_id'      => $docId,
            ];
        }
    }

    return $results;
}

/**
 * Main Strictly-Internal Pic Get entry point (Zero Web Image Scraping).
 * Order: Tier 0 NServer StudyVault Media Bucket -> Tier 1 iLearn Bridge Images & Smart Slides.
 */
function mreadPicGet(
    array $catalog,
    string $prompt,
    string $courseFilter = '__ALL__',
    array $citations = [],
    string $mode = 'auto',
    int $limit = 2,
    string $serveBaseUrl = '/mread/pic_serve.php'
): array {
    $limit = max(1, min(4, $limit));
    if (!mreadShouldAutoFetchPics($prompt, $mode)) {
        return [
            'ok'           => true,
            'skipped'      => true,
            'visual_query' => '',
            'source_mode'  => 'internal_only',
            'images'       => [],
        ];
    }

    $courseInfo = resolveCourseFilterSlug($catalog, $courseFilter);
    $courseSlug = $courseInfo ? (string)$courseInfo['slug'] : '__ALL__';
    $courseLabel = $courseInfo ? (string)$courseInfo['course'] : 'All Courses';

    $queryTerms = tokenizeMReadQuery($prompt);
    $visualQuery = mreadBuildVisualQuery($prompt, $courseLabel);

    $images = [];
    $haveFiles = [];

    // Tier 0: NServer / StudyVault Media Bucket (user's curated drop-in database!)
    $bucketPics = mreadFetchBucketPics($courseLabel, $queryTerms, $limit, $serveBaseUrl);
    foreach ($bucketPics as $bp) {
        if (count($images) >= $limit) break;
        $cf = (string)($bp['cache_file'] ?? '');
        if ($cf !== '' && isset($haveFiles[$cf])) continue;
        $images[] = $bp;
        if ($cf !== '') $haveFiles[$cf] = true;
    }

    // Tier 1: Existing iLearn Bridge images & smart lecture PDF slides (NO web fallback!)
    if (count($images) < $limit) {
        $internalPics = mreadFetchInternalPics($catalog, $courseSlug, $queryTerms, $citations, $limit, $serveBaseUrl);
        foreach ($internalPics as $ip) {
            if (count($images) >= $limit) break;
            $cf = (string)($ip['cache_file'] ?? '');
            if ($cf !== '' && isset($haveFiles[$cf])) continue;
            $images[] = $ip;
            if ($cf !== '') $haveFiles[$cf] = true;
        }
    }

    return [
        'ok'           => true,
        'skipped'      => false,
        'visual_query' => $visualQuery,
        'source_mode'  => 'internal_only',
        'images'       => array_slice($images, 0, $limit),
    ];
}
