#!/usr/bin/env node
// Script de deploy para api.evilgrow.com
// Uso: npm run publish
// Pasos:
//   1. Empaqueta api.php, lib/, routes/, vendor/ en un tar
//   2. Sube al servidor vía scp (pedirá contraseña SSH)
//   3. Extrae + permisos + backup de BD vía ssh (pedirá contraseña SSH)
//
// NOTA primera vez en servidor:
//   - Crear /var/www/api.evilgrow.com/config.php con las credenciales de producción
//   - Crear el vhost de Nginx para api.evilgrow.com
//   - Si hay imágenes existentes en blackbook.evilgrow.com/images/, migrarlas:
//     sudo cp -r /var/www/blackbook.evilgrow.com/images/ /var/www/api.evilgrow.com/

import { execSync }                            from 'child_process';
import { copyFileSync, mkdirSync, readdirSync, existsSync } from 'fs';
import { join }                                from 'path';

const SERVER  = 'ubuntu@51.178.25.3';
const WEBROOT = '/var/www/api.evilgrow.com';
const TMP_TAR = '/tmp/evilgrow_api_dist.tar.gz';
const DIST    = 'dist';

const run = (cmd) => execSync(cmd, { stdio: 'inherit', shell: 'bash' });

function copyDir(src, dest) {
    mkdirSync(dest, { recursive: true });
    for (const entry of readdirSync(src, { withFileTypes: true })) {
        const s = join(src, entry.name);
        const d = join(dest, entry.name);
        if (entry.isDirectory()) copyDir(s, d);
        else copyFileSync(s, d);
    }
}

if (!existsSync('vendor')) {
    console.error('\n✗ No existe vendor/. Ejecuta: composer install\n');
    process.exit(1);
}

// ── 1. Empaquetar ─────────────────────────────────────────
console.log('\n[1/3] Empaquetando...');
mkdirSync(DIST, { recursive: true });
copyFileSync('api.php',    `${DIST}/api.php`);
copyDir('lib',             `${DIST}/lib`);
copyDir('routes',          `${DIST}/routes`);
copyDir('scripts',         `${DIST}/scripts`);
copyDir('vendor',          `${DIST}/vendor`);

run(`tar -czf ${TMP_TAR} -C ${DIST} .`);

// ── 2. Subir tar vía scp ──────────────────────────────────
console.log('\n[2/3] Subiendo archivos (pedirá contraseña SSH)...');
run(`scp ${TMP_TAR} ${SERVER}:${TMP_TAR}`);

// ── 3. Backup BD + extraer + permisos ────────────────────
console.log('\n[3/3] Desplegando en servidor (pedirá contraseña SSH)...');
const remoteCmd = [
    `mkdir -p ${WEBROOT}/backups ${WEBROOT}/logs ${WEBROOT}/images`,
    `if [ -f ${WEBROOT}/scripts/pg_backup.php ]; then php ${WEBROOT}/scripts/pg_backup.php; else echo "Sin backup script — saltando backup"; fi`,
    `tar -xzf ${TMP_TAR} -C ${WEBROOT}/`,
    `rm -f ${TMP_TAR}`,
    `sudo chown -R ubuntu:www-data ${WEBROOT}/`,
    `sudo chmod -R 775 ${WEBROOT}/`,
].join(' && ');

run(`ssh ${SERVER} '${remoteCmd}'`);

console.log('\n✓ api.evilgrow.com desplegado.\n');
