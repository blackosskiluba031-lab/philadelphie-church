<?php
// includes/sms_gateway.php
// Passerelle SMS multi-fournisseurs + file d'attente pour diffusion en arrière-plan

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/db_helpers.php';

/**
 * Crée automatiquement la table sms_queue si elle n'existe pas encore
 * (compatible MySQL / TiDB Cloud sans migration manuelle)
 */
function ensure_sms_tables(): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        db()->exec("
            CREATE TABLE IF NOT EXISTS `sms_queue` (
                `id` BIGINT NOT NULL AUTO_INCREMENT,
                `annonce_id` INT DEFAULT NULL,
                `fidele_id` INT DEFAULT NULL,
                `destinataire_nom` VARCHAR(120) DEFAULT NULL,
                `telephone` VARCHAR(40) NOT NULL,
                `message` TEXT NOT NULL,
                `provider` VARCHAR(40) NOT NULL DEFAULT 'simulation',
                `statut` ENUM('en_attente','en_cours','envoye','echoue') NOT NULL DEFAULT 'en_attente',
                `tentatives` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `reponse_api` TEXT DEFAULT NULL,
                `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                `sent_at` DATETIME DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_sms_statut_id` (`statut`, `id`),
                KEY `idx_sms_annonce` (`annonce_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Exception $e) {
        error_log('Erreur ensure_sms_tables: ' . $e->getMessage());
    }
}

/**
 * Récupère la configuration de la passerelle SMS depuis la table parametres
 */
function get_sms_config(): array {
    $secret = get_param('sms_worker_secret', '');
    if (empty($secret)) {
        try {
            $secret = bin2hex(random_bytes(16));
            set_param('sms_worker_secret', $secret, 'Jeton secret interne pour le worker SMS en arrière-plan');
        } catch (Exception $e) {
            $secret = hash('sha256', __DIR__ . php_uname());
        }
    }

    $envUser = getenv('SMSGATE_USER') ?: '';
    $envPass = getenv('SMSGATE_PASS') ?: '';

    return [
        'enabled'      => get_param('sms_enabled', '0') === '1',
        'auto_annonces'=> get_param('sms_auto_annonces', '1') === '1',
        'provider'     => get_param('sms_provider', 'simulation'),
        'sender_id'    => get_param('sms_sender_id', '0995239872'),
        'country_code' => get_param('sms_default_country_code', '+243'),
        'api_url'      => get_param('sms_api_url', ''),
        'api_user'     => $envUser !== '' ? $envUser : get_param('sms_api_user', ''),
        'api_key'      => $envPass !== '' ? $envPass : get_param('sms_api_key', ''),
        'sim_number'   => (int)get_param('sms_sim_number', '0'),
        'worker_secret'=> $secret,
    ];
}

/**
 * Normalise un numéro de téléphone vers le format international E.164 (ex: +243990945558)
 */
function normalize_phone_e164(string $rawPhone, string $defaultCountryCode = '+243'): string {
    $cleaned = preg_replace('/[^\d+]/', '', trim($rawPhone));
    if (empty($cleaned)) {
        return '';
    }

    $cc = '+' . preg_replace('/\D/', '', $defaultCountryCode ?: '+243');
    if ($cc === '+') {
        $cc = '+243';
    }
    $ccDigits = ltrim($cc, '+');

    if (str_starts_with($cleaned, '00')) {
        $cleaned = '+' . substr($cleaned, 2);
    } elseif (str_starts_with($cleaned, '+')) {
        // Déjà en format international
    } elseif (str_starts_with($cleaned, '0')) {
        // Numéro local type 0990945558 -> +243990945558
        $cleaned = $cc . ltrim($cleaned, '0');
    } elseif (str_starts_with($cleaned, $ccDigits) && strlen($cleaned) >= 11) {
        $cleaned = '+' . $cleaned;
    } else {
        $cleaned = $cc . $cleaned;
    }

    $digitsOnly = preg_replace('/\D/', '', $cleaned);
    if (strlen($digitsOnly) < 8 || strlen($digitsOnly) > 15) {
        return '';
    }

    return '+' . $digitsOnly;
}

/**
 * Construit le texte SMS concis à partir d'une annonce
 */
function build_annonce_sms_text(string $titre, string $contenu, string $senderLabel = 'Philadelphie Church'): string {
    $titreClean = trim(preg_replace('/\s+/', ' ', strip_tags($titre)));
    $bodyClean  = trim(preg_replace('/\s+/', ' ', strip_tags($contenu)));

    $prefix = "[{$senderLabel}] {$titreClean} : ";
    $maxTotal = 300; // Max 2 segments SMS standard
    $remaining = $maxTotal - mb_strlen($prefix);
    if ($remaining < 40) {
        $remaining = 40;
    }

    if (mb_strlen($bodyClean) > $remaining) {
        $bodyClean = rtrim(mb_substr($bodyClean, 0, $remaining - 3)) . '...';
    }

    return $prefix . $bodyClean;
}

/**
 * Récupère TOUTES les personnes distinctes ayant un numéro de téléphone
 * dans la base de données (fidèles actifs ou non, demandes de prière, entraide, dons, messages pasteur)
 */
function get_all_sms_recipients(string $defaultCountryCode = '+243'): array {
    if (function_exists('cleanup_demo_seed_contacts')) {
        cleanup_demo_seed_contacts();
    }
    $pdo = db();
    $rows = [];

    $queries = [
        "SELECT id AS fidele_id, TRIM(CONCAT(COALESCE(prenom, ''), ' ', COALESCE(nom, ''))) AS nom_complet, telephone FROM fideles WHERE telephone IS NOT NULL AND TRIM(telephone) <> ''",
        "SELECT fidele_id, nom_demandeur AS nom_complet, telephone FROM demandes_priere WHERE telephone IS NOT NULL AND TRIM(telephone) <> ''",
        "SELECT fidele_id, nom_demandeur AS nom_complet, telephone FROM besoins_entraide WHERE telephone IS NOT NULL AND TRIM(telephone) <> ''",
        "SELECT fidele_id, nom_donateur AS nom_complet, telephone FROM dons WHERE telephone IS NOT NULL AND TRIM(telephone) <> ''",
        "SELECT fidele_id, nom_expediteur AS nom_complet, telephone FROM messages_pasteur WHERE telephone IS NOT NULL AND TRIM(telephone) <> ''",
    ];

    foreach ($queries as $sql) {
        try {
            $fetched = $pdo->query($sql)->fetchAll();
            foreach ($fetched as $r) {
                $rows[] = $r;
            }
        } catch (Exception $e) {
            error_log('Erreur lecture destinataires SMS: ' . $e->getMessage());
        }
    }

    $seenPhones = [];
    $recipients = [];

    foreach ($rows as $r) {
        $normalized = normalize_phone_e164((string)$r['telephone'], $defaultCountryCode);
        if ($normalized === '' || isset($seenPhones[$normalized])) {
            continue;
        }
        $seenPhones[$normalized] = true;
        $name = trim((string)($r['nom_complet'] ?? ''));

        $recipients[] = [
            'fidele_id' => !empty($r['fidele_id']) ? (int)$r['fidele_id'] : null,
            'nom'       => $name !== '' ? $name : 'Membre / Contact',
            'telephone' => $normalized,
        ];
    }

    return $recipients;
}

/**
 * Met en file d'attente les SMS pour toutes les personnes ayant un numéro en base (actifs ou non)
 * Retourne le nombre de SMS ajoutés à la file
 */
function queue_annonce_sms(int $annonceId, string $titre, string $contenu): int {
    ensure_sms_tables();
    $cfg = get_sms_config();
    if (!$cfg['enabled']) {
        return 0;
    }

    $church = get_church_info();
    $senderName = !empty($cfg['sender_id']) ? $cfg['sender_id'] : ($church['nom'] ?? 'Philadelphie Church');
    $smsText = build_annonce_sms_text($titre, $contenu, $senderName);

    $recipients = get_all_sms_recipients($cfg['country_code']);
    if (empty($recipients)) {
        return 0;
    }

    $stmtInsert = db()->prepare("
        INSERT INTO sms_queue (annonce_id, fidele_id, destinataire_nom, telephone, message, provider, statut, created_at) 
        VALUES (?, ?, ?, ?, ?, ?, 'en_attente', NOW())
    ");

    $queuedCount = 0;
    foreach ($recipients as $r) {
        $stmtInsert->execute([
            $annonceId > 0 ? $annonceId : null,
            $r['fidele_id'],
            $r['nom'],
            $r['telephone'],
            $smsText,
            $cfg['provider'],
        ]);
        $queuedCount++;
    }

    return $queuedCount;
}

/**
 * Lance le worker d'envoi SMS en arrière-plan sans bloquer la page HTTP
 */
function trigger_sms_background_worker(): void {
    $workerScript = realpath(__DIR__ . '/../scripts/sms_worker.php');
    if (!$workerScript) {
        return;
    }

    // Marque en session pour filet de sécurité JS non-bloquant au chargement suivant
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['trigger_sms_worker'] = true;
    }

    // Tentative lancement CLI asynchrone (Linux / Docker Render)
    if (function_exists('exec')) {
        $phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
        // Sous Apache mod_php sur Linux, PHP_BINARY peut être apache2; on force php CLI
        if (stripos(basename($phpBin), 'apache') !== false || stripos(basename($phpBin), 'httpd') !== false) {
            $phpBin = 'php';
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            // Windows (Laragon)
            if (function_exists('popen')) {
                $cmd = 'start /B "" "' . $phpBin . '" "' . $workerScript . '" --batch=200 > NUL 2>&1';
                @pclose(@popen($cmd, 'r'));
            }
        } else {
            // Linux / Render Docker
            $cmd = escapeshellcmd($phpBin) . ' ' . escapeshellarg($workerScript) . ' --batch=200 > /dev/null 2>&1 &';
            @exec($cmd);
        }
    }
}

/**
 * Exécute une requête HTTP GET via cURL ou flux PHP natif
 */
function sms_http_get(string $url, array $headers = [], ?string $basicAuth = null): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET        => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($basicAuth !== null) {
            curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
        }
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        return [
            'ok'     => ($err === '' && $code >= 200 && $code < 300),
            'status' => $code,
            'body'   => $resp !== false ? (string)$resp : $err,
        ];
    }

    if ($basicAuth !== null) {
        $headers[] = 'Authorization: Basic ' . base64_encode($basicAuth);
    }
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'header'        => implode("\r\n", $headers),
            'timeout'       => 12,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return [
        'ok'     => ($status >= 200 && $status < 300),
        'status' => $status,
        'body'   => $resp !== false ? (string)$resp : 'Erreur réseau HTTP',
    ];
}

/**
 * Interroge SMSGate pour obtenir l'état réel sur le téléphone (Pending / Processed / Sent / Delivered / Failed)
 */
function fetch_smsgate_message_status(string $msgId, array $cfg): ?array {
    $username = trim((string)($cfg['api_user'] ?? ''));
    $password = trim((string)($cfg['api_key'] ?? ''));
    if ($username === '' || $password === '' || $msgId === '') {
        return null;
    }

    $baseUrl = trim((string)($cfg['api_url'] ?? ''));
    if ($baseUrl === '') {
        $statusUrl = 'https://api.sms-gate.app/3rdparty/v1/messages/' . rawurlencode($msgId);
    } else {
        $root = preg_replace('#/(3rdparty/v1/)?(message|messages)$#i', '', rtrim($baseUrl, '/'));
        $statusUrl = $root . (str_contains($baseUrl, '3rdparty') ? '/3rdparty/v1/messages/' : '/messages/') . rawurlencode($msgId);
    }

    $res = sms_http_get($statusUrl, ['Accept: application/json'], $username . ':' . $password);
    if (!$res['ok']) {
        return null;
    }
    $data = json_decode($res['body'], true);
    return is_array($data) ? $data : null;
}

/**
 * Exécute une requête HTTP POST via cURL ou flux PHP natif
 */
function sms_http_post(string $url, $body, array $headers = [], ?string $basicAuth = null): array {
    $isJson = is_array($body) && in_array('Content-Type: application/json', $headers, true);
    $payload = is_string($body) ? $body : ($isJson ? json_encode($body, JSON_UNESCAPED_UNICODE) : http_build_query($body));

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($basicAuth !== null) {
            curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
        }
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        return [
            'ok'     => ($err === '' && $code >= 200 && $code < 300),
            'status' => $code,
            'body'   => $resp !== false ? (string)$resp : $err,
        ];
    }

    // Fallback sans cURL
    if ($basicAuth !== null) {
        $headers[] = 'Authorization: Basic ' . base64_encode($basicAuth);
    }
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers),
            'content'       => $payload,
            'timeout'       => 25,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }

    return [
        'ok'     => ($status >= 200 && $status < 300),
        'status' => $status,
        'body'   => $resp !== false ? (string)$resp : 'Erreur réseau HTTP',
    ];
}

/**
 * Envoie un lot de SMS (ou un SMS unique) via SMSGate Cloud/Local en Haute Priorité (priority=100)
 */
function send_smsgate_batch(array $phones, string $message, array $cfg): array {
    $username = trim((string)($cfg['api_user'] ?? ''));
    $password = trim((string)($cfg['api_key'] ?? ''));
    if ($username === '' || $password === '') {
        return ['success' => false, 'response' => 'Identifiants SMSGate manquants (Username ou Password Cloud Server).'];
    }

    $endpoint = trim((string)($cfg['api_url'] ?? ''));
    if ($endpoint === '') {
        $endpoint = 'https://api.sms-gate.app/3rdparty/v1/message';
    } elseif (!preg_match('#/(message|messages)$#i', $endpoint)) {
        $endpoint = rtrim($endpoint, '/') . '/3rdparty/v1/message';
    }

    $payload = [
        'textMessage'        => ['text' => $message],
        'phoneNumbers'       => array_values($phones),
        'priority'           => 100, // Haute priorité : contourne les délais de file
        'withDeliveryReport' => true,
    ];
    if (!empty($cfg['sim_number']) && in_array((int)$cfg['sim_number'], [1, 2], true)) {
        $payload['simNumber'] = (int)$cfg['sim_number'];
    }

    $res = sms_http_post($endpoint, $payload, [
        'Accept: application/json',
        'Content-Type: application/json',
    ], $username . ':' . $password);

    return [
        'success'  => $res['ok'],
        'response' => 'HTTP ' . $res['status'] . ' : ' . mb_substr($res['body'], 0, 300),
    ];
}

/**
 * Envoie un SMS unique via le fournisseur configuré
 */
function send_single_sms(string $to, string $message, array $cfg): array {
    $provider = $cfg['provider'] ?? 'simulation';

    if ($provider === 'simulation') {
        return [
            'success' => true,
            'response' => '[SIMULATION] SMS enregistré pour ' . $to,
        ];
    }

    if ($provider === 'africastalking') {
        $username = trim((string)($cfg['api_user'] ?? ''));
        $apiKey   = trim((string)($cfg['api_key'] ?? ''));
        if ($username === '' || $apiKey === '') {
            return ['success' => false, 'response' => "Configuration Africa's Talking incomplète (Username ou API Key manquant)."];
        }

        $endpoint = ($username === 'sandbox')
            ? 'https://api.sandbox.africastalking.com/version1/messaging'
            : 'https://api.africastalking.com/version1/messaging';

        $fields = [
            'username' => $username,
            'to'       => $to,
            'message'  => $message,
        ];
        if (!empty($cfg['sender_id'])) {
            $fields['from'] = trim($cfg['sender_id']);
        }

        $res = sms_http_post($endpoint, $fields, [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'apiKey: ' . $apiKey,
        ]);

        return [
            'success'  => $res['ok'],
            'response' => 'HTTP ' . $res['status'] . ' : ' . mb_substr($res['body'], 0, 300),
        ];
    }

    if ($provider === 'twilio') {
        $sid   = trim((string)($cfg['api_user'] ?? ''));
        $token = trim((string)($cfg['api_key'] ?? ''));
        $from  = trim((string)($cfg['sender_id'] ?? ''));
        if ($sid === '' || $token === '' || $from === '') {
            return ['success' => false, 'response' => 'Configuration Twilio incomplète (SID, Token ou Numéro expéditeur manquant).'];
        }

        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';
        $res = sms_http_post($endpoint, [
            'To'   => $to,
            'From' => $from,
            'Body' => $message,
        ], [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ], $sid . ':' . $token);

        return [
            'success'  => $res['ok'],
            'response' => 'HTTP ' . $res['status'] . ' : ' . mb_substr($res['body'], 0, 300),
        ];
    }

    if ($provider === 'smsgate') {
        return send_smsgate_batch([$to], $message, $cfg);
    }

    if ($provider === 'webhook') {
        $url = trim((string)($cfg['api_url'] ?? ''));
        if ($url === '') {
            return ['success' => false, 'response' => 'URL de la passerelle HTTP/Android manquante.'];
        }

        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $apiKey = trim((string)($cfg['api_key'] ?? ''));
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
            $headers[] = 'X-API-Key: ' . $apiKey;
        }
        $basicAuth = !empty($cfg['api_user']) && $apiKey !== '' ? ($cfg['api_user'] . ':' . $apiKey) : null;

        // Payload compatible avec la majorité des passerelles HTTP & Android SMS Gateway
        $payload = [
            'to'           => $to,
            'phone'        => $to,
            'phoneNumbers' => [$to],
            'message'      => $message,
            'text'         => $message,
            'sender'       => $cfg['sender_id'] ?? 'Philadelphie',
        ];

        $res = sms_http_post($url, $payload, $headers, $basicAuth);
        return [
            'success'  => $res['ok'],
            'response' => 'HTTP ' . $res['status'] . ' : ' . mb_substr($res['body'], 0, 300),
        ];
    }

    return ['success' => false, 'response' => 'Fournisseur SMS inconnu : ' . $provider];
}

/**
 * Traite un lot de SMS en attente de manière atomique (sans doublons)
 */
function process_sms_queue(int $batchSize = 50): array {
    ensure_sms_tables();
    $cfg = get_sms_config();
    $pdo = db();

    $stats = [
        'processed' => 0,
        'sent'      => 0,
        'failed'    => 0,
        'remaining' => 0,
    ];

    if (!$cfg['enabled']) {
        $stats['remaining'] = (int)$pdo->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'en_attente'")->fetchColumn();
        return $stats;
    }

    // Verrou exclusif pour éviter que 2 workers (CLI + HTTP) appellent SMSGate en parallèle
    $lockAcquired = false;
    try {
        $lockAcquired = ((int)$pdo->query("SELECT GET_LOCK('eglise_sms_worker_lock', 2)")->fetchColumn()) === 1;
    } catch (Exception $e) {
        $lockAcquired = true;
    }

    if (!$lockAcquired) {
        $stats['remaining'] = (int)$pdo->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'en_attente'")->fetchColumn();
        return $stats;
    }

    try {
        // Récupère les anciens jobs bloqués 'en_cours' depuis plus de 3 minutes (ex: crash worker)
        $pdo->exec("UPDATE sms_queue SET statut = 'en_attente' WHERE statut = 'en_cours' AND created_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)");

        $limit = max(1, min(200, $batchSize));
        $stmtIds = $pdo->query("SELECT id FROM sms_queue WHERE statut = 'en_attente' ORDER BY id ASC LIMIT $limit");
        $ids = $stmtIds->fetchAll(PDO::FETCH_COLUMN);

        $stmtClaim = $pdo->prepare("UPDATE sms_queue SET statut = 'en_cours', tentatives = tentatives + 1 WHERE id = ? AND statut = 'en_attente'");
        $stmtSelect = $pdo->prepare("SELECT * FROM sms_queue WHERE id = ?");
        $stmtDone = $pdo->prepare("UPDATE sms_queue SET statut = ?, reponse_api = ?, sent_at = ? WHERE id = ?");

        $claimedRows = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            $stmtClaim->execute([$id]);
            if ($stmtClaim->rowCount() !== 1) {
                continue;
            }
            $stmtSelect->execute([$id]);
            $row = $stmtSelect->fetch();
            if ($row) {
                $claimedRows[] = $row;
            }
        }

        if (($cfg['provider'] ?? '') === 'smsgate' && !empty($claimedRows)) {
            // Regroupe par texte identique (jusqu'à 50 numéros par requête HTTP pour envoi instantané)
            $groups = [];
            foreach ($claimedRows as $row) {
                $key = sha1((string)$row['message']);
                $groups[$key]['message'] = (string)$row['message'];
                $groups[$key]['rows'][]  = $row;
            }

            foreach ($groups as $group) {
                $chunks = array_chunk($group['rows'], 50);
                foreach ($chunks as $chunk) {
                    $phones = array_map(fn($r) => (string)$r['telephone'], $chunk);
                    $result = send_smsgate_batch($phones, $group['message'], $cfg);
                    if (!$result['success']) {
                        usleep(300000);
                        $result = send_smsgate_batch($phones, $group['message'], $cfg);
                    }

                    $nowStr = date('Y-m-d H:i:s');
                    foreach ($chunk as $r) {
                        $stats['processed']++;
                        if ($result['success']) {
                            $stmtDone->execute(['envoye', $result['response'], $nowStr, (int)$r['id']]);
                            $stats['sent']++;
                        } else {
                            $stmtDone->execute(['echoue', $result['response'], null, (int)$r['id']]);
                            $stats['failed']++;
                        }
                    }
                }
            }
        } else {
            foreach ($claimedRows as $row) {
                $id = (int)$row['id'];
                $result = send_single_sms((string)$row['telephone'], (string)$row['message'], $cfg);
                if (!$result['success'] && (int)$row['tentatives'] < 2) {
                    usleep(400000);
                    $result = send_single_sms((string)$row['telephone'], (string)$row['message'], $cfg);
                }

                $stats['processed']++;
                if ($result['success']) {
                    $stmtDone->execute(['envoye', $result['response'], date('Y-m-d H:i:s'), $id]);
                    $stats['sent']++;
                } else {
                    $stmtDone->execute(['echoue', $result['response'], null, $id]);
                    $stats['failed']++;
                }
            }
        }

        $stats['remaining'] = (int)$pdo->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'en_attente'")->fetchColumn();
    } finally {
        try {
            $pdo->query("SELECT RELEASE_LOCK('eglise_sms_worker_lock')");
        } catch (Exception $e) {
            // Ignore
        }
    }

    return $stats;
}
