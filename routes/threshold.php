<?php

$thresholdStorageDir = (defined('STORAGE_DIR') ? STORAGE_DIR : __DIR__ . '/../storage') . '/threshold_avatars';

// ── GET threshold_perfil — público, sin auth ──────────────────────────────────
if ($method === 'GET' && $action === 'threshold_perfil') {
    $username = $_GET['u'] ?? '';
    if ($username === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Falta el parámetro u']);
        exit;
    }

    $stmt = getDb()->prepare("
        SELECT display_name, titulo, bio, avatar_url, links, agenda_abierta, theme
        FROM threshold_profiles
        WHERE username = ? AND activo = true
    ");
    $stmt->execute([$username]);
    $perfil = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$perfil) {
        http_response_code(404);
        echo json_encode(['error' => 'Perfil no encontrado']);
        exit;
    }

    $perfil['links']          = json_decode($perfil['links'], true) ?? [];
    $perfil['theme']          = json_decode($perfil['theme'], true) ?? (object)[];
    $perfil['agenda_abierta'] = (bool)$perfil['agenda_abierta'];

    echo json_encode($perfil);
    exit;
}

// ── GET threshold_avatar — público, sirve el avatar ──────────────────────────
if ($method === 'GET' && $action === 'threshold_avatar') {
    $username = $_GET['u'] ?? '';
    if ($username === '') { http_response_code(400); exit; }

    $stmt = getDb()->prepare("SELECT user_id FROM threshold_profiles WHERE username = ? AND activo = true");
    $stmt->execute([$username]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { http_response_code(404); exit; }

    $filePath = $thresholdStorageDir . '/' . $row['user_id'] . '.jpg';
    if (!file_exists($filePath)) { http_response_code(404); exit; }

    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($filePath);
    exit;
}

// ── POST threshold_solicitud — público, sin auth ───────────────────────────────
if ($method === 'POST' && $action === 'threshold_solicitud') {
    $username = $_GET['u'] ?? $body['u'] ?? '';
    if ($username === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Falta el parámetro u']);
        exit;
    }

    $stmt = getDb()->prepare("SELECT id, user_id, agenda_abierta FROM threshold_profiles WHERE username = ? AND activo = true");
    $stmt->execute([$username]);
    $perfil = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$perfil) {
        http_response_code(404);
        echo json_encode(['error' => 'Perfil no encontrado']);
        exit;
    }

    if (!$perfil['agenda_abierta']) {
        echo json_encode(['ok' => false, 'agenda_cerrada' => true]);
        exit;
    }

    $nombre      = trim($body['nombre'] ?? '');
    $contacto    = trim($body['contacto'] ?? '');
    $zona        = trim($body['zona'] ?? '');
    $descripcion = trim($body['descripcion'] ?? '');

    if ($nombre === '' || $contacto === '') {
        http_response_code(400);
        echo json_encode(['error' => 'nombre y contacto son obligatorios']);
        exit;
    }

    $artistaId = $perfil['user_id'];
    $db        = getDb();

    $stmtCliente = $db->prepare("
        SELECT id FROM clients
        WHERE user_id = ? AND (telefono = ? OR instagram = ?)
        LIMIT 1
    ");
    $stmtCliente->execute([$artistaId, $contacto, $contacto]);
    $clienteRow = $stmtCliente->fetch(PDO::FETCH_ASSOC);

    if ($clienteRow) {
        $clienteId = $clienteRow['id'];
    } else {
        $clienteId   = bin2hex(random_bytes(8));
        $esInstagram = str_starts_with($contacto, '@');
        $db->prepare("
            INSERT INTO clients (id, user_id, nombre, telefono, instagram, estado, procedencia)
            VALUES (?, ?, ?, ?, ?, 'Lead', 'Threshold')
        ")->execute([
            $clienteId, $artistaId, $nombre,
            $esInstagram ? null : $contacto,
            $esInstagram ? $contacto : null,
        ]);
    }

    $sesionId   = bin2hex(random_bytes(8));
    $notas      = "Solicitud desde Threshold\nZona: {$zona}\nDescripción: {$descripcion}";
    $fotoDataUrl = trim($body['foto_ref_dataurl'] ?? '');

    // Guardar imagen de referencia si viene adjunta
    if ($fotoDataUrl !== '' && preg_match('/^data:image\/(jpeg|png|gif|webp);base64,(.+)$/s', $fotoDataUrl, $m)) {
        $raw = base64_decode($m[2]);
        if ($raw !== false && strlen($raw) <= 4 * 1024 * 1024) { // máx 4 MB tras comprimir
            $refsDir = (defined('STORAGE_DIR') ? STORAGE_DIR : __DIR__ . '/../storage') . '/threshold_refs';
            if (!is_dir($refsDir)) mkdir($refsDir, 0755, true);
            $fotoPath = $refsDir . '/' . $sesionId . '.jpg';
            if (extension_loaded('gd')) {
                $src = @imagecreatefromstring($raw);
                if ($src !== false) {
                    imagejpeg($src, $fotoPath, 85);
                    imagedestroy($src);
                } else {
                    file_put_contents($fotoPath, $raw);
                }
            } else {
                file_put_contents($fotoPath, $raw);
            }
            $notas .= "\n[Imagen de referencia adjunta]";
        }
    }

    $db->prepare("
        INSERT INTO sessions (id, user_id, client_id, tipo_cita, estado, fuente, zona, notas)
        VALUES (?, ?, ?, 'normal', 'Por confirmar', 'threshold', ?, ?)
    ")->execute([$sesionId, $artistaId, $clienteId, $zona, $notas]);

    echo json_encode(['ok' => true]);
    exit;
}

// ── GET threshold_config — requiere auth ──────────────────────────────────────
if ($method === 'GET' && $action === 'threshold_config') {
    $userId = authCheck();

    $stmt = getDb()->prepare("SELECT * FROM threshold_profiles WHERE user_id = ?");
    $stmt->execute([$userId]);
    $perfil = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$perfil) {
        echo json_encode(['perfil' => null]);
        exit;
    }

    $perfil['links']          = json_decode($perfil['links'], true) ?? [];
    $perfil['theme']          = json_decode($perfil['theme'], true) ?? (object)[];
    $perfil['agenda_abierta'] = (bool)$perfil['agenda_abierta'];
    $perfil['plan']           = getUserPlan($userId, 'threshold');

    echo json_encode(['perfil' => $perfil]);
    exit;
}

