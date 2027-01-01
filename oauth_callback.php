<?php
/**
 * SOTA OAuth 2.0 / OpenID Connect Callback Handler
 *
 * Endpoints (Keycloak realm "SOTA"):
 *   Auth:     https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/auth
 *   Token:    https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/token
 *   UserInfo: https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/userinfo
 *   Logout:   https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/logout
 *
 * To activate:
 *  1. Register at reflector.sota.org.uk and join the 'API-consumers' group
 *  2. Request a clientId + clientSecret from the SOTA development team
 *  3. Add SOTA_CLIENT_ID and SOTA_CLIENT_SECRET to sotaplanner_secrets.php
 *  4. Set $sota_oauth_enabled = true in login.php
 *  5. Update SOTA_REDIRECT_URI below to match your deployed URL
 */

require_once 'config.php';
session_start();

define('SOTA_AUTH_URL',     'https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/auth');
define('SOTA_TOKEN_URL',    'https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/token');
define('SOTA_USERINFO_URL', 'https://sso.sota.org.uk/auth/realms/SOTA/protocol/openid-connect/userinfo');
define('SOTA_REDIRECT_URI', 'https://sotaplanner.com/oauth_callback.php');

// ── Step 1: Redirect browser to SOTA SSO ──────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'login') {
    if (!defined('SOTA_CLIENT_ID') || SOTA_CLIENT_ID === '') {
        die('SOTA OAuth is not configured. Add SOTA_CLIENT_ID to sotaplanner_secrets.php.');
    }

    $state = bin2hex(random_bytes(16));

    // Store state in DB, cookies and sessions are unreliable across OAuth redirects in Safari
    $db = getDbConnection();
    $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
       ->execute(['oauth_state_' . $state, time() + 600]);

    // Carry a pending "Add this Multi-Summit to your own dashboard" route across the SSO round trip
    // the same way (keyed by state), in case the session doesn't survive it.
    if (!empty($_SESSION['pending_multi_import'])) {
        $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
           ->execute(['oauth_import_' . $state, (int)$_SESSION['pending_multi_import']]);
    }

    // Same for a shared summit page: either "Save this summit" (import) or plain "Login" (return to the page)
    if (!empty($_SESSION['pending_summit_import']) || !empty($_SESSION['pending_share_return']) || !empty($_SESSION['pending_multi_return'])) {
        $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
           ->execute(['oauth_share_' . $state, json_encode([
               'import' => (string)($_SESSION['pending_summit_import'] ?? ''),
               'ret'    => (string)($_SESSION['pending_share_return'] ?? ''),
               'mret'   => (int)($_SESSION['pending_multi_return'] ?? 0),
           ])]);
    }

    $params = [
        'response_type' => 'code',
        'client_id'     => SOTA_CLIENT_ID,
        'redirect_uri'  => SOTA_REDIRECT_URI,
        'scope'         => 'openid profile',
        'state'         => $state,
    ];

    header('Location: ' . SOTA_AUTH_URL . '?' . http_build_query($params));
    exit;
}

