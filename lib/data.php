<?php

const PLAN_LIMITS = [
    'free'    => ['maxClientes' => 10, 'maxStorageBytes' => 104_857_600,    'lockedFeatures' => ['imagenes', 'contenidoRedes']],
    'pro'     => ['maxClientes' => PHP_INT_MAX, 'maxStorageBytes' => 2_147_483_648, 'lockedFeatures' => []],
    'master'  => ['maxClientes' => PHP_INT_MAX, 'maxStorageBytes' => 2_147_483_648, 'lockedFeatures' => []],
];

// ── Usuarios ─────────────────────────────────────────────────────────────────

function loadUsers(): array {
    $rows = getDb()->query(
        'SELECT id, nombre, email, password_hash, role, activo FROM users'
    )->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($r) => [
        'id'           => $r['id'],
        'nombre'       => $r['nombre'],
        'email'        => $r['email'],
        'passwordHash' => $r['password_hash'],
        'role'         => $r['role'],
        'activo'       => (bool)$r['activo'],
    ], $rows);
}

function saveUser(array $u): void {
    getDb()->prepare(
        'INSERT INTO users (id, nombre, email, password_hash, role, activo)
         VALUES (:id, :nombre, :email, :hash, :role, :activo)
         ON CONFLICT(id) DO UPDATE SET
             nombre=excluded.nombre, email=excluded.email,
             password_hash=excluded.password_hash,
             role=excluded.role, activo=excluded.activo'
    )->execute([
        ':id'     => $u['id'],
        ':nombre' => $u['nombre'],
        ':email'  => strtolower($u['email']),
        ':hash'   => $u['passwordHash'],
        ':role'   => $u['role']   ?? 'user',
        ':activo' => ($u['activo'] ?? true) ? 1 : 0,
    ]);
}

function saveUsers(array $users): void {
    $db = getDb();
    $db->beginTransaction();
    foreach ($users as $u) saveUser($u);
    $db->commit();
}

// ── Plan / feature gating ────────────────────────────────────────────────────

function getUserPlan(string $userId, string $tool = 'blackbook'): string {
    $db   = getDb();
    $stmt = $db->prepare('SELECT plan, trial_ends_at FROM user_plans WHERE user_id = ? AND tool = ?');
    $stmt->execute([$userId, $tool]);
    $row  = $stmt->fetch(PDO::FETCH_ASSOC);

    // Fallback a users.plan si aún no existe fila en user_plans (compatibilidad con cuentas antiguas)
    if (!$row) {
        $stmt2 = $db->prepare('SELECT plan, trial_ends_at FROM users WHERE id = ?');
        $stmt2->execute([$userId]);
        $row = $stmt2->fetch(PDO::FETCH_ASSOC);
    }

    $plan = $row['plan'] ?? 'free';
    if ($plan === 'pro' && !empty($row['trial_ends_at']) && (int)$row['trial_ends_at'] < time()) {
        $db->prepare("UPDATE user_plans SET plan = 'free', trial_ends_at = NULL WHERE user_id = ? AND tool = ?")
           ->execute([$userId, $tool]);
        return 'free';
    }
    return $plan;
}

function getUserPlans(string $userId): array {
    $stmt = getDb()->prepare('SELECT tool, plan FROM user_plans WHERE user_id = ?');
    $stmt->execute([$userId]);
    $rows  = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $plans = [];
    foreach ($rows as $r) $plans[$r['tool']] = $r['plan'];
    if (empty($plans)) {
        // Fallback para cuentas sin filas en user_plans
        $plans['blackbook'] = getUserPlan($userId, 'blackbook');
    }
    return $plans;
}

function getTrialEndsAt(string $userId, string $tool = 'blackbook'): ?int {
    $stmt = getDb()->prepare('SELECT trial_ends_at FROM user_plans WHERE user_id = ? AND tool = ?');
    $stmt->execute([$userId, $tool]);
    $row  = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $stmt2 = getDb()->prepare('SELECT trial_ends_at FROM users WHERE id = ?');
        $stmt2->execute([$userId]);
        $row = $stmt2->fetch(PDO::FETCH_ASSOC);
    }
    $val = $row['trial_ends_at'] ?? null;
    return $val !== null ? (int)$val : null;
}

