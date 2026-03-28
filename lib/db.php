<?php

function getDb(): PDO {
    static $db = null;
    if ($db) return $db;
    $db = new PDO('pgsql:host=' . PG_HOST . ';dbname=' . PG_DBNAME, PG_USER, PG_PASSWORD);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    _pgMigrate($db);
    return $db;
}

// Migraciones para PostgreSQL — cada entrada se aplica exactamente una vez
// Si el usuario de BD no tiene permisos CREATE, las migraciones se omiten sin romper la app
function _pgMigrate(PDO $db): void {
    // Intentar crear la tabla de tracking; si falla por permisos, salir silenciosamente
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
            name TEXT PRIMARY KEY,
            applied_at BIGINT NOT NULL
        )");
    } catch (\Exception $e) {
        logError('_pgMigrate: sin permisos CREATE — ' . $e->getMessage());
        return;
    }

    $migrations = [
        '001_esquema_inicial' => "
            CREATE TABLE IF NOT EXISTS users (
                id TEXT PRIMARY KEY,
                nombre TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'user',
                activo INTEGER NOT NULL DEFAULT 1,
                via_invite INTEGER NOT NULL DEFAULT 0,
                plan TEXT NOT NULL DEFAULT 'free'
            );
            CREATE TABLE IF NOT EXISTS tokens (
                token TEXT PRIMARY KEY,
                user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                expires_at BIGINT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_tokens_user ON tokens(user_id);
            CREATE TABLE IF NOT EXISTS user_data (
                user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                clients_json TEXT NOT NULL DEFAULT '[]',
                prefs_json TEXT NOT NULL DEFAULT '{}',
                posts_json TEXT NOT NULL DEFAULT '[]',
                gastos_json TEXT NOT NULL DEFAULT '[]',
                storage_bytes BIGINT NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS images (
                id TEXT PRIMARY KEY,
                user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                session_id TEXT NOT NULL,
                tipo TEXT NOT NULL DEFAULT 'Referencia',
                nombre TEXT NOT NULL DEFAULT '',
                mime TEXT NOT NULL DEFAULT 'image/jpeg',
                created_at BIGINT NOT NULL DEFAULT EXTRACT(EPOCH FROM NOW())::BIGINT
            );
            CREATE INDEX IF NOT EXISTS idx_images_user_session ON images(user_id, session_id);
            CREATE TABLE IF NOT EXISTS invitations (
                token TEXT PRIMARY KEY,
                created_by TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                created_at BIGINT NOT NULL DEFAULT EXTRACT(EPOCH FROM NOW())::BIGINT,
                used INTEGER NOT NULL DEFAULT 0,
                plan TEXT NOT NULL DEFAULT 'free',
                invite_role TEXT NOT NULL DEFAULT 'user'
            );
            CREATE TABLE IF NOT EXISTS password_reset_tokens (
                token TEXT PRIMARY KEY,
                user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                expires_at BIGINT NOT NULL
            );
        ",
        '002_login_attempts' => "
            CREATE TABLE IF NOT EXISTS login_attempts (
                ip TEXT NOT NULL,
                attempted_at BIGINT NOT NULL
            )
        ",
        '002b_login_attempts_idx' => "
            CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_time ON login_attempts(ip, attempted_at)
        ",
        '003_user_data_storage_bytes' => "
            ALTER TABLE user_data ADD COLUMN IF NOT EXISTS storage_bytes BIGINT NOT NULL DEFAULT 0
        ",
        '004_new_schema' => "
            CREATE TABLE IF NOT EXISTS clients (
                id            TEXT PRIMARY KEY,
                user_id       TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                nombre        TEXT NOT NULL,
                email         TEXT,
                telefono      TEXT,
                instagram     TEXT,
                mayor_de_edad BOOLEAN DEFAULT TRUE,
                pieles        TEXT,
                alergias      TEXT,
                historial     TEXT,
                estado        TEXT NOT NULL DEFAULT 'Lead',
                procedencia   TEXT,
                tags          TEXT[] NOT NULL DEFAULT '{}',
                notas         TEXT,
                creado_en     TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );
            CREATE INDEX IF NOT EXISTS idx_clients_user ON clients(user_id);

            CREATE TABLE IF NOT EXISTS sessions (
                id                       TEXT PRIMARY KEY,
                user_id                  TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                client_id                TEXT REFERENCES clients(id) ON DELETE SET NULL,
                tipo_cita                TEXT NOT NULL DEFAULT 'normal',
                fecha                    DATE,
                hora                     TEXT,
                descripcion              TEXT,
                zona                     TEXT,
                estilo                   TEXT,
                tamanyo                  TEXT,
                tipo_precio              TEXT DEFAULT 'cerrado',
                precio_hora              NUMERIC(10,2),
                precio_presupuestado     NUMERIC(10,2),
                precio_final             NUMERIC(10,2),
                duracion_estimada        NUMERIC(4,2),
                horas_reales             NUMERIC(4,2),
                senya_pagada             NUMERIC(10,2) DEFAULT 0,
                senya_cobrada_en         DATE,
                total_cobrado            NUMERIC(10,2),
                cobrado_en_sesion        NUMERIC(10,2),
                estado                   TEXT NOT NULL DEFAULT 'Pendiente',
                completado_en            DATE,
                seguimiento_terminado_en DATE,
                senya_transferida        BOOLEAN,
                notas                    TEXT,
                historial_notas          JSONB NOT NULL DEFAULT '[]',
                creado_en                TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );
            CREATE INDEX IF NOT EXISTS idx_sessions_user   ON sessions(user_id);
            CREATE INDEX IF NOT EXISTS idx_sessions_client ON sessions(client_id);

            CREATE TABLE IF NOT EXISTS session_extras (
                id         SERIAL PRIMARY KEY,
                session_id TEXT NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
                fecha      DATE NOT NULL,
                hora       TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_session_extras_session ON session_extras(session_id);

            CREATE TABLE IF NOT EXISTS user_prefs (
                user_id                TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                nombre_estudio         TEXT,
                precio_hora            NUMERIC(10,2),
                hora_default           TEXT DEFAULT '16:00',
                duracion_default       NUMERIC(4,2) DEFAULT 2,
                dias_seguimiento       INTEGER DEFAULT 14,
                posts_objetivo_semana  INTEGER DEFAULT 4,
                hora_publicacion_prime TEXT DEFAULT '22:00',
                redes_activas          TEXT[] DEFAULT ARRAY['instagram'],
                tema                   TEXT DEFAULT 'sistema',
                color_acento           TEXT DEFAULT 'amber'
            );

            CREATE TABLE IF NOT EXISTS posts (
                id               TEXT PRIMARY KEY,
                user_id          TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                tipo             TEXT NOT NULL,
                intencion        TEXT NOT NULL,
                plataforma       TEXT NOT NULL,
                estado           TEXT NOT NULL DEFAULT 'idea',
                fecha_edicion    DATE,
                fecha_planificada DATE,
                hora_publicacion TEXT DEFAULT '22:00',
                fecha_publicado  DATE,
                session_id       TEXT REFERENCES sessions(id) ON DELETE SET NULL,
                hook             TEXT,
                caption_borrador TEXT,
                creado_en        DATE NOT NULL DEFAULT CURRENT_DATE
            );
            CREATE INDEX IF NOT EXISTS idx_posts_user ON posts(user_id);

            CREATE TABLE IF NOT EXISTS gastos (
                id          TEXT PRIMARY KEY,
                user_id     TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                descripcion TEXT NOT NULL,
                cantidad    NUMERIC(10,2) NOT NULL,
                fecha       DATE NOT NULL,
                categoria   TEXT,
                creado_en   TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );
            CREATE INDEX IF NOT EXISTS idx_gastos_user ON gastos(user_id);
        ",
        '005_storage_to_users' => "
            ALTER TABLE users ADD COLUMN IF NOT EXISTS storage_bytes BIGINT NOT NULL DEFAULT 0;
            UPDATE users u SET storage_bytes = COALESCE(
                (SELECT ud.storage_bytes FROM user_data ud WHERE ud.user_id = u.id), 0
            );
            DROP TABLE IF EXISTS user_data;
        ",
        '006_rename_estados' => "
            UPDATE sessions SET estado = 'Por confirmar' WHERE estado = 'Pendiente';
            UPDATE sessions SET estado = CASE WHEN fecha IS NOT NULL THEN 'Confirmada' ELSE 'Por confirmar' END WHERE estado = 'En proceso';
            UPDATE sessions SET estado = 'Confirmada'  WHERE estado = 'Confirmado';
            UPDATE sessions SET estado = 'Completada'  WHERE estado = 'Completado';
            UPDATE sessions SET estado = 'Cancelada'   WHERE estado = 'Cancelado';
        ",
        '007_estados_auto' => "
            UPDATE sessions SET estado = 'En espera'  WHERE estado = 'Por confirmar' AND fecha IS NULL AND COALESCE(senya_pagada, 0) = 0;
            UPDATE sessions SET estado = 'Confirmada' WHERE estado = 'Por confirmar' AND fecha IS NOT NULL AND COALESCE(senya_pagada, 0) > 0;
        ",
        '008_estados_auto_v2' => "
            UPDATE sessions SET estado = 'Por confirmar' WHERE estado = 'En espera' AND COALESCE(senya_pagada, 0) > 0;
        ",
        '009_trial_ends_at' => "
            ALTER TABLE users ADD COLUMN IF NOT EXISTS trial_ends_at BIGINT DEFAULT NULL;
        ",
        '010_stripe' => "
            ALTER TABLE users ADD COLUMN IF NOT EXISTS stripe_customer_id TEXT DEFAULT NULL;
            ALTER TABLE users ADD COLUMN IF NOT EXISTS stripe_subscription_id TEXT DEFAULT NULL;
            CREATE UNIQUE INDEX IF NOT EXISTS idx_users_stripe_customer ON users(stripe_customer_id)
                WHERE stripe_customer_id IS NOT NULL;
        ",
        '011_invite_tag' => "
            ALTER TABLE invitations ADD COLUMN IF NOT EXISTS tag TEXT DEFAULT NULL;
        ",
        '012_subscription_renews_at' => "
            ALTER TABLE users ADD COLUMN IF NOT EXISTS subscription_renews_at BIGINT DEFAULT NULL;
        ",
        '013_threshold' => "
            CREATE TABLE IF NOT EXISTS threshold_profiles (
                id              SERIAL PRIMARY KEY,
                user_id         TEXT REFERENCES users(id) ON DELETE CASCADE,
                username        TEXT UNIQUE NOT NULL,
                display_name    TEXT,
                bio             TEXT,
                avatar_url      TEXT,
                links           JSONB DEFAULT '[]',
                agenda_abierta  BOOLEAN DEFAULT true,
                agenda_cerrada_msg TEXT DEFAULT 'La agenda está cerrada por el momento.',
                theme           JSONB DEFAULT '{}',
                activo          BOOLEAN DEFAULT true,
                creado_en       TIMESTAMPTZ DEFAULT NOW()
            );
            ALTER TABLE sessions ADD COLUMN IF NOT EXISTS fuente TEXT DEFAULT 'blackbook';
        ",
        '014_threshold_titulo' => "
            ALTER TABLE threshold_profiles ADD COLUMN IF NOT EXISTS titulo TEXT;
        ",
        '015_user_plans' => "
            CREATE TABLE IF NOT EXISTS user_plans (
                user_id                TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                tool                   TEXT NOT NULL,
                plan                   TEXT NOT NULL DEFAULT 'free',
                trial_ends_at          BIGINT,
                stripe_customer_id     TEXT,
                stripe_subscription_id TEXT,
                subscription_renews_at BIGINT,
                PRIMARY KEY (user_id, tool)
            );
            INSERT INTO user_plans (user_id, tool, plan, trial_ends_at, stripe_customer_id, stripe_subscription_id, subscription_renews_at)
            SELECT id, 'blackbook', plan, trial_ends_at, stripe_customer_id, stripe_subscription_id, subscription_renews_at
            FROM users
            ON CONFLICT DO NOTHING;
        ",
        '016_google_id' => "
            ALTER TABLE users ADD COLUMN IF NOT EXISTS google_id TEXT DEFAULT NULL;
            CREATE UNIQUE INDEX IF NOT EXISTS idx_users_google_id ON users(google_id) WHERE google_id IS NOT NULL;
            ALTER TABLE users ALTER COLUMN password_hash DROP NOT NULL;
        ",
    ];

    foreach ($migrations as $name => $sql) {
        $stmt = $db->prepare("SELECT 1 FROM schema_migrations WHERE name = ?");
        $stmt->execute([$name]);
        if ($stmt->fetch()) continue;
        try {
            $db->exec($sql);
            $db->prepare("INSERT INTO schema_migrations (name, applied_at) VALUES (?, ?)")->execute([$name, time()]);
        } catch (\Exception $e) {
            logError("_pgMigrate [{$name}]: " . $e->getMessage());
        }
    }
}
