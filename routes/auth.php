<?php

// ── Login ─────────────────────────────────────────────────
if ($method === 'POST' && $action === 'login') {
    $email    = strtolower(trim($body['email'] ?? ''));
    $password = $body['password'] ?? '';
    $ip       = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $db       = getDb();
    $ventana  = time() - 600; // 10 minutos

    try {
        $db->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([$ventana]);
        $cntStmt = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= ?');
        $cntStmt->execute([$ip, $ventana]);
        if ((int)$cntStmt->fetchColumn() >= 5) {
            logError('login_bloqueado email=' . $email);
            http_response_code(429);
            echo json_encode(['error' => 'Demasiados intentos fallidos. Espera 10 minutos.']);
            exit;
        }
    } catch (\Exception $e) {
        logError('login_attempts no disponible: ' . $e->getMessage());
    }

    $stmt  = $db->prepare('SELECT id, nombre, email, password_hash, role, activo, plan, trial_ends_at FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $found = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$found || !password_verify($password, $found['password_hash'] ?? '')) {
        try { $db->prepare('INSERT INTO login_attempts (ip, attempted_at) VALUES (?, ?)')->execute([$ip, time()]); } catch (\Exception $e) {}
        logError('login_fallido email=' . $email);
        http_response_code(401);
        echo json_encode(['error' => 'Credenciales incorrectas']);
        exit;
    }
    if (!$found['activo']) {
        http_response_code(401);
        echo json_encode(['error' => 'Cuenta desactivada']);
        exit;
    }
    try { $db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]); } catch (\Exception $e) {}
    $token = bin2hex(random_bytes(32));
    $db->prepare('DELETE FROM tokens WHERE user_id = ? AND expires_at < ?')->execute([$found['id'], time()]);
    $db->prepare('INSERT INTO tokens (token, user_id, expires_at) VALUES (?, ?, ?)')->execute([$token, $found['id'], time() + (30 * 24 * 3600)]);
    $loginPlans    = getUserPlans($found['id']);
    $loginPlan     = $loginPlans['blackbook'] ?? 'free';
    $loginTrialEnd = getTrialEndsAt($found['id'], 'blackbook');
    echo json_encode([
        'token'       => $token,
        'userId'      => $found['id'],
        'nombre'      => $found['nombre'],
        'email'       => $found['email'],
        'role'        => $found['role'] ?? 'user',
        'plan'        => $loginPlan,
        'plans'       => $loginPlans,
        'trialEndsAt' => $loginTrialEnd,
    ]);
    exit;
}

// ── Público: verificar invitación ─────────────────────────
if ($method === 'GET' && $action === 'invite_info') {
    $token = $_GET['token'] ?? '';
    $stmt  = getDb()->prepare(
        'SELECT i.token, i.plan, i.invite_role, u.nombre AS created_by_nombre
         FROM invitations i JOIN users u ON u.id = i.created_by
         WHERE i.token = ? AND i.used = 0'
    );
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { echo json_encode(['valid' => false]); exit; }
    echo json_encode(['valid' => true, 'createdBy' => $row['created_by_nombre'], 'plan' => $row['plan'] ?? 'free', 'invite_role' => $row['invite_role'] ?? 'user']);
    exit;
}

// ── Público: registro abierto (plan free) ─────────────────
if ($method === 'POST' && $action === 'register') {
    $nombre   = trim($body['nombre']   ?? '');
    $email    = strtolower(trim($body['email'] ?? ''));
    $password = $body['password'] ?? '';
    if (!$nombre || !$email || strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['error' => 'Datos incompletos (contraseña mínimo 6 caracteres)']);
        exit;
    }
    $db  = getDb();
    $chk = $db->prepare('SELECT 1 FROM users WHERE email = ?');
    $chk->execute([$email]);
    if ($chk->fetch()) {
        http_response_code(400);
        echo json_encode(['error' => 'El email ya está registrado']);
        exit;
    }
    $newId = genUserId();
    $db->prepare(
        'INSERT INTO users (id, nombre, email, password_hash, role, activo, plan) VALUES (?,?,?,?,?,1,?)'
    )->execute([$newId, $nombre, $email, password_hash($password, PASSWORD_BCRYPT), 'user', 'free']);
    $db->prepare(
        'INSERT INTO user_plans (user_id, tool, plan) VALUES (?,?,?) ON CONFLICT DO NOTHING'
    )->execute([$newId, 'blackbook', 'free']);
    $token = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO tokens (token, user_id, expires_at) VALUES (?,?,?)')->execute([$token, $newId, time() + (30 * 24 * 3600)]);
    echo json_encode(['ok' => true, 'token' => $token, 'userId' => $newId, 'nombre' => $nombre, 'email' => $email, 'role' => 'user', 'plan' => 'free', 'plans' => ['blackbook' => 'free']]);
    exit;
}