function planAllows(string $userId, string $feature, string $tool = 'blackbook'): bool {
    $plan   = getUserPlan($userId, $tool);
    $limits = PLAN_LIMITS[$plan] ?? PLAN_LIMITS['free'];
    return !in_array($feature, $limits['lockedFeatures']);
}

function planDeny(string $feature): void {
    http_response_code(403);
    echo json_encode(['error' => "Plan insuficiente: la función '{$feature}' requiere plan Pro o superior"]);
    exit;
}

// ── Helpers internos ─────────────────────────────────────────────────────────

function _pgArrayToPhp(?string $pgArr): array {
    if (!$pgArr || $pgArr === '{}') return [];
    $inner = substr($pgArr, 1, -1);
    if ($inner === '') return [];
    return array_map(fn($v) => trim($v, '"'), str_getcsv($inner));
}

function _phpArrayToPg(array $arr): string {
    $escaped = array_map(fn($s) => '"' . str_replace('"', '\\"', (string)$s) . '"', $arr);
    return '{' . implode(',', $escaped) . '}';
}

function _pgBool(?string $v): ?bool {
    if ($v === null) return null;
    return $v === 't';
}

function _nullFloat($v): ?float {
    if ($v === null || $v === '') return null;
    return (float)$v;
}

function _mapSession(array $s): array {
    return [
        'id'                     => $s['id'],
        'tipoCita'               => $s['tipo_cita'],
        'fecha'                  => $s['fecha'],
        'hora'                   => $s['hora'],
        'descripcion'            => $s['descripcion'],
        'zona'                   => $s['zona'],
        'estilo'                 => $s['estilo'],
        'tamanyo'                => $s['tamanyo'],
        'tipoPrecio'             => $s['tipo_precio'],
        'precioHora'             => _nullFloat($s['precio_hora']),
        'precioPresupuestado'    => _nullFloat($s['precio_presupuestado']),
        'precioFinal'            => _nullFloat($s['precio_final']),
        'duracionEstimada'       => _nullFloat($s['duracion_estimada']),
        'horasReales'            => _nullFloat($s['horas_reales']),
        'senyaPagada'            => _nullFloat($s['senya_pagada']) ?? 0,
        'senyaCobradaEn'         => $s['senya_cobrada_en'],
        'totalCobrado'           => _nullFloat($s['total_cobrado']),
        'cobradoEnSesion'        => _nullFloat($s['cobrado_en_sesion']),
        'estado'                 => $s['estado'],
        'completadoEn'           => $s['completado_en'],
        'seguimientoTerminadoEn' => $s['seguimiento_terminado_en'],
        'senyaTransferida'       => _pgBool($s['senya_transferida'] ?? null),
        'notas'                  => $s['notas'],
        'historialNotas'         => json_decode($s['historial_notas'] ?? '[]', true) ?? [],
        'creadoEn'               => $s['creado_en'],
        'sesionesExtra'          => json_decode($s['sesiones_extra'] ?? '[]', true) ?? [],
    ];
}

function _mapPrefs(array $p): array {
    return [
        'nombreEstudio'        => $p['nombre_estudio'],
        'precioHora'           => _nullFloat($p['precio_hora']),
        'horaDefault'          => $p['hora_default'],
        'duracionDefault'      => _nullFloat($p['duracion_default']) ?? 2,
        'diasSeguimiento'      => (int)$p['dias_seguimiento'],
        'postsObjetivoSemana'  => (int)$p['posts_objetivo_semana'],
        'horaPublicacionPrime' => $p['hora_publicacion_prime'],
        'redesActivas'         => _pgArrayToPhp($p['redes_activas'] ?? '{"instagram"}'),
        'tema'                 => $p['tema'],
        'colorAccento'         => $p['color_acento'],
    ];
}

// ── Carga relacional ─────────────────────────────────────────────────────────

