<?php

// ── Admin: listar usuarios ────────────────────────────────
if ($method === 'GET' && $action === 'list_users') {
    authAdmin();
    $rows = getDb()->query(
        "SELECT u.id, u.nombre, u.email, u.role, u.activo, u.via_invite, u.plan, u.trial_ends_at,
                tp.plan AS plan_threshold
         FROM users u
         LEFT JOIN user_plans tp ON tp.user_id = u.id AND tp.tool = 'threshold'"
    )->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(array_map(fn($u) => [
        'id'            => $u['id'],
        'nombre'        => $u['nombre'],
        'email'         => $u['email'],
        'role'          => $u['role'],
        'activo'        => (bool)$u['activo'],
        'viaInvite'     => (bool)$u['via_invite'],
        'plan'          => $u['plan'] ?? 'free',
        'trialEndsAt'   => !empty($u['trial_ends_at']) ? (int)$u['trial_ends_at'] : null,
        'planThreshold' => $u['plan_threshold'] ?? 'free',
    ], $rows));
    exit;
}

// ── Admin: crear usuario ──────────────────────────────────
if ($method === 'POST' && $action === 'create_user') {
    authAdmin();
    $nombre = trim($body['nombre'] ?? '');
    $email  = strtolower(trim($body['email'] ?? ''));
    if (!$nombre || !$email) {
        http_response_code(400);
        echo json_encode(['error' => 'Nombre y email son obligatorios']);
        exit;
    }
    $db  = getDb();
    $chk = $db->prepare('SELECT 1 FROM users WHERE email = ?');
    $chk->execute([$email]);
    if ($chk->fetch()) {
        http_response_code(400);
        echo json_encode(['error' => 'El email ya está en uso']);
        exit;
    }
    $plain = genPassword();
    $newId = genUserId();
    $db->prepare(
        'INSERT INTO users (id, nombre, email, password_hash, role, activo) VALUES (?,?,?,?,\'user\',1)'
    )->execute([$newId, $nombre, $email, password_hash($plain, PASSWORD_BCRYPT)]);
    echo json_encode(['ok' => true, 'userId' => $newId, 'password' => $plain]);
    exit;
}

