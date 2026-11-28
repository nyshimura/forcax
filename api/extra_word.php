<?php
header('Content-Type: application/json');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/word_generator.php';

if (!isset($pdo)) {
    echo json_encode(['success' => false, 'error' => 'Database error']);
    exit;
}

$lang = preg_replace('/[^a-z]/', '', strtolower($_GET['lang'] ?? 'pt')) ?: 'pt';
$mode = (int)($_GET['mode'] ?? 1);
if (!in_array($mode, [1, 2, 4], true)) {
    $mode = max(1, min(4, $mode));
}

// Generate unique random extra words with real sanitized hints without consuming the daily pool
$words = generateDailyWords($pdo, $lang, $mode, false);

echo json_encode(['success' => true, 'words' => $words]);
?>