function loadPrefs(string $userId): array {
    $stmt = getDb()->prepare('SELECT * FROM user_prefs WHERE user_id = ?');
    $stmt->execute([$userId]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    return $p ? _mapPrefs($p) : [];
}

function loadData(string $userId): array {
    $db = getDb();

    $prefs = loadPrefs($userId);

    $sStmt = $db->prepare("
        SELECT s.*,
               COALESCE(
                   json_agg(
                       json_build_object('fecha', se.fecha::TEXT, 'hora', se.hora)
                       ORDER BY se.fecha, se.hora
                   ) FILTER (WHERE se.id IS NOT NULL),
                   '[]'
               ) AS sesiones_extra
        FROM sessions s
        LEFT JOIN session_extras se ON se.session_id = s.id
        WHERE s.user_id = ?
        GROUP BY s.id
        ORDER BY s.fecha ASC NULLS LAST
    ");
    $sStmt->execute([$userId]);
    $allSessions = $sStmt->fetchAll(PDO::FETCH_ASSOC);

    $cStmt = $db->prepare('SELECT * FROM clients WHERE user_id = ? ORDER BY nombre');
    $cStmt->execute([$userId]);
    $clientRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);

    $sessionsByClient = [];
    $practiceSessions = [];
    $eventSessions    = [];
    foreach ($allSessions as $s) {
        $mapped = _mapSession($s);
        if ($s['client_id'] === null) {
            if ($s['tipo_cita'] === 'practica') {
                $practiceSessions[] = $mapped;
            } else {
                $eventSessions[] = $mapped;
            }
        } else {
            $sessionsByClient[$s['client_id']][] = $mapped;
        }
    }

    $clients = [];
    foreach ($clientRows as $c) {
        $clients[] = [
            'id'          => $c['id'],
            'nombre'      => $c['nombre'],
            'email'       => $c['email'],
            'telefono'    => $c['telefono'],
            'instagram'   => $c['instagram'],
            'mayorDeEdad' => _pgBool($c['mayor_de_edad'] ?? null) ?? true,
            'pieles'      => $c['pieles'],
            'alergias'    => $c['alergias'],
            'historial'   => $c['historial'],
            'estado'      => $c['estado'],
            'procedencia' => $c['procedencia'],
            'tags'        => _pgArrayToPhp($c['tags'] ?? '{}'),
            'notas'       => $c['notas'],
            'creadoEn'    => $c['creado_en'],
            'sesiones'    => $sessionsByClient[$c['id']] ?? [],
        ];
    }

    $sesionesInternas = array_merge($practiceSessions, $eventSessions);

    $postStmt = $db->prepare('SELECT * FROM posts WHERE user_id = ? ORDER BY creado_en DESC');
    $postStmt->execute([$userId]);
    $posts = array_map(fn($p) => [
        'id'               => $p['id'],
        'tipo'             => $p['tipo'],
        'intencion'        => $p['intencion'],
        'plataforma'       => $p['plataforma'],
        'estado'           => $p['estado'],
        'fechaEdicion'     => $p['fecha_edicion'],
        'fechaPlanificada' => $p['fecha_planificada'],
        'horaPublicacion'  => $p['hora_publicacion'],
        'fechaPublicado'   => $p['fecha_publicado'],
        'sessionId'        => $p['session_id'],
        'hook'             => $p['hook'],
        'captionBorrador'  => $p['caption_borrador'],
        'creadoEn'         => $p['creado_en'],
    ], $postStmt->fetchAll(PDO::FETCH_ASSOC));

    $gStmt = $db->prepare('SELECT * FROM gastos WHERE user_id = ? ORDER BY fecha DESC');
    $gStmt->execute([$userId]);
    $gastos = array_map(fn($g) => [
        'id'        => $g['id'],
        'concepto'  => $g['descripcion'],
        'importe'   => (float)$g['cantidad'],
        'fecha'     => $g['fecha'],
        'categoria' => $g['categoria'],
    ], $gStmt->fetchAll(PDO::FETCH_ASSOC));

    return ['clients' => $clients, 'sesionesInternas' => $sesionesInternas, 'prefs' => $prefs, 'posts' => $posts, 'gastos' => $gastos];
}

// ── Escritura relacional ─────────────────────────────────────────────────────

function saveClients(string $userId, array $clients): void {
    $db = getDb();

    $realClientIds = [];
    $allSessionIds = [];
    foreach ($clients as $c) {
        $cid = $c['id'] ?? null;
        if (!$cid) continue;
        $realClientIds[] = $cid;
        foreach ($c['sesiones'] ?? [] as $s) {
            if ($s['id'] ?? null) $allSessionIds[] = $s['id'];
        }
    }

    $db->beginTransaction();
    try {
        // Solo borra sessions vinculadas a clientes reales (client_id IS NOT NULL)
        if ($allSessionIds) {
            $ph = implode(',', array_fill(0, count($allSessionIds), '?'));
            $db->prepare("DELETE FROM sessions WHERE user_id = ? AND client_id IS NOT NULL AND id NOT IN ($ph)")
               ->execute([$userId, ...$allSessionIds]);
        } else {
            $db->prepare("DELETE FROM sessions WHERE user_id = ? AND client_id IS NOT NULL")->execute([$userId]);
        }

        // Borrar clientes no presentes
        if ($realClientIds) {
            $ph = implode(',', array_fill(0, count($realClientIds), '?'));
            $db->prepare("DELETE FROM clients WHERE user_id = ? AND id NOT IN ($ph)")
               ->execute([$userId, ...$realClientIds]);
        } else {
            $db->prepare("DELETE FROM clients WHERE user_id = ?")->execute([$userId]);
        }

        foreach ($clients as $c) {
            $cid = $c['id'] ?? null;
            if (!$cid) continue;

            $db->prepare("
                INSERT INTO clients
                    (id, user_id, nombre, email, telefono, instagram, mayor_de_edad,
                     pieles, alergias, historial, estado, procedencia, tags, notas, creado_en)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT (id) DO UPDATE SET
                    nombre=excluded.nombre, email=excluded.email, telefono=excluded.telefono,
                    instagram=excluded.instagram, mayor_de_edad=excluded.mayor_de_edad,
                    pieles=excluded.pieles, alergias=excluded.alergias, historial=excluded.historial,
                    estado=excluded.estado, procedencia=excluded.procedencia, tags=excluded.tags,
                    notas=excluded.notas
            ")->execute([
                $cid, $userId,
                $c['nombre']      ?? '',
                $c['email']       ?: null,
                $c['telefono']    ?: null,
                $c['instagram']   ?: null,
                isset($c['mayorDeEdad']) ? ($c['mayorDeEdad'] ? 'true' : 'false') : 'true',
                $c['pieles']      ?: null,
                $c['alergias']    ?: null,
                $c['historial']   ?: null,
                $c['estado']      ?? 'Lead',
                $c['procedencia'] ?: null,
                _phpArrayToPg($c['tags'] ?? []),
                $c['notas']       ?: null,
                substr($c['creadoEn'] ?? '', 0, 10) ?: date('Y-m-d'),
            ]);

            foreach ($c['sesiones'] ?? [] as $s) {
                $sid = $s['id'] ?? null;
                if (!$sid) continue;

                $db->prepare("
                    INSERT INTO sessions
                        (id, user_id, client_id, tipo_cita, fecha, hora, descripcion, zona,
                         estilo, tamanyo, tipo_precio, precio_hora, precio_presupuestado, precio_final,
                         duracion_estimada, horas_reales, senya_pagada, senya_cobrada_en, total_cobrado,
                         cobrado_en_sesion, estado, completado_en, seguimiento_terminado_en,
                         senya_transferida, notas, historial_notas, creado_en)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                    ON CONFLICT (id) DO UPDATE SET
                        client_id=excluded.client_id, tipo_cita=excluded.tipo_cita,
                        fecha=excluded.fecha, hora=excluded.hora, descripcion=excluded.descripcion,
                        zona=excluded.zona, estilo=excluded.estilo, tamanyo=excluded.tamanyo,
                        tipo_precio=excluded.tipo_precio, precio_hora=excluded.precio_hora,
                        precio_presupuestado=excluded.precio_presupuestado,
                        precio_final=excluded.precio_final,
                        duracion_estimada=excluded.duracion_estimada,
                        horas_reales=excluded.horas_reales, senya_pagada=excluded.senya_pagada,
                        senya_cobrada_en=excluded.senya_cobrada_en,
                        total_cobrado=excluded.total_cobrado,
                        cobrado_en_sesion=excluded.cobrado_en_sesion, estado=excluded.estado,
                        completado_en=excluded.completado_en,
                        seguimiento_terminado_en=excluded.seguimiento_terminado_en,
                        senya_transferida=excluded.senya_transferida, notas=excluded.notas,
                        historial_notas=excluded.historial_notas
                ")->execute([
                    $sid, $userId, $cid,
                    $s['tipoCita']   ?? 'normal',
                    substr($s['fecha'] ?? '', 0, 10)               ?: null,
                    $s['hora']                                      ?: null,
                    $s['descripcion']                               ?: null,
                    $s['zona']                                      ?: null,
                    $s['estilo']                                    ?: null,
                    $s['tamanyo']                                   ?: null,
                    $s['tipoPrecio'] ?? 'cerrado',
                    _nullFloat($s['precioHora']          ?? null),
                    _nullFloat($s['precioPresupuestado'] ?? null),
                    _nullFloat($s['precioFinal']         ?? null),
                    _nullFloat($s['duracionEstimada']    ?? null),
                    _nullFloat($s['horasReales']         ?? null),
                    _nullFloat($s['senyaPagada']         ?? null) ?? 0,
                    substr($s['senyaCobradaEn'] ?? '', 0, 10)      ?: null,
                    _nullFloat($s['totalCobrado']        ?? null),
                    _nullFloat($s['cobradoEnSesion']     ?? null),
                    $s['estado']     ?? 'Pendiente',
                    substr($s['completadoEn']           ?? '', 0, 10) ?: null,
                    substr($s['seguimientoTerminadoEn'] ?? '', 0, 10) ?: null,
                    isset($s['senyaTransferida']) && $s['senyaTransferida'] !== null
                        ? ($s['senyaTransferida'] ? 'true' : 'false') : null,
                    $s['notas']      ?: null,
                    json_encode($s['historialNotas'] ?? []),
                    substr($s['creadoEn'] ?? '', 0, 10) ?: date('Y-m-d'),
                ]);

                // session_extras: borrar y reinsertar
                $db->prepare("DELETE FROM session_extras WHERE session_id = ?")->execute([$sid]);
                foreach ($s['sesionesExtra'] ?? [] as $extra) {
                    $fExtra = substr($extra['fecha'] ?? '', 0, 10);
                    $hExtra = $extra['hora'] ?? null;
                    if (!$fExtra || !$hExtra) continue;
                    $db->prepare("INSERT INTO session_extras (session_id, fecha, hora) VALUES (?,?,?)")
                       ->execute([$sid, $fExtra, $hExtra]);
                }
            }
        }

        $db->commit();
    } catch (\Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function saveSesionesInternas(string $userId, array $sesiones): void {
    $db = getDb();

    $ids = array_values(array_filter(array_column($sesiones, 'id')));

    $db->beginTransaction();
    try {
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM sessions WHERE user_id = ? AND client_id IS NULL AND id NOT IN ($ph)")
               ->execute([$userId, ...$ids]);
        } else {
            $db->prepare("DELETE FROM sessions WHERE user_id = ? AND client_id IS NULL")->execute([$userId]);
        }

        foreach ($sesiones as $s) {
            $sid = $s['id'] ?? null;
            if (!$sid) continue;

            $db->prepare("
                INSERT INTO sessions
                    (id, user_id, client_id, tipo_cita, fecha, hora, descripcion, zona,
                     estilo, tamanyo, tipo_precio, precio_hora, precio_presupuestado, precio_final,
                     duracion_estimada, horas_reales, senya_pagada, senya_cobrada_en, total_cobrado,
                     cobrado_en_sesion, estado, completado_en, seguimiento_terminado_en,
                     senya_transferida, notas, historial_notas, creado_en)
                VALUES (?,?,NULL,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT (id) DO UPDATE SET
                    tipo_cita=excluded.tipo_cita, fecha=excluded.fecha, hora=excluded.hora,
                    descripcion=excluded.descripcion, zona=excluded.zona, estilo=excluded.estilo,
                    tamanyo=excluded.tamanyo, tipo_precio=excluded.tipo_precio,
                    precio_hora=excluded.precio_hora,
                    precio_presupuestado=excluded.precio_presupuestado,
                    precio_final=excluded.precio_final,
                    duracion_estimada=excluded.duracion_estimada,
                    horas_reales=excluded.horas_reales, senya_pagada=excluded.senya_pagada,
                    senya_cobrada_en=excluded.senya_cobrada_en, total_cobrado=excluded.total_cobrado,
                    cobrado_en_sesion=excluded.cobrado_en_sesion, estado=excluded.estado,
                    completado_en=excluded.completado_en,
                    seguimiento_terminado_en=excluded.seguimiento_terminado_en,
                    senya_transferida=excluded.senya_transferida, notas=excluded.notas,
                    historial_notas=excluded.historial_notas
            ")->execute([
                $sid, $userId,
                $s['tipoCita']   ?? 'practica',
                substr($s['fecha'] ?? '', 0, 10)               ?: null,
                $s['hora']                                      ?: null,
                $s['descripcion']                               ?: null,
                $s['zona']                                      ?: null,
                $s['estilo']                                    ?: null,
                $s['tamanyo']                                   ?: null,
                $s['tipoPrecio'] ?? 'cerrado',
                _nullFloat($s['precioHora']          ?? null),
                _nullFloat($s['precioPresupuestado'] ?? null),
                _nullFloat($s['precioFinal']         ?? null),
                _nullFloat($s['duracionEstimada']    ?? null),
                _nullFloat($s['horasReales']         ?? null),
                _nullFloat($s['senyaPagada']         ?? null) ?? 0,
                substr($s['senyaCobradaEn'] ?? '', 0, 10)      ?: null,
                _nullFloat($s['totalCobrado']        ?? null),
                _nullFloat($s['cobradoEnSesion']     ?? null),
                $s['estado']     ?? 'Pendiente',
                substr($s['completadoEn']           ?? '', 0, 10) ?: null,
                substr($s['seguimientoTerminadoEn'] ?? '', 0, 10) ?: null,
                isset($s['senyaTransferida']) && $s['senyaTransferida'] !== null
                    ? ($s['senyaTransferida'] ? 'true' : 'false') : null,
                $s['notas']      ?: null,
                json_encode($s['historialNotas'] ?? []),
                substr($s['creadoEn'] ?? '', 0, 10) ?: date('Y-m-d'),
            ]);

            $db->prepare("DELETE FROM session_extras WHERE session_id = ?")->execute([$sid]);
            foreach ($s['sesionesExtra'] ?? [] as $extra) {
                $fExtra = substr($extra['fecha'] ?? '', 0, 10);
                $hExtra = $extra['hora'] ?? null;
                if (!$fExtra || !$hExtra) continue;
                $db->prepare("INSERT INTO session_extras (session_id, fecha, hora) VALUES (?,?,?)")
                   ->execute([$sid, $fExtra, $hExtra]);
            }
        }

        $db->commit();
    } catch (\Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function savePrefs(string $userId, array $prefs): void {
    getDb()->prepare("
        INSERT INTO user_prefs
            (user_id, nombre_estudio, precio_hora, hora_default, duracion_default,
             dias_seguimiento, posts_objetivo_semana, hora_publicacion_prime,
             redes_activas, tema, color_acento)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)
        ON CONFLICT (user_id) DO UPDATE SET
            nombre_estudio=excluded.nombre_estudio, precio_hora=excluded.precio_hora,
            hora_default=excluded.hora_default, duracion_default=excluded.duracion_default,
            dias_seguimiento=excluded.dias_seguimiento,
            posts_objetivo_semana=excluded.posts_objetivo_semana,
            hora_publicacion_prime=excluded.hora_publicacion_prime,
            redes_activas=excluded.redes_activas, tema=excluded.tema,
            color_acento=excluded.color_acento
    ")->execute([
        $userId,
        $prefs['nombreEstudio']        ?: null,
        _nullFloat($prefs['precioHora']       ?? null),
        $prefs['horaDefault']          ?? '16:00',
        _nullFloat($prefs['duracionDefault']  ?? null) ?? 2,
        isset($prefs['diasSeguimiento'])     ? (int)$prefs['diasSeguimiento']     : 14,
        isset($prefs['postsObjetivoSemana']) ? (int)$prefs['postsObjetivoSemana'] : 4,
        $prefs['horaPublicacionPrime'] ?? '22:00',
        _phpArrayToPg($prefs['redesActivas'] ?? ['instagram']),
        $prefs['tema']                 ?? 'sistema',
        $prefs['colorAccento']         ?? 'amber',
    ]);
}

