<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ═══════════════════════════════════════════════════════════════════
 * BESTANDSNAAM: users_manage_v2.php
 * LOCATIE:      /admin/users_manage.php
 * VERSIE:       2.0 - Complete User Management (Table Layout)
 * 
 * FEATURES:
 * - Tabel overzicht met alle users
 * - Sorteerbaar op elke kolom
 * - Live zoeken & filteren
 * - Inline editing (expandable rows)
 * - Account + Features + Presentatie in 1 pagina
 * ═══════════════════════════════════════════════════════════════════
 */

// CRITICAL: NO CACHE HEADERS
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/license_check.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../includes/infoscreen_rights.php';

requireAdmin();
requireAdminFeature('manage_users');
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/request_guard.php';
require_once __DIR__ . '/../includes/audit_helper.php';
require_once __DIR__ . '/../includes/twofa.php';
require_once __DIR__ . '/../includes/infoscreen.php';
pd_infoscreen_ensure_schema($db); // users.screen_mode (Infoscherm, 2.4.0)
pd_security_ensure_schema($db);
pd_2fa_ensure_schema($db);

$message    = '';
$error      = '';
$limitAlert = null;

if (!empty($_SESSION['pd_flash'])) {
    $message = $_SESSION['pd_flash'];
    unset($_SESSION['pd_flash']);
}
if (!empty($_SESSION['pd_limit_alert'])) {
    $alertData  = $_SESSION['pd_limit_alert'];
    unset($_SESSION['pd_limit_alert']);
    if (!function_exists('getLimitExceededMessage')) {
        require_once __DIR__ . '/../includes/license.php';
    }
    $limitAlert = getLimitExceededMessage($alertData['type'], (int)$alertData['limit']);
}

// Check if current user is superadmin
$currentUserId = $_SESSION['user_id'];
$currentUserStmt = $db->prepare("SELECT role FROM users WHERE id = ?");
$currentUserStmt->execute([$currentUserId]);
$currentUserData = $currentUserStmt->fetch();
$currentRole = (string)$currentUserData['role'];
$isSuperAdmin = ($currentRole === 'superadmin');

/**
 * Ensure the database has the user_groups table and related column.
 * This is safe to run on every page load for admin pages.
 */
function ensureUserGroupsSchema(PDO $db): void
{
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS user_groups (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            description VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $col = $db->query("SHOW COLUMNS FROM users LIKE 'group_id'")->fetch();
        if (!$col) {
            $db->exec("ALTER TABLE users ADD COLUMN group_id INT NULL AFTER role");
        }

        // 🆕 Koppeling gebruiker -> eigen medewerkerskaart. Hier ook zelf-herstellend
        // toevoegen (naast includes/migrations.php), zodat deze pagina ook werkt als
        // er nog niet eerder via het dashboard gemigreerd is.
        $linkCol = $db->query("SHOW COLUMNS FROM users LIKE 'linked_employee_id'")->fetch();
        if (!$linkCol) {
            $db->exec("ALTER TABLE users ADD COLUMN linked_employee_id VARCHAR(100) DEFAULT NULL AFTER group_id");
        }

        // Add foreign key constraint if it doesn't exist
        $fk = $db->prepare("SELECT COUNT(*) as cnt FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'group_id' AND REFERENCED_TABLE_NAME = 'user_groups'");
        $fk->execute();
        $fkExists = (int) $fk->fetchColumn();
        if ($fkExists === 0) {
            $db->exec("ALTER TABLE users ADD CONSTRAINT fk_users_group_id FOREIGN KEY (group_id) REFERENCES user_groups(id) ON DELETE SET NULL");
        }
    } catch (Throwable $e) {
        error_log('User groups schema ensure failed: ' . $e->getMessage());
    }
}

ensureUserGroupsSchema($db);

// Load groups for filtering and assignment
// This may fail on older installs where the user_groups table / group_id column
// does not yet exist. In that case we fall back to an empty list and keep the
// page working.
try {
    $groupsStmt = $db->query("SELECT id, name, description FROM user_groups ORDER BY name ASC");
    $groups = $groupsStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Log the error so it can be investigated; don't block the page.
    error_log('users_manage.php: failed to load user groups: ' . $e->getMessage());
    $groups = [];
    $error = 'Gebruikersgroepen konden niet geladen worden; controleer de database migratie.';
}

// 🆕 Load active employees for the "Gekoppelde medewerker" dropdown (koppeling
// gebruiker -> eigen medewerkerskaart). Alleen employee_id + naam nodig.
try {
    $employeesLinkStmt = $db->query("SELECT employee_id, naam FROM employees WHERE actief = 1 ORDER BY naam ASC");
    $employeesForLink = $employeesLinkStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('users_manage.php: failed to load employees for linking: ' . $e->getMessage());
    $employeesForLink = [];
}

// ═══════════════════════════════════════════════════════════════════
// AJAX ENDPOINTS
// ═══════════════════════════════════════════════════════════════════

// Get all groups (for dropdowns / filtering)
if (isset($_GET['action']) && $_GET['action'] === 'get_groups') {
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'groups' => $groups]);
    exit;
}

// Create or update a group
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['create_group', 'update_group'], true)) {
    header('Content-Type: application/json');

    if (!$isSuperAdmin) {
        echo json_encode(['success' => false, 'error' => 'Alleen SuperAdmin kan groepen beheren']);
        exit;
    }

    $groupName = trim($_POST['name'] ?? '');
    $groupDesc = trim($_POST['description'] ?? '');

    if ($groupName === '') {
        echo json_encode(['success' => false, 'error' => 'Groepsnaam is verplicht']);
        exit;
    }

    try {
        if ($_POST['action'] === 'create_group') {
            $stmt = $db->prepare("INSERT INTO user_groups (name, description) VALUES (?, ?)");
            $stmt->execute([$groupName, $groupDesc]);
            echo json_encode(['success' => true, 'message' => 'Groep aangemaakt']);
        } else {
            $groupId = intval($_POST['group_id'] ?? 0);
            if ($groupId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Ongeldige groep']);
                exit;
            }
            $stmt = $db->prepare("UPDATE user_groups SET name = ?, description = ? WHERE id = ?");
            $stmt->execute([$groupName, $groupDesc, $groupId]);
            echo json_encode(['success' => true, 'message' => 'Groep bijgewerkt']);
        }
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => 'Database fout: ' . pd_public_error($e)]);
    }
    exit;
}

// Delete a group (2.23.1: alleen via POST vanaf de eigen website, en in de audit log)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'delete_group' && isset($_POST['group_id'])) {
    header('Content-Type: application/json');
    pd_require_post_same_origin();

    if (!$isSuperAdmin) {
        echo json_encode(['success' => false, 'error' => 'Alleen SuperAdmin kan groepen verwijderen']);
        exit;
    }

    $groupId = intval($_POST['group_id']);
    if ($groupId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Ongeldige groep']);
        exit;
    }

    try {
        $nameStmt = $db->prepare("SELECT name FROM user_groups WHERE id = ?");
        $nameStmt->execute([$groupId]);
        $groupName = (string)$nameStmt->fetchColumn();

        $stmt = $db->prepare("DELETE FROM user_groups WHERE id = ?");
        $stmt->execute([$groupId]);
        if ($stmt->rowCount() > 0) {
            pd_audit($db, 'USERS', 'DELETE', 'groep', $groupName !== '' ? $groupName : ('#' . $groupId), null);
        }
        echo json_encode(['success' => true, 'message' => 'Groep verwijderd']);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => 'Database fout: ' . pd_public_error($e)]);
    }
    exit;
}

