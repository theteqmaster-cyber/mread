<?php
/**
 * bridge_manifest.php — CLI-only bridge exporter reading live iLearn Unified Library
 * (NoTak StudyVault + Zwanane) into structured JSON for indexer.py.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once '/var/www/html/reader/bridge_core.php';

$items = loadUnifiedLibrary();
$pulse = computeBridgePulse();

foreach ($items as &$item) {
    $id = (string)($item['id'] ?? '');
    unset($item['search_extra']);
    // Inline text for Zwanane, Okum & gnresearch virtual live dossiers
    if (preg_match('/^(znote|zlec|zfocus|ztask|oknote|gnproj):/', $id)) {
        $resolved = resolveUnifiedItem($id, (string)($item['source'] ?? ''));
        if ($resolved && ($resolved['type'] ?? '') === 'virtual_md') {
            $item['virtual_content'] = (string)($resolved['content'] ?? '');
            $item['path'] = '';
        }
    }
}
unset($item);

echo json_encode([
    'ok'    => true,
    'pulse' => $pulse,
    'count' => count($items),
    'items' => $items,
], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