function savePosts(string $userId, array $posts): void {
    $db = getDb();
    $db->beginTransaction();
    try {
        $ids = array_values(array_filter(array_column($posts, 'id')));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM posts WHERE user_id = ? AND id NOT IN ($ph)")
               ->execute([$userId, ...$ids]);
        } else {
            $db->prepare("DELETE FROM posts WHERE user_id = ?")->execute([$userId]);
        }
        foreach ($posts as $p) {
            if (!($p['id'] ?? null)) continue;
            $db->prepare("
                INSERT INTO posts
                    (id, user_id, tipo, intencion, plataforma, estado,
                     fecha_edicion, fecha_planificada, hora_publicacion, fecha_publicado,
                     session_id, hook, caption_borrador, creado_en)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT (id) DO UPDATE SET
                    tipo=excluded.tipo, intencion=excluded.intencion, plataforma=excluded.plataforma,
                    estado=excluded.estado, fecha_edicion=excluded.fecha_edicion,
                    fecha_planificada=excluded.fecha_planificada,
                    hora_publicacion=excluded.hora_publicacion,
                    fecha_publicado=excluded.fecha_publicado, session_id=excluded.session_id,
                    hook=excluded.hook, caption_borrador=excluded.caption_borrador
            ")->execute([
                $p['id'], $userId,
                $p['tipo']             ?? '',
                $p['intencion']        ?? '',
                $p['plataforma']       ?? '',
                $p['estado']           ?? 'idea',
                substr($p['fechaEdicion']     ?? '', 0, 10) ?: null,
                substr($p['fechaPlanificada'] ?? '', 0, 10) ?: null,
                $p['horaPublicacion']  ?: null,
                substr($p['fechaPublicado']   ?? '', 0, 10) ?: null,
                ($p['sessionId']       ?? null) ?: null,
                ($p['hook']            ?? null) ?: null,
                ($p['captionBorrador'] ?? null) ?: null,
                substr($p['creadoEn']  ?? '', 0, 10) ?: date('Y-m-d'),
            ]);
        }
        $db->commit();
    } catch (\Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function saveGastos(string $userId, array $gastos): void {
    $db = getDb();
    $db->beginTransaction();
    try {
        $ids = array_values(array_filter(array_column($gastos, 'id')));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("DELETE FROM gastos WHERE user_id = ? AND id NOT IN ($ph)")
               ->execute([$userId, ...$ids]);
        } else {
            $db->prepare("DELETE FROM gastos WHERE user_id = ?")->execute([$userId]);
        }
        foreach ($gastos as $g) {
            if (!($g['id'] ?? null)) continue;
            $db->prepare("
                INSERT INTO gastos (id, user_id, descripcion, cantidad, fecha, categoria)
                VALUES (?,?,?,?,?,?)
                ON CONFLICT (id) DO UPDATE SET
                    descripcion=excluded.descripcion, cantidad=excluded.cantidad,
                    fecha=excluded.fecha, categoria=excluded.categoria
            ")->execute([
                (string)$g['id'], $userId,
                $g['concepto'] ?? $g['descripcion'] ?? '',
                (float)($g['importe'] ?? $g['cantidad'] ?? 0),
                substr($g['fecha'] ?? '', 0, 10) ?: date('Y-m-d'),
                $g['categoria'] ?: null,
            ]);
        }
        $db->commit();
    } catch (\Exception $e) {
        $db->rollBack();
        throw $e;
    }
}