// Get user details (for editing)
if (isset($_GET['action']) && $_GET['action'] === 'get_user' && isset($_GET['user_id'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    
    $userId = intval($_GET['user_id']);
    $stmt = $db->prepare("SELECT SQL_NO_CACHE * FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($user) {
        // Wachtwoord-hash nooit naar de browser sturen
        unset($user['password_hash']);

        // 2FA-status en kiosk-token voor het bewerkformulier (knop "2FA resetten", kioskmelding).
        // SELECT * levert deze berekende velden niet; zonder deze twee bleef de resetknop altijd verborgen.
        $statusStmt = $db->prepare("SELECT (SELECT COUNT(*) FROM user_2fa WHERE user_id = ?) AS twofa_enabled,
                                           (SELECT COUNT(*) FROM kiosk_tokens WHERE user_id = ?) AS has_kiosk_token");
        $statusStmt->execute([$userId, $userId]);
        $user += $statusStmt->fetch(PDO::FETCH_ASSOC) ?: ['twofa_enabled' => 0, 'has_kiosk_token' => 0];

        // Parse features JSON
        $features = json_decode($user['features'] ?? '{}', true) ?: [];
        
        // Get all locations for checkboxes
        $locationsStmt = $db->query("SELECT location_name FROM locations WHERE active = 1 ORDER BY sort_order, location_name");
        $allLocations = $locationsStmt->fetchAll(PDO::FETCH_COLUMN);
        
        // Get all afdelingen for checkboxes
        $afdelingenStmt = $db->query("SELECT id, afdeling_name FROM afdelingen WHERE active = 1 ORDER BY sort_order, afdeling_name");
        $allAfdelingen = $afdelingenStmt->fetchAll(PDO::FETCH_ASSOC);
        $allAfdelingenFormatted = array_map(function($afd) {
            return ['id' => $afd['id'], 'name' => $afd['afdeling_name']];
        }, $allAfdelingen);
        
        // Get user's selected afdelingen
        $userAfdelingenStmt = $db->prepare("SELECT afdeling_id FROM user_afdelingen WHERE user_id = ?");
        $userAfdelingenStmt->execute([$userId]);
        $userAfdelingen = $userAfdelingenStmt->fetchAll(PDO::FETCH_COLUMN);
        
        echo json_encode([
            'success' => true,
            'user' => $user,
            'features' => $features,
            'allLocations' => $allLocations,
            'allAfdelingen' => $allAfdelingenFormatted,
            'afdelingen' => array_map('intval', $userAfdelingen),  // Convert to integers
            // Infoscherm-rechten (2.10.0), ook afgeleid van de instellingen van vóór 2.10.0
            'infoscreen' => pd_infoscreen_rights_from_features($features, (string)$user['role'])
                + ['onlyInfoscreen' => (string)$user['role'] === 'user' && !empty($features['onlyInfoscreen'])], // 2.19.0
            'infoscreenRights' => array_map(fn($r) => ['label' => $r[0], 'help' => $r[1], 'orgWide' => $r[2]], PD_IS_RIGHTS),
            'infoscreenPresets' => array_map(fn($p) => ['label' => $p[0], 'help' => $p[1], 'rights' => $p[2]], PD_IS_PRESETS),
        ]);
    } else {
        echo json_encode(['success' => false, 'error' => 'User not found']);
    }
    exit;
}

// Save user (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_user') {
    header('Content-Type: application/json');
    
    
    $userId = intval($_POST['user_id']);
    $displayName = trim($_POST['display_name']);
    $email = trim($_POST['email']);
    $role = $_POST['role'];
    $active = isset($_POST['active']) ? 1 : 0;
    $groupId = isset($_POST['group_id']) && $_POST['group_id'] !== '' ? intval($_POST['group_id']) : null;
    // 🆕 Koppeling gebruiker -> eigen medewerkerskaart (werkt alleen voor rol 'user',
    // zie app.js / get-user-features.php — hier gewoon opslaan zoals opgegeven)
    $linkedEmployeeId = isset($_POST['linked_employee_id']) && $_POST['linked_employee_id'] !== '' ? trim($_POST['linked_employee_id']) : null;

    // Presentatie settings
    $canShowPresentation = isset($_POST['can_show_presentation']) ? 1 : 0;
    $presentationId = trim($_POST['presentation_id'] ?? '');
    $presentationIdleSeconds = intval($_POST['presentation_idle_seconds'] ?? 120);
    
    // Scanner settings
    $canUseScanner = isset($_POST['can_use_scanner']) ? 1 : 0;
    
    // Features
    $visibleFields = $_POST['visible_fields'] ?? [];
    $extraButtons = [
        'PAUZE' => ($_POST['btn_pauze'] ?? '0') === '1',
        'THUISWERKEN' => ($_POST['btn_thuiswerken'] ?? '0') === '1',
        'VAKANTIE' => ($_POST['btn_vakantie'] ?? '0') === '1'
    ];
    
    $locations = $_POST['locations'] ?? [];

    // ✨ Sorteer Toggle Feature
    $sorteerFunctie = isset($_POST['can_toggle_sort']) ? true : false;
    $sorteerStandaard = in_array($_POST['sorteer_standaard'] ?? '', ['achternaam','voornaam','voornaam_status'])
        ? $_POST['sorteer_standaard']
        : 'voornaam_status';
    $zoomFunctie = isset($_POST['can_toggle_zoom']) ? true : false;
    $zoomStandaard = isset($_POST['zoom_standaard']) && is_numeric($_POST['zoom_standaard'])
        ? max(50, min(150, (int)$_POST['zoom_standaard']))
        : 100;

    // 📋 IN/UIT Bord weergave feature
    $inuitBord = isset($_POST['can_inuitbord']) ? true : false;

    // 📺 Infoscherm-rechten (2.6.0 / 2.9.0): berichten plaatsen en huisstijl aanpassen, alleen
    // voor de infoscherm-locaties van deze gebruiker
    // 2.10.0: alle rechten op het tabblad 📺 Infoscherm (alleen als dat tabblad is meegestuurd)
    $infoscreenNew = isset($_POST['infoscreen_set']) ? pd_infoscreen_rights_from_post($_POST) : null;

    // 🔐 Admin features (alleen voor admins)
    $adminFeatures = [];
    if ($role === 'admin') {
        $adminFeatureKeys = [
            'manage_locations', 'manage_departments', 'manage_locations_order',
            'manage_departments_order', 'manage_kiosk_tokens', 'manage_visitors',
            'manage_badges', 'manage_bulk_actions', 'view_audit_log',
            'manage_system_config', 'manage_substatus_dates', 'manage_users',
            'create_backup'
        ];
        foreach ($adminFeatureKeys as $key) {
            $adminFeatures[$key] = isset($_POST['admin_feature_' . $key]);
        }
    }

    // Per-screen infoscreen choices (Infoscherm › Schermen, 2.8.1) are not on this form: keep them
    $oldFeatStmt = $db->prepare("SELECT features FROM users WHERE id = ?");
    $oldFeatStmt->execute([$userId]);
    $oldFeatures = json_decode((string)$oldFeatStmt->fetchColumn(), true) ?: [];

    // 2.19.0: "Alleen infoscherm" (geen medewerkerskaarten), alleen voor de rol Gebruiker. Zonder het
    // tabblad Infoscherm in het formulier blijft de oude keuze staan.
    $onlyInfoscreen = ($role === 'user')
        && (isset($_POST['infoscreen_set']) ? isset($_POST['only_infoscreen']) : !empty($oldFeatures['onlyInfoscreen']));

    $features = json_encode([
        'visibleFields' => $visibleFields,
        'extraButtons' => $extraButtons,
        'locations' => $locations,
        'sorteerFunctie' => $sorteerFunctie,  // ← CORRECT FIELD NAME!
        'sorteerStandaard' => $sorteerStandaard,
        'zoomFunctie' => $zoomFunctie,
        'zoomStandaard' => $zoomStandaard,
        'inuitBord' => $inuitBord,            // ← IN/UIT Bord weergave
        'admin_features' => $adminFeatures,   // ← NEW: Admin feature permissions
        'onlyInfoscreen' => $onlyInfoscreen,  // 2.19.0: alleen infoscherm, geen medewerkerskaarten
    ] + (isset($oldFeatures['infoscreenParts']) ? ['infoscreenParts' => $oldFeatures['infoscreenParts']] : [])
      + (isset($oldFeatures['infoscreenBrand']) ? ['infoscreenBrand' => $oldFeatures['infoscreenBrand']] : [])
      + (isset($oldFeatures['infoscreenPlaylist']) ? ['infoscreenPlaylist' => $oldFeatures['infoscreenPlaylist']] : [])
      + ($infoscreenNew ?? array_intersect_key($oldFeatures, array_flip(['infoscreenRights', 'infoscreenAllLocations', 'infoscreenLocations', 'infoscreenEditor', 'infoscreenBranding']))));
    
    
    // Validation
    if (empty($displayName)) {
        echo json_encode(['success' => false, 'error' => 'Display name is verplicht']);
        exit;
    }

    // Nieuw wachtwoord: eerst controleren, zodat er niets half wordt opgeslagen
    $newPasswordInput = (string)($_POST['new_password'] ?? '');
    if ($newPasswordInput !== '') {
        $policyError = pd_password_policy_error($newPasswordInput);
        if ($policyError !== null) {
            echo json_encode(['success' => false, 'error' => $policyError]);
            exit;
        }
    }
    $mustChangePassword = isset($_POST['must_change_password']) ? 1 : 0;
    
    // Check permissions
    $targetUser = $db->query("SELECT role FROM users WHERE id = $userId")->fetch();
    if (!pd_can_manage_role($currentRole, (string)$targetUser['role'])) {
        echo json_encode(['success' => false, 'error' => 'Je mag geen gebruikers met een hogere rol dan jezelf bewerken']);
        exit;
    }
    if (!pd_can_manage_role($currentRole, (string)$role)) {
        echo json_encode(['success' => false, 'error' => 'Je mag geen gebruiker maken met een hogere rol dan jezelf']);
        exit;
    }
    
    try {
        // 2.23.0: stand van vóór de wijziging, voor de audit log
        $auditBefore = $db->prepare("SELECT display_name, email, role, active, linked_employee_id, features, twofa_required, must_change_password FROM users WHERE id = ?");
        $auditBefore->execute([$userId]);
        $auditOld = $auditBefore->fetch(PDO::FETCH_ASSOC) ?: [];
        
        // NO TRANSACTION - Direct update
        
        $stmt = $db->prepare("
            UPDATE users
            SET display_name = ?,
                email = ?,
                role = ?,
                group_id = ?,
                linked_employee_id = ?,
                active = ?,
                features = ?,
                can_show_presentation = ?,
                presentation_id = ?,
                presentation_idle_seconds = ?,
                can_use_scanner = ?,
                updated_at = NOW()
            WHERE id = ?
        ");

        $result = $stmt->execute([
            $displayName,
            $email,
            $role,
            $groupId,
            $linkedEmployeeId,
            $active,
            $features,
            $canShowPresentation,
            $presentationId,
            $presentationIdleSeconds,
            $canUseScanner,
            $userId
        ]);
        
        $rowsAffected = $stmt->rowCount();
        
        // CRITICAL: Verify IMMEDIATELY in separate query
        $verifyStmt = $db->prepare("SELECT presentation_idle_seconds, updated_at, LENGTH(features) as flen FROM users WHERE id = ?");
        $verifyStmt->execute([$userId]);
        $savedData = $verifyStmt->fetch(PDO::FETCH_ASSOC);
        
        // Update password if provided
        if ($newPasswordInput !== '') {
            $passwordHash = password_hash($newPasswordInput, PASSWORD_DEFAULT);
            $db->prepare("UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?")->execute([$passwordHash, $userId]);
        }

        // Infoscherm (2.4.0): wat het scherm bij inactiviteit toont
        require_once __DIR__ . '/../includes/infoscreen.php';
        $screenMode = $_POST['screen_mode'] ?? 'slides';
        if (in_array($screenMode, PD_IS_MODES, true) && pd_infoscreen_ensure_schema($db)) {
            $db->prepare("UPDATE users SET screen_mode = ? WHERE id = ?")->execute([$screenMode, $userId]);
        }

        // Verplichte wachtwoordwijziging bij eerstvolgende inlog (vinkje)
        $db->prepare("UPDATE users SET must_change_password = ? WHERE id = ?")->execute([$mustChangePassword, $userId]);

        // 2FA verplicht (2.3.0): bij aanzetten begint het uitstel van 7 dagen
        $twofaRequired = isset($_POST['twofa_required']) ? 1 : 0;
        $prevStmt = $db->prepare("SELECT twofa_required FROM users WHERE id = ?");
        $prevStmt->execute([$userId]);
        $prevRequired = (int)$prevStmt->fetchColumn();
        if ($twofaRequired === 1 && $prevRequired === 0) {
            $db->prepare("UPDATE users SET twofa_required = 1, twofa_grace_until = NOW() + INTERVAL " . (int)PD_2FA_GRACE_DAYS . " DAY WHERE id = ?")->execute([$userId]);
        } elseif ($twofaRequired === 0 && $prevRequired === 1) {
            $db->prepare("UPDATE users SET twofa_required = 0, twofa_grace_until = NULL WHERE id = ?")->execute([$userId]);
        }
        
        // Update user_afdelingen
        $afdelingen = $_POST['afdelingen'] ?? [];
        
        // Delete existing afdelingen for this user
        $deleteResult = $db->prepare("DELETE FROM user_afdelingen WHERE user_id = ?")->execute([$userId]);
        
        // Insert new afdelingen
        if (!empty($afdelingen)) {
            $insertStmt = $db->prepare("INSERT INTO user_afdelingen (user_id, afdeling_id) VALUES (?, ?)");
            foreach ($afdelingen as $afdelingId) {
                $insertStmt->execute([$userId, intval($afdelingId)]);
            }
        }
        
        
        // Audit log (2.23.0): wie veranderde wat aan deze gebruiker (nooit de wachtwoordwaarde zelf)
        if ($auditOld) {
            $auditAfter = $db->prepare("SELECT display_name, email, role, active, linked_employee_id, features, twofa_required, must_change_password FROM users WHERE id = ?");
            $auditAfter->execute([$userId]);
            $auditNew = $auditAfter->fetch(PDO::FETCH_ASSOC) ?: [];
            $featuresChanged = (string)($auditNew['features'] ?? '') !== (string)($auditOld['features'] ?? '');
            pd_audit_diff($db, 'USER_' . $userId, $auditOld, $auditNew, [
                'display_name' => 'naam', 'email' => 'e-mailadres', 'role' => 'rol', 'active' => 'actief',
                'linked_employee_id' => 'gekoppelde medewerker', 'twofa_required' => '2FA verplicht',
                'must_change_password' => 'wachtwoord moet gewijzigd worden',
            ]);
            if ($featuresChanged) pd_audit($db, 'USER_' . $userId, 'UPDATE', 'rechten en instellingen', null, 'gewijzigd');
            if ($newPasswordInput !== '') pd_audit($db, 'USER_' . $userId, 'UPDATE', 'wachtwoord', null, 'gewijzigd');
        }

        echo json_encode([
            'success' => true, 
            'message' => 'Gebruiker succesvol bijgewerkt'
        ]);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => 'Database fout: ' . pd_public_error($e)]);
    }
    exit;
}

// Create new user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_user') {
    header('Content-Type: application/json');
    
    $username = trim($_POST['username']);
    $password = $_POST['password'];
    $displayName = trim($_POST['display_name']);
    $email = trim($_POST['email']);
    $role = $_POST['role'];
    
    // Validation
    if (empty($username) || empty($password)) {
        echo json_encode(['success' => false, 'error' => 'Username en wachtwoord verplicht']);
        exit;
    }
    $policyError = pd_password_policy_error((string)$password);
    if ($policyError !== null) {
        echo json_encode(['success' => false, 'error' => $policyError]);
        exit;
    }
    $mustChangePassword = isset($_POST['must_change_password']) ? 1 : 0;
    
    if (!pd_can_manage_role($currentRole, (string)$role)) {
        echo json_encode(['success' => false, 'error' => 'Je mag geen gebruiker maken met een hogere rol dan jezelf']);
        exit;
    }
    
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    
    try {
        $stmt = $db->prepare("
            INSERT INTO users (username, password_hash, display_name, email, role, active, features, must_change_password)
            VALUES (?, ?, ?, ?, ?, 1, '{}', ?)
        ");
        $stmt->execute([$username, $passwordHash, $displayName, $email, $role, $mustChangePassword]);
        pd_audit($db, 'USER_' . (int)$db->lastInsertId(), 'INSERT', 'gebruiker', null, $username . ' (rol: ' . $role . ')');
        
        echo json_encode(['success' => true, 'message' => "Gebruiker '$username' succesvol aangemaakt"]);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Duplicate entry') !== false) {
            echo json_encode(['success' => false, 'error' => 'Username bestaat al']);
        } else {
            echo json_encode(['success' => false, 'error' => 'Database fout: ' . pd_public_error($e)]);
        }
    }
    exit;
}

// 2FA van een gebruiker resetten (telefoon kwijt, geen herstelcodes meer)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_2fa') {
    header('Content-Type: application/json');
    $userId = intval($_POST['user_id'] ?? 0);
    $targetStmt = $db->prepare("SELECT username, role, twofa_required FROM users WHERE id = ?");
    $targetStmt->execute([$userId]);
    $targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);
    if (!$targetUser) {
        echo json_encode(['success' => false, 'error' => 'Gebruiker niet gevonden']);
        exit;
    }
    if (!pd_can_manage_role($currentRole, (string)$targetUser['role'])) {
        echo json_encode(['success' => false, 'error' => 'Je mag de 2FA van een gebruiker met een hogere rol dan jezelf niet resetten']);
        exit;
    }
    try {
        pd_2fa_disable($db, $userId);
        // Is 2FA voor deze gebruiker verplicht, dan krijgt hij weer 7 dagen om het opnieuw in te stellen
        if ((int)$targetUser['twofa_required'] === 1) {
            $db->prepare("UPDATE users SET twofa_grace_until = NOW() + INTERVAL " . (int)PD_2FA_GRACE_DAYS . " DAY WHERE id = ?")->execute([$userId]);
        }
        error_log('2FA reset voor gebruiker ' . $targetUser['username'] . ' door ' . ($_SESSION['username'] ?? '?'));
        pd_audit($db, 'USER_' . $userId, 'UPDATE', '2FA', 'ingesteld', 'gereset');
        $resetMessage = ((int)$targetUser['twofa_required'] === 1)
            ? '2FA is gereset voor ' . $targetUser['username'] . '. Omdat 2FA voor deze gebruiker verplicht is, wordt bij de volgende inlog gevraagd het opnieuw in te stellen (' . (int)PD_2FA_GRACE_DAYS . ' dagen uitstel).'
            : '2FA is gereset voor ' . $targetUser['username'] . '. Bij de volgende inlog is alleen het wachtwoord nodig.';
        echo json_encode(['success' => true, 'message' => $resetMessage]);
    } catch (Throwable $e) {
        error_log('reset_2fa: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Resetten mislukt']);
    }
    exit;
}

// Bulk: 2FA verplicht stellen (met 7 dagen uitstel) of opheffen voor meerdere rollen tegelijk
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk_twofa') {
    header('Content-Type: application/json');

    $allowedRoles = array_values(array_filter(['user', 'employee_manager', 'user_manager', 'admin', 'superadmin'],
        function ($r) use ($currentRole) { return pd_can_manage_role($currentRole, $r); }));
    $roles = array_values(array_intersect($allowedRoles, (array)($_POST['roles'] ?? [])));
    if (!$roles) {
        echo json_encode(['success' => false, 'error' => 'Kies minimaal één rol']);
        exit;
    }
    $value = (($_POST['value'] ?? '1') === '1') ? 1 : 0;
    $placeholders = implode(',', array_fill(0, count($roles), '?'));

    try {
        // Alleen actieve accounts; kiosk-/tabletaccounts (met een kiosk-token) blijven buiten schot.
        if ($value === 1) {
            // let op: in MySQL worden de toewijzingen van links naar rechts uitgevoerd; de uitstelregel staat daarom eerst
            $sql = "UPDATE users u SET
                        u.twofa_grace_until = IF(u.twofa_required = 1 AND u.twofa_grace_until IS NOT NULL, u.twofa_grace_until, NOW() + INTERVAL " . (int)PD_2FA_GRACE_DAYS . " DAY),
                        u.twofa_required = 1
                    WHERE u.role IN ($placeholders) AND u.active = 1
                      AND NOT EXISTS (SELECT 1 FROM kiosk_tokens kt WHERE kt.user_id = u.id)";
        } else {
            $sql = "UPDATE users u SET u.twofa_required = 0, u.twofa_grace_until = NULL
                    WHERE u.role IN ($placeholders) AND u.active = 1
                      AND NOT EXISTS (SELECT 1 FROM kiosk_tokens kt WHERE kt.user_id = u.id)";
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($roles);
        pd_audit($db, 'USERS', 'UPDATE', '2FA verplicht (hele groep)', null, ($value ? 'aan' : 'uit') . ' voor rollen: ' . implode(', ', $roles) . ' (' . $stmt->rowCount() . ' gebruikers)');
        echo json_encode([
            'success' => true,
            'count'   => $stmt->rowCount(),
            'message' => $value
                ? '2FA verplicht gesteld voor ' . $stmt->rowCount() . ' gebruiker(s), met ' . (int)PD_2FA_GRACE_DAYS . ' dagen uitstel.'
                : '2FA-verplichting opgeheven voor ' . $stmt->rowCount() . ' gebruiker(s).',
        ]);
    } catch (PDOException $e) {
        error_log('bulk_twofa: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Database fout bij het instellen']);
    }
    exit;
}

// Bulk: verplichte wachtwoordwijziging voor meerdere rollen tegelijk aan- of uitzetten
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk_must_change') {
    header('Content-Type: application/json');

    $allowedRoles = array_values(array_filter(['user', 'employee_manager', 'user_manager', 'admin', 'superadmin'],
        function ($r) use ($currentRole) { return pd_can_manage_role($currentRole, $r); }));
    $roles = array_values(array_intersect($allowedRoles, (array)($_POST['roles'] ?? [])));
    if (!$roles) {
        echo json_encode(['success' => false, 'error' => 'Kies minimaal één rol']);
        exit;
    }
    $value = (($_POST['value'] ?? '1') === '1') ? 1 : 0;
    $placeholders = implode(',', array_fill(0, count($roles), '?'));

    try {
        // Alleen actieve accounts; kiosk-/tabletaccounts (met een kiosk-token) blijven buiten schot.
        $sql = "UPDATE users u SET u.must_change_password = ?
                WHERE u.role IN ($placeholders) AND u.active = 1
                  AND NOT EXISTS (SELECT 1 FROM kiosk_tokens kt WHERE kt.user_id = u.id)";
        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge([$value], $roles));
        pd_audit($db, 'USERS', 'UPDATE', 'wachtwoord wijzigen verplicht (hele groep)', null, ($value ? 'aan' : 'uit') . ' voor rollen: ' . implode(', ', $roles) . ' (' . $stmt->rowCount() . ' gebruikers)');
        echo json_encode([
            'success' => true,
            'count'   => $stmt->rowCount(),
            'message' => $value
                ? 'Verplichte wachtwoordwijziging ingesteld voor ' . $stmt->rowCount() . ' gebruiker(s).'
                : 'Verplichte wachtwoordwijziging uitgezet voor ' . $stmt->rowCount() . ' gebruiker(s).',
        ]);
    } catch (PDOException $e) {
        error_log('bulk_must_change: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Database fout bij het instellen']);
    }
    exit;
}

