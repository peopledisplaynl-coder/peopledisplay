<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Kiosk Token Actions API
 * Handles CRUD operations for kiosk auto-login tokens
 * 
 * Actions: list, create, delete, toggle_status, update, get_users
 * Access: Admin/SuperAdmin met het recht 'Kiosk tokens' (en de licentiefunctie kiosk_mode).
 *
 * 2.24.2: een kiosk-link logt zonder wachtwoord en zonder 2FA in. Daarom mag je alleen tokens zien,
 * maken, wijzigen en verwijderen voor accounts met een rol die niet hoger is dan je eigen rol
 * (een Admin kan dus geen token voor een SuperAdmin maken of lezen), en elke wijziging komt in de audit log.
 */

// Geen foutmeldingen naar de bezoeker (met paden en databasetekst)
ini_set('display_errors', '0');

// Start session
require_once __DIR__ . '/../../includes/session_boot.php';
pd_session_start();

// Database connectie
try {
    require_once __DIR__ . '/../../includes/db.php';
} catch (Exception $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'message' => 'Database connectie fout: ' . pd_public_error($e)
    ]);
    exit;
}

// Security: Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Niet ingelogd']);
    exit;
}

if (!in_array($_SESSION['role'], ['admin', 'superadmin'], true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Geen toegang - alleen voor admins']);
    exit;
}

// Hetzelfde recht als de pagina zelf (Admin: 'Kiosk tokens'; SuperAdmin altijd) en de licentiefunctie
require_once __DIR__ . '/../auth_helper.php';
require_once __DIR__ . '/../../includes/license_check.php';
require_once __DIR__ . '/../../includes/audit_helper.php';
if (!hasAdminFeature('manage_kiosk_tokens') || !hasFeature('kiosk_mode')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Geen toegang - je hebt het recht Kiosk tokens niet']);
    exit;
}
$actorRole = (string)$_SESSION['role'];
/** Mag de ingelogde beheerder iets met een account van deze rol? */
$mayManage = function (string $targetRole) use ($actorRole): bool {
    return pd_can_manage_role($actorRole, $targetRole);
};

header('Content-Type: application/json');

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// 2.23.1: alles behalve meelezen moet via POST vanaf de eigen website
if (!in_array($action, ['list', 'get_users'], true)) {
    require_once __DIR__ . '/../../includes/request_guard.php';
    pd_require_post_same_origin();
}

/** Het token en zijn account; stopt met 403 als het account een hogere rol heeft dan jij, en met een fout als het token niet bestaat. */
$pdTokenOwner = function (int $tokenId) use ($db, $mayManage): array {
    $st = $db->prepare("SELECT kt.id, kt.user_id, kt.allowed_ip, u.role FROM kiosk_tokens kt INNER JOIN users u ON u.id = kt.user_id WHERE kt.id = ?");
    $st->execute([$tokenId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new Exception('Token niet gevonden');
    }
    if (!$mayManage((string)$row['role'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Dit token hoort bij een account met een hogere rol dan jezelf']);
        exit;
    }
    return $row;
};

try {
    switch ($action) {
        
        case 'list':
            // Haal alle kiosk tokens op met user info
            try {
                $stmt = $db->prepare("
                    SELECT 
                        kt.id,
                        kt.token,
                        kt.description,
                        kt.allowed_ip,
                        kt.created_at,
                        kt.last_used,
                        kt.expires_at,
                        kt.is_active,
                        u.username,
                        u.display_name,
                        u.role,
                        creator.display_name as created_by_name
                    FROM kiosk_tokens kt
                    INNER JOIN users u ON kt.user_id = u.id
                    LEFT JOIN users creator ON kt.created_by = creator.id
                    ORDER BY kt.created_at DESC
                ");
                $stmt->execute();
                // Alleen tokens van accounts waar je zelf iets mee mag (een token is een inlogsleutel)
                $tokens = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), function ($t) use ($mayManage) {
                    return $mayManage((string)$t['role']);
                }));
                
                echo json_encode([
                    'success' => true,
                    'tokens' => $tokens
                ]);
            } catch (PDOException $e) {
                // Als tabel niet bestaat, return lege array
                echo json_encode([
                    'success' => true,
                    'tokens' => [],
                    'message' => 'Tabel bestaat nog niet of is leeg'
                ]);
            }
            break;
            
        case 'create':
            // Genereer nieuwe kiosk token
            $user_id = intval($_POST['user_id'] ?? 0);
            $description = trim($_POST['description'] ?? '');
            $allowed_ip = trim($_POST['allowed_ip'] ?? '');
            $expires_days = intval($_POST['expires_days'] ?? 0);
            
            if (!$user_id) {
                throw new Exception('Gebruiker is verplicht');
            }
            
            // Check if user exists
            $stmt = $db->prepare("SELECT id, username, role FROM users WHERE id = ? AND active = 1 AND deleted_at IS NULL");
            $stmt->execute([$user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$user) {
                throw new Exception('Gebruiker niet gevonden of niet actief');
            }
            if (!$mayManage((string)$user['role'])) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Je kunt geen kiosk token maken voor een account met een hogere rol dan jezelf']);
                exit;
            }
            
            // Genereer cryptografisch veilige token
            $token = bin2hex(random_bytes(32)); // 64 character hex string
            
            // Bereken expiry date
            $expires_at = null;
            if ($expires_days > 0) {
                $expires_at = date('Y-m-d H:i:s', strtotime("+{$expires_days} days"));
            }
            
            // Valideer IP (optioneel)
            if ($allowed_ip && !filter_var($allowed_ip, FILTER_VALIDATE_IP)) {
                throw new Exception('Ongeldig IP-adres formaat');
            }
            
            // Insert token
            $stmt = $db->prepare("
                INSERT INTO kiosk_tokens 
                (user_id, token, description, allowed_ip, expires_at, created_by)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $user_id,
                $token,
                $description ?: null,
                $allowed_ip ?: null,
                $expires_at,
                $_SESSION['user_id']
            ]);
            
            $token_id = $db->lastInsertId();
            pd_audit($db, 'USER_' . $user_id, 'INSERT', 'kiosk token', null,
                'aangemaakt' . ($description !== '' ? ' (' . mb_substr($description, 0, 80) . ')' : '')
                . ($allowed_ip ? ', alleen vanaf ' . $allowed_ip : ', zonder IP-beperking')
                . ($expires_at ? ', verloopt ' . $expires_at : ', verloopt niet'));
            
            // Genereer volledige URL
            $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'];
            $base_path = dirname(dirname(dirname($_SERVER['SCRIPT_NAME']))); // Ga 3 niveaus omhoog van /admin/api/filename.php
            $base_path = rtrim($base_path, '/'); // Verwijder trailing slash
            $kiosk_url = $protocol . '://' . $host . $base_path . '/kiosk_login.php?token=' . $token;
            
            echo json_encode([
                'success' => true,
                'message' => 'Kiosk token succesvol aangemaakt',
                'token_id' => $token_id,
                'token' => $token,
                'kiosk_url' => $kiosk_url,
                'username' => $user['username']
            ]);
            break;
            
        case 'delete':
            // Verwijder een kiosk token
            $token_id = intval($_POST['token_id'] ?? 0);
            
            if (!$token_id) {
                throw new Exception('Token ID is verplicht');
            }
            $owner = $pdTokenOwner($token_id);
            
            $stmt = $db->prepare("DELETE FROM kiosk_tokens WHERE id = ?");
            $stmt->execute([$token_id]);
            
            if ($stmt->rowCount() > 0) {
                pd_audit($db, 'USER_' . $owner['user_id'], 'DELETE', 'kiosk token', 'verwijderd', null);
                echo json_encode([
                    'success' => true,
                    'message' => 'Kiosk token succesvol verwijderd'
                ]);
            } else {
                throw new Exception('Token niet gevonden');
            }
            break;
            
        case 'toggle_status':
            // Toggle active status van een token
            $token_id = intval($_POST['token_id'] ?? 0);
            
            if (!$token_id) {
                throw new Exception('Token ID is verplicht');
            }
            
            $owner = $pdTokenOwner($token_id);
            $stmt = $db->prepare("
                UPDATE kiosk_tokens 
                SET is_active = NOT is_active 
                WHERE id = ?
            ");
            $stmt->execute([$token_id]);
            
            if ($stmt->rowCount() > 0) {
                // Haal nieuwe status op
                $stmt = $db->prepare("SELECT is_active FROM kiosk_tokens WHERE id = ?");
                $stmt->execute([$token_id]);
                $new_status = $stmt->fetchColumn();
                pd_audit($db, 'USER_' . $owner['user_id'], 'UPDATE', 'kiosk token', null, $new_status ? 'geactiveerd' : 'gedeactiveerd');
                
                echo json_encode([
                    'success' => true,
                    'message' => $new_status ? 'Token geactiveerd' : 'Token gedeactiveerd',
                    'is_active' => (bool)$new_status
                ]);
            } else {
                throw new Exception('Token niet gevonden');
            }
            break;
            
        case 'update':
            // Update token IP adres en/of beschrijving
            $token_id = intval($_POST['token_id'] ?? 0);
            $allowed_ip = trim($_POST['allowed_ip'] ?? '');
            $description = trim($_POST['description'] ?? '');
            
            if (!$token_id) {
                throw new Exception('Token ID is verplicht');
            }
            
            // Valideer IP (optioneel, mag leeg zijn)
            if ($allowed_ip && !filter_var($allowed_ip, FILTER_VALIDATE_IP)) {
                throw new Exception('Ongeldig IP-adres formaat');
            }
            
            // Update token
            $owner = $pdTokenOwner($token_id);
            $stmt = $db->prepare("
                UPDATE kiosk_tokens 
                SET allowed_ip = ?, description = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $allowed_ip ?: null,
                $description ?: null,
                $token_id
            ]);
            
            {
                if ((string)($owner['allowed_ip'] ?? '') !== (string)$allowed_ip) {
                    pd_audit($db, 'USER_' . $owner['user_id'], 'UPDATE', 'kiosk token IP-beperking', $owner['allowed_ip'] ?: 'geen', $allowed_ip ?: 'geen');
                }
                echo json_encode([
                    'success' => true,
                    'message' => 'Token succesvol bijgewerkt'
                ]);
            }
            break;
            
        case 'get_users':
            // Haal alle actieve users op voor dropdown
            try {
                $stmt = $db->prepare("
                    SELECT id, username, display_name, role
                    FROM users
                    WHERE active = 1 AND deleted_at IS NULL
                    ORDER BY username
                ");
                $stmt->execute();
                // Alleen accounts waarvoor je een token mag maken
                $users = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), function ($u) use ($mayManage) {
                    return $mayManage((string)$u['role']);
                }));
                
                echo json_encode([
                    'success' => true,
                    'users' => $users,
                    'count' => count($users)
                ]);
            } catch (PDOException $e) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Fout bij ophalen gebruikers: ' . pd_public_error($e),
                    'users' => []
                ]);
            }
            break;
            
        default:
            throw new Exception('Onbekende actie: ' . $action);
    }
    
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database fout: ' . pd_public_error($e),
        'error_code' => $e->getCode()
    ]);
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => pd_public_error($e)
    ]);
}
