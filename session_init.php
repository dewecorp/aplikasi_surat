<?php
if (session_status() == PHP_SESSION_NONE) {
    // Idle timeout aplikasi: user baru dipaksa login ulang setelah tidak aktif > 2 jam.
    $timeout_duration = 2 * 60 * 60;

    // Samakan umur session PHP di server agar tidak terhapus lebih cepat dari aturan idle aplikasi.
    @ini_set('session.gc_maxlifetime', (string)$timeout_duration);
    @ini_set('session.gc_probability', '1');
    @ini_set('session.gc_divisor', '100');

    // Folder sesi khusus aplikasi agar tidak ikut dibersihkan GC sesi aplikasi lain di hosting.
    $session_dir = __DIR__ . '/sessions';
    if (!is_dir($session_dir)) {
        @mkdir($session_dir, 0700, true);
    }
    if (!is_dir($session_dir) || !is_writable($session_dir)) {
        $session_dir = rtrim(sys_get_temp_dir(), '/\\') . '/sims_ok_sessions_' . substr(md5(__DIR__), 0, 12);
        if (!is_dir($session_dir)) {
            @mkdir($session_dir, 0700, true);
        }
    }
    if (is_dir($session_dir) && is_writable($session_dir)) {
        @session_save_path($session_dir);
    }

    // Deteksi HTTPS yang konsisten untuk cookie sesi (termasuk di balik reverse proxy/CDN).
    $secure = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['REQUEST_SCHEME']) && strtolower((string)$_SERVER['REQUEST_SCHEME']) === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https')
        || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
        || (isset($_SERVER['HTTP_CF_VISITOR']) && stripos((string)$_SERVER['HTTP_CF_VISITOR'], 'https') !== false);

    // Konfigurasi Keamanan Sesi dengan Kompatibilitas Versi PHP
    if (PHP_VERSION_ID >= 70300) {
        // PHP 7.3+ mendukung parameter array (termasuk SameSite)
        session_set_cookie_params([
            'lifetime' => $timeout_duration,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        // Fallback untuk PHP versi lama (< 7.3)
        session_set_cookie_params($timeout_duration, '/', '', $secure, true);
    }
    
    // Set nama session unik untuk mencegah konflik
    session_name('SIMS_OK_APP_SESSION');
    session_start();

    if (isset($_SESSION['user_id'])) {
        if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout_duration)) {
            // Activity timeout occurred
            session_unset();
            session_destroy();
            
            // Re-initialize session to show message
            session_name('SIMS_OK_APP_SESSION');
            session_start();
            $_SESSION['error'] = "Sesi Anda telah berakhir karena tidak ada aktivitas selama 2 jam.";
            
            // Tidak redirect untuk endpoint JSON (XHR) — kembalikan ke script agar bisa merespons JSON
            $current_file = isset($_SERVER['PHP_SELF']) ? basename((string)$_SERVER['PHP_SELF']) : '';
            $no_login_redirect = in_array($current_file, ['login.php', 'logout.php', 'sync_guru_simad.php'], true);
            if (!$no_login_redirect) {
                header("Location: login.php");
                exit();
            }
        }
        // Update last activity time dan perpanjang cookie sesi (sliding 2 jam).
        $_SESSION['last_activity'] = time();
        $cookie_expire = time() + $timeout_duration;
        if (PHP_VERSION_ID >= 70300) {
            @setcookie(session_name(), session_id(), [
                'expires' => $cookie_expire,
                'path' => '/',
                'domain' => '',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
        } else {
            @setcookie(session_name(), session_id(), $cookie_expire, '/', '', $secure, true);
        }
    }
}
?>
