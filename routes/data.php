<?php

// ── Get data ──────────────────────────────────────────────
if ($method === 'GET' && $action === '') {
    $userId = authCheck();
    $data   = loadData($userId);
    $uStmt  = getDb()->prepare('SELECT role, storage_bytes, subscription_renews_at FROM users WHERE id = ?');
    $uStmt->execute([$userId]);
    $uRow            = $uStmt->fetch(PDO::FETCH_ASSOC);
    $storageBytes    = (int)($uRow['storage_bytes'] ?? 0);
    $plans                = getUserPlans($userId);
    $plan                 = $plans['blackbook'] ?? 'free'; // backward compat
    $trialEndsAt          = getTrialEndsAt($userId, 'blackbook');
    $subscriptionRenewsAt = (int)($uRow['subscription_renews_at'] ?? 0) ?: null;
    echo json_encode([
        'clients'               => $data['clients'],
        'sesionesInternas'      => $data['sesionesInternas'],
        'prefs'                 => $data['prefs'],
        'posts'                 => $data['posts'],
        'gastos'                => $data['gastos'],
        'role'                  => $uRow['role'] ?? 'user',
        'plan'                  => $plan,
        'plans'                 => $plans,
        'trialEndsAt'           => $trialEndsAt,
        'storageBytes'          => $storageBytes,
        'subscriptionRenewsAt'  => $subscriptionRenewsAt,
    ]);
    exit;
}

// ── Save clients ──────────────────────────────────────────
if ($method === 'POST' && $action === 'save') {
    $userId     = authCheck();
    $newClients  = $body['data'] ?? [];
    $plan        = getUserPlan($userId, 'blackbook');
    $maxClients  = PLAN_LIMITS[$plan]['maxClientes'] ?? 10;
    if (count($newClients) > $maxClients) {
        http_response_code(403);
        echo json_encode(['error' => "Plan insuficiente: el plan Free tiene un límite de {$maxClients} clientes"]);
        exit;
    }
    saveClients($userId, $newClients);
    saveSesionesInternas($userId, $body['sesionesInternas'] ?? []);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Save prefs ────────────────────────────────────────────
if ($method === 'POST' && $action === 'save_prefs') {
    $userId = authCheck();
    savePrefs($userId, $body['prefs'] ?? []);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Save posts ────────────────────────────────────────────
if ($method === 'POST' && $action === 'save_posts') {
    $userId = authCheck();
    if (!planAllows($userId, 'contenidoRedes', 'blackbook')) planDeny('contenidoRedes');
    savePosts($userId, $body['posts'] ?? []);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Save gastos ───────────────────────────────────────────
if ($method === 'POST' && $action === 'save_gastos') {
    $userId = authCheck();
    saveGastos($userId, $body['gastos'] ?? []);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Get perfil ────────────────────────────────────────────
if ($method === 'GET' && $action === 'me') {
    $userId = authCheck();
    $stmt   = getDb()->prepare('SELECT nombre, email, role FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['userId' => $userId, 'nombre' => $u['nombre'] ?? '', 'email' => $u['email'] ?? '', 'role' => $u['role'] ?? 'user']);
    exit;
}

// ── Update perfil ─────────────────────────────────────────
if ($method === 'POST' && $action === 'update_me') {
    $userId = authCheck();
    $db     = getDb();
    $stmt   = $db->prepare('SELECT nombre, email, password_hash FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$u) { http_response_code(404); echo json_encode(['error' => 'Usuario no encontrado']); exit; }
    $nombre = !empty($body['nombre']) ? trim($body['nombre'])            : $u['nombre'];
    $email  = !empty($body['email'])  ? strtolower(trim($body['email'])) : $u['email'];
    $hash   = $u['password_hash'];
    if (!empty($body['newPassword'])) {
        if (!password_verify($body['currentPassword'] ?? '', $u['password_hash'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Contraseña actual incorrecta']);
            exit;
        }
        $hash = password_hash($body['newPassword'], PASSWORD_BCRYPT);
    }
    $db->prepare('UPDATE users SET nombre=?, email=?, password_hash=? WHERE id=?')
       ->execute([$nombre, $email, $hash, $userId]);
    echo json_encode(['ok' => true, 'nombre' => $nombre, 'email' => $email]);
    exit;
}
