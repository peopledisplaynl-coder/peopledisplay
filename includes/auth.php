<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
// Authentication Helper
// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Attempt an auto-login using the remember me token.
 *
 * This function is safe to call on every page load. It will only log in the user
 * if a valid remember token is present in cookies and no user is currently logged in.
 *
 * @param PDO $db
 * @return bool True when the session was restored, false otherwise.
 */
if (!function_exists('pd_try_remember_me_login')) {
    function pd_try_remember_me_login(PDO $db): bool {
        if (!empty($_SESSION['user_id'])) {
            return false; // already logged in
        }

    if (empty($_COOKIE['remember_selector']) || empty($_COOKIE['remember_token'])) {
        return false;
    }

    $selector = $_COOKIE['remember_selector'];
    $token = $_COOKIE['remember_token'];

    try {
        // Check if remember_tokens table exists
        $checkTable = $db->query("SHOW TABLES LIKE 'remember_tokens'");
        if (!$checkTable || $checkTable->rowCount() === 0) {
            return false;
        }

        // Kolom must_change_password moet bestaan (de gewone migraties draaien alleen voor beheerders)
        require_once __DIR__ . '/security.php';
        pd_security_ensure_schema($db);

        $stmt = $db->prepare("SELECT rt.user_id, rt.token, u.username, u.display_name, u.role, u.active, u.must_change_password
            FROM remember_tokens rt
            JOIN users u ON rt.user_id = u.id
            WHERE rt.selector = ? AND rt.expires_at > NOW()");
        $stmt->execute([$selector]);
        $tokenData = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$tokenData || !hash_equals($tokenData['token'], hash('sha256', $token))) {
            // Invalid token: delete any matching selector for hygiene
            $deleteStmt = $db->prepare("DELETE FROM remember_tokens WHERE selector = ?");
            $deleteStmt->execute([$selector]);
            return false;
        }

        if (empty($tokenData['active'])) {
            return false;
        }

        // Tweestapsverificatie (2.3.0): "ingelogd blijven" is geen vrijbrief voor 2FA. Heeft de
        // gebruiker 2FA aan, dan is een code nodig tenzij dit een vertrouwd apparaat is.
        require_once __DIR__ . '/twofa.php';
        if (pd_2fa_challenge_needed($db, (int)$tokenData['user_id'])) {
            return false;
        }

        // Valid token: restore session (met nieuw sessie-ID)
        pd_login_start_session($db, [
            'id' => $tokenData['user_id'],
            'username' => $tokenData['username'],
            'display_name' => $tokenData['display_name'],
            'role' => $tokenData['role'],
            'must_change_password' => $tokenData['must_change_password'] ?? 0,
        ]);
        $_SESSION['remember_me'] = true;

        // Update last_login
        try {
            $updateStmt = $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
            $updateStmt->execute([$tokenData['user_id']]);
        } catch (Exception $e) {
            error_log("Last login update failed: " . $e->getMessage());
        }

        // Start session tracking for restored session
        try {
            require_once __DIR__ . '/session_tracker.php';
            $tracker = new SessionTracker($db);
            $tracker->startSession($tokenData['user_id']);
        } catch (Exception $e) {
            error_log("Session tracking start failed: " . $e->getMessage());
        }

        return true;

    } catch (Exception $e) {
        error_log("Remember me check failed: " . $e->getMessage());
        // Clear cookies to avoid repeated failures
        setcookie('remember_selector', '', time() - 3600, '/', '', false, true);
        setcookie('remember_token', '', time() - 3600, '/', '', false, true);
        return false;
    }
    }
}

// Authentication check function
if (!function_exists('requireAuth')) {
    function requireAuth() {
        if (!isset($_SESSION['user_id']) || !$_SESSION['user_id']) {
            return false;
        }
        return true;
    }
}

// requireAdmin() staat bewust NIET in dit bestand (2.23.1). De enige versie staat in
// admin/auth_helper.php en stopt het verzoek bij een niet-beheerder. Een tweede versie hier
// (die alleen false teruggaf) werd door db.php eerst geladen en maakte pagina's die
// requireAdmin() aanriepen zonder het resultaat te controleren openbaar.