// Bulk: het domein van e-mailadressen vervangen (bijvoorbeeld na een nieuwe organisatienaam), eerst als controle (dry_run)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk_email_domain') {
    header('Content-Type: application/json');
    pd_require_post_same_origin();

    $clean = function (string $d): string {
        return strtolower(trim(ltrim(trim($d), '@')));
    };
    $oldDomain = $clean((string)($_POST['old_domain'] ?? ''));
    $newDomain = $clean((string)($_POST['new_domain'] ?? ''));
    $dryRun = ($_POST['dry_run'] ?? '1') !== '0';
    $domainOk = function (string $d): bool {
        return strlen($d) <= 190 && (bool)preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}$/', $d);
    };
    if (!$domainOk($oldDomain) || !$domainOk($newDomain)) {
        echo json_encode(['success' => false, 'error' => 'Vul twee geldige domeinnamen in, bijvoorbeeld oudebedrijf.nl en nieuwebedrijf.nl']);
        exit;
    }
    if ($oldDomain === $newDomain) {
        echo json_encode(['success' => false, 'error' => 'Het oude en het nieuwe domein zijn hetzelfde']);
        exit;
    }

    try {
        // Alleen adressen die precies op @oud eindigen (dus niet @sub.oud of @oud.com)
        $st = $db->prepare("SELECT id, username, role, email FROM users WHERE deleted_at IS NULL AND email IS NOT NULL AND LOWER(email) LIKE ? ORDER BY username");
        $st->execute(['%@' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $oldDomain)]);
        $todo = [];
        $notAllowed = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            if (!pd_can_manage_role($currentRole, (string)$u['role'])) {
                $notAllowed++; // hoger dan je eigen rol
                continue;
            }
            $local = substr((string)$u['email'], 0, strrpos((string)$u['email'], '@'));
            $u['new_email'] = $local . '@' . $newDomain;
            $todo[] = $u;
        }

        if (!$dryRun && $todo) {
            $db->beginTransaction();
            $up = $db->prepare("UPDATE users SET email = ? WHERE id = ?");
            foreach ($todo as $u) {
                $up->execute([$u['new_email'], $u['id']]);
                pd_audit($db, 'USER_' . $u['id'], 'UPDATE', 'e-mailadres', null, 'gewijzigd (domein vervangen)');
            }
            pd_audit($db, 'USERS', 'UPDATE', 'e-maildomein vervangen', null, '@' . $oldDomain . ' → @' . $newDomain . ' (' . count($todo) . ' gebruikers)');
            $db->commit();
        }

        $sample = [];
        foreach (array_slice($todo, 0, 10) as $u) {
            $sample[] = $u['username'] . ': ' . $u['email'] . ' → ' . $u['new_email'];
        }
        echo json_encode([
            'success' => true,
            'dry_run' => $dryRun,
            'count'   => count($todo),
            'not_allowed' => $notAllowed,
            'sample'  => $sample,
            'message' => $dryRun
                ? count($todo) . ' gebruiker(s) krijgen een ander e-mailadres. Er is nog niets opgeslagen.'
                : count($todo) . ' e-mailadres(sen) aangepast.',
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('bulk_email_domain: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Database fout bij het aanpassen']);
    }
    exit;
}

// Delete user
// 2.23.0: alleen via POST vanaf de eigen website (voorheen een GET-link, die van buitenaf aan te roepen was)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_user' && isset($_POST['user_id'])) {
    header('Content-Type: application/json');
    pd_require_post_same_origin();
    
    $userId = intval($_POST['user_id']);
    
    if ($userId === (int)($_SESSION['user_id'] ?? 0)) {
        echo json_encode(['success' => false, 'error' => 'Je kunt je eigen account niet verwijderen']);
        exit;
    }

    // Check permissions
    $targetStmt = $db->prepare("SELECT username, role FROM users WHERE id = ?");
    $targetStmt->execute([$userId]);
    $targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);
    if (!$targetUser) {
        echo json_encode(['success' => false, 'error' => 'Gebruiker niet gevonden']);
        exit;
    }
    if (!pd_can_manage_role($currentRole, (string)$targetUser['role'])) {
        echo json_encode(['success' => false, 'error' => 'Je mag geen gebruikers met een hogere rol dan jezelf verwijderen']);
        exit;
    }
    
    try {
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
        pd_audit($db, 'USER_' . $userId, 'DELETE', 'gebruiker', $targetUser['username'] . ' (rol: ' . $targetUser['role'] . ')', null);
        echo json_encode(['success' => true, 'message' => 'Gebruiker verwijderd']);
    } catch (PDOException $e) {
        error_log('delete_user: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Verwijderen is niet gelukt']);
    }
    exit;
}

// ═══════════════════════════════════════════════════════════════════
// GET ALL USERS FOR TABLE
// ═══════════════════════════════════════════════════════════════════

