<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ============================================================================
 * BESTANDSNAAM:  auth_helper.php
 * UPLOAD NAAR:   /admin/auth_helper.php (OVERSCHRIJF)
 * DATUM:         2024-12-04
 * VERSIE:        FIXED - Redirects naar ../login.php
 * 
 * FIX: Changed login.html → ../login.php
 * ============================================================================
 */

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Require user to be logged in
 * Redirects to login page if not authenticated
 */
// Weiger een verzoek: JSON-fout voor API's (admin/api/...), anders doorsturen naar een pagina
if (!function_exists('pd_auth_deny')) {
    function pd_auth_deny(int $status, string $redirect): void {
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if (strpos($script, '/api/') !== false) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => $status === 401 ? 'Niet ingelogd' : 'Geen toegang']);
            exit;
        }
        header('Location: ' . $redirect);
        exit;
    }
}

if (!function_exists('requireLogin')) {
    function requireLogin() {
        if (!isset($_SESSION['user_id'])) {
            pd_auth_deny(401, '../login.php');
        }
    }
}

/**
 * Require user to have admin or superadmin role
 * Redirects to login page if not admin
 */
if (!function_exists('requireAdmin')) {
    function requireAdmin() {
        requireLogin(); // First check if logged in
        
        $userRole = $_SESSION['role'] ?? 'user';
        
        if (!in_array($userRole, ['admin', 'superadmin', 'employee_manager', 'user_manager'])) {
            // Ingelogd maar geen beheerder
            pd_auth_deny(403, '../frontpage.php');
        }

        // Prevent stale admin page caches in browser
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Cache-Control: post-check=0, pre-check=0', false);
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');

        // 2.24.0: onthoud de domeinnaam waarmee een beheerder werkt; alleen zulke namen komen in
        // links in e-mails (wachtwoord vergeten)
        if (in_array($userRole, ['admin', 'superadmin'], true)) {
            try {
                global $db;
                if ($db instanceof PDO) {
                    require_once __DIR__ . '/../includes/password_reset.php';
                    pd_trusted_host_learn($db);
                }
            } catch (Throwable $e) {
                // nooit de admin pagina blokkeren
            }
        }

        // Heartbeat — registreer activiteit voor online gebruikers overzicht
        // Alleen bij GET requests om dubbele pings bij POST te vermijden
        if (isset($_SESSION['user_id']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            try {
                global $db;
                if ($db instanceof PDO) {
                    $sid = session_id();
                    $uid = $_SESSION['user_id'];
                    // Alleen het adres dat de server zelf ziet: X-Forwarded-For is door de bezoeker te vervalsen
                    $ip  = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
                    $ua  = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
                    $url = isset($_SERVER['REQUEST_URI']) ? substr((string)$_SERVER['REQUEST_URI'], 0, 255) : null;
                    if (!class_exists('SessionTracker')) {
                        require_once __DIR__ . '/../includes/session_tracker.php';
                    }
                    $browser = SessionTracker::parseBrowser($ua);
                    $device  = SessionTracker::parseDevice($ua);
                    // Een door een beheerder uitgelogde sessie (is_active = 0) wordt nooit weer actief gezet
                    $stmt = $db->prepare("INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent, browser, device, page_url, login_time, last_activity, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1) ON DUPLICATE KEY UPDATE last_activity = IF(is_active = 1, NOW(), last_activity), page_url = IF(is_active = 1, VALUES(page_url), page_url)");
                    $stmt->execute([$uid, $sid, $ip, $ua, $browser, $device, $url]);
                }
            } catch (Throwable $e) {
                // Nooit de admin pagina blokkeren door heartbeat fout
            }
        }
    }
}

/**
 * Require user to have superadmin role
 * Redirects appropriately if not superadmin
 */
if (!function_exists('requireSuperAdmin')) {
    function requireSuperAdmin() {
        requireLogin(); // First check if logged in
        
        $userRole = $_SESSION['role'] ?? 'user';
        
        if ($userRole !== 'superadmin') {
            // Not superadmin - redirect based on role
            if ($userRole === 'admin') {
                header('Location: dashboard.php'); // Admin → dashboard
            } else {
                header('Location: ../frontpage.php'); // User → frontpage
            }
            exit;
        }

        // Prevent stale admin page caches in browser
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Cache-Control: post-check=0, pre-check=0', false);
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    }
}

/**
 * Hoe zwaar een rol weegt. Je mag alleen gebruikers beheren en uitloggen die niet boven je staan.
 */
if (!function_exists('pd_role_rank')) {
    function pd_role_rank(string $role): int {
        return ['superadmin' => 4, 'admin' => 3, 'user_manager' => 2, 'employee_manager' => 2][$role] ?? 1;
    }
}

/**
 * Mag iemand met rol $actorRole een gebruiker met rol $targetRole aanmaken, wijzigen of verwijderen?
 * SuperAdmin alles; Admin alles behalve SuperAdmin; de beheerrollen alleen rollen tot en met hun eigen niveau.
 */
if (!function_exists('pd_can_manage_role')) {
    function pd_can_manage_role(string $actorRole, string $targetRole): bool {
        if ($actorRole === 'superadmin') return true;
        if ($targetRole === 'superadmin') return false;
        return pd_role_rank($targetRole) <= pd_role_rank($actorRole);
    }
}

/**
 * Check if user is logged in (without redirect)
 * @return bool
 */
if (!function_exists('isLoggedIn')) {
    function isLoggedIn() {
        return isset($_SESSION['user_id']);
    }
}

/**
 * Check if user is admin (without redirect)
 * @return bool
 */
if (!function_exists('isAdmin')) {
    function isAdmin() {
        if (!isLoggedIn()) {
            return false;
        }
        
        $userRole = $_SESSION['role'] ?? 'user';
        return in_array($userRole, ['admin', 'superadmin']);
    }
}

/**
 * Check if user is superadmin (without redirect)
 * @return bool
 */
if (!function_exists('isSuperAdmin')) {
    function isSuperAdmin() {
        if (!isLoggedIn()) {
            return false;
        }
        
        return ($_SESSION['role'] ?? '') === 'superadmin';
    }
}

/**
 * Get current user ID
 * @return int|null
 */
if (!function_exists('getCurrentUserId')) {
    function getCurrentUserId() {
        return $_SESSION['user_id'] ?? null;
    }
}

/**
 * Get current user role
 * @return string|null
 */
if (!function_exists('getCurrentUserRole')) {
    function getCurrentUserRole() {
        return $_SESSION['role'] ?? null;
    }
}

/**
 * Get current username
 * @return string|null
 */
if (!function_exists('getCurrentUsername')) {
    function getCurrentUsername() {
        return $_SESSION['username'] ?? null;
    }
}


/**
 * Check if the logged-in admin has a specific feature right.
 * SuperAdmins always have access.
 * Admins only if the feature is in their admin_features JSON, or if admin_features is empty (all allowed).
 * @param string $feature Feature key, e.g. 'manage_locations'
 * @return bool
 */
if (!function_exists('hasAdminFeature')) {
    function hasAdminFeature(string $feature): bool {
        global $db;
        $role = $_SESSION['role'] ?? '';

        // SuperAdmin mag altijd alles
        if ($role === 'superadmin') return true;

        // 2.23.2: de rollen Medewerker Beheerder en Gebruiker Beheerder hebben geen tabblad Rechten
        // en mogen alleen wat de handleiding zegt (medewerkers; Gebruiker Beheerder ook gebruikers),
        // plus de badge generator en bulk acties die in hun dashboard staan. Voorheen betekende
        // "geen rechten ingesteld" bij hen: alles, ook via de URL.
        if ($role === 'employee_manager') return in_array($feature, ['manage_badges', 'manage_bulk_actions'], true);
        if ($role === 'user_manager') return in_array($feature, ['manage_badges', 'manage_bulk_actions', 'manage_users'], true);

        // Geen admin = geen toegang
        if ($role !== 'admin') return false;

        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) return false;

        try {
            $stmt = $db->prepare("SELECT features FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || empty($row['features'])) return true; // Leeg = alles toegestaan

            $features = json_decode($row['features'], true) ?? [];

            // Als admin_features niet bestaat = alles toegestaan (backward compatible)
            if (!isset($features['admin_features'])) return true;

            return !empty($features['admin_features'][$feature]);
        } catch (Exception $e) {
            return false; // Bij fout: geen toegang (2.23.1: fail closed)
        }
    }
}

/**
 * Redirect naar dashboard als admin de feature niet heeft.
 * @param string $feature Feature key, e.g. 'manage_locations'
 * @return void
 */
if (!function_exists('requireAdminFeature')) {
    function requireAdminFeature(string $feature): void {
        if (!hasAdminFeature($feature)) {
            // JSON 403 voor API-scripts, anders terug naar het dashboard
            pd_auth_deny(403, 'dashboard.php?error=no_permission');
        }
    }
}
