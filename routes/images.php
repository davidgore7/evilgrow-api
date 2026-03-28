<?php

// ── Servir imagen ─────────────────────────────────────────
if ($method === 'GET' && $action === 'image') {
    $token   = $_GET['token'] ?? bearerToken();
    $imageId = $_GET['id']    ?? '';
    $stmt    = getDb()->prepare('SELECT user_id FROM tokens WHERE token = ? AND expires_at > ?');
    $stmt->execute([$token, time()]);
    $tRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tRow) { http_response_code(401); exit; }
    $imgStmt = getDb()->prepare('SELECT user_id, mime FROM images WHERE id = ?');
    $imgStmt->execute([$imageId]);
    $img = $imgStmt->fetch(PDO::FETCH_ASSOC);
    if (!$img || $img['user_id'] !== $tRow['user_id']) { http_response_code(404); exit; }
    $ext      = $img['mime'] === 'image/jpeg' ? 'jpg' : explode('/', $img['mime'])[1];
    // Servir thumbnail si se solicita y existe
    if (!empty($_GET['thumb'])) {
        $thumbPath = STORAGE_DIR . '/' . $tRow['user_id'] . '/' . $imageId . '_thumb.jpg';
        if (file_exists($thumbPath)) {
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, max-age=2592000');
            header('X-Content-Type-Options: nosniff');
            readfile($thumbPath);
            exit;
        }
    }
    $filePath = STORAGE_DIR . '/' . $tRow['user_id'] . '/' . $imageId . '.' . $ext;
    if (!file_exists($filePath)) { http_response_code(404); exit; }
    header('Content-Type: ' . $img['mime']);
    header('Cache-Control: private, max-age=2592000');
    header('X-Content-Type-Options: nosniff');
    readfile($filePath);
    exit;
}

// ── Subir imagen ──────────────────────────────────────────
if ($method === 'POST' && $action === 'upload_image') {
    $userId    = authCheck();
    if (!planAllows($userId, 'imagenes')) planDeny('imagenes');
    $sessionId = (string)($body['sessionId'] ?? '');
    $tipo      = $body['tipo']    ?? 'Referencia';
    $nombre    = $body['nombre']  ?? 'imagen.jpg';
    $dataUrl   = $body['dataUrl'] ?? '';
    $limitesPorPlan = ['free' => 1, 'pro' => 5, 'master' => 5];
    $plan   = getUserPlan($userId);
    $limite = $limitesPorPlan[$plan] ?? 1;
    $stmt   = getDb()->prepare('SELECT COUNT(*) FROM images WHERE user_id=? AND session_id=? AND tipo=?');
    $stmt->execute([$userId, $sessionId, $tipo]);
    if ((int)$stmt->fetchColumn() >= $limite) {
        http_response_code(403);
        echo json_encode(['error' => "Límite de {$limite} imagen(es) de tipo '{$tipo}' alcanzado para el plan {$plan}"]);
        exit;
    }
    if (!$sessionId || !$dataUrl) {
        http_response_code(400);
        echo json_encode(['error' => 'sessionId y dataUrl requeridos']);
        exit;
    }
    if (!preg_match('/^data:image\/(jpeg|png|gif|webp);base64,(.+)$/s', $dataUrl, $matches)) {
        http_response_code(400);
        echo json_encode(['error' => 'Formato de imagen inválido']);
        exit;
    }
    $mime = 'image/' . $matches[1];
    $ext  = $matches[1] === 'jpeg' ? 'jpg' : $matches[1];
    $raw  = base64_decode($matches[2]);
    if ($raw === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Base64 inválido']);
        exit;
    }
    // Verificar límite de almacenamiento
    $fileSize   = strlen($raw);
    $limits     = PLAN_LIMITS[$plan] ?? PLAN_LIMITS['free'];
    $maxStorage = $limits['maxStorageBytes'] ?? 104_857_600;
    $udStmt    = getDb()->prepare('SELECT storage_bytes FROM users WHERE id = ?');
    $udStmt->execute([$userId]);
    $udRow     = $udStmt->fetch(PDO::FETCH_ASSOC);
    $usedBytes = (int)($udRow['storage_bytes'] ?? 0);
    if ($usedBytes + $fileSize > $maxStorage) {
        http_response_code(403);
        echo json_encode(['error' => 'Límite de almacenamiento del plan alcanzado']);
        exit;
    }
    $imageId = (string)round(microtime(true) * 1000) . sprintf('%03d', mt_rand(0, 999));
    $dir     = STORAGE_DIR . '/' . $userId;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents($dir . '/' . $imageId . '.' . $ext, $raw);
    // Generar thumbnail (300px de ancho) si GD está disponible
    if (extension_loaded('gd')) {
        $src = @imagecreatefromstring($raw);
        if ($src !== false) {
            $w    = imagesx($src);
            $h    = imagesy($src);
            $maxW = 300;
            if ($w > $maxW) {
                $newW  = $maxW;
                $newH  = (int)round($h * $maxW / $w);
                $thumb = imagecreatetruecolor($newW, $newH);
                imagecopyresampled($thumb, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
                imagejpeg($thumb, $dir . '/' . $imageId . '_thumb.jpg', 80);
                imagedestroy($thumb);
            } else {
                imagejpeg($src, $dir . '/' . $imageId . '_thumb.jpg', 80);
            }
            imagedestroy($src);
        }
    }
    getDb()->prepare(
        'INSERT INTO images (id, user_id, session_id, tipo, nombre, mime) VALUES (?,?,?,?,?,?)'
    )->execute([$imageId, $userId, $sessionId, $tipo, $nombre, $mime]);
    // Actualizar storage_bytes
    getDb()->prepare(
        'UPDATE users SET storage_bytes = storage_bytes + ? WHERE id = ?'
    )->execute([$fileSize, $userId]);
    echo json_encode(['ok' => true, 'imageId' => $imageId]);
    exit;
}

// ── Eliminar imagen ───────────────────────────────────────
if ($method === 'POST' && $action === 'delete_image') {
    $userId  = authCheck();
    $imageId = $body['imageId'] ?? '';
    $imgStmt = getDb()->prepare('SELECT user_id, mime FROM images WHERE id = ?');
    $imgStmt->execute([$imageId]);
    $img = $imgStmt->fetch(PDO::FETCH_ASSOC);
    if (!$img || $img['user_id'] !== $userId) {
        http_response_code(404);
        echo json_encode(['error' => 'Imagen no encontrada']);
        exit;
    }
    $ext       = $img['mime'] === 'image/jpeg' ? 'jpg' : explode('/', $img['mime'])[1];
    $filePath  = STORAGE_DIR . '/' . $userId . '/' . $imageId . '.' . $ext;
    $thumbPath = STORAGE_DIR . '/' . $userId . '/' . $imageId . '_thumb.jpg';
    $fileSize  = file_exists($filePath) ? filesize($filePath) : 0;
    if (file_exists($filePath))  unlink($filePath);
    if (file_exists($thumbPath)) unlink($thumbPath);
    getDb()->prepare('DELETE FROM images WHERE id = ?')->execute([$imageId]);
    if ($fileSize > 0) {
        getDb()->prepare(
            'UPDATE users SET storage_bytes = GREATEST(storage_bytes - ?, 0) WHERE id = ?'
        )->execute([$fileSize, $userId]);
    }
    echo json_encode(['ok' => true]);
    exit;
}
