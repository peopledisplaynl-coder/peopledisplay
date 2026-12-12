<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ============================================================
 * FORCE LOGOUT USER API - COMPLETE FIX
 * ============================================================
 * Forceert een gebruiker uit te loggen via 2 methoden:
 * 1. Verwijdert session bestanden fysiek (instant effect)
 * 2. Zet database is_active op 0 (logout checker vangt op)
 * 
 * METHOD: POST
 * INPUT: user_id (int)
 * OUTPUT: JSON success/error
 * 
 * LOCATIE: /admin/api/force_logout_user.php
 * ============================================================
 */

// Start sessie en check admin rechten
require_once __DIR__ . '/../../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/request_guard.php';
require_once __DIR__ . '/../../includes/audit_helper.php';
require_once __DIR__ . '/../auth_helper.php';

// Headers
header('Content-Type: application/json');

// Moet admin zijn, met het recht Gebruikers beheren (2.23.0: voorheen mocht elke beheerrol dit)
requireAdmin();
if (!hasAdminFeature('manage_users')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Je hebt geen recht om gebruikers uit te loggen']);
    exit;
}

// Alleen POST, en alleen vanaf de eigen website (2.23.0)
pd_require_post_same_origin();

/** Hoe zwaar een rol weegt: je kunt alleen gebruikers uitloggen die niet boven je staan. */
function pd_role_rank(string $role): int
{
    return ['superadmin' => 4, 'admin' => 3, 'user_manager' => 2, 'employee_manager' => 2][$role] ?? 1;
}

try {
    // Haal user_id op
    $input = json_decode(file_get_contents('php://input'), true);
    $target_user_id = isset($input['user_id']) ? intval($input['user_id']) : 0;
    
    if ($target_user_id <= 0) {
        throw new InvalidArgumentException('Ongeldige gebruiker');
    }
    
    // Voorkom dat admin zichzelf uitlogt
    if ($target_user_id === (int)($_SESSION['user_id'] ?? 0)) {
        throw new InvalidArgumentException('Je kunt jezelf niet uitloggen');
    }
    
    // Check of deze user bestaat
    $stmt = $db->prepare("SELECT id, username, display_name, role FROM users WHERE id = ?");
    $stmt->execute([$target_user_id]);
    $target_user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$target_user) {
        throw new InvalidArgumentException('Gebruiker niet gevonden');
    }

    if (pd_role_rank((string)$target_user['role']) > pd_role_rank((string)($_SESSION['role'] ?? ''))) {
        throw new InvalidArgumentException('Je kunt geen gebruiker met een hogere rol uitloggen');
    }
    
    // Haal alle actieve sessies op van deze user
    $stmt = $db->prepare("
        SELECT session_id 
        FROM user_sessions 
        WHERE user_id = ? 
        AND is_active = 1
    ");
    $stmt->execute([$target_user_id]);
    $sessions = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    // METHODE 1: zet alle sessies op inactief in de database (ALTIJD doen). Sinds 2.23.0 maakt de
    // heartbeat ze niet meer opnieuw actief; elke pagina en de controle-ping vangen dit op.
    $stmt = $db->prepare("
        UPDATE user_sessions 
        SET is_active = 0
        WHERE user_id = ? 
        AND is_active = 1
    ");
    $stmt->execute([$target_user_id]);
    $db_sessions_updated = $stmt->rowCount();

    // METHODE 2: probeer ook de sessiebestanden te verwijderen (direct effect, ook zonder pagina-aanroep)
    $sessions_destroyed = 0;
    $paths = [];
    $savePath = (string)ini_get('session.save_path');
    if ($savePath !== '') {
        $paths[] = preg_replace('/^\d+;(?:\d+;)?/', '', $savePath);   // "N;/pad" -> "/pad"
    }
    $paths = array_merge($paths, [sys_get_temp_dir() . '/sessions', '/tmp/sessions', '/var/lib/php/sessions', sys_get_temp_dir()]);
    foreach ($sessions as $session_id) {
        if (!preg_match('/^[A-Za-z0-9,-]{16,255}$/', (string)$session_id)) continue;
        foreach (array_unique(array_filter($paths)) as $path) {
            $file = rtrim($path, '/\\') . '/sess_' . $session_id;
            if (is_file($file) && @unlink($file)) {
                $sessions_destroyed++;
                break;
            }
        }
    }
    
    // Audit log
    pd_audit($db, 'USER_' . $target_user_id, 'FORCE_LOGOUT', 'sessie', 'actief', 'uitgelogd door beheerder (' . count($sessions) . ' sessie(s))');
    
    echo json_encode([
        'success' => true,
        'message' => 'Gebruiker is uitgelogd',
        'user' => [
            'id' => $target_user['id'],
            'username' => $target_user['username'],
            'display_name' => $target_user['display_name']
        ],
        'sessions_found' => count($sessions),
        'sessions_destroyed' => $sessions_destroyed,
        'db_sessions_updated' => $db_sessions_updated,
        'result' => $sessions_destroyed > 0
            ? 'De gebruiker is direct uitgelogd'
            : 'De gebruiker wordt uitgelogd bij de volgende pagina of binnen een minuut'
    ]);
    
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => pd_public_error($e)]);
} catch (Throwable $e) {
    error_log('force_logout_user.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Uitloggen is niet gelukt']);
}
