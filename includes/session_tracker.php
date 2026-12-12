<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
// ============================================
// SESSION TRACKER - Helper Class
// ============================================
// File: includes/session_tracker.php
// Install location: /includes/session_tracker.php
// ============================================

class SessionTracker {
    private $db;
    private $session_timeout = 900; // 15 minutes in seconds
    
    public function __construct($database) {
        $this->db = $database;
    }
    
    /**
     * Start tracking session (call on login)
     */
    public function startSession($user_id) {
        // 2.23.0: af en toe oude regels opruimen (zie includes/audit_helper.php)
        require_once __DIR__ . '/audit_helper.php';
        pd_audit_purge_sometimes($this->db);

        $session_id = session_id();
        $ip_address = $this->getIpAddress();
        $user_agent = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'), 0, 500);
        $browser = self::parseBrowser($user_agent);
        $device = self::parseDevice($user_agent);
        
        // Delete old session if exists
        $stmt = $this->db->prepare("DELETE FROM user_sessions WHERE session_id = ?");
        $stmt->execute([$session_id]);
        
        // Insert new session
        $stmt = $this->db->prepare("
            INSERT INTO user_sessions 
            (user_id, session_id, ip_address, user_agent, browser, device, login_time, last_activity, is_active)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)
        ");
        
        return $stmt->execute([
            $user_id,
            $session_id,
            $ip_address,
            $user_agent,
            $browser,
            $device
        ]);
    }
    
    /**
     * Update activity (call on every page load)
     * 2.23.0: een sessie die is uitgelogd (door de gebruiker of door een beheerder) wordt hier niet
     * meer "levend" gemaakt; alleen een actieve sessie krijgt een nieuwe activiteitstijd.
     */
    public function updateActivity($page_url = null) {
        if (!isset($_SESSION['user_id'])) {
            return false;
        }
        
        $session_id = session_id();
        $page_url = $page_url ?? $_SERVER['REQUEST_URI'] ?? null;
        
        $stmt = $this->db->prepare("
            UPDATE user_sessions 
            SET last_activity = NOW(), 
                page_url = ?
            WHERE session_id = ? AND user_id = ? AND is_active = 1
        ");
        
        return $stmt->execute([
            $page_url,
            $session_id,
            $_SESSION['user_id']
        ]);
    }
    
    /**
     * End session (call on logout)
     */
    public function endSession() {
        $session_id = session_id();
        
        $stmt = $this->db->prepare("
            UPDATE user_sessions 
            SET is_active = 0
            WHERE session_id = ?
        ");
        
        return $stmt->execute([$session_id]);
    }
    
    /**
     * Opruimen (aangeroepen door de beheerpagina Online gebruikers).
     * 2.23.0: een inactieve sessie wordt NIET meer uitgezet. Wie een kwartier niets doet staat gewoon
     * niet meer in de lijst (zie getActiveSessions), maar blijft ingelogd; vroeger werd zo iemand bij de
     * eerstvolgende pagina uitgelogd zodra een beheerder de lijst had geopend. Oude regels worden na
     * PD_SESSIONS_KEEP_DAYS dagen verwijderd.
     */
    public function cleanupExpiredSessions() {
        require_once __DIR__ . '/audit_helper.php';
        $stmt = $this->db->prepare("DELETE FROM user_sessions WHERE last_activity < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000");
        return $stmt->execute([PD_SESSIONS_KEEP_DAYS]);
    }
    
    /**
     * Get all active sessions with user details
     */
    public function getActiveSessions() {
        $timeout_minutes = ceil($this->session_timeout / 60);
        
        $stmt = $this->db->query("
            SELECT 
                s.id,
                s.user_id,
                u.username,
                u.display_name,
                u.email,
                u.role,
                s.session_id,
                s.ip_address,
                s.user_agent,
                s.browser,
                s.device,
                s.login_time,
                s.last_activity,
                s.page_url,
                s.is_active,
                TIMESTAMPDIFF(SECOND, s.login_time, NOW()) as session_duration,
                TIMESTAMPDIFF(SECOND, s.last_activity, NOW()) as idle_seconds,
                CASE 
                    WHEN TIMESTAMPDIFF(SECOND, s.last_activity, NOW()) < 60 THEN 'online'
                    WHEN TIMESTAMPDIFF(SECOND, s.last_activity, NOW()) < 300 THEN 'idle'
                    ELSE 'away'
                END as status
            FROM user_sessions s
            INNER JOIN users u ON s.user_id = u.id
            WHERE s.is_active = 1
            AND s.last_activity > DATE_SUB(NOW(), INTERVAL $timeout_minutes MINUTE)
            ORDER BY s.last_activity DESC
        ");
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * Get session count
     */
    public function getActiveSessionCount() {
        $timeout_minutes = ceil($this->session_timeout / 60);
        
        $stmt = $this->db->query("
            SELECT COUNT(*) as count
            FROM user_sessions
            WHERE is_active = 1
            AND last_activity > DATE_SUB(NOW(), INTERVAL $timeout_minutes MINUTE)
        ");
        
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result['count'];
    }
    
    /**
     * Force logout user (admin function)
     */
    public function forceLogout($user_id) {
        $stmt = $this->db->prepare("
            UPDATE user_sessions 
            SET is_active = 0
            WHERE user_id = ? AND is_active = 1
        ");
        
        return $stmt->execute([$user_id]);
    }
    
    /**
     * IP-adres van de bezoeker. 2.23.0: alleen REMOTE_ADDR. De headers Client-IP en X-Forwarded-For
     * kan iedereen zelf meesturen; ze waren een manier om eigen tekst in het beheer te krijgen.
     */
    private function getIpAddress() {
        return mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? 'Unknown'), 0, 45);
    }
    
    /** Browser uit de user agent (Edge en Opera bevatten ook "Chrome", dus eerst die). */
    public static function parseBrowser($user_agent) {
        $ua = (string)$user_agent;
        if (preg_match('/Edg(e|A|iOS)?\//i', $ua)) return 'Edge';
        if (preg_match('/OPR\/|Opera/i', $ua)) return 'Opera';
        if (preg_match('/MSIE|Trident\//i', $ua)) return 'Internet Explorer';
        if (preg_match('/Firefox|FxiOS/i', $ua)) return 'Firefox';
        if (preg_match('/Chrome|CriOS/i', $ua)) return 'Chrome';
        if (preg_match('/Safari/i', $ua)) return 'Safari';
        return 'Unknown';
    }
    
    /** Apparaat uit de user agent (een iPad zegt ook "Mobile"; een Android-tablet zegt dat niet). */
    public static function parseDevice($user_agent) {
        $ua = (string)$user_agent;
        if (preg_match('/tablet|ipad/i', $ua) || (preg_match('/Android/i', $ua) && !preg_match('/mobile/i', $ua))) return 'Tablet';
        if (preg_match('/mobile|iphone|ipod/i', $ua)) return 'Mobile';
        return 'Desktop';
    }
}