// ── Público: registrarse con invitación ───────────────────
if ($method === 'POST' && $action === 'register_invite') {
    $inviteToken = $body['inviteToken'] ?? '';
    $nombre      = trim($body['nombre']   ?? '');
    $email       = strtolower(trim($body['email'] ?? ''));
    $password    = $body['password'] ?? '';
    if (!$inviteToken || !$nombre || !$email || strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['error' => 'Datos incompletos (contraseña mínimo 6 caracteres)']);
        exit;
    }
    $db   = getDb();
    $stmt = $db->prepare('SELECT token, plan, invite_role FROM invitations WHERE token = ? AND used = 0');
    $stmt->execute([$inviteToken]);
    $invRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invRow) {
        http_response_code(400);
        echo json_encode(['error' => 'Invitación inválida o ya utilizada']);
        exit;
    }
    $invPlan = $invRow['plan'] ?? 'free';
    $invRole = in_array($invRow['invite_role'] ?? '', ['user', 'admin']) ? $invRow['invite_role'] : 'user';
    $chk = $db->prepare('SELECT 1 FROM users WHERE email = ?');
    $chk->execute([$email]);
    if ($chk->fetch()) {
        http_response_code(400);
        echo json_encode(['error' => 'El email ya está registrado']);
        exit;
    }
    $newId = genUserId();
    $db->prepare(
        'INSERT INTO users (id, nombre, email, password_hash, role, activo, via_invite, plan) VALUES (?,?,?,?,?,1,1,?)'
    )->execute([$newId, $nombre, $email, password_hash($password, PASSWORD_BCRYPT), $invRole, $invPlan]);
    $db->prepare(
        'INSERT INTO user_plans (user_id, tool, plan) VALUES (?,?,?) ON CONFLICT DO NOTHING'
    )->execute([$newId, 'blackbook', $invPlan]);
    $db->prepare('UPDATE invitations SET used = 1 WHERE token = ?')->execute([$inviteToken]);
    $token = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO tokens (token, user_id, expires_at) VALUES (?,?,?)')->execute([$token, $newId, time() + (30 * 24 * 3600)]);
    echo json_encode(['ok' => true, 'token' => $token, 'userId' => $newId, 'nombre' => $nombre, 'email' => $email, 'role' => $invRole, 'plan' => $invPlan, 'plans' => ['blackbook' => $invPlan]]);
    exit;
}

// ── Recuperación de contraseña: solicitar reset ───────────
if ($method === 'POST' && $action === 'forgot_password') {
    $email = strtolower(trim($body['email'] ?? ''));
    if (!$email) {
        http_response_code(400);
        echo json_encode(['error' => 'Email requerido']);
        exit;
    }
    $db   = getDb();
    $stmt = $db->prepare('SELECT id, nombre FROM users WHERE email = ? AND activo = 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    // Siempre devolver ok para no revelar si el email existe
    if ($user) {
        $token     = bin2hex(random_bytes(32));
        $expiresAt = time() + 3600;
        $db->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$user['id']]);
        $db->prepare('INSERT INTO password_reset_tokens (token, user_id, expires_at) VALUES (?,?,?)')->execute([$token, $user['id'], $expiresAt]);

        $loginUrl = defined('LOGIN_URL') ? rtrim(LOGIN_URL, '/') : (defined('APP_URL') ? rtrim(APP_URL, '/') : '');
        $link     = "{$loginUrl}?reset={$token}";
        $nombre   = $user['nombre'];
        $subject  = "Recupera tu contraseña — evilgrow";
        $mensaje = "Hola {$nombre},\n\nPulsa el siguiente enlace para restablecer tu contraseña. Caduca en 1 hora:\n\n{$link}\n\nSi no solicitaste este cambio, ignora este mensaje.\n";
        $htmlMsg = "<p>Hola <strong>{$nombre}</strong>,</p>"
                 . "<p>Pulsa el siguiente enlace para restablecer tu contraseña. Caduca en 1 hora:</p>"
                 . "<p><a href=\"{$link}\">{$link}</a></p>"
                 . "<p>Si no solicitaste este cambio, ignora este mensaje.</p>";

        if (defined('RESEND_API_KEY') && RESEND_API_KEY) {
            $fromAddr = defined('MAIL_FROM') ? MAIL_FROM : "noreply@{$host}";
            $payload  = json_encode([
                'from'    => $fromAddr,
                'to'      => [$email],
                'subject' => $subject,
                'text'    => $mensaje,
                'html'    => $htmlMsg,
            ]);
            $ch = curl_init('https://api.resend.com/emails');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . RESEND_API_KEY,
                ],
            ]);
            curl_exec($ch);
            curl_close($ch);
        } else {
            $fromAddr = defined('MAIL_FROM') ? MAIL_FROM : "noreply@{$host}";
            $headers  = "From: {$fromAddr}\r\nContent-Type: text/plain; charset=UTF-8";
            mail($email, $subject, $mensaje, $headers);
        }
    }
    echo json_encode(['ok' => true]);
    exit;
}

