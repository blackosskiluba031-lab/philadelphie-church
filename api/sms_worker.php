<?php
// api/sms_worker.php
// Point d'entrée HTTP asynchrone pour traiter la file d'attente SMS en arrière-plan

@ignore_user_abort(true);
@set_time_limit(120);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_helpers.php';
require_once __DIR__ . '/../includes/sms_gateway.php';

$cfg = get_sms_config();
$providedSecret = $_REQUEST['token'] ?? ($_SERVER['HTTP_X_SMS_TOKEN'] ?? '');
$isValidToken = ($providedSecret !== '' && hash_equals($cfg['worker_secret'], $providedSecret));
$isAuthorizedAdmin = function_exists('is_logged_in') && is_logged_in() && function_exists('has_role') && has_role(ROLE_MEDIA);

if (!$isAuthorizedAdmin && !$isValidToken) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Accès non autorisé.']);
    exit;
}

$batch = isset($_REQUEST['batch']) ? (int)$_REQUEST['batch'] : 50;
$result = process_sms_queue($batch);

echo json_encode([
    'success'   => true,
    'processed' => $result['processed'],
    'sent'      => $result['sent'],
    'failed'    => $result['failed'],
    'remaining' => $result['remaining'],
]);