// ── POST threshold_config_save — requiere auth ────────────────────────────────
if ($method === 'POST' && $action === 'threshold_config_save') {
    $userId = authCheck();

    $username    = trim($body['username'] ?? '');
    $displayName = trim($body['display_name'] ?? '');
    $titulo      = trim($body['titulo'] ?? '');
    $bio         = trim($body['bio'] ?? '');
    $links       = $body['links'] ?? [];
    $theme       = $body['theme'] ?? (object)[];

    $plan = getUserPlan($userId, 'threshold');
    if ($plan === 'free') {
        $SOCIAL_TYPES = ['instagram', 'tiktok', 'twitter', 'youtube', 'behance', 'email'];
        $sociales     = array_values(array_filter($links, fn($l) => in_array($l['type'] ?? '', $SOCIAL_TYPES)));
        $normales     = array_values(array_filter($links, fn($l) =>
            !in_array($l['type'] ?? '', $SOCIAL_TYPES) && ($l['type'] ?? '') !== 'section'
        ));
        $links = array_merge($sociales, array_slice($normales, 0, 3));
        $theme = (object)[];
    }

    if ($username === '') {
        http_response_code(400);
        echo json_encode(['error' => 'El username es obligatorio']);
        exit;
    }

    $db   = getDb();
    $stmt = $db->prepare("SELECT id FROM threshold_profiles WHERE user_id = ?");
    $stmt->execute([$userId]);
    $existe = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existe) {
        $db->prepare("
            UPDATE threshold_profiles
            SET username = ?, display_name = ?, titulo = ?, bio = ?, links = ?, theme = ?
            WHERE user_id = ?
        ")->execute([
            $username, $displayName, $titulo, $bio,
            json_encode($links), json_encode($theme),
            $userId,
        ]);
    } else {
        $db->prepare("
            INSERT INTO threshold_profiles (user_id, username, display_name, titulo, bio, links, theme)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $userId, $username, $displayName, $titulo, $bio,
            json_encode($links), json_encode($theme),
        ]);
    }

    echo json_encode(['ok' => true]);
    exit;
}

