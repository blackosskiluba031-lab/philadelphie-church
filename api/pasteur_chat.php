<?php
// api/pasteur_chat.php
// API JSON temps réel pour le Chat avec le Pasteur (côté Public & côté Admin Pasteur)

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_helpers.php';
require_once __DIR__ . '/../includes/pasteur_chat.php';

ensure_pasteur_chat_tables();

$mode = $_REQUEST['mode'] ?? 'user'; // 'admin' ou 'user'
$action = $_REQUEST['action'] ?? 'messages';
$convId = (int)($_REQUEST['conversation_id'] ?? 0);

$isAdminPastor = function_exists('is_logged_in') && is_logged_in() && function_exists('has_role') && has_role([ROLE_RESPONSABLE, ROLE_DEVELOPPEUR]);

if ($mode === 'admin' && !$isAdminPastor) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Accès réservé au Pasteur.']);
    exit;
}

if ($convId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Conversation invalide.']);
    exit;
}

$stmtConv = db()->prepare("SELECT * FROM messages_pasteur WHERE id = ?");
$stmtConv->execute([$convId]);
$conv = $stmtConv->fetch();

if (!$conv) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Conversation introuvable.']);
    exit;
}

// Vérification d'accès côté visiteur public (token cookie ou liste d'IDs autorisés par code d'accès)
if ($mode !== 'admin') {
    $visitorToken = trim((string)($_COOKIE['eglise_pasteur_token'] ?? ''));
    $extraIdsRaw  = trim((string)($_COOKIE['eglise_pasteur_ids'] ?? ''));
    $extraIds     = array_filter(array_map('intval', $extraIdsRaw ? explode(',', $extraIdsRaw) : []));
    $ownsByToken  = ($visitorToken !== '' && !empty($conv['chat_token']) && hash_equals($conv['chat_token'], $visitorToken));
    $ownsById     = in_array($convId, $extraIds, true);

    if (!$ownsByToken && !$ownsById) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Accès refusé à cette discussion confidentielle.']);
        exit;
    }
}

// Action GET : récupérer les messages et marquer comme lus
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'messages') {
    if ($mode === 'admin') {
        db()->prepare("UPDATE messages_pasteur SET unread_for_pastor = 0, statut = CASE WHEN statut = 'non_lu' THEN 'en_cours' ELSE statut END WHERE id = ?")->execute([$convId]);
    } else {
        db()->prepare("UPDATE messages_pasteur SET unread_for_user = 0 WHERE id = ?")->execute([$convId]);
    }

    $messages = get_pasteur_chat_messages($convId);
    echo json_encode([
        'success'  => true,
        'messages' => $messages,
        'statut'   => $conv['statut'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Action POST : envoyer un message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Session expirée, veuillez recharger la page.']);
        exit;
    }

    $text = trim((string)($_POST['message'] ?? ''));
    if ($text === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Le message est vide.']);
        exit;
    }

    $senderType = ($mode === 'admin') ? 'pasteur' : 'fidele';
    $res = append_pasteur_chat_message($convId, $senderType, $text);

    if ($senderType === 'pasteur' && $res['success']) {
        log_admin_action(current_user()['id'], 'Réponse chat pastorale', ['conversation_id' => $convId, 'sms_notified' => $res['sms_notified']]);
    }

    $messages = get_pasteur_chat_messages($convId);
    echo json_encode([
        'success'      => $res['success'],
        'sms_notified' => $res['sms_notified'] ?? false,
        'messages'     => $messages,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Action non reconnue.']);