// ── Admin: eliminar usuario ───────────────────────────────
if ($method === 'POST' && $action === 'delete_user') {
    $adminId = authAdmin();
    $uid     = $body['userId'] ?? '';
    if ($uid === $adminId) {
        http_response_code(400);
        echo json_encode(['error' => 'No puedes eliminar tu propia cuenta']);
        exit;
    }
    $imgs = getDb()->prepare('SELECT id, mime FROM images WHERE user_id = ?');
    $imgs->execute([$uid]);
    foreach ($imgs->fetchAll(PDO::FETCH_ASSOC) as $img) {
        $ext  = $img['mime'] === 'image/jpeg' ? 'jpg' : explode('/', $img['mime'])[1];
        $path = STORAGE_DIR . '/' . $uid . '/' . $img['id'] . '.' . $ext;
        if (file_exists($path)) unlink($path);
    }
    @rmdir(STORAGE_DIR . '/' . $uid);
    getDb()->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Admin: activar / desactivar usuario ───────────────────
if ($method === 'POST' && $action === 'toggle_user') {
    $adminId = authAdmin();
    $uid     = $body['userId'] ?? '';
    if ($uid === $adminId) {
        http_response_code(400);
        echo json_encode(['error' => 'No puedes desactivar tu propia cuenta']);
        exit;
    }
    $db   = getDb();
    $stmt = $db->prepare('SELECT activo FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $row   = $stmt->fetch(PDO::FETCH_ASSOC);
    $nuevo = $row ? ($row['activo'] ? 0 : 1) : 1;
    $db->prepare('UPDATE users SET activo=? WHERE id=?')->execute([$nuevo, $uid]);
    echo json_encode(['ok' => true, 'activo' => (bool)$nuevo]);
    exit;
}

// ── Admin: resetear contraseña ────────────────────────────
if ($method === 'POST' && $action === 'reset_password') {
    authAdmin();
    $uid   = $body['userId'] ?? '';
    $plain = genPassword();
    getDb()->prepare('UPDATE users SET password_hash=? WHERE id=?')
           ->execute([password_hash($plain, PASSWORD_BCRYPT), $uid]);
    getDb()->prepare('DELETE FROM tokens WHERE user_id = ?')->execute([$uid]);
    echo json_encode(['ok' => true, 'password' => $plain]);
    exit;
}

// ── Admin: crear invitación ───────────────────────────────
if ($method === 'POST' && $action === 'create_invite') {
    $adminId    = authAdmin();
    $token      = bin2hex(random_bytes(16));
    $validPlans = ['free', 'pro', 'master'];
    $validRoles = ['user', 'admin'];
    $plan       = in_array($body['plan'] ?? '', $validPlans) ? $body['plan'] : 'free';
    $inviteRole = in_array($body['role'] ?? '', $validRoles) ? $body['role'] : 'user';
    $tag        = trim($body['tag'] ?? '') ?: null;
    getDb()->prepare('INSERT INTO invitations (token, created_by, created_at, plan, invite_role, tag) VALUES (?, ?, ?, ?, ?, ?)')->execute([$token, $adminId, time(), $plan, $inviteRole, $tag]);
    echo json_encode(['ok' => true, 'token' => $token, 'plan' => $plan, 'invite_role' => $inviteRole, 'tag' => $tag]);
    exit;
}

// ── Admin: listar invitaciones activas ────────────────────
if ($method === 'GET' && $action === 'list_invites') {
    authAdmin();
    $rows = getDb()->query(
        'SELECT i.token, i.created_at, i.plan, i.invite_role, i.tag, u.nombre AS created_by_nombre
         FROM invitations i
         JOIN users u ON u.id = i.created_by
         WHERE i.used = 0
         ORDER BY i.created_at DESC'
    )->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows);
    exit;
}

// ── Admin: editar tag de invitación ──────────────────────
if ($method === 'POST' && $action === 'update_invite_tag') {
    authAdmin();
    $inviteToken = $body['inviteToken'] ?? '';
    if (!$inviteToken) { http_response_code(400); echo json_encode(['error' => 'Token requerido']); exit; }
    $tag = trim($body['tag'] ?? '') ?: null;
    getDb()->prepare('UPDATE invitations SET tag = ? WHERE token = ? AND used = 0')->execute([$tag, $inviteToken]);
    echo json_encode(['ok' => true, 'tag' => $tag]);
    exit;
}

// ── Admin: eliminar invitación ────────────────────────────
if ($method === 'POST' && $action === 'delete_invite') {
    authAdmin();
    $token = $body['inviteToken'] ?? '';
    if (!$token) { http_response_code(400); echo json_encode(['error' => 'Token requerido']); exit; }
    getDb()->prepare('DELETE FROM invitations WHERE token = ?')->execute([$token]);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Admin: cambiar plan de usuario ───────────────────────
if ($method === 'POST' && $action === 'set_user_plan') {
    authAdmin();
    $uid        = $body['userId'] ?? '';
    $validPlans = ['free', 'pro', 'master'];
    $plan       = $body['plan'] ?? '';
    $tool       = $body['tool'] ?? 'blackbook';
    if (!$uid || !in_array($plan, $validPlans)) {
        http_response_code(400);
        echo json_encode(['error' => 'userId y plan válido requeridos']);
        exit;
    }
    $db = getDb();
    $db->prepare('UPDATE users SET plan=?, trial_ends_at=NULL WHERE id=?')->execute([$plan, $uid]);
    $db->prepare("
        INSERT INTO user_plans (user_id, tool, plan) VALUES (?,?,?)
        ON CONFLICT (user_id, tool) DO UPDATE SET plan=excluded.plan, trial_ends_at=NULL
    ")->execute([$uid, $tool, $plan]);
    echo json_encode(['ok' => true, 'plan' => $plan, 'trialEndsAt' => null]);
    exit;
}

// ── Admin: gestionar trial ────────────────────────────────
if ($method === 'POST' && $action === 'set_trial') {
    authAdmin();
    $uid  = $body['userId'] ?? '';
    $dias = max(0, (int)($body['dias'] ?? 14));
    $tool = $body['tool'] ?? 'blackbook';
    if (!$uid) {
        http_response_code(400);
        echo json_encode(['error' => 'userId requerido']);
        exit;
    }
    $db = getDb();
    if ($dias === 0) {
        $db->prepare('UPDATE users SET plan = \'free\', trial_ends_at = NULL WHERE id = ?')->execute([$uid]);
        $db->prepare("
            INSERT INTO user_plans (user_id, tool, plan) VALUES (?,?,?)
            ON CONFLICT (user_id, tool) DO UPDATE SET plan='free', trial_ends_at=NULL
        ")->execute([$uid, $tool, 'free']);
        echo json_encode(['ok' => true, 'plan' => 'free', 'trialEndsAt' => null]);
    } else {
        $trialEnd = time() + ($dias * 86400);
        $db->prepare('UPDATE users SET plan = \'pro\', trial_ends_at = ? WHERE id = ?')->execute([$trialEnd, $uid]);
        $db->prepare("
            INSERT INTO user_plans (user_id, tool, plan, trial_ends_at) VALUES (?,?,?,?)
            ON CONFLICT (user_id, tool) DO UPDATE SET plan='pro', trial_ends_at=excluded.trial_ends_at
        ")->execute([$uid, $tool, 'pro', $trialEnd]);
        echo json_encode(['ok' => true, 'plan' => 'pro', 'trialEndsAt' => $trialEnd]);
    }
    exit;
}