// ── Recuperación de contraseña: establecer nueva contraseña
if ($method === 'POST' && $action === 'do_reset_password') {
    $token    = $body['token']    ?? '';
    $password = $body['password'] ?? '';
    if (!$token || strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['error' => 'Token y contraseña (mín. 6 caracteres) requeridos']);
        exit;
    }
    $db   = getDb();
    $stmt = $db->prepare('SELECT user_id FROM password_reset_tokens WHERE token = ? AND expires_at > ?');
    $stmt->execute([$token, time()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(400);
        echo json_encode(['error' => 'El enlace es inválido o ha caducado']);
        exit;
    }
    $userId = $row['user_id'];
    $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_BCRYPT), $userId]);
    $db->prepare('DELETE FROM password_reset_tokens WHERE token=?')->execute([$token]);
    $db->prepare('DELETE FROM tokens WHERE user_id=?')->execute([$userId]);
    echo json_encode(['ok' => true]);
    exit;
}

// ── Login / registro con Google ───────────────────────────
if ($method === 'POST' && $action === 'google_auth') {
    $credential = $body['credential'] ?? '';
    if (!$credential) {
        http_response_code(400);
        echo json_encode(['error' => 'credential requerido']);
        exit;
    }

    $clientId = defined('GOOGLE_CLIENT_ID') ? GOOGLE_CLIENT_ID : '';
    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($credential));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status !== 200 || !$resp) {
        http_response_code(401);
        echo json_encode(['error' => 'Token de Google inválido']);
        exit;
    }
    $gData = json_decode($resp, true);
    if (!isset($gData['sub']) || !isset($gData['email'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Token de Google inválido']);
        exit;
    }
    if ($clientId && ($gData['aud'] ?? '') !== $clientId) {
        http_response_code(401);
        echo json_encode(['error' => 'Token de Google inválido']);
        exit;
    }

    $googleId = $gData['sub'];
    $email    = strtolower(trim($gData['email']));
    $nombre   = $gData['name'] ?? explode('@', $email)[0];
    $db       = getDb();

    // Buscar usuario existente por google_id o email
    $stmt = $db->prepare('SELECT id, nombre, email, role, activo, plan FROM users WHERE google_id = ? OR email = ? LIMIT 1');
    $stmt->execute([$googleId, $email]);
    $found = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($found) {
        if (!$found['activo']) {
            http_response_code(401);
            echo json_encode(['error' => 'Cuenta desactivada']);
            exit;
        }
        // Vincular google_id si aún no está vinculado
        $db->prepare('UPDATE users SET google_id = ? WHERE id = ? AND google_id IS NULL')->execute([$googleId, $found['id']]);
        $userId = $found['id'];
        $isNew  = false;
    } else {
        $userId = genUserId();
        $db->prepare(
            'INSERT INTO users (id, nombre, email, password_hash, role, activo, plan, google_id) VALUES (?,?,?,NULL,?,1,?,?)'
        )->execute([$userId, $nombre, $email, 'user', 'free', $googleId]);
        $db->prepare(
            'INSERT INTO user_plans (user_id, tool, plan) VALUES (?,?,?) ON CONFLICT DO NOTHING'
        )->execute([$userId, 'blackbook', 'free']);
        $isNew = true;
    }

    $token = bin2hex(random_bytes(32));
    $db->prepare('DELETE FROM tokens WHERE user_id = ? AND expires_at < ?')->execute([$userId, time()]);
    $db->prepare('INSERT INTO tokens (token, user_id, expires_at) VALUES (?,?,?)')->execute([$token, $userId, time() + (30 * 24 * 3600)]);
    $plans = getUserPlans($userId);
    echo json_encode([
        'token'  => $token,
        'userId' => $userId,
        'nombre' => $found['nombre'] ?? $nombre,
        'email'  => $email,
        'role'   => $found['role'] ?? 'user',
        'plan'   => $plans['blackbook'] ?? 'free',
        'plans'  => $plans,
        'isNew'  => $isNew,
    ]);
    exit;
}
