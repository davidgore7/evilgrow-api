<?php

function bearerToken(): string {
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $h = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $h = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        $h = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    } else {
        $h = '';
    }
    if (preg_match('/^Bearer\s+(.+)$/i', $h, $m)) return $m[1];
    return '';
}

function authCheck(): string {
    $token = bearerToken();
    if (!$token) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    $stmt = getDb()->prepare(
        'SELECT t.user_id, u.activo FROM tokens t
         JOIN users u ON u.id = t.user_id
         WHERE t.token = ? AND t.expires_at > ?'
    );
    $stmt->execute([$token, time()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    if (!$row['activo']) {
        http_response_code(401);
        echo json_encode(['error' => 'Cuenta desactivada']);
        exit;
    }
    return $row['user_id'];
}

function authAdmin(): string {
    $userId = authCheck();
    $stmt   = getDb()->prepare('SELECT role FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (($row['role'] ?? 'user') !== 'admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Acceso restringido a administradores']);
        exit;
    }
    return $userId;
}

function genPassword(int $len = 12): string {
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $pass  = '';
    for ($i = 0; $i < $len; $i++) $pass .= $chars[random_int(0, strlen($chars) - 1)];
    return $pass;
}

function genUserId(): string {
    $db = getDb();
    $n  = 1;
    while (true) {
        $id   = 'u' . $n;
        $stmt = $db->prepare('SELECT 1 FROM users WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetch()) return $id;
        $n++;
    }
}