// ── POST threshold_upload_avatar — requiere auth ──────────────────────────────
if ($method === 'POST' && $action === 'threshold_upload_avatar') {
    $userId  = authCheck();
    $dataUrl = $body['dataUrl'] ?? '';

    if (!preg_match('/^data:image\/(jpeg|png|gif|webp);base64,(.+)$/s', $dataUrl, $matches)) {
        http_response_code(400);
        echo json_encode(['error' => 'Formato de imagen inválido']);
        exit;
    }

    $raw = base64_decode($matches[2]);
    if ($raw === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Base64 inválido']);
        exit;
    }

    if (!is_dir($thresholdStorageDir)) {
        mkdir($thresholdStorageDir, 0755, true);
    }

    $filePath = $thresholdStorageDir . '/' . $userId . '.jpg';

    // Convertir a JPEG con GD si está disponible
    if (extension_loaded('gd')) {
        $src = @imagecreatefromstring($raw);
        if ($src !== false) {
            $w    = imagesx($src);
            $h    = imagesy($src);
            $maxS = 400;
            if ($w > $maxS || $h > $maxS) {
                $ratio  = min($maxS / $w, $maxS / $h);
                $newW   = (int)round($w * $ratio);
                $newH   = (int)round($h * $ratio);
                $resized = imagecreatetruecolor($newW, $newH);
                imagecopyresampled($resized, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
                imagedestroy($src);
                $src = $resized;
            }
            imagejpeg($src, $filePath, 85);
            imagedestroy($src);
        } else {
            file_put_contents($filePath, $raw);
        }
    } else {
        file_put_contents($filePath, $raw);
    }

    // Guardar la URL del avatar en el perfil
    $apiBase   = (defined('APP_URL') ? APP_URL : '') . '/api.php';
    $avatarUrl = $apiBase . '?action=threshold_avatar&u=__USERNAME__';

    $stmt = getDb()->prepare("SELECT username FROM threshold_profiles WHERE user_id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $avatarUrl = str_replace('__USERNAME__', $row['username'], $avatarUrl);
        getDb()->prepare("UPDATE threshold_profiles SET avatar_url = ? WHERE user_id = ?")
               ->execute([$avatarUrl, $userId]);
    }

    echo json_encode(['ok' => true, 'url' => $avatarUrl]);
    exit;
}

// ── POST threshold_toggle_agenda — requiere auth ──────────────────────────────
if ($method === 'POST' && $action === 'threshold_toggle_agenda') {
    $userId = authCheck();

    if (getUserPlan($userId, 'threshold') === 'free') {
        http_response_code(403);
        echo json_encode(['error' => 'Plan Pro requerido para gestionar la agenda']);
        exit;
    }

    $db = getDb();

    $stmt = $db->prepare("SELECT agenda_abierta FROM threshold_profiles WHERE user_id = ?");
    $stmt->execute([$userId]);
    $perfil = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$perfil) {
        http_response_code(404);
        echo json_encode(['error' => 'Perfil no encontrado. Guarda primero tu perfil.']);
        exit;
    }

    $nuevoEstado = !$perfil['agenda_abierta'];
    $db->prepare("UPDATE threshold_profiles SET agenda_abierta = ? WHERE user_id = ?")
       ->execute([$nuevoEstado ? 'true' : 'false', $userId]);

    echo json_encode(['ok' => true, 'agenda_abierta' => $nuevoEstado]);
    exit;
}
