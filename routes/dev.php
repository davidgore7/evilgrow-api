<?php

if ($method === 'POST' && $action === 'reset_dev_data') {
    if (!defined('DEV_MODE') || !DEV_MODE) {
        http_response_code(403);
        echo json_encode(['error' => 'Solo disponible en modo desarrollo']);
        exit;
    }
    $userId = authCheck();
    $stmt = getDb()->prepare('SELECT email FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if (($u['email'] ?? '') !== 'dev@dev.local') {
        http_response_code(403);
        echo json_encode(['error' => 'Solo disponible para la cuenta de desarrollo']);
        exit;
    }
    $seedFile = __DIR__ . '/../dev_seed.json';
    $seed = file_exists($seedFile) ? json_decode(file_get_contents($seedFile), true) : null;
    if (!$seed) {
        http_response_code(500);
        echo json_encode(['error' => 'dev_seed.json no encontrado']);
        exit;
    }
    saveClients($userId, $seed['clients'] ?? []);
    savePrefs($userId, $seed['prefs']    ?? []);
    savePosts($userId,   $seed['posts']  ?? []);
    echo json_encode(['ok' => true]);
    exit;
}