// FORCE NO CACHE - get fresh data every time
$usersStmt = $db->query("
    SELECT SQL_NO_CACHE u.id, u.username, u.display_name, u.email, u.role, u.active,
           u.group_id, g.name AS group_name,
           u.linked_employee_id,
           u.can_show_presentation, u.presentation_id, u.presentation_idle_seconds,
           u.screen_mode,
           u.can_use_scanner,
           u.features,
           u.must_change_password,
           u.twofa_required,
           u.twofa_grace_until,
           (SELECT COUNT(*) FROM user_2fa t2 WHERE t2.user_id = u.id) AS twofa_enabled,
           (SELECT COUNT(*) FROM kiosk_tokens kt2 WHERE kt2.user_id = u.id) AS has_kiosk_token,
           u.last_login,
           u.created_at,
           u.updated_at
    FROM users u
    LEFT JOIN user_groups g ON u.group_id = g.id
    ORDER BY u.username ASC
");
$users = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gebruikers Beheren</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body { 
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', system-ui, sans-serif;
            background: #f7fafc;
            padding: 20px;
            color: #2d3748;
        }
        
        .container { 
            max-width: 1600px; 
            margin: 0 auto; 
        }
        
        /* ═══ HEADER ═══ */
        .page-header {
            background: white;
            padding: 16px 20px;
            border-radius: 12px;
            margin-bottom: 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        
        .page-header h1 {
            font-size: 24px;
            color: #1a202c;
        }

        .page-header > div:first-child { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
        .page-header h1 { margin-top: 0 !important; }

        .page-header-actions {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .btn-sm {
            padding: 7px 14px;
            font-size: 13px;
        }
        
        .btn {
            padding: 10px 20px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            font-size: 14px;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-block;
        }
        
        .btn-back {
            background: #718096;
            color: white;
        }
        
        .btn-back:hover {
            background: #4a5568;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4);
        }
        
        .btn-success {
            background: #48bb78;
            color: white;
        }
        
        .btn-success:hover {
            background: #38a169;
        }
        
        .btn-danger {
            background: #f56565;
            color: white;
        }
        
        .btn-danger:hover {
            background: #e53e3e;
        }
        
        .btn-secondary {
            background: #e2e8f0;
            color: #4a5568;
        }
        
        .btn-secondary:hover {
            background: #cbd5e0;
        }
        
        /* ═══ TOOLBAR ═══ */
        .toolbar {
            background: white;
            padding: 12px 16px;
            border-radius: 12px;
            margin-bottom: 12px;
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        
        .search-box {
            flex: 1;
            min-width: 250px;
        }
        
        .search-box input {
            width: 100%;
            padding: 8px 12px;
            border: 1px solid #cbd5e0;
            border-radius: 8px;
            font-size: 14px;
        }
        
        .search-box input:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .filter-group {
            display: flex;
            gap: 10px;
            align-items: center;
        }
        
        .filter-group select {
            padding: 8px 12px;
            border: 1px solid #cbd5e0;
            border-radius: 8px;
            font-size: 14px;
            background: white;
            cursor: pointer;
        }
        
        .filter-group select:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .checkbox-filter {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 12px;
            background: #f7fafc;
            border-radius: 8px;
            font-size: 14px;
        }
        
        .checkbox-filter input[type="checkbox"] {
            width: 18px;
            height: 18px;
            cursor: pointer;
        }
        
        /* ═══ TABLE ═══ */
        /* Geen overflow:hidden: dat blokkeert de vaste Opslaan-balk (position: sticky) in het bewerkformulier */
        .users-table-container {
            background: white;
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }

        .users-table thead th:first-child { border-top-left-radius: 12px; }
        .users-table thead th:last-child { border-top-right-radius: 12px; }

        /* Rijen die door een filter verborgen zijn (gebruikersrij én bewerkrij samen) */
        .users-table tbody tr.is-filtered { display: none !important; }

        .user-sub { display: none; font-size: 12px; color: #718096; margin-top: 2px; word-break: break-all; }
        .user-count { font-size: 13px; color: #718096; white-space: nowrap; }
        .sort-select-mobile { display: none; }
        .edit-status { text-align: center; padding: 20px; color: #4a5568; }
        .edit-status-error { color: #c53030; }
        .edit-status .btn { margin: 8px 4px 0; }
        
        .users-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .users-table thead {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .users-table th {
            padding: 10px;
            text-align: left;
            font-weight: 600;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            cursor: pointer;
            user-select: none;
            position: relative;
        }
        
        .users-table th:hover {
            background: rgba(255,255,255,0.1);
        }
        
        .users-table th.sortable::after {
            content: ' ↕';
            opacity: 0.5;
            font-size: 12px;
        }
        
        .users-table th.sorted-asc::after {
            content: ' ↑';
            opacity: 1;
        }
        
        .users-table th.sorted-desc::after {
            content: ' ↓';
            opacity: 1;
        }
        
        .users-table tbody tr {
            border-bottom: 1px solid #e2e8f0;
            transition: background 0.2s;
        }
        
        .users-table tbody tr:hover {
            background: #f7fafc;
        }
        
        .users-table td {
            padding: 8px 10px;
            font-size: 13px;
            vertical-align: middle;
        }
        
        .user-role {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        
        .role-superadmin {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            color: white;
        }
        
        .role-admin {
            background: #4299e1;
            color: white;
        }
        
        .role-employee-manager {
            background: #ed8936;
            color: white;
        }

        .role-user-manager {
            background: #9f7aea;
            color: white;
        }
        
        .role-user {
            background: #48bb78;
            color: white;
        }

        .user-group-badge {
            display: inline-block;
            margin-left: 6px;
            padding: 2px 8px;
            border-radius: 10px;
            background: #e2e8f0;
            color: #2d3748;
            font-size: 11px;
            font-weight: 600;
        }
        
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
        }
        
        .status-active {
            background: #c6f6d5;
            color: #22543d;
        }
        
        .status-inactive {
            background: #fed7d7;
            color: #c53030;
        }
        
        .action-buttons {
            display: flex;
            gap: 6px;
        }
        
        .btn-icon {
            padding: 6px 10px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-size: 16px;
            transition: all 0.2s;
            background: #e2e8f0;
        }
        
        .btn-icon:hover {
            transform: translateY(-2px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        
        .btn-edit {
            background: #4299e1;
            color: white;
        }
        
        .btn-delete {
            background: #f56565;
            color: white;
        }
        
        /* ═══ EXPANDABLE ROW ═══ */
        .edit-row {
            display: none;
            background: #f7fafc;
        }
        
        .edit-row.active {
            display: table-row;
        }
        
        .edit-content {
            padding: 12px 16px 16px;
        }
        
        /* Vaste balk bovenaan: Opslaan blijft in beeld, ook bij lange tabbladen */
        .edit-header {
            position: sticky;
            top: 0;
            z-index: 20;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin: -12px 0 12px;
            padding: 10px 4px;
            background: #fff;
            border-bottom: 1px solid #e2e8f0;
            box-shadow: 0 2px 6px rgba(0,0,0,0.06);
        }
        
        .edit-header h3 {
            font-size: 16px;
            color: #1a202c;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        
        .edit-actions {
            display: flex;
            gap: 8px;
            flex: none;
        }
        
        .edit-section {
            background: white;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        
        .edit-section h4 {
            font-size: 16px;
            color: #2d3748;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }
        
        /* TAB NAVIGATION */
        .tabs-container {
            background: white;
            border-radius: 10px;
            overflow: hidden;
            border: 1px solid #e2e8f0;
            margin-bottom: 0;
        }
        
        .tabs-header {
            display: flex;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            padding: 6px 8px 0;
            margin: 0;
            overflow-x: auto;
            gap: 2px;
            scrollbar-width: thin;
            -webkit-overflow-scrolling: touch;
        }
        
        .tab-button {
            flex: 0 0 auto;
            padding: 9px 14px;
            background: transparent;
            border: none;
            border-bottom: 3px solid transparent;
            border-radius: 8px 8px 0 0;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            color: #64748b;
            transition: all 0.2s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            white-space: nowrap;
        }
        
        .tab-button:hover {
            background: rgba(102, 126, 234, 0.08);
            color: #667eea;
        }
        
        .tab-button.active {
            background: white;
            color: #667eea;
            border-bottom-color: #667eea;
        }
        
        .tab-content {
            display: none;
            padding: 16px;
            background: white;
        }
        
        .tab-content.active {
            display: block;
            animation: tabFadeIn 0.3s ease;
        }
        
        .tab-content h4 {
            font-size: 15px;
            color: #2d3748;
            margin-bottom: 12px;
            padding-bottom: 8px;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        @keyframes tabFadeIn {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        /* ═══ GROUP FILTER ═══ */
        .group-filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 12px;
        }
        
        .group-filter-button {
            padding: 7px 12px;
            font-size: 13px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            background: white;
            color: #4a5568;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.2s;
        }
        
        .group-filter-button:hover {
            background: rgba(102, 126, 234, 0.1);
            border-color: #667eea;
        }
        
        .group-filter-button.active {
            background: #667eea;
            color: white;
            border-color: #667eea;
        }
        
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 12px 16px;
        }

        /* Vaste kolomindeling in het bewerkscherm: geen velden van 2000 px breed op een groot scherm */
        .edit-content form { max-width: 1120px; }
        .tab-content > h4 { display: none; }
        .form-grid-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .form-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .field-hint { font-size: 12px; color: #718096; margin-top: 8px; }
        .section-title { font-size: 13px; font-weight: 700; color: #4a5568; margin-bottom: 8px; }
        .split { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 12px; }
        .panel { border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 12px; background: #fff; }
        .checkbox-grid.compact { grid-template-columns: repeat(auto-fill, minmax(135px, 1fr)); gap: 6px 10px; }

        /* Optiekaartjes: een vinkje met uitleg, de hele kaart is klikbaar */
        .opt-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 10px; margin-top: 14px; }
        .opt-card { display: flex; gap: 10px; align-items: flex-start; padding: 9px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; font-size: 13px; line-height: 1.35; cursor: pointer; }
        .opt-card.static { cursor: default; flex-direction: column; gap: 8px; align-items: stretch; }
        .opt-card .opt-inner { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
        .opt-card input[type="checkbox"] { width: 18px; height: 18px; flex: none; margin-top: 1px; cursor: pointer; }
        .opt-card small { display: block; color: #718096; font-size: 12px; margin-top: 2px; font-weight: normal; }
        .opt-card .btn { align-self: flex-start; }
        .opt-control { display: block; width: 100%; margin-top: 6px; padding: 6px 8px; border: 1px solid #cbd5e0; border-radius: 6px; font-size: 13px; background: #fff; }
        .opt-card:has(input[type="checkbox"]:checked) { background: #eef2ff; border-color: #c3dafe; }
        .idle-time-label { font-size: 14px; }
        
        .form-group {
            margin-bottom: 0;
        }
        
        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 5px;
            color: #4a5568;
            font-size: 13px;
        }
        
        .form-group input,
        .form-group select {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #cbd5e0;
            border-radius: 6px;
            font-size: 14px;
        }
        
        .form-group input:focus,
        .form-group select:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .checkbox-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
            gap: 8px 12px;
        }
        
        .checkbox-item {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .checkbox-item input[type="checkbox"] {
            width: 18px;
            height: 18px;
            cursor: pointer;
        }
        
        .checkbox-item label {
            cursor: pointer;
            font-size: 14px;
            margin: 0;
        }
        
        .idle-time-input {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .idle-time-input input {
            width: 90px;
            padding: 6px 8px;
            font-size: 15px;
            font-weight: 600;
            text-align: center;
            border: 1px solid #3182ce;
            border-radius: 6px;
        }
        
        .idle-time-label {
            font-weight: 600;
            color: #2d3748;
            font-size: 16px;
        }
        
        .idle-time-preview {
            color: #718096;
            font-size: 14px;
        }
        
        .idle-time-preview span {
            font-weight: 600;
            color: #3182ce;
        }
        
        .info-text {
            color: #4a5568;
            font-size: 13px;
            line-height: 1.5;
            margin-top: 8px;
        }
        
        /* ═══ MODAL ═══ */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
        }
        
        .modal.active {
            display: flex;
        }
        
        .modal-content {
            background: white;
            padding: 30px;
            border-radius: 12px;
            max-width: 500px;
            width: 90%;
            max-height: 90vh;
            overflow-y: auto;
        }
        
        .modal-header {
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #e2e8f0;
        }
        
        .modal-header h3 {
            font-size: 20px;
            color: #1a202c;
        }
        
        .modal-footer {
            margin-top: 20px;
            padding-top: 15px;
            border-top: 2px solid #e2e8f0;
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }
        
        /* ═══ TOAST NOTIFICATIONS ═══ */
        .toast {
            position: fixed;
            top: 20px;
            right: 20px;
            max-width: calc(100vw - 40px);
            padding: 15px 20px;
            border-radius: 8px;
            color: white;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
            z-index: 2000;
            animation: slideIn 0.3s ease-out;
        }
        
        @keyframes slideIn {
            from {
                transform: translateX(400px);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }
        
        .toast-success {
            background: #48bb78;
        }
        
        .toast-error {
            background: #f56565;
        }
        
        /* ═══ RESPONSIVE ═══ */
        @media (max-width: 1100px) {
            /* Smalle schermen: gebruikersnaam en e-mail onder de naam in plaats van eigen kolommen */
            .users-table th.col-username, .users-table td.col-username,
            .users-table th.col-email, .users-table td.col-email { display: none; }
            .user-sub { display: block; }
        }

        @media (max-width: 900px) {
            .form-grid-3, .form-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }

        @media (max-width: 800px) {
            body { padding: 10px; }
            .page-header { padding: 12px 14px; margin-bottom: 10px; }
            .page-header h1 { font-size: 19px; }
            .page-header-actions { width: 100%; gap: 6px; }
            .page-header-actions .btn { padding: 7px 10px; font-size: 12px; }
            .toast { left: 10px; right: 10px; top: 10px; }

            .sort-select-mobile { display: block; width: 100%; padding: 8px 12px; border: 1px solid #cbd5e0; border-radius: 8px; font-size: 16px; background: white; }
            .toolbar { padding: 10px; gap: 8px; }
            .search-box { min-width: 0; }
            .search-box input, .filter-group select { font-size: 16px; }

            /* Elke gebruiker wordt een compacte kaart: past altijd op het scherm, niets om naar links/rechts te scrollen */
            .users-table-container { background: transparent; box-shadow: none; }
            .users-table, .users-table tbody { display: block; width: 100%; }
            .users-table thead { display: none; }
            .users-table tbody tr.user-row {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 6px 8px;
                background: white;
                border: none;
                border-radius: 10px;
                padding: 10px 12px;
                margin-bottom: 8px;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .users-table tbody tr.user-row:hover { background: white; }
            .users-table td { display: block; padding: 0; font-size: 13px; }
            .users-table td.col-name { flex: 1 1 calc(100% - 110px); min-width: 0; order: 1; }
            .users-table td.col-actions { flex: 0 0 auto; order: 2; }
            .users-table td.col-role { flex: 0 0 auto; order: 3; }
            .users-table td.col-status { flex: 1 1 auto; order: 4; min-width: 0; }
            .users-table td.col-pres, .users-table td.col-scan,
            .users-table td.col-username, .users-table td.col-email { display: none; }
            .btn-icon { min-width: 42px; min-height: 40px; }

            .users-table tbody tr.edit-row.active { display: block; margin: -4px 0 10px; }
            .users-table tbody tr.edit-row td { display: block; padding: 0; }
            .edit-content { padding: 0 10px 12px; background: white; border-radius: 10px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); }
            .edit-header { margin: 0 -10px 10px; padding: 8px 10px; border-radius: 10px 10px 0 0; }
            .edit-header .btn-text { display: none; }
            .tab-content { padding: 12px; }
            .form-grid-3, .form-grid-2 { grid-template-columns: 1fr; }
            .opt-grid { grid-template-columns: 1fr; }
            .split { grid-template-columns: 1fr; }
            .opt-control, .idle-time-input input { font-size: 16px; }
            .form-group input, .form-group select, .tab-content select, .tab-content input[type=text], .tab-content input[type=number] { font-size: 16px; }
            .checkbox-grid, .checkbox-grid.compact { grid-template-columns: 1fr 1fr; }
            .checkbox-item { min-height: 32px; }
        }
        
        @media (max-width: 768px) {
            .toolbar {
                flex-direction: column;
                align-items: stretch;
            }
            
            .search-box {
                width: 100%;
            }
            
            .filter-group {
                flex-wrap: wrap;
                width: 100%;
            }
            
            .filter-group select {
                flex: 1 1 150px;
                width: auto;
            }

            .filter-group .sort-select-mobile {
                flex: 1 1 100%;
            }
            
            .form-grid {
                grid-template-columns: 1fr;
            }
        }

        .license-limit-alert {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 25px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            gap: 20px;
            margin: 20px 0;
            box-shadow: 0 8px 20px rgba(102, 126, 234, 0.3);
        }
        .license-limit-alert .alert-icon { font-size: 48px; opacity: 0.9; }
        .license-limit-alert .alert-content { flex: 1; }
        .license-limit-alert .alert-content h3 { margin: 0 0 10px 0; font-size: 20px; }
        .license-limit-alert .alert-content p { margin: 5px 0; opacity: 0.95; }
        .license-limit-alert .alert-actions { flex-shrink: 0; }
        .btn-upgrade {
            background: white;
            color: #667eea;
            padding: 12px 30px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            white-space: nowrap;
            transition: transform 0.2s;
            display: inline-block;
        }
        .btn-upgrade:hover { transform: scale(1.05); box-shadow: 0 4px 12px rgba(0,0,0,0.2); }
    </style>
</head>
<body>
    <div class="container">
        <!-- HEADER -->
        <div class="page-header">
            <div>
                <a href="dashboard.php" class="btn btn-back">← Dashboard</a>
                <h1 style="margin-top: 10px;">👥 Gebruikers Beheren</h1>
            </div>
            <div class="page-header-actions">
                <?php if ($isSuperAdmin): ?>
                <button onclick="openGroupModal()" class="btn btn-secondary">⚙️ Groepen beheren</button>
                <?php endif; ?>
                <button onclick="openMustChangeModal()" class="btn btn-secondary" title="Laat gebruikers bij hun volgende inlog een nieuw wachtwoord kiezen">🔑 Wachtwoord wijzigen verplichten</button>
                <button onclick="openTwofaModal()" class="btn btn-secondary" title="Maak tweestapsverificatie verplicht voor gekozen rollen">🔐 2FA verplichten</button>
                <button onclick="openEmailDomainModal()" class="btn btn-secondary" title="Vervang het domein van e-mailadressen, bijvoorbeeld na een nieuwe organisatienaam">✉️ E-maildomein vervangen</button>
                <button onclick="openCreateModal()" class="btn btn-primary">+ Nieuwe Gebruiker</button>
            </div>
        </div>
        
        <?php if ($message): ?>
            <div style="background:#d4edda;color:#155724;padding:15px;border-radius:6px;margin-bottom:20px;"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($limitAlert): ?>
            <div class="license-limit-alert">
                <div class="alert-icon"><?= $limitAlert['icon'] ?></div>
                <div class="alert-content">
                    <h3><?= $limitAlert['title'] ?></h3>
                    <p><?= $limitAlert['message'] ?></p>
                    <p><?= $limitAlert['upgradeMessage'] ?></p>
                </div>
                <div class="alert-actions">
                    <a href="license_management.php" class="btn-upgrade">Upgrade Pakket</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- TOOLBAR -->
        <div class="toolbar">
            <div class="search-box">
                <input type="text" id="search-input" placeholder="🔍 Zoek op naam, username of email...">
            </div>
            
            <div class="filter-group">
                <select id="filter-role">
                    <option value="">Alle rollen</option>
                    <option value="superadmin">👑 SuperAdmin</option>
                    <option value="admin">🔧 Admin</option>
                    <option value="employee_manager">👷 Medewerker Beheerder</option>
                    <option value="user_manager">👥 Gebruiker Beheerder</option>
                    <option value="user">👤 User</option>
                </select>
                
                <div class="checkbox-filter">
                    <input type="checkbox" id="filter-active" checked>
                    <label for="filter-active">Alleen actieve users</label>
                </div>

                <select id="sort-select" class="sort-select-mobile" aria-label="Sorteren">
                    <option value="display_name:asc">Sorteer: naam A→Z</option>
                    <option value="display_name:desc">Sorteer: naam Z→A</option>
                    <option value="role:asc">Sorteer: rol</option>
                    <option value="active:desc">Sorteer: actief eerst</option>
                    <option value="last_login:desc">Sorteer: laatst ingelogd</option>
                </select>
            </div>
            <span class="user-count" id="user-count"></span>
        </div>

        <!-- GROUP FILTER -->
        <div class="group-filter-bar" id="group-filter-bar">
            <button class="group-filter-button active" data-group-id="">Alle gebruikers</button>
            <?php foreach ($groups as $group): ?>
                <button class="group-filter-button" data-group-id="<?= $group['id'] ?>"><?= htmlspecialchars($group['name']) ?></button>
            <?php endforeach; ?>
        </div>
        
        <!-- TABLE -->
        <div class="users-table-container">
            <table class="users-table">
                <thead>
                    <tr>
                        <th class="sortable col-name" data-sort="display_name">Naam</th>
                        <th class="sortable col-username" data-sort="username">Username</th>
                        <th class="sortable col-email" data-sort="email">Email</th>
                        <th class="sortable col-role" data-sort="role">Rol</th>
                        <th class="sortable col-status" data-sort="active">Status</th>
                        <th class="sortable col-pres" data-sort="can_show_presentation">Presentatie</th>
                        <th class="sortable col-scan" data-sort="can_use_scanner">Scanner</th>
                        <th class="col-actions">Acties</th>
                    </tr>
                </thead>
                <tbody id="users-table-body">
                    <?php foreach ($users as $user): ?>
                    <tr class="user-row" data-user-id="<?= $user['id'] ?>" data-role="<?= $user['role'] ?>" data-active="<?= $user['active'] ?>" data-group-id="<?= $user['group_id'] ?? '' ?>">
                        <td class="col-name">
                            <strong><?= htmlspecialchars($user['display_name'] ?: $user['username']) ?></strong>
                            <?php if (!empty($user['group_name'])): ?>
                                <span class="user-group-badge"><?= htmlspecialchars($user['group_name']) ?></span>
                            <?php endif; ?>
                            <div class="user-sub"><?= htmlspecialchars($user['username']) ?><?= !empty($user['email']) ? ' · ' . htmlspecialchars($user['email']) : '' ?></div>
                        </td>
                        <td class="col-username"><?= htmlspecialchars($user['username']) ?></td>
                        <td class="col-email"><?= htmlspecialchars($user['email'] ?: '-') ?></td>
                        <td class="col-role">
                            <?php if ($user['role'] === 'superadmin'): ?>
                                <span class="user-role role-superadmin">👑 SuperAdmin</span>
                            <?php elseif ($user['role'] === 'admin'): ?>
                                <span class="user-role role-admin">🔧 Admin</span>
                            <?php elseif ($user['role'] === 'employee_manager'): ?>
                                <span class="user-role role-employee-manager">👷 Medewerker Beheerder</span>
                            <?php elseif ($user['role'] === 'user_manager'): ?>
                                <span class="user-role role-user-manager">👥 Gebruiker Beheerder</span>
                            <?php else: ?>
                                <span class="user-role role-user">👤 User</span>
                            <?php endif; ?>
                        </td>
                        <td class="col-status">
                            <?php if ($user['active']): ?>
                                <span class="status-badge status-active">✅ Actief</span>
                            <?php else: ?>
                                <span class="status-badge status-inactive">❌ Inactief</span>
                            <?php endif; ?>
                            <?php if (!empty($user['must_change_password'])): ?>
                                <span class="status-badge" style="background:#fefcbf; color:#744210; margin-left:4px;" title="Moet bij de eerstvolgende inlog een nieuw wachtwoord kiezen">🔑 nieuw ww</span>
                            <?php endif; ?>
                            <?php if (!empty($user['twofa_enabled'])): ?>
                                <span class="status-badge" style="background:#c6f6d5; color:#22543d; margin-left:4px;" title="Tweestapsverificatie staat aan">🔐 2FA aan</span>
                            <?php elseif (!empty($user['twofa_required']) && !empty($user['has_kiosk_token'])): ?>
                                <span class="status-badge" style="background:#e2e8f0; color:#4a5568; margin-left:4px;" title="Kiosk-/tabletaccount (heeft een kiosk-token): 2FA wordt nooit gevraagd">📺 kiosk: geen 2FA</span>
                            <?php elseif (!empty($user['twofa_required'])): ?>
                                <span class="status-badge" style="background:#feebc8; color:#7b341e; margin-left:4px;" title="2FA is verplicht gesteld, maar nog niet ingesteld<?= !empty($user['twofa_grace_until']) ? ' (uitstel tot ' . htmlspecialchars(date('d-m-Y', strtotime($user['twofa_grace_until']))) . ')' : '' ?>">🔐 2FA verplicht</span>
                            <?php endif; ?>
                            <div style="font-size:11px; color:#718096; margin-top:3px;">
                                <?= !empty($user['last_login']) ? 'Laatste inlog: ' . htmlspecialchars(date('d-m-Y H:i', strtotime($user['last_login']))) : 'Nog niet ingelogd' ?>
                            </div>
                        </td>
                        <td class="col-pres">
                            <?php if ($user['can_show_presentation'] && in_array($user['screen_mode'] ?? 'slides', ['infoscreen', 'combined'], true)): ?>
                                <span title="<?= ($user['screen_mode'] ?? '') === 'combined' ? 'Google Slides + infoscherm' : 'Infoscherm' ?>">📺 <?= $user['presentation_idle_seconds'] ?>s</span>
                            <?php elseif ($user['can_show_presentation'] && $user['presentation_id']): ?>
                                <span title="Presentatie: <?= htmlspecialchars($user['presentation_id']) ?>">🎬 <?= $user['presentation_idle_seconds'] ?>s</span>
                            <?php else: ?>
                                <span style="color: #cbd5e0;">-</span>
                            <?php endif; ?>
                        </td>
                        <td class="col-scan">
                            <?php if ($user['can_use_scanner']): ?>
                                <span class="status-badge" style="background: #10b981; color: white;">📷 Aan</span>
                            <?php else: ?>
                                <span class="status-badge" style="background: #cbd5e0; color: #64748b;">📷 Uit</span>
                            <?php endif; ?>
                        </td>
                        <td class="col-actions">
                            <div class="action-buttons">
                                <button class="btn-icon btn-edit" onclick="toggleEditRow(<?= $user['id'] ?>)" title="Bewerken">✏️</button>
                                <?php if ($user['id'] != $currentUserId): ?>
                                <button class="btn-icon btn-delete" onclick="deleteUser(<?= $user['id'] ?>, '<?= htmlspecialchars($user['username']) ?>')" title="Verwijderen">🗑️</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <tr class="edit-row" id="edit-row-<?= $user['id'] ?>">
                        <td colspan="8">
                            <div class="edit-content" id="edit-content-<?= $user['id'] ?>">
                                <!-- Content loaded via AJAX -->
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    
    <!-- CREATE USER MODAL -->
    <div class="modal" id="create-modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>➕ Nieuwe Gebruiker Aanmaken</h3>
            </div>
            
            <form id="create-user-form">
                <div class="form-group">
                    <label>Username *</label>
                    <input type="text" name="username" required>
                </div>
                
                <div class="form-group">
                    <label>Wachtwoord * (minimaal <?= (int)PD_MIN_PASSWORD_LENGTH ?> tekens)</label>
                    <input type="password" name="password" required minlength="<?= (int)PD_MIN_PASSWORD_LENGTH ?>" autocomplete="new-password">
                    <label style="display:flex; gap:8px; align-items:flex-start; font-weight:normal; margin-top:8px;">
                        <input type="checkbox" name="must_change_password" value="1" checked style="width:auto; padding:0; border:none; margin:3px 0 0 0; flex:none;">
                        <span>Gebruiker moet bij de eerste inlog zelf een nieuw wachtwoord kiezen <small style="color:#666;">(aanbevolen: dan kent alleen de gebruiker het wachtwoord)</small></span>
                    </label>
                </div>
                
                <div class="form-group">
                    <label>Display Naam</label>
                    <input type="text" name="display_name">
                </div>
                
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email">
                </div>
                
                <div class="form-group">
                    <label>Rol</label>
                    <select name="role">
                        <option value="user">👤 User</option>
                        <option value="employee_manager">👷 Medewerker Beheerder</option>
                        <option value="user_manager">👥 Gebruiker Beheerder</option>
                        <option value="admin">🔧 Admin</option>
                        <?php if ($isSuperAdmin): ?>
                        <option value="superadmin">👑 SuperAdmin</option>
                        <?php endif; ?>
                    </select>
                </div>
            </form>
            
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="closeCreateModal()">Annuleren</button>
                <button class="btn btn-success" onclick="createUser()">✓ Aanmaken</button>
            </div>
        </div>
    </div>

    <!-- GROUP MANAGEMENT MODAL -->
    <!-- Modal: wachtwoord wijzigen verplichten -->
    <div id="mustchange-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>🔑 Wachtwoord wijzigen verplichten</h3>
            </div>
            <p style="font-size:14px; color:#4a5568; margin-bottom:12px;">
                Gebruikers met de gekozen rol moeten bij hun eerstvolgende inlog (of binnen 5 minuten als ze nu ingelogd zijn) een nieuw wachtwoord kiezen.
                Alleen actieve accounts. Kiosk- en tabletaccounts (met een kiosk-token) worden overgeslagen.
                <strong>Let op:</strong> jijzelf valt er ook onder als je rol is aangevinkt.
            </p>
            <div class="form-group">
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="mcp-role" value="user" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👤 User</label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="mcp-role" value="employee_manager" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👷 Medewerker Beheerder</label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="mcp-role" value="user_manager" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👥 Gebruiker Beheerder</label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="mcp-role" value="admin" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 🔧 Admin</label>
                <?php if ($isSuperAdmin): ?>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="mcp-role" value="superadmin" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👑 SuperAdmin</label>
                <?php endif; ?>
            </div>
            <div class="modal-footer" style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
                <button class="btn btn-secondary" onclick="closeMustChangeModal()">Annuleren</button>
                <button class="btn btn-secondary" onclick="bulkMustChange(0)">Verplichting opheffen</button>
                <button class="btn btn-success" onclick="bulkMustChange(1)">✓ Verplichten</button>
            </div>
        </div>
    </div>

    <!-- Modal: e-maildomein vervangen -->
    <div id="emaildomain-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>✉️ E-maildomein vervangen</h3>
            </div>
            <p style="font-size:14px; color:#4a5568; margin-bottom:12px;">
                Vervangt het deel achter de @ van de e-mailadressen van gebruikersaccounts, bijvoorbeeld wanneer je organisatie een andere naam heeft gekregen.
                Alleen adressen die precies op het oude domein eindigen worden aangepast (de naam voor de @ blijft). Eerst zie je wat er verandert; pas na bevestiging wordt het opgeslagen.
                Accounts met een hogere rol dan jij worden overgeslagen. De e-mailadressen van medewerkers pas je aan met de CSV-export en -import.
            </p>
            <div class="form-group">
                <label for="ed-old">Oud domein</label>
                <input type="text" id="ed-old" placeholder="oudebedrijf.nl" autocomplete="off">
            </div>
            <div class="form-group">
                <label for="ed-new">Nieuw domein</label>
                <input type="text" id="ed-new" placeholder="nieuwebedrijf.nl" autocomplete="off">
            </div>
            <div id="ed-result" style="font-size:14px; margin-bottom:10px;"></div>
            <div class="modal-footer" style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
                <button class="btn btn-secondary" onclick="closeEmailDomainModal()">Sluiten</button>
                <button class="btn btn-primary" id="ed-check-btn" onclick="emailDomain(true)">🔍 Controleren</button>
                <button class="btn btn-success" id="ed-apply-btn" onclick="emailDomain(false)" style="display:none;">✓ Doorvoeren</button>
            </div>
        </div>
    </div>

    <!-- Modal: 2FA verplichten -->
    <div id="twofa-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>🔐 Tweestapsverificatie verplichten</h3>
            </div>
            <p style="font-size:14px; color:#4a5568; margin-bottom:12px;">
                Gebruikers met de gekozen rol moeten tweestapsverificatie (authenticator-app) instellen. Ze krijgen <?= (int)PD_2FA_GRACE_DAYS ?> dagen uitstel: bij het inloggen wordt het ze voorgesteld en na die periode is instellen verplicht om verder te kunnen.
                Alleen actieve accounts. Kiosk- en tabletaccounts (met een kiosk-token) worden overgeslagen.
                <strong>Let op:</strong> jijzelf valt er ook onder als je rol is aangevinkt.
            </p>
            <div class="form-group">
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="twofa-role" value="user" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👤 User</label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="twofa-role" value="employee_manager" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👷 Medewerker Beheerder</label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="twofa-role" value="user_manager" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👥 Gebruiker Beheerder</label>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="twofa-role" value="admin" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 🔧 Admin</label>
                <?php if ($isSuperAdmin): ?>
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal; margin-bottom:6px;"><input type="checkbox" class="twofa-role" value="superadmin" checked style="width:auto; padding:0; border:none; margin:0; flex:none;"> 👑 SuperAdmin</label>
                <?php endif; ?>
            </div>
            <div class="modal-footer" style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
                <button class="btn btn-secondary" onclick="closeTwofaModal()">Annuleren</button>
                <button class="btn btn-secondary" onclick="bulkTwofa(0)">Verplichting opheffen</button>
                <button class="btn btn-success" onclick="bulkTwofa(1)">✓ Verplichten</button>
            </div>
        </div>
    </div>

    <div class="modal" id="group-modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>👥 Groepen Beheren</h3>
            </div>
            <div class="modal-body">
                <form id="group-form" onsubmit="saveGroup(); return false;">
                    <input type="hidden" name="group_id" id="group-id" value="">
                    <div class="form-group">
                        <label>Naam</label>
                        <input type="text" name="name" id="group-name" required>
                    </div>
                    <div class="form-group">
                        <label>Beschrijving</label>
                        <input type="text" name="description" id="group-description">
                    </div>
                    <div class="form-group" style="margin-top: 10px;">
                        <button type="submit" class="btn btn-success">💾 Opslaan</button>
                        <button type="button" class="btn btn-secondary" onclick="resetGroupForm()">✚ Nieuwe groep</button>
                    </div>
                </form>

                <div style="margin-top: 20px;">
                    <h4 style="margin-bottom: 10px;">Bestaande groepen</h4>
                    <div id="group-list"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="closeGroupModal()">Sluiten</button>
            </div>
        </div>
    </div>

    <script>
        // ═══════════════════════════════════════════════════════════════════
        // JAVASCRIPT
        // ═══════════════════════════════════════════════════════════════════
        
        // ⚠️ FIX: Force reload on back button (bfcache prevention)
        window.addEventListener('pageshow', function(event) {
            if (event.persisted || (window.performance && window.performance.navigation.type === 2)) {
                console.log('🔄 Page loaded from cache - forcing reload');
                window.location.href = window.location.pathname + '?t=' + Date.now();
            }
        });
        
        // HTML-veilig maken van tekst die in een template-string komt (namen, e-mail, locaties, ...)
        function esc(v) {
            return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        }

        const allUsers = <?= json_encode($users) ?>;
        const PD_GRACE_DAYS = <?= (int)PD_2FA_GRACE_DAYS ?>;
        const allGroups = <?= json_encode($groups) ?>;
        const allEmployeesForLink = <?= json_encode($employeesForLink) ?>; // 🆕 Voor "Gekoppelde medewerker" dropdown
        const isSuperAdmin = <?= json_encode($isSuperAdmin) ?>;

        // Admin features beschikbaar voor admin rechten
        const adminFeatures = [
            { key: 'manage_locations',         label: 'Locaties beheren' },
            { key: 'manage_departments',       label: 'Afdelingen beheren' },
            { key: 'manage_locations_order',   label: 'Locatie volgorde sorteren' },
            { key: 'manage_departments_order', label: 'Afdeling volgorde sorteren' },
            { key: 'manage_kiosk_tokens',      label: 'Kiosk tokens beheren' },
            { key: 'manage_visitors',          label: 'Bezoekersbeheer' },
            { key: 'manage_badges',            label: 'Badge generator' },
            { key: 'manage_bulk_actions',      label: 'Bulk acties' },
            { key: 'view_audit_log',           label: 'Audit log inzien' },
            { key: 'manage_system_config',     label: 'Systeemconfiguratie' },
            { key: 'manage_substatus_dates',   label: 'Sub-status datum instellingen' },
            { key: 'manage_users',             label: 'Gebruikersbeheer' },
            { key: 'create_backup',            label: '🗄️ Backup aanmaken' },
        ];

        /**
         * Get admin feature status for a user
         * @param {Object} user User object
         * @param {string} key Feature key
         * @returns {boolean} True if feature is enabled
         */
        function getAdminFeature(user, key) {
            try {
                const f = typeof user.features === 'string'
                    ? JSON.parse(user.features) : (user.features || {});
                if (!f.admin_features) return true; // Standaard alles aan (backward compatible)
                return !!f.admin_features[key];
            } catch(e) {
                return true; // Bij parse error: alles aanstaan
            }
        }

        let currentGroupFilter = '';
        
        let currentSort = { column: 'display_name', order: 'asc' };
        let openEditRow = null;
        
        // Toast notification
        function showToast(message, type = 'success') {
            const toast = document.createElement('div');
            toast.className = `toast toast-${type}`;
            toast.textContent = message;
            document.body.appendChild(toast);
            
            setTimeout(() => {
                toast.remove();
            }, 3000);
        }
        
        // ═══ FILTERING & SORTING ═══
        
        function applyFilters() {
            const searchTerm = document.getElementById('search-input').value.toLowerCase();
            const roleFilter = document.getElementById('filter-role').value;
            const activeOnly = document.getElementById('filter-active').checked;
            
            let shown = 0;
            const total = document.querySelectorAll('.user-row').length;
            document.querySelectorAll('.user-row').forEach(row => {
                const userId = row.dataset.userId;
                const user = allUsers.find(u => u.id == userId);
                
                if (!user) return;
                
                // Search filter
                const searchMatch = !searchTerm || 
                    (user.display_name && user.display_name.toLowerCase().includes(searchTerm)) ||
                    (user.username && user.username.toLowerCase().includes(searchTerm)) ||
                    (user.email && user.email.toLowerCase().includes(searchTerm));
                
                // Role filter
                const roleMatch = !roleFilter || user.role === roleFilter;
                
                // Active filter
                const activeMatch = !activeOnly || user.active == 1;

                // Group filter
                const groupMatch = !currentGroupFilter || (user.group_id && user.group_id.toString() === currentGroupFilter);

                // Verbergen via een klasse op BEIDE rijen. Vroeger kreeg de bewerkrij een inline
                // display:none die bij "alles tonen" nooit werd teruggezet, waardoor het potlood
                // niets meer deed tot de pagina werd ververst.
                const editRow = document.getElementById(`edit-row-${userId}`);
                const show = searchMatch && roleMatch && activeMatch && groupMatch;
                row.classList.toggle('is-filtered', !show);
                if (editRow) editRow.classList.toggle('is-filtered', !show);
                if (show) shown++;
            });
            const counter = document.getElementById('user-count');
            if (counter) counter.textContent = shown === total ? `${total} gebruikers` : `${shown} van ${total} gebruikers`;
        }
        
        function sortTable(column, forcedOrder) {
            // Zelfde kolom nogmaals = omdraaien; een expliciete volgorde (keuzelijst op telefoon) wint altijd
            if (forcedOrder) {
                currentSort.column = column;
                currentSort.order = forcedOrder;
            } else if (currentSort.column === column) {
                currentSort.order = currentSort.order === 'asc' ? 'desc' : 'asc';
            } else {
                currentSort.column = column;
                currentSort.order = 'asc';
            }
            
            // Update header classes
            document.querySelectorAll('.users-table th').forEach(th => {
                th.classList.remove('sorted-asc', 'sorted-desc');
            });
            
            const header = document.querySelector(`th[data-sort="${column}"]`);
            if (header) {
                header.classList.add(`sorted-${currentSort.order}`);
            }
            
            // Sort rows
            const tbody = document.getElementById('users-table-body');
            const rows = Array.from(tbody.querySelectorAll('.user-row, .edit-row'));
            
            // Group pairs (user-row + edit-row)
            const pairs = [];
            for (let i = 0; i < rows.length; i += 2) {
                pairs.push([rows[i], rows[i + 1]]);
            }
            
            pairs.sort((a, b) => {
                const userA = allUsers.find(u => u.id == a[0].dataset.userId);
                const userB = allUsers.find(u => u.id == b[0].dataset.userId);
                
                let valA = userA[column] ?? '';
                let valB = userB[column] ?? '';
                
                // Handle different types
                if (column === 'active' || column === 'can_show_presentation' || column === 'can_use_scanner') {
                    valA = parseInt(valA) || 0;
                    valB = parseInt(valB) || 0;
                } else {
                    // lege waarden (nog nooit ingelogd, geen e-mail) sorteren als leeg; datums zijn tekst (JJJJ-MM-DD)
                    valA = String(valA).toLowerCase();
                    valB = String(valB).toLowerCase();
                }
                
                if (valA < valB) return currentSort.order === 'asc' ? -1 : 1;
                if (valA > valB) return currentSort.order === 'asc' ? 1 : -1;
                return 0;
            });
            
            // Re-append sorted pairs
            pairs.forEach(pair => {
                tbody.appendChild(pair[0]);
                tbody.appendChild(pair[1]);
            });
        }
        
        // ═══ EDIT ROW ═══
        
        let editRequestSeq = 0;

        async function toggleEditRow(userId) {
            userId = Number(userId);
            const editRow = document.getElementById(`edit-row-${userId}`);
            if (!editRow) return;

            // Tweede klik: sluiten (en een nog lopende aanvraag mag daarna niets meer tonen)
            if (editRow.classList.contains('active')) {
                editRow.classList.remove('active');
                editRequestSeq++;
                openEditRow = null;
                return;
            }

            // Altijd maar één open bewerkrij
            document.querySelectorAll('.edit-row.active').forEach(r => r.classList.remove('active'));
            editRow.classList.add('active');
            openEditRow = userId;

            // Gebruiker in beeld brengen, zodat de bewerkbalk meteen zichtbaar is
            const userRow = document.querySelector(`.user-row[data-user-id="${userId}"]`);
            if (userRow) userRow.scrollIntoView({ behavior: 'smooth', block: 'start' });

            await loadEditForm(userId);
        }

        // Haalt de gegevens op en toont het formulier. Bij een fout of time-out komt er een melding
        // met "Opnieuw proberen", zodat de pagina niet ververst hoeft te worden.
        async function loadEditForm(userId) {
            const editContent = document.getElementById(`edit-content-${userId}`);
            if (!editContent) return;
            const seq = ++editRequestSeq;
            editContent.innerHTML = '<p class="edit-status">⏳ Laden...</p>';

            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 20000);
            try {
                const response = await fetch(`?action=get_user&user_id=${userId}&_=${Date.now()}`, {
                    method: 'GET',
                    credentials: 'same-origin',
                    signal: controller.signal,
                    headers: { 'Cache-Control': 'no-cache, no-store, must-revalidate', 'Pragma': 'no-cache', 'Expires': '0' }
                });
                const text = await response.text();
                let data;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    throw new Error('De server gaf geen bruikbaar antwoord. Is je sessie verlopen? Ververs de pagina en log zo nodig opnieuw in.');
                }
                if (seq !== editRequestSeq) return; // intussen gesloten of een andere gebruiker geopend
                if (!data.success) throw new Error(data.error || 'Onbekende fout');

                window.pdInfoscreenDefs = { rights: data.infoscreenRights, presets: data.infoscreenPresets };
                renderEditForm(userId, data.user, data.features, data.allLocations, data.allAfdelingen, data.afdelingen, data.infoscreen);
            } catch (error) {
                if (seq !== editRequestSeq) return;
                const msg = error.name === 'AbortError' ? 'De server reageerde niet op tijd.' : error.message;
                editContent.innerHTML = `<div class="edit-status edit-status-error">❌ ${esc(msg)}<br>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="loadEditForm(${userId})">🔄 Opnieuw proberen</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="toggleEditRow(${userId})">Sluiten</button></div>`;
            } finally {
                clearTimeout(timer);
            }
        }
        
        // 📺 Infoscherm-rechten (2.10.0): per onderdeel, voor alle of gekozen locaties, met snelkeuzes
        function renderInfoscreenTab(userId, user, is, allLocations) {
            const defs = window.pdInfoscreenDefs || { rights: {}, presets: {} };
            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            is = is || { all: false, locations: [], rights: {} };
            if (user.role === 'superadmin') {
                return `<h4>📺 Infoscherm</h4><p style="font-size:13px;color:#718096">Een SuperAdmin mag op het infoscherm altijd alles, voor alle locaties.</p>`;
            }
            const presets = Object.entries(defs.presets).map(([k, p]) =>
                `<button type="button" class="btn btn-secondary" style="padding:6px 12px;font-size:13px" title="${esc(p.help)}"
                    onclick="pdInfoscreenPreset(${userId}, '${k}')">${esc(p.label)}</button>`).join('');
            const rights = Object.entries(defs.rights).map(([k, r]) => `
                <div class="checkbox-item" style="align-items:flex-start" data-org-wide="${r.orgWide ? 1 : 0}">
                    <input type="checkbox" id="isr-${userId}-${k}" name="infoscreen_rights[]" value="${k}" ${is.rights[k] ? 'checked' : ''}>
                    <label for="isr-${userId}-${k}" style="flex:1"><strong style="display:block;margin-bottom:2px">${esc(r.label)}</strong>
                        <span style="font-size:12px;color:#718096;line-height:1.4">${esc(r.help)}</span></label>
                </div>`).join('');
            const locs = allLocations.map((loc) => {
                const id = 'isloc-' + userId + '-' + String(loc).replace(/[^a-z0-9]/gi, '-');
                return `<div class="checkbox-item"><input type="checkbox" id="${id}" name="infoscreen_locations[]" value="${esc(loc)}"
                    ${!is.all && (is.locations || []).includes(loc) ? 'checked' : ''}><label for="${id}">${esc(loc)}</label></div>`;
            }).join('');
            setTimeout(() => pdInfoscreenSync(userId), 0);
            return `
                <h4>📺 Infoscherm</h4>
                <p style="font-size:13px;color:#718096;margin-bottom:14px">
                    Wat mag deze gebruiker op het infoscherm, en voor welke locaties? Dit kan bij elke rol, ook bij een gewone gebruiker.
                    De gebruiker krijgt dan de knop “Infoscherm” en ziet alleen wat hier is aangevinkt. Andere beheerrechten krijgt hij niet.
                </p>
                <input type="hidden" name="infoscreen_set" value="1">
                ${user.role === 'user' ? `
                <div style="background:#ebf8ff;border:1px solid #bee3f8;border-radius:8px;padding:10px 12px;margin-bottom:16px">
                    <label class="checkbox-item" style="align-items:flex-start;gap:8px">
                        <input type="checkbox" name="only_infoscreen" value="1" ${is.onlyInfoscreen ? 'checked' : ''}>
                        <span style="flex:1"><strong style="display:block;margin-bottom:2px">📺 Alleen infoscherm</strong>
                        <span style="font-size:12px;color:#4a5568;line-height:1.4">Deze gebruiker ziet de medewerkerskaarten niet: het aanmeldscherm, Overzicht, de scanner en het IN/UIT-bord zijn dicht. Voor een locatie die het infoscherm los van het aanmelden gebruikt. Schermen koppelen en berichten plaatsen blijven werken volgens de rechten hieronder.</span></span>
                    </label>
                </div>` : `<p style="font-size:12px;color:#718096;margin-bottom:12px">📺 De keuze “Alleen infoscherm” is er alleen voor de rol Gebruiker.</p>`}
                <strong style="display:block;margin-bottom:8px">1. Voor welke locaties?</strong>
                <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:8px">
                    <label class="checkbox-item" style="gap:6px"><input type="radio" name="infoscreen_scope" value="locations" ${is.all ? '' : 'checked'} onchange="pdInfoscreenSync(${userId})"> Alleen de aangevinkte locaties</label>
                    <label class="checkbox-item" style="gap:6px"><input type="radio" name="infoscreen_scope" value="all" ${is.all ? 'checked' : ''} onchange="pdInfoscreenSync(${userId})"> 🌐 Alle locaties (hele organisatie)</label>
                </div>
                <div class="checkbox-grid" data-is-locs="${userId}">${locs}</div>
                <p style="font-size:12px;color:#718096;margin-top:6px">💡 Los van de Zichtbare Locaties op het tabblad Features (die bepalen welke kaarten iemand ziet en, bij een schermaccount, wat dat scherm toont).</p>
                <strong style="display:block;margin:16px 0 8px">2. Wat mag deze gebruiker?</strong>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px;align-items:center">
                    <span style="font-size:12px;color:#718096">Snelkeuze:</span>${presets}
                    <button type="button" class="btn btn-secondary" style="padding:6px 12px;font-size:13px" onclick="pdInfoscreenPreset(${userId}, '')">Geen rechten</button>
                </div>
                <div class="checkbox-grid" data-is-rights="${userId}" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))">${rights}</div>
                <div data-is-summary="${userId}" style="margin-top:12px;font-size:13px;padding:10px 12px;border-radius:8px;background:#f7fafc"></div>`;
        }
        function pdInfoscreenPreset(userId, key) {
            const defs = window.pdInfoscreenDefs || { presets: {} };
            const form = document.getElementById(`edit-form-${userId}`);
            const p = defs.presets[key];
            form.querySelectorAll('input[name="infoscreen_rights[]"]').forEach((c) => { c.checked = !!p && p.rights.includes(c.value); });
            if (key === 'beheerder') form.querySelector('input[name="infoscreen_scope"][value="all"]').checked = true;
            if (key === 'hoofdredacteur' || key === 'redacteur') form.querySelector('input[name="infoscreen_scope"][value="locations"]').checked = true;
            pdInfoscreenSync(userId);
        }
        function pdInfoscreenSync(userId) {
            const form = document.getElementById(`edit-form-${userId}`);
            if (!form || !form.querySelector('input[name="infoscreen_set"]')) return;
            form.querySelectorAll('[data-is-rights] input, [data-is-locs] input, input[name="infoscreen_scope"]').forEach((c) => {
                if (!c.dataset.isBound) { c.dataset.isBound = 1; c.addEventListener('change', () => pdInfoscreenSync(userId)); }
            });
            const all = form.querySelector('input[name="infoscreen_scope"][value="all"]').checked;
            form.querySelectorAll('[data-is-locs] input').forEach((c) => { c.disabled = all; });
            form.querySelectorAll('[data-org-wide="1"]').forEach((row) => {
                const c = row.querySelector('input'); c.disabled = !all; if (!all) c.checked = false;
                row.style.opacity = all ? 1 : .5;
            });
            const rights = [...form.querySelectorAll('input[name="infoscreen_rights[]"]:checked')].map((c) => c.closest('.checkbox-item').querySelector('strong').textContent);
            const locs = [...form.querySelectorAll('[data-is-locs] input:checked')].map((c) => c.value);
            const box = form.querySelector('[data-is-summary]');
            if (!rights.length) { box.innerHTML = 'Deze gebruiker heeft <strong>geen</strong> rechten op het infoscherm.'; box.style.background = '#f7fafc'; return; }
            const where = all ? '<strong>alle locaties</strong>' : (locs.length ? locs.map((l) => '<strong>' + l.replace(/[<>&]/g, '') + '</strong>').join(', ') : '<strong style="color:#c53030">nog geen locatie aangevinkt</strong>');
            box.innerHTML = `✅ Mag: ${rights.join(', ')} — voor ${where}.`;
            box.style.background = all || locs.length ? '#f0fff4' : '#fff5f5';
        }

        function renderEditForm(userId, user, features, allLocations, allAfdelingen, afdelingen, infoscreen) {
            const editContent = document.getElementById(`edit-content-${userId}`);
            
            const visibleFields = features.visibleFields || [];
            const extraButtons = features.extraButtons || {};
            const locations = features.locations || [];
            
            const allFields = ['Foto', 'Voornaam', 'Achternaam', 'Functie', 'Afdeling', 'Locatie', 'Status', 'BHV', 'Tijdstip'];
            
            const idleMinutes = Math.round((user.presentation_idle_seconds || 120) / 60 * 10) / 10;
            
            editContent.innerHTML = `
                <form id="edit-form-${userId}" onsubmit="saveUser(${userId}); return false;">
                    <div class="edit-header">
                        <h3>✏️ ${esc(user.display_name || user.username)}</h3>
                        <div class="edit-actions">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleEditRow(${userId})" title="Annuleren" aria-label="Annuleren">❌<span class="btn-text"> Annuleren</span></button>
                            <button type="submit" class="btn btn-success btn-sm">💾 Opslaan</button>
                        </div>
                    </div>
                    
                    <!-- TAB NAVIGATION -->
                    <div class="tabs-container">
                        <div class="tabs-header">
                            <button type="button" class="tab-button active" onclick="switchTab(event, 'account-${userId}')">
                                📋 Account
                            </button>
                            <button type="button" class="tab-button" onclick="switchTab(event, 'features-${userId}')">
                                🎨 Features
                            </button>
                            ${user.role === 'admin' ? `<button type="button" class="tab-button" onclick="switchTab(event, 'rights-${userId}')">
                                🔐 Rechten
                            </button>` : ''}
                            <button type="button" class="tab-button" onclick="switchTab(event, 'infoscreen-${userId}')">
                                📺 Infoscherm
                            </button>
                            <button type="button" class="tab-button" onclick="switchTab(event, 'presentation-${userId}')">
                                🎬 Presentatie
                            </button>
                            <button type="button" class="tab-button" onclick="switchTab(event, 'scanner-${userId}')">
                                📷 Scanner
                            </button>
                        </div>
                        
                        <!-- TAB 1: ACCOUNT INFO -->
                        <div id="account-${userId}" class="tab-content active">
                            <h4>📋 Account Informatie</h4>
                            <div class="form-grid form-grid-3">
                                <div class="form-group">
                                    <label>Display naam</label>
                                    <input type="text" name="display_name" value="${esc(user.display_name || '')}" required>
                                </div>

                                <div class="form-group">
                                    <label>E-mail</label>
                                    <input type="email" name="email" value="${esc(user.email || '')}">
                                </div>

                                <div class="form-group">
                                    <label>Rol</label>
                                    <select name="role">
                                        <option value="user" ${user.role === 'user' ? 'selected' : ''}>👤 User</option>
                                        <option value="employee_manager" ${user.role === 'employee_manager' ? 'selected' : ''}>👷 Medewerker Beheerder</option>
                                        <option value="user_manager" ${user.role === 'user_manager' ? 'selected' : ''}>👥 Gebruiker Beheerder</option>
                                        <option value="admin" ${user.role === 'admin' ? 'selected' : ''}>🔧 Admin</option>
                                        ${isSuperAdmin ? `<option value="superadmin" ${user.role === 'superadmin' ? 'selected' : ''}>👑 SuperAdmin</option>` : ''}
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label>Groep</label>
                                    <select name="group_id">
                                        <option value="">— Geen groep —</option>
                                        ${allGroups.map(group => `
                                            <option value="${esc(group.id)}" ${user.group_id == group.id ? 'selected' : ''}>${esc(group.name)}</option>
                                        `).join('')}
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label title="Toont bij inloggen standaard alleen de eigen kaart i.p.v. de locatieweergave of het admin dashboard">Gekoppelde medewerker (eigen kaart)</label>
                                    <select name="linked_employee_id">
                                        <option value="">— Geen koppeling —</option>
                                        ${allEmployeesForLink.map(emp => `
                                            <option value="${esc(emp.employee_id)}" ${user.linked_employee_id === emp.employee_id ? 'selected' : ''}>${esc(emp.naam)}</option>
                                        `).join('')}
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label>Nieuw wachtwoord (optioneel, min. <?= (int)PD_MIN_PASSWORD_LENGTH ?> tekens)</label>
                                    <input type="password" name="new_password" placeholder="Leeg laten om niet te wijzigen" autocomplete="new-password"
                                           oninput="if(this.value){ document.getElementById('mcp-${userId}').checked = true; }">
                                </div>
                            </div>
                            <div class="field-hint">💡 Een gekoppelde medewerker toont bij het inloggen standaard alleen de eigen kaart in plaats van de locatieweergave of het admin dashboard.</div>

                            <div class="opt-grid">
                                <label class="opt-card">
                                    <input type="checkbox" id="mcp-${userId}" name="must_change_password" value="1" ${Number(user.must_change_password) === 1 ? 'checked' : ''}>
                                    <span><strong>Nieuw wachtwoord kiezen bij volgende inlog</strong>
                                        <small>${user.last_login ? `Laatste inlog: ${esc(user.last_login)}` : 'Nog niet ingelogd (of laatste inlog onbekend)'}</small></span>
                                </label>
                                <div class="opt-card static">
                                    <label class="opt-inner">
                                        <input type="checkbox" name="twofa_required" value="1" ${Number(user.twofa_required) === 1 ? 'checked' : ''}>
                                        <span><strong>Tweestapsverificatie (2FA) verplicht</strong>
                                            <small>${Number(user.has_kiosk_token) > 0 ? '📺 Kiosk-/tabletaccount (heeft een kiosk-token): 2FA wordt hier nooit gevraagd, ook niet als dit vinkje aan staat.' : Number(user.twofa_enabled) > 0 ? '✅ 2FA is ingesteld door de gebruiker.' : `Nog niet ingesteld. Bij aanzetten krijgt de gebruiker ${PD_GRACE_DAYS} dagen uitstel.`}</small></span>
                                    </label>
                                    ${Number(user.twofa_enabled) > 0 ? `<button type="button" class="btn btn-secondary btn-sm" onclick="resetTwofa(${userId}, '${String(user.username).replace(/'/g, "\\'")}')">🔄 2FA resetten (telefoon kwijt)</button>` : ''}
                                </div>
                                <label class="opt-card">
                                    <input type="checkbox" id="active-${userId}" name="active" ${user.active ? 'checked' : ''}>
                                    <span><strong>Account actief</strong><small>Niet-actieve accounts kunnen niet inloggen.</small></span>
                                </label>
                            </div>
                        </div>

                    <!-- TAB 2: FEATURES -->
                    <div id="features-${userId}" class="tab-content">
                        <h4>🎨 Features & Rechten</h4>

                        <div class="split">
                            <div class="panel">
                                <div class="section-title">Zichtbare velden</div>
                                <div class="checkbox-grid compact">
                                    ${allFields.map(field => `
                                        <div class="checkbox-item">
                                            <input type="checkbox" id="field-${userId}-${field}" name="visible_fields[]" value="${field}" ${visibleFields.includes(field) ? 'checked' : ''}>
                                            <label for="field-${userId}-${field}">${field}</label>
                                        </div>
                                    `).join('')}
                                </div>
                            </div>
                            <div class="panel">
                                <div class="section-title">Extra knoppen</div>
                                <div class="checkbox-grid compact">
                                    <div class="checkbox-item">
                                        <input type="checkbox" id="btn-pauze-${userId}" onchange="document.getElementById('hidden-btn-pauze-${userId}').value = this.checked ? '1' : '0'" ${extraButtons.PAUZE ? 'checked' : ''}>
                                        <input type="hidden" id="hidden-btn-pauze-${userId}" name="btn_pauze" value="${extraButtons.PAUZE ? '1' : '0'}">
                                        <label for="btn-pauze-${userId}">🌸 PAUZE</label>
                                    </div>
                                    <div class="checkbox-item">
                                        <input type="checkbox" id="btn-thuiswerken-${userId}" onchange="document.getElementById('hidden-btn-thuiswerken-${userId}').value = this.checked ? '1' : '0'" ${extraButtons.THUISWERKEN ? 'checked' : ''}>
                                        <input type="hidden" id="hidden-btn-thuiswerken-${userId}" name="btn_thuiswerken" value="${extraButtons.THUISWERKEN ? '1' : '0'}">
                                        <label for="btn-thuiswerken-${userId}">💜 THUISWERKEN</label>
                                    </div>
                                    <div class="checkbox-item">
                                        <input type="checkbox" id="btn-vakantie-${userId}" onchange="document.getElementById('hidden-btn-vakantie-${userId}').value = this.checked ? '1' : '0'" ${extraButtons.VAKANTIE ? 'checked' : ''}>
                                        <input type="hidden" id="hidden-btn-vakantie-${userId}" name="btn_vakantie" value="${extraButtons.VAKANTIE ? '1' : '0'}">
                                        <label for="btn-vakantie-${userId}">🌿 VAKANTIE</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="section-title" style="margin-top:14px;">⚙️ Extra functies</div>
                        <div class="opt-grid">
                            <label class="opt-card">
                                <input type="checkbox" id="can-toggle-sort-${userId}" name="can_toggle_sort" value="1" ${features.sorteerFunctie ? 'checked' : ''}>
                                <span><strong>🔄 Sorteer toggle knop</strong>
                                    <small>User kan zelf switchen tussen voornaam/achternaam sortering via de header knop</small></span>
                            </label>
                            <label class="opt-card">
                                <input type="checkbox" id="can-toggle-zoom-${userId}" name="can_toggle_zoom" value="1" ${features.zoomFunctie ? 'checked' : ''}>
                                <span><strong>🔍 Zoomknop tonen</strong>
                                    <small>Kleine +/- knopjes naast de sorteerknop om het scherm lokaal aan te passen</small></span>
                            </label>
                            <label class="opt-card">
                                <input type="checkbox" id="can-inuitbord-${userId}" name="can_inuitbord" value="1" ${features.inuitBord ? 'checked' : ''}>
                                <span><strong>📋 IN/UIT bord weergave</strong>
                                    <small>Klassiek IN/UIT bord met alleen namen en BHV-indicatie, i.p.v. de normale kaartweergave</small></span>
                            </label>
                            <div class="opt-card static">
                                <span style="flex:1; min-width:0;"><strong>↕️ Standaard sorteervolgorde</strong>
                                    <small>Geldt altijd, ook als de sorteerknop uit staat.</small>
                                    <select id="sorteer-standaard-${userId}" name="sorteer_standaard" class="opt-control">
                                        <option value="voornaam_status" ${(!features.sorteerStandaard || features.sorteerStandaard === 'voornaam_status') ? 'selected' : ''}>Voornaam A→Z, status IN eerst</option>
                                        <option value="voornaam" ${features.sorteerStandaard === 'voornaam' ? 'selected' : ''}>Voornaam A→Z</option>
                                        <option value="achternaam" ${features.sorteerStandaard === 'achternaam' ? 'selected' : ''}>Achternaam A→Z</option>
                                    </select></span>
                            </div>
                            <div class="opt-card static">
                                <span style="flex:1; min-width:0;"><strong>🔍 Standaard zoomniveau (%)</strong>
                                    <small>Geldt altijd bij het laden van de pagina. Tussen 50 en 150.</small>
                                    <input type="number" id="zoom-standaard-${userId}" name="zoom_standaard" min="50" max="150" step="5" value="${features.zoomStandaard || 100}" class="opt-control" style="max-width:110px;"></span>
                            </div>
                        </div>

                        <div class="split" style="margin-top:14px;">
                            <div class="panel">
                                <div class="section-title">Zichtbare locaties</div>
                                <div class="checkbox-grid compact">
                                    ${allLocations.map(loc => `
                                        <div class="checkbox-item">
                                            <input type="checkbox" id="loc-${userId}-${loc.replace(/\s+/g, '-')}" name="locations[]" value="${esc(loc)}" ${locations.includes(loc) ? 'checked' : ''}>
                                            <label for="loc-${userId}-${loc.replace(/\s+/g, '-')}">${esc(loc)}</label>
                                        </div>
                                    `).join('')}
                                </div>
                            </div>
                            <div class="panel">
                                <div class="section-title">Zichtbare afdelingen</div>
                                <div class="checkbox-grid compact">
                                    ${allAfdelingen.map(afd => `
                                        <div class="checkbox-item">
                                            <input type="checkbox" id="afd-${userId}-${afd.id}" name="afdelingen[]" value="${afd.id}" ${afdelingen.includes(afd.id) ? 'checked' : ''}>
                                            <label for="afd-${userId}-${afd.id}">${esc(afd.name)}</label>
                                        </div>
                                    `).join('')}
                                </div>
                                <div class="field-hint" style="margin-top:8px;">💡 Geen afdelingen aangevinkt = alle afdelingen worden getoond.</div>
                            </div>
                        </div>
                    </div>

                    <!-- TAB: ADMIN RECHTEN (2.7.0, alleen voor de rol Admin) -->
                    ${user.role === 'admin' ? `
                    <div id="rights-${userId}" class="tab-content">
                        <h4>🔐 Admin Rechten</h4>
                        <p style="font-size: 13px; color: #718096; margin-bottom: 14px;">
                            Welke beheerfuncties mag deze admin gebruiken? Een SuperAdmin mag altijd alles.
                        </p>
                        <div style="display: flex; gap: 8px; margin-bottom: 14px;">
                            <button type="button" class="btn btn-secondary" style="padding: 6px 12px; font-size: 13px;"
                                    onclick="this.closest('.tab-content').querySelectorAll('input[type=checkbox]').forEach(c => c.checked = true)">✅ Alles aan</button>
                            <button type="button" class="btn btn-secondary" style="padding: 6px 12px; font-size: 13px;"
                                    onclick="this.closest('.tab-content').querySelectorAll('input[type=checkbox]').forEach(c => c.checked = false)">⬜ Alles uit</button>
                        </div>
                        <div class="checkbox-grid" style="grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));">
                            ${adminFeatures.map(f => `
                                <div class="checkbox-item">
                                    <input type="checkbox" id="af-${userId}-${f.key}" name="admin_feature_${f.key}"
                                           ${getAdminFeature(user, f.key) ? 'checked' : ''}>
                                    <label for="af-${userId}-${f.key}">${f.label}</label>
                                </div>
                            `).join('')}
                        </div>
                    </div>
                    ` : ''}

                    <!-- TAB: INFOSCHERM-RECHTEN (2.10.0) -->
                    <div id="infoscreen-${userId}" class="tab-content">
                        ${renderInfoscreenTab(userId, user, infoscreen, allLocations)}
                    </div>

                    <!-- TAB 3: PRESENTATION -->
                    <div id="presentation-${userId}" class="tab-content">
                        <h4>🎬 Presentatie Instellingen</h4>

                        <div class="form-grid form-grid-2">
                            <div class="form-group">
                                <label>Wat toont het scherm bij inactiviteit?</label>
                                <select name="screen_mode">
                                    <option value="slides" ${(user.screen_mode || 'slides') === 'slides' ? 'selected' : ''}>Google Slides presentatie</option>
                                    <option value="infoscreen" ${user.screen_mode === 'infoscreen' ? 'selected' : ''}>Infoscherm (berichten, nieuws en weer)</option>
                                    <option value="combined" ${user.screen_mode === 'combined' ? 'selected' : ''}>Google Slides + infoscherm (weer, mededelingen en nieuwsbalk eromheen)</option>
                                </select>
                                <div class="info-text">💡 Berichten, nieuws en weer beheert u onder Dashboard → Infoscherm. Het infoscherm heeft geen presentatie-ID nodig.</div>
                            </div>

                            <div class="form-group">
                                <label>Presentatie ID</label>
                                <input type="text" name="presentation_id" value="${esc(user.presentation_id || '')}" placeholder="Bijv: 1zmun1n-2QltJxLJSUs1yclo5wppg-l8yBtTTVkq15KY" style="font-family: monospace; font-size: 13px;">
                                <div class="info-text">💡 De ID uit de URL: docs.google.com/presentation/d/<strong>ID</strong>/edit</div>
                            </div>

                            <div class="form-group">
                                <label>Idle tijd voordat presentatie start</label>
                                <div class="idle-time-input">
                                    <input type="number" name="presentation_idle_seconds" value="${user.presentation_idle_seconds || 120}" min="10" max="600" id="idle-input-${userId}" oninput="updateIdlePreview(${userId})">
                                    <span class="idle-time-label">seconden</span>
                                    <span class="idle-time-preview">(≈ <span id="idle-minutes-${userId}">${idleMinutes}</span> min)</span>
                                </div>
                                <div class="info-text">💡 Start automatisch na deze tijd van inactiviteit. Aanbevolen: 60-180 seconden.</div>
                            </div>

                            <div style="align-self:end;">
                                <label class="opt-card">
                                    <input type="checkbox" id="can-show-${userId}" name="can_show_presentation" ${user.can_show_presentation ? 'checked' : ''}>
                                    <span><strong>Presentatie auto-show inschakelen</strong>
                                        <small>Start de presentatie automatisch na de idle tijd.</small></span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- TAB 4: SCANNER -->
                    <div id="scanner-${userId}" class="tab-content">
                        <h4>📷 QR/Barcode Scanner</h4>
                        <div class="opt-grid" style="margin-top:0;">
                            <label class="opt-card">
                                <input type="checkbox" id="can-scan-${userId}" name="can_use_scanner" ${user.can_use_scanner ? 'checked' : ''}>
                                <span><strong>QR/Barcode scanner toegang</strong>
                                    <small>De gebruiker kan QR-codes en barcodes scannen voor snelle check-in/out. Vereist een camera of externe scanner.</small></span>
                            </label>
                        </div>
                    </div>

                    </div> <!-- END tabs-container -->
                </form>
            `;
        }
        
        // Tab switching
        function switchTab(event, tabId) {
            const container = event.target.closest('.tabs-container');
            
            // Hide all tabs in this container
            container.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.remove('active');
            });
            
            // Deactivate all tab buttons
            container.querySelectorAll('.tab-button').forEach(btn => {
                btn.classList.remove('active');
            });
            
            // Activate clicked tab
            document.getElementById(tabId).classList.add('active');
            event.target.classList.add('active');
        }
        
        function updateIdlePreview(userId) {
            const input = document.getElementById(`idle-input-${userId}`);
            const preview = document.getElementById(`idle-minutes-${userId}`);
            const minutes = Math.round(input.value / 60 * 10) / 10;
            preview.textContent = minutes;
        }
        
        let savingUser = false;

        // Opslaan met bescherming tegen dubbel klikken: de knoppen zijn tijdens het opslaan vergrendeld
        async function saveUser(userId) {
            if (savingUser) return;
            savingUser = true;
            const form = document.getElementById(`edit-form-${userId}`);
            const buttons = form ? Array.from(form.querySelectorAll('button[type=submit]')) : [];
            buttons.forEach(b => { b.disabled = true; b.dataset.label = b.textContent; b.textContent = '⏳ Opslaan…'; });
            let saved = false;
            try {
                saved = await saveUserRequest(userId);
            } finally {
                if (!saved) {
                    savingUser = false;
                    buttons.forEach(b => { b.disabled = false; b.textContent = b.dataset.label || '💾 Opslaan'; });
                }
            }
        }

        async function saveUserRequest(userId) {
            console.log('🔧 Saving user:', userId);
            
            const form = document.getElementById(`edit-form-${userId}`);
            const formData = new FormData(form);
            formData.append('action', 'save_user');
            formData.append('user_id', userId);
            
            // Log to see if checkboxes are included
            console.log('🔍 Button checkboxes:');
            console.log('  btn_pauze:', formData.get('btn_pauze'));
            console.log('  btn_thuiswerken:', formData.get('btn_thuiswerken'));
            console.log('  btn_vakantie:', formData.get('btn_vakantie'));
            console.log('  presentation_idle_seconds:', formData.get('presentation_idle_seconds'));
            
            try {
                console.log('📤 Sending request...');
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                console.log('📥 Response status:', response.status);
                const responseText = await response.text();
                console.log('📄 Raw response:', responseText);
                
                let data;
                try {
                    data = JSON.parse(responseText);
                } catch (e) {
                    console.error('❌ Failed to parse JSON:', e);
                    console.log('Response was:', responseText);
                    showToast('Server response was not JSON: ' + responseText.substring(0, 100), 'error');
                    return;
                }
                
                console.log('📊 Response data:', data);
                
                if (data.success) {
                    showToast(data.message || 'Opgeslagen!', 'success');
                    
                    // Show debug info if available
                    if (data.debug) {
                        console.log('🐛 Server debug info:', data.debug);
                    }
                    
                    // Reload page to reflect changes
                    setTimeout(() => {
                        console.log('🔄 Reloading page...');
                        window.location.href = window.location.pathname + '?t=' + Date.now();
                    }, 1000);
                    return true;
                } else {
                    console.error('❌ Save failed:', data.error);
                    showToast(data.error || 'Opslaan mislukt', 'error');
                }
            } catch (error) {
                console.error('❌ Exception:', error);
                showToast('Fout bij opslaan: ' + error.message, 'error');
            }
        }
        
        // ═══ CREATE USER ═══
        
        function openCreateModal() {
            document.getElementById('create-modal').classList.add('active');
        }
        
        function closeCreateModal() {
            document.getElementById('create-modal').classList.remove('active');
            document.getElementById('create-user-form').reset();
        }
        
        async function createUser() {
            const form = document.getElementById('create-user-form');
            const formData = new FormData(form);
            formData.append('action', 'create_user');
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await response.json();
                
                if (data.success) {
                    showToast(data.message, 'success');
                    closeCreateModal();
                    
                    // Reload page
                    setTimeout(() => {
                        window.location.href = window.location.pathname + '?t=' + Date.now();
                    }, 1000);
                } else {
                    showToast(data.error, 'error');
                }
            } catch (error) {
                showToast('Fout bij aanmaken: ' + error.message, 'error');
            }
        }

        // ═══ VERPLICHTE WACHTWOORDWIJZIGING (bulk) ═══

        function openMustChangeModal() {
            document.getElementById('mustchange-modal').classList.add('active');
        }

        function closeMustChangeModal() {
            document.getElementById('mustchange-modal').classList.remove('active');
        }

        async function bulkMustChange(value) {
            const roles = Array.from(document.querySelectorAll('.mcp-role:checked')).map(el => el.value);
            if (roles.length === 0) {
                showToast('Kies minimaal één rol', 'error');
                return;
            }
            const text = value
                ? 'Alle actieve gebruikers met de gekozen rollen moeten bij hun volgende inlog een nieuw wachtwoord kiezen. Doorgaan?'
                : 'De verplichting wordt voor alle gekozen rollen opgeheven. Doorgaan?';
            if (!confirm(text)) return;

            const formData = new FormData();
            formData.append('action', 'bulk_must_change');
            formData.append('value', value ? '1' : '0');
            roles.forEach(r => formData.append('roles[]', r));

            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                if (data.success) {
                    showToast(data.message, 'success');
                    closeMustChangeModal();
                    setTimeout(() => { window.location.href = window.location.pathname + '?t=' + Date.now(); }, 1200);
                } else {
                    showToast(data.error || 'Instellen mislukt', 'error');
                }
            } catch (error) {
                showToast('Fout: ' + error.message, 'error');
            }
        }

        // ═══ E-MAILDOMEIN VERVANGEN ═══

        function openEmailDomainModal() {
            document.getElementById('ed-result').innerHTML = '';
            document.getElementById('ed-apply-btn').style.display = 'none';
            document.getElementById('emaildomain-modal').classList.add('active');
        }

        function closeEmailDomainModal() {
            document.getElementById('emaildomain-modal').classList.remove('active');
        }

        ['ed-old', 'ed-new'].forEach(id => document.addEventListener('DOMContentLoaded', () => {
            document.getElementById(id).addEventListener('input', () => {
                document.getElementById('ed-apply-btn').style.display = 'none';
                document.getElementById('ed-result').innerHTML = '';
            });
        }));

        function edEsc(t) {
            return String(t).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        async function emailDomain(dryRun) {
            const oldD = document.getElementById('ed-old').value;
            const newD = document.getElementById('ed-new').value;
            const out = document.getElementById('ed-result');
            if (!dryRun && !confirm('De e-mailadressen worden nu echt aangepast. Doorgaan?')) return;

            const formData = new FormData();
            formData.append('action', 'bulk_email_domain');
            formData.append('old_domain', oldD);
            formData.append('new_domain', newD);
            formData.append('dry_run', dryRun ? '1' : '0');
            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                if (!data.success) {
                    out.innerHTML = '<div style="color:#c0392b;">❌ ' + edEsc(data.error || 'Mislukt') + '</div>';
                    return;
                }
                let html = '<strong>' + edEsc(data.message) + '</strong>';
                if (data.not_allowed) html += '<div style="color:#856404;margin-top:6px;">' + data.not_allowed + ' account(s) met een hogere rol dan jij worden overgeslagen.</div>';
                if (data.sample && data.sample.length) {
                    html += '<ul style="margin:8px 0 0 18px;font-size:13px;line-height:1.5;">' + data.sample.map(t => '<li>' + edEsc(t) + '</li>').join('') + '</ul>';
                    if (data.count > data.sample.length) html += '<div style="font-size:13px;color:#666;">... en nog ' + (data.count - data.sample.length) + ' andere.</div>';
                }
                out.innerHTML = html;
                if (dryRun && data.count > 0) {
                    document.getElementById('ed-apply-btn').style.display = '';
                } else if (!dryRun) {
                    document.getElementById('ed-apply-btn').style.display = 'none';
                    showToast(data.message, 'success');
                    setTimeout(() => { window.location.href = window.location.pathname + '?t=' + Date.now(); }, 1500);
                }
            } catch (error) {
                out.innerHTML = '<div style="color:#c0392b;">❌ Fout: ' + edEsc(error.message) + '</div>';
            }
        }

        // ═══ 2FA (verplichten per rol, resetten per gebruiker) ═══

        function openTwofaModal() {
            document.getElementById('twofa-modal').classList.add('active');
        }

        function closeTwofaModal() {
            document.getElementById('twofa-modal').classList.remove('active');
        }

        async function bulkTwofa(value) {
            const roles = Array.from(document.querySelectorAll('.twofa-role:checked')).map(el => el.value);
            if (roles.length === 0) {
                showToast('Kies minimaal één rol', 'error');
                return;
            }
            const text = value
                ? 'Alle actieve gebruikers met de gekozen rollen moeten tweestapsverificatie instellen (met uitstel). Doorgaan?'
                : 'De 2FA-verplichting wordt voor alle gekozen rollen opgeheven. Wie 2FA al heeft ingesteld, houdt het. Doorgaan?';
            if (!confirm(text)) return;

            const formData = new FormData();
            formData.append('action', 'bulk_twofa');
            formData.append('value', value ? '1' : '0');
            roles.forEach(r => formData.append('roles[]', r));

            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                if (data.success) {
                    showToast(data.message, 'success');
                    closeTwofaModal();
                    setTimeout(() => { window.location.href = window.location.pathname + '?t=' + Date.now(); }, 1200);
                } else {
                    showToast(data.error || 'Instellen mislukt', 'error');
                }
            } catch (error) {
                showToast('Fout: ' + error.message, 'error');
            }
        }

        async function resetTwofa(userId, username) {
            if (!confirm('2FA van ' + username + ' resetten? De gebruiker kan daarna met alleen het wachtwoord inloggen en moet 2FA opnieuw instellen (als het verplicht is).')) return;
            const formData = new FormData();
            formData.append('action', 'reset_2fa');
            formData.append('user_id', userId);
            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                if (data.success) {
                    showToast(data.message, 'success');
                    setTimeout(() => { window.location.href = window.location.pathname + '?t=' + Date.now(); }, 1200);
                } else {
                    showToast(data.error || 'Resetten mislukt', 'error');
                }
            } catch (error) {
                showToast('Fout: ' + error.message, 'error');
            }
        }

        function openGroupModal() {
            document.getElementById('group-modal').classList.add('active');
            resetGroupForm();
            renderGroupList();
        }

        function closeGroupModal() {
            document.getElementById('group-modal').classList.remove('active');
        }

        function resetGroupForm() {
            document.getElementById('group-id').value = '';
            document.getElementById('group-name').value = '';
            document.getElementById('group-description').value = '';
        }

        function renderGroupList() {
            const container = document.getElementById('group-list');
            container.innerHTML = '';

            if (!allGroups || allGroups.length === 0) {
                container.innerHTML = '<p style="color: #718096;">Geen groepen gevonden.</p>';
                return;
            }

            const list = document.createElement('div');
            list.style.display = 'grid';
            list.style.gridTemplateColumns = '1fr 1fr 160px';
            list.style.gap = '10px';
            list.style.alignItems = 'center';

            allGroups.forEach(group => {
                const name = document.createElement('div');
                name.textContent = group.name;
                name.style.fontWeight = '600';

                const desc = document.createElement('div');
                desc.textContent = group.description || '—';
                desc.style.color = '#4a5568';
                desc.style.fontSize = '13px';

                const actions = document.createElement('div');
                actions.style.display = 'flex';
                actions.style.gap = '8px';

                const editBtn = document.createElement('button');
                editBtn.type = 'button';
                editBtn.className = 'btn btn-secondary';
                editBtn.textContent = 'Bewerken';
                editBtn.onclick = () => {
                    document.getElementById('group-id').value = group.id;
                    document.getElementById('group-name').value = group.name;
                    document.getElementById('group-description').value = group.description || '';
                };

                const deleteBtn = document.createElement('button');
                deleteBtn.type = 'button';
                deleteBtn.className = 'btn btn-danger';
                deleteBtn.textContent = 'Verwijderen';
                deleteBtn.onclick = () => deleteGroup(group.id, group.name);

                actions.appendChild(editBtn);
                actions.appendChild(deleteBtn);

                list.appendChild(name);
                list.appendChild(desc);
                list.appendChild(actions);
            });

            container.appendChild(list);
        }

        async function saveGroup() {
            const groupId = document.getElementById('group-id').value;
            const name = document.getElementById('group-name').value.trim();
            const description = document.getElementById('group-description').value.trim();

            if (!name) {
                showToast('Groepsnaam is verplicht', 'error');
                return;
            }

            const formData = new FormData();
            formData.append('action', groupId ? 'update_group' : 'create_group');
            if (groupId) formData.append('group_id', groupId);
            formData.append('name', name);
            formData.append('description', description);

            try {
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                const data = await response.json();

                if (data.success) {
                    showToast(data.message, 'success');
                    setTimeout(() => { window.location.href = window.location.pathname + '?t=' + Date.now(); }, 800);
                } else {
                    showToast(data.error, 'error');
                }
            } catch (error) {
                showToast('Fout bij opslaan: ' + error.message, 'error');
            }
        }

        async function deleteGroup(groupId, groupName) {
            if (!confirm(`Weet je zeker dat je groep '${groupName}' wilt verwijderen?`)) {
                return;
            }

            try {
                const response = await fetch(window.location.pathname, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'delete_group', group_id: groupId }) });
                const data = await response.json();

                if (data.success) {
                    showToast(data.message, 'success');
                    setTimeout(() => { window.location.href = window.location.pathname + '?t=' + Date.now(); }, 800);
                } else {
                    showToast(data.error, 'error');
                }
            } catch (error) {
                showToast('Fout bij verwijderen: ' + error.message, 'error');
            }
        }
        
        // ═══ DELETE USER ═══
        
        async function deleteUser(userId, username) {
            if (!confirm(`Weet je zeker dat je gebruiker '${username}' wilt verwijderen?\n\nDit kan niet ongedaan gemaakt worden!`)) {
                return;
            }
            
            try {
                const response = await fetch('?', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ action: 'delete_user', user_id: String(userId) })
                });
                const data = await response.json();
                
                if (data.success) {
                    showToast(data.message, 'success');
                    
                    // Remove row from table
                    setTimeout(() => {
                        window.location.href = window.location.pathname + '?t=' + Date.now();
                    }, 1000);
                } else {
                    showToast(data.error, 'error');
                }
            } catch (error) {
                showToast('Fout bij verwijderen: ' + error.message, 'error');
            }
        }
        
        // ═══ EVENT LISTENERS ═══
        
        function setGroupFilter(groupId) {
            currentGroupFilter = groupId;
            document.querySelectorAll('.group-filter-button').forEach(btn => {
                btn.classList.toggle('active', btn.dataset.groupId === groupId);
            });
            applyFilters();
            saveUserFilters();
        }

        // Filter persistentie via localStorage
        const USR_STORE = 'pd_usr_filters';

        function saveUserFilters() {
            localStorage.setItem(USR_STORE, JSON.stringify({
                search: document.getElementById('search-input').value,
                role: document.getElementById('filter-role').value,
                active: document.getElementById('filter-active').checked,
                group: currentGroupFilter
            }));
            updateUserFilterBar();
        }

        function loadUserFilters() {
            try {
                const saved = JSON.parse(localStorage.getItem(USR_STORE));
                if (!saved) return;
                if (saved.search) document.getElementById('search-input').value = saved.search;
                if (saved.role) document.getElementById('filter-role').value = saved.role;
                if (typeof saved.active !== 'undefined') document.getElementById('filter-active').checked = saved.active;
                if (saved.group !== undefined) {
                    currentGroupFilter = saved.group;
                    document.querySelectorAll('.group-filter-button').forEach(btn => {
                        btn.classList.toggle('active', btn.dataset.groupId === saved.group);
                    });
                }
            } catch(e) {}
        }

        function updateUserFilterBar() {
            const bar = document.querySelector('.filter-toolbar') || document.querySelector('.search-box')?.closest('div');
            if (!bar) return;
            const hasFilter =
                document.getElementById('search-input').value ||
                document.getElementById('filter-role').value ||
                !document.getElementById('filter-active').checked ||
                currentGroupFilter !== '';
            bar.style.borderLeft = hasFilter ? '4px solid #27ae60' : '4px solid transparent';
            bar.style.background = hasFilter ? '#f0fff4' : '';
        }

        document.getElementById('search-input').addEventListener('input', () => { applyFilters(); saveUserFilters(); });
        document.getElementById('filter-role').addEventListener('change', () => { applyFilters(); saveUserFilters(); });
        document.getElementById('filter-active').addEventListener('change', () => { applyFilters(); saveUserFilters(); });

        document.querySelectorAll('.group-filter-button').forEach(btn => {
            btn.addEventListener('click', () => setGroupFilter(btn.dataset.groupId));
        });
        
        document.querySelectorAll('.users-table th.sortable').forEach(th => {
            th.addEventListener('click', () => {
                sortTable(th.dataset.sort);
            });
        });
        
        // Close modal on background click
        document.getElementById('create-modal').addEventListener('click', (e) => {
            if (e.target === e.currentTarget) {
                closeCreateModal();
            }
        });
        document.getElementById('group-modal').addEventListener('click', (e) => {
            if (e.target === e.currentTarget) {
                closeGroupModal();
            }
        });
        
        // Sorteerkeuze voor smalle schermen (daar staan geen kolomkoppen)
        const sortSelect = document.getElementById('sort-select');
        if (sortSelect) {
            sortSelect.addEventListener('change', () => {
                const [column, order] = sortSelect.value.split(':');
                sortTable(column, order);
            });
        }

        // Start: opgeslagen filters terugzetten én toepassen, daarna sorteren (naam A→Z)
        loadUserFilters();
        sortTable('display_name', 'asc');
        applyFilters();
        updateUserFilterBar();
    </script>
</body>
</html>