// ── Step 2: Handle callback from SOTA SSO ─────────────────────────────────
if (isset($_GET['code'])) {
    $debug = defined('SOTA_SSO_DEBUG') && SOTA_SSO_DEBUG;
    if ($debug) {
        echo "<pre style='background:#1a1a2e;color:#00ff88;padding:1rem;font-size:13px;'>";
        echo "=== SOTA SSO DEBUG ===\n";
        echo "code present: yes\n";
        echo "state param:  " . htmlspecialchars($_GET['state'] ?? '(none)') . "\n";
        echo "error param:  " . htmlspecialchars($_GET['error'] ?? '(none)') . "\n";
        echo "</pre>";
    }
    // Validate state via DB, immune to Safari ITP and shared-hosting session issues
    $incoming_state = $_GET['state'] ?? '';
    if (empty($incoming_state)) {
        http_response_code(403);
        die('OAuth error: no state parameter returned from SOTA.');
    }
    $db = getDbConnection();
    $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
    $stmt->execute(['oauth_state_' . $incoming_state]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['setting_value'] < time()) {
        http_response_code(403);
        die('OAuth state invalid or expired. Please try logging in again.');
    }
    $db->prepare("DELETE FROM app_settings WHERE setting_key = ?")->execute(['oauth_state_' . $incoming_state]);

    $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
    $stmt->execute(['oauth_import_' . $incoming_state]);
    $pending_import = (int)$stmt->fetchColumn();
    if ($pending_import) {
        $db->prepare("DELETE FROM app_settings WHERE setting_key = ?")->execute(['oauth_import_' . $incoming_state]);
    }

    $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
    $stmt->execute(['oauth_share_' . $incoming_state]);
    $share_state = json_decode((string)$stmt->fetchColumn(), true) ?: [];
    if ($share_state) {
        $db->prepare("DELETE FROM app_settings WHERE setting_key = ?")->execute(['oauth_share_' . $incoming_state]);
    }

    if (!defined('SOTA_CLIENT_ID')) {
        die('SOTA OAuth credentials are not configured.');
    }

    // Exchange code for tokens
    $token_data = [
        'grant_type'   => 'authorization_code',
        'code'         => $_GET['code'],
        'redirect_uri' => SOTA_REDIRECT_URI,
        'client_id'    => SOTA_CLIENT_ID,
    ];
    if (defined('SOTA_CLIENT_SECRET') && SOTA_CLIENT_SECRET !== '') {
        $token_data['client_secret'] = SOTA_CLIENT_SECRET;
    }

    $ch = curl_init(SOTA_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($token_data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code !== 200 || !$response) {
        error_log("SOTA token exchange failed: HTTP $http_code, $response");
        if ($debug) {
            die("<pre>TOKEN EXCHANGE FAILED\nHTTP: $http_code\nResponse: " . htmlspecialchars($response) . "\nRequest params: " . htmlspecialchars(http_build_query($token_data)) . "</pre>");
        }
        die('Login failed: could not exchange authorization code. Please try again.');
    }

    $tokens = json_decode($response, true);
    if ($debug) {
        echo "<pre>TOKEN RESPONSE (HTTP $http_code):\n" . htmlspecialchars(json_encode($tokens, JSON_PRETTY_PRINT)) . "</pre>";
    }

    if (empty($tokens['access_token'])) {
        error_log("SOTA token response missing access_token: $response");
        if ($debug) {
            die("<pre>NO ACCESS TOKEN\nFull response: " . htmlspecialchars($response) . "</pre>");
        }
        die('Login failed: no access token received.');
    }

    // Decode id_token JWT payload, no UserInfo round-trip needed.
    // The "sotaplanner" client's claim mappers were fixed 2026-08 (previously scoped to a different
    // client), the token now includes verified "Callsign" and "UserID" claims directly.
    $id_token_parts = explode('.', $tokens['id_token'] ?? '');
    $id_payload = [];
    if (count($id_token_parts) === 3) {
        $raw  = str_replace(['-', '_'], ['+', '/'], $id_token_parts[1]);
        $json = base64_decode(str_pad($raw, strlen($raw) + (4 - strlen($raw) % 4) % 4, '='));
        $id_payload = ($json && ($decoded = json_decode($json, true))) ? $decoded : [];
    }

    if ($debug) {
        echo "<pre>ID_TOKEN PAYLOAD:\n" . htmlspecialchars(json_encode($id_payload, JSON_PRETTY_PRINT)) . "</pre>";
    }

    $verified_callsign = trim($id_payload['Callsign'] ?? '');
    $callsign = strtoupper($verified_callsign !== '' ? $verified_callsign : ($id_payload['preferred_username'] ?? ''));

    if (empty($callsign)) {
        error_log("SOTA id_token missing Callsign and preferred_username: " . json_encode($id_payload));
        if ($debug) {
            die("<pre>NO CALLSIGN IN ID_TOKEN\nDecoded payload: " . htmlspecialchars(json_encode($id_payload, JSON_PRETTY_PRINT)) . "</pre>");
        }
        die('Login failed: could not retrieve callsign from SOTA account.');
    }

    if ($debug) {
        die("<pre>DEBUG: Login would succeed for callsign: $callsign\nClick <a href='index.php'>here</a> to skip debug and continue normally (disable SOTA_SSO_DEBUG first).</pre>");
    }

    // Store in session, under a fresh session ID (so an ID planted before sign-in is useless)
    session_regenerate_id(true);
    $_SESSION['sota_callsign']              = $callsign;
    $_SESSION['sota_login_type']            = 'sota_oauth';
    $_SESSION['sota_access_token']          = $tokens['access_token'];
    $_SESSION['sota_id_token']              = $tokens['id_token'] ?? null;
    $_SESSION['sota_refresh_token']         = $tokens['refresh_token'] ?? null;
    $_SESSION['sota_token_expires']         = time() + ($tokens['expires_in'] ?? 300);
    $_SESSION['sota_sso_sub']               = $id_payload['sub'] ?? null;
    $_SESSION['sota_sso_userid']            = $id_payload['UserID'] ?? null;
    $_SESSION['sota_sso_preferred_username'] = $id_payload['preferred_username'] ?? null;

    // SOTA's "Callsign" claim is verified server-side on every login, trust it and record the
    // user with no manual confirmation step. (Fallback to preferred_username above only applies
    // if a future token is ever missing the claim; the empty-callsign check earlier already
    // rejects logins with neither.)
    $db->prepare("
        INSERT INTO users (callsign, callsign_confirmed, sso_sub)
        VALUES (?, 1, ?)
        ON DUPLICATE KEY UPDATE callsign_confirmed = 1, sso_sub = VALUES(sso_sub)
    ")->execute([$callsign, $id_payload['sub'] ?? null]);

    // Arrived via "Add this Multi-Summit to your own dashboard" on a shared route: onboarding
    // builds a new dashboard for it, whether or not this user already has one.
    if ($pending_import) $_SESSION['pending_multi_import'] = $pending_import;
    if (!empty($_SESSION['pending_multi_import'])) {
        header('Location: onboarding.php');
        exit;
    }

    // Arrived via a shared summit page: "Save this summit" goes through onboarding to pick or create a
    // dashboard; plain "Login" just returns to the page they came from.
    if (!empty($share_state['import']) && preg_match('~^[A-Z0-9]{1,6}/[A-Z0-9]{1,6}-\d{1,4}$~', $share_state['import'])) $_SESSION['pending_summit_import'] = $share_state['import'];
    if (!empty($share_state['ret']) && preg_match('/^[a-z0-9-]{1,120}$/', $share_state['ret'])) $_SESSION['pending_share_return'] = $share_state['ret'];
    if (!empty($share_state['mret'])) $_SESSION['pending_multi_return'] = (int)$share_state['mret'];
    if (!empty($_SESSION['pending_summit_import'])) {
        header('Location: onboarding.php');
        exit;
    }
    if (!empty($_SESSION['pending_multi_return'])) {
        $mret = (int)$_SESSION['pending_multi_return'];
        unset($_SESSION['pending_multi_return']);
        require_once 'invite_lib.php';
        header('Location: multi_activate.php?' . multi_share_query(getDbConnection(), $mret));
        exit;
    }
    if (!empty($_SESSION['pending_share_return'])) {
        $ret = $_SESSION['pending_share_return'];
        unset($_SESSION['pending_share_return']);
        header('Location: summit_share.php?s=' . urlencode($ret));
        exit;
    }

    // Demo mode (Admin Mode switch): run KI6CR through the new-user wizard
    if (isDemoOnboarding($db, $callsign)) {
        unset($_SESSION['demo_onboarding_active']);
        header('Location: onboarding.php');
        exit;
    }

    // Find user's planning groups
    $stmt = $db->prepare("
        SELECT pg.id FROM planning_groups pg
        LEFT JOIN planning_group_members pgm ON pg.id = pgm.planning_group_id
        WHERE pg.owner_callsign = ? OR pgm.callsign = ?
        ORDER BY pg.id ASC
    ");
    $stmt->execute([$callsign, $callsign]);
    $groups = $stmt->fetchAll();

    if (empty($groups)) {
        // New user, send to onboarding wizard
        header('Location: onboarding.php');
        exit;
    }

    // Try to restore last-used group from cookie (may be gone in Safari, fall back to first group)
    $target_group_id = $groups[0]['id'];
    if (!empty($_COOKIE['sota_default_group'])) {
        $cookie_id = (int)$_COOKIE['sota_default_group'];
        foreach ($groups as $g) {
            if ((int)$g['id'] === $cookie_id) {
                $target_group_id = $cookie_id;
                break;
            }
        }
    }

    setCurrentPlanningGroup($target_group_id);
    header('Location: index.php');
    exit;
}

// ── Error / unknown state ──────────────────────────────────────────────────
if (isset($_GET['error'])) {
    $err = htmlspecialchars($_GET['error_description'] ?? $_GET['error']);
    die("SOTA login error: $err");
}

// Fallback
header('Location: login.php');
exit;
