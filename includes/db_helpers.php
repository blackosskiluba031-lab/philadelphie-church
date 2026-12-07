<?php
// includes/db_helpers.php
// Fonctions d'accès aux données réutilisables, sécurité brute-force et audit

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/**
 * Récupère les informations générales de l'église
 */
function get_church_info(): array {
    static $church = null;
    if ($church === null) {
        if (function_exists('sync_transfer_phone_once')) {
            sync_transfer_phone_once();
        }
        try {
            $stmt = db()->query("SELECT * FROM eglise LIMIT 1");
            $church = $stmt->fetch() ?: [
                'nom'          => 'Église de la Grâce',
                'slogan'       => 'Une communauté de foi et d\'amour',
                'adresse'      => 'Adresse non configurée',
                'telephone'    => '',
                'email'        => '',
                'logo'         => null,
                'a_propos'     => '',
                'facebook_url' => '',
                'youtube_url'  => '',
                'tiktok_url'   => '',
                'whatsapp'     => '',
            ];
        } catch (Exception $e) {
            error_log('Erreur get_church_info: ' . $e->getMessage());
            $church = [];
        }
    }
    return $church;
}

/**
 * Récupère la valeur d'un paramètre système
 */
function get_param(string $key, ?string $default = null): ?string {
    try {
        $stmt = db()->prepare("SELECT valeur FROM parametres WHERE cle = ?");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return $val !== false ? $val : $default;
    } catch (Exception $e) {
        error_log('Erreur get_param: ' . $e->getMessage());
        return $default;
    }
}

/**
 * Définit ou met à jour un paramètre système
 */
function set_param(string $key, ?string $value, ?string $description = null): bool {
    try {
        $stmt = db()->prepare("
            INSERT INTO parametres (cle, valeur, description, updated_at) 
            VALUES (?, ?, ?, NOW()) 
            ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), description = COALESCE(VALUES(description), description), updated_at = NOW()
        ");
        return $stmt->execute([$key, $value, $description]);
    } catch (Exception $e) {
        error_log('Erreur set_param: ' . $e->getMessage());
        return false;
    }
}

/**
 * Journalise une action d'un administrateur dans admin_logs
 */
