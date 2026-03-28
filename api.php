<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/logger.php';
require_once __DIR__ . '/vendor/autoload.php';
\Stripe\Stripe::setApiKey(STRIPE_SECRET_KEY);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', defined('LOG_FILE') ? LOG_FILE : __DIR__ . '/logs/app.log');

$allowedOrigins = [
    'https://blackbook.evilgrow.com',
    'https://threshold.evilgrow.com',
    'https://calculator.evilgrow.com',
    'https://evilgrow.com',
    'https://www.evilgrow.com',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$corsOrigin = in_array($origin, $allowedOrigins) ? $origin : $allowedOrigins[0];

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: ' . $corsOrigin);
header('Vary: Origin');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

if (defined('MAINTENANCE_MODE') && MAINTENANCE_MODE) {
    http_response_code(503);
    echo json_encode(['error' => 'Servicio en mantenimiento. Vuelve en unos minutos.']);
    exit;
}

set_exception_handler(function (\Throwable $e) use ($corsOrigin) {
    logError('EXCEPTION ' . get_class($e) . ': ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: ' . $corsOrigin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Authorization, Content-Type');
    }
    echo json_encode(['error' => $e->getMessage()]);
});

$method    = $_SERVER['REQUEST_METHOD'];
$rawInput  = file_get_contents('php://input'); // guardado antes de json_decode para el webhook de Stripe
$body      = [];
$action    = $_GET['action'] ?? '';
if ($method !== 'GET') {
    $body   = json_decode($rawInput, true) ?? [];
    if ($action === '') $action = $body['action'] ?? '';
}

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/data.php';

// ── Enrutador por dominio ─────────────────────────────────
$authActions      = ['login', 'register', 'register_invite', 'invite_info', 'forgot_password', 'do_reset_password', 'google_auth'];
$imageActions     = ['image', 'upload_image', 'delete_image'];
$adminActions     = ['list_users', 'create_user', 'delete_user', 'toggle_user', 'reset_password',
                     'create_invite', 'list_invites', 'delete_invite', 'update_invite_tag', 'set_user_plan'];
$billingActions   = ['create_checkout', 'billing_portal', 'stripe_webhook'];
$thresholdActions = ['threshold_perfil', 'threshold_avatar', 'threshold_solicitud', 'threshold_config', 'threshold_config_save', 'threshold_upload_avatar', 'threshold_toggle_agenda'];
if (in_array($action, $authActions)) {
    require __DIR__ . '/routes/auth.php';
} elseif (in_array($action, $imageActions)) {
    require __DIR__ . '/routes/images.php';
} elseif (in_array($action, $adminActions)) {
    require __DIR__ . '/routes/admin.php';
} elseif (in_array($action, $billingActions)) {
    require __DIR__ . '/routes/billing.php';
} elseif (in_array($action, $thresholdActions)) {
    require __DIR__ . '/routes/threshold.php';
} elseif ($action === 'reset_dev_data') {
    require __DIR__ . '/routes/dev.php';
} else {
    require __DIR__ . '/routes/data.php';
}

http_response_code(404);
echo json_encode(['error' => 'Not found']);