function log_admin_action(int $adminId, string $action, ?array $details = null): void {
    try {
        $ip = get_client_ip();
        $userAgent = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
        $detailsJson = $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null;

        $stmt = db()->prepare("INSERT INTO admin_logs (admin_id, action, ip, user_agent, details, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$adminId, $action, $ip, $userAgent, $detailsJson]);
    } catch (Exception $e) {
        error_log('Erreur log_admin_action: ' . $e->getMessage());
    }
}

/**
 * Enregistre une tentative de connexion (sécurité brute-force)
 */
function record_login_attempt(string $username, bool $success): void {
    try {
        $ip = get_client_ip();
        $statut = $success ? 'succes' : 'echec';
        $userAgent = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

        $stmt = db()->prepare("INSERT INTO tentatives_connexion (ip, username, statut, user_agent, date_tentative) VALUES (?, ?, ?, ?, NOW())");
        $stmt->execute([$ip, $username, $statut, $userAgent]);
    } catch (Exception $e) {
        error_log('Erreur record_login_attempt: ' . $e->getMessage());
    }
}

/**
 * Vérifie si l'adresse IP est bloquée suite à trop d'échecs récents
 */
function is_ip_rate_limited(string $ip, int $maxAttempts = 5, int $decayMinutes = 15): bool {
    try {
        $stmt = db()->prepare("
            SELECT COUNT(*) FROM tentatives_connexion 
            WHERE ip = ? AND statut = 'echec' 
            AND date_tentative >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
        ");
        $stmt->execute([$ip, $decayMinutes]);
        $echecs = (int)$stmt->fetchColumn();
        return $echecs >= $maxAttempts;
    } catch (Exception $e) {
        error_log('Erreur is_ip_rate_limited: ' . $e->getMessage());
        return false;
    }
}

/**
 * Enregistre une vue analytique et incrémente le compteur correspondant
 */
function record_view(string $type, int $contentId): void {
    try {
        $ip = get_client_ip();
        $ipHash = hash('sha256', $ip . '_eglise_salt');
        $userAgent = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

        // Enregistre dans statistiques_vues
        $stmt = db()->prepare("INSERT INTO statistiques_vues (type_contenu, contenu_id, ip_hash, user_agent, date_vue) VALUES (?, ?, ?, ?, NOW())");
        $stmt->execute([$type, $contentId, $ipHash, $userAgent]);

        // Incrémente le compteur de vues de la table
        if ($type === 'video') {
            db()->prepare("UPDATE videos SET vues_count = vues_count + 1 WHERE id = ?")->execute([$contentId]);
        } elseif ($type === 'annonce') {
            db()->prepare("UPDATE annonces SET vues_count = vues_count + 1 WHERE id = ?")->execute([$contentId]);
        }
    } catch (Exception $e) {
        error_log('Erreur record_view: ' . $e->getMessage());
    }
}

/**
 * Lit les derniers IDs vus par le visiteur depuis le cookie (ou mémoire)
 */
function get_seen_section_ids(): array {
    $raw = $_COOKIE['eglise_seen_ids'] ?? '';
    $decoded = $raw ? json_decode($raw, true) : [];
    return is_array($decoded) ? $decoded : [];
}

/**
 * Marque une section comme lue jusqu'au dernier ID publié actuel
 * À appeler avant l'inclusion de templates/header.php
 */
function mark_section_seen(string $section): void {
    try {
        $pdo = db();
        $maxId = 0;
        if ($section === 'annonces') {
            $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM annonces WHERE statut = 'publie'")->fetchColumn();
        } elseif ($section === 'publications') {
            $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM publications_communaute WHERE statut = 'publie'")->fetchColumn();
        } elseif ($section === 'evenements') {
            $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM evenements WHERE statut = 'publie'")->fetchColumn();
        } elseif ($section === 'videos') {
            $maxVideoId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM videos WHERE statut = 'publie'")->fetchColumn();
            $maxStreamId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM streams WHERE statut IN ('en_direct', 'programme')")->fetchColumn();
            $seen = get_seen_section_ids();
            $seen['videos'] = $maxVideoId;
            $seen['streams'] = $maxStreamId;
            save_seen_section_ids($seen);
            return;
        }

        $seen = get_seen_section_ids();
        $seen[$section] = $maxId;
        save_seen_section_ids($seen);
    } catch (Exception $e) {
        error_log('Erreur mark_section_seen: ' . $e->getMessage());
    }
}

/**
 * Persiste les IDs vus dans $_COOKIE (en mémoire) et dans le cookie HTTP
 */
function save_seen_section_ids(array $seen): void {
    $json = json_encode($seen);
    $_COOKIE['eglise_seen_ids'] = $json;
    if (!headers_sent()) {
        $isHttps = defined('BASE_URL') && str_starts_with(BASE_URL, 'https://');
        setcookie('eglise_seen_ids', $json, [
            'expires'  => time() + 60 * 60 * 24 * 180,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
}

/**
 * Calcule le nombre de nouveautés non lues par section pour la navigation
 */
function get_public_unread_counts(): array {
    static $counts = null;
    if ($counts !== null) {
        return $counts;
    }

    $counts = [
        'annonces'     => 0,
        'publications' => 0,
        'videos'       => 0,
        'evenements'   => 0,
        'pasteur'      => 0,
        'has_live'     => false,
        'total'        => 0,
    ];

    try {
        $pdo = db();
        // Force la relecture du cookie potentiellement mis à jour par mark_section_seen()
        $raw = $_COOKIE['eglise_seen_ids'] ?? '';
        $seen = $raw ? (json_decode($raw, true) ?: []) : [];

        $seenAnnonces     = (int)($seen['annonces'] ?? 0);
        $seenPublications = (int)($seen['publications'] ?? 0);
        $seenVideos       = (int)($seen['videos'] ?? 0);
        $seenStreams      = (int)($seen['streams'] ?? 0);
        $seenEvenements   = (int)($seen['evenements'] ?? 0);

        $stmtA = $pdo->prepare("SELECT COUNT(*) FROM annonces WHERE statut = 'publie' AND id > ?");
        $stmtA->execute([$seenAnnonces]);
        $counts['annonces'] = (int)$stmtA->fetchColumn();

        $stmtP = $pdo->prepare("SELECT COUNT(*) FROM publications_communaute WHERE statut = 'publie' AND id > ?");
        $stmtP->execute([$seenPublications]);
        $counts['publications'] = (int)$stmtP->fetchColumn();

        $stmtV = $pdo->prepare("SELECT COUNT(*) FROM videos WHERE statut = 'publie' AND id > ?");
        $stmtV->execute([$seenVideos]);
        $newVideos = (int)$stmtV->fetchColumn();

        $stmtS = $pdo->prepare("SELECT COUNT(*) FROM streams WHERE statut IN ('en_direct', 'programme') AND id > ?");
        $stmtS->execute([$seenStreams]);
        $newStreams = (int)$stmtS->fetchColumn();

        $liveCount = (int)$pdo->query("SELECT COUNT(*) FROM streams WHERE statut = 'en_direct'")->fetchColumn();
        $counts['has_live'] = $liveCount > 0;
        $counts['videos'] = $newVideos + $newStreams;

        $stmtE = $pdo->prepare("SELECT COUNT(*) FROM evenements WHERE statut = 'publie' AND date_debut >= NOW() AND id > ?");
        $stmtE->execute([$seenEvenements]);
        $counts['evenements'] = (int)$stmtE->fetchColumn();

        if (!function_exists('get_visitor_pasteur_unread_count') && file_exists(__DIR__ . '/pasteur_chat.php')) {
            require_once __DIR__ . '/pasteur_chat.php';
        }
        if (function_exists('get_visitor_pasteur_unread_count')) {
            $counts['pasteur'] = get_visitor_pasteur_unread_count();
        }

        $counts['total'] = $counts['annonces'] + $counts['publications'] + $counts['videos'] + $counts['evenements'] + $counts['pasteur'] + ($counts['has_live'] && $counts['videos'] === 0 ? 1 : 0);
    } catch (Exception $e) {
        error_log('Erreur get_public_unread_counts: ' . $e->getMessage());
    }

    return $counts;
}

/**
 * Supprime automatiquement une seule fois les fiches fictives de démonstration (+336... / @email.fr)
 */
function cleanup_demo_seed_contacts(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        if (get_param('cleanup_demo_seeds_v2', '0') === '1') {
            return;
        }

        $pdo = db();
        $demoPhones = [
            '+33601020304', '+33605060708', '+33609101112', '+33613141516',
            '+33617181920', '+33621222324', '+33625262728', '+33629303132'
        ];
        $placeholders = implode(',', array_fill(0, count($demoPhones), '?'));

        $stmtFid = $pdo->prepare("DELETE FROM fideles WHERE telephone IN ($placeholders) OR email LIKE '%@email.fr'");
        $stmtFid->execute($demoPhones);

        $stmtPri = $pdo->prepare("DELETE FROM demandes_priere WHERE telephone IN ($placeholders)");
        $stmtPri->execute($demoPhones);

        try {
            $stmtSms = $pdo->prepare("DELETE FROM sms_queue WHERE telephone IN ($placeholders)");
            $stmtSms->execute($demoPhones);
        } catch (Exception $e) {
            // Table sms_queue peut ne pas encore exister
        }

        set_param('cleanup_demo_seeds_v2', '1', 'Nettoyage unique des contacts fictifs de démonstration');
    } catch (Exception $e) {
        error_log('Erreur cleanup_demo_seed_contacts: ' . $e->getMessage());
    }
}

/**
 * Met à jour automatiquement une seule fois le numéro de transfert Mobile Money vers le numéro du Pasteur (0995239872)
 */
function sync_transfer_phone_once(): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        if (get_param('migration_transfer_phone_0995239872', '0') === '1') {
            return;
        }
        set_param('paiement_support_app', '0995239872', 'Numéro officiel de transfert Mobile Money (Pasteur)');
        db()->exec("UPDATE eglise SET telephone = '0995239872' WHERE telephone IS NULL OR TRIM(telephone) = '' OR telephone = '0990945558' OR telephone LIKE '+33%'");
        set_param('migration_transfer_phone_0995239872', '1', 'Migration numéro transfert Pasteur');
    } catch (Exception $e) {
        error_log('Erreur sync_transfer_phone_once: ' . $e->getMessage());
    }
}
