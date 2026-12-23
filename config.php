<?php
// Database config dipisah ke database_config.php agar update aplikasi tidak mengubah akun database.
$database_config = __DIR__ . '/database_config.php';
if (!is_file($database_config)) {
    die('Database configuration file missing. Upload database_config.php.');
}
require_once $database_config;

date_default_timezone_set('Asia/Jakarta');

// Base URL
// Deteksi HTTPS yang konsisten untuk cookie sesi dan redirect (termasuk di balik reverse proxy/CDN).
$https_request = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['REQUEST_SCHEME']) && strtolower((string)$_SERVER['REQUEST_SCHEME']) === 'https')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https')
    || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
    || (isset($_SERVER['HTTP_CF_VISITOR']) && stripos((string)$_SERVER['HTTP_CF_VISITOR'], 'https') !== false);
$protocol = $https_request ? 'https' : 'http';
$host_url = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';
$app_url = getenv('APP_URL') ?: '';
if ($app_url && filter_var($app_url, FILTER_VALIDATE_URL)) {
    $base_url = rtrim($app_url, '/') . '/';
} elseif ($host_url !== '') {
    $script_dir = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'])) : '';
    $script_dir = trim(rawurldecode($script_dir), '/');
    if (strpos($script_dir, ':') !== false || stripos($script_dir, 'laragon/www') !== false) {
        $script_dir = '';
    }
    $base_path = ($script_dir !== '' && $script_dir !== '.') ? '/' . $script_dir : '';
    $base_url = $protocol . '://' . $host_url . $base_path . '/';
} else {
    $base_url = $protocol . '://localhost/';
}

function getRomawi($n){
    $hasil = "";
    $iromawi = array("","I","II","III","IV","V","VI","VII","VIII","IX","X","XI","XII");
    if(array_key_exists($n,$iromawi)){
        $hasil = $iromawi[$n];
    }
    return $hasil;
}

function to_romawi($number) {
    $map = array('M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1);
    $returnValue = '';
    while ($number > 0) {
        foreach ($map as $roman => $int) {
            if($number >= $int) {
                $number -= $int;
                $returnValue .= $roman;
                break;
            }
        }
    }
    return $returnValue;
}

// Migrasi otomatis tabel pengaturan. Tidak perlu menjalankan SQL manual di hosting.
function sims_ensure_pengaturan_schema($conn) {
    $q_table = @mysqli_query($conn, "SHOW TABLES LIKE 'pengaturan'");
    if (!$q_table || mysqli_num_rows($q_table) === 0) {
        return false;
    }

    $columns = [
        'singkatan' => "VARCHAR(255) NULL AFTER nama_madrasah",
        'format_nomor_surat' => "VARCHAR(255) NULL AFTER singkatan",
        'format_nomor_sk' => "VARCHAR(255) NULL AFTER format_nomor_surat",
    ];

    foreach ($columns as $column => $definition) {
        $q_column = @mysqli_query($conn, "SHOW COLUMNS FROM `pengaturan` LIKE '$column'");
        if ($q_column && mysqli_num_rows($q_column) === 0) {
            if (!@mysqli_query($conn, "ALTER TABLE `pengaturan` ADD COLUMN `$column` $definition")) {
                error_log("Migrasi pengaturan gagal menambah kolom $column: " . mysqli_error($conn));
                return false;
            }
        }
    }

    return true;
}

sims_ensure_pengaturan_schema($conn);

// Singkatan sekolah. Ambil dari pengaturan; jika kosong, bentuk otomatis dari nama sekolah.
function sims_buat_singkatan_sekolah($nama) {
    $nama = strtoupper(trim((string)$nama));
    $nama = preg_replace('/[^A-Z0-9]+/', ' ', $nama);
    $kata = preg_split('/\s+/', trim($nama), -1, PREG_SPLIT_NO_EMPTY);
    if (!$kata) {
        return '';
    }
    $hasil = [];
    foreach ($kata as $i => $word) {
        // MI/SD/MTs tetap sebagai identitas sekolah.
        if ($i === 0 || !in_array($word, ['DAN', 'DI', 'KE', 'DARI', 'ISLAM', 'NEGERI', 'SWASTA'], true)) {
            $hasil[] = $word === 'MI' ? 'MI' : substr($word, 0, 1);
        }
    }
    return implode('', $hasil);
}

function sims_get_singkatan($conn) {
    $q = @mysqli_query($conn, "SELECT * FROM pengaturan LIMIT 1");
    if ($q && ($r = mysqli_fetch_assoc($q))) {
        $v = isset($r['singkatan']) ? trim((string)$r['singkatan']) : '';
        if ($v !== '') {
            return $v;
        }
        $auto = sims_buat_singkatan_sekolah($r['nama_madrasah'] ?? '');
        if ($auto !== '' && sims_column_exists($conn, 'singkatan')) {
            $safe = mysqli_real_escape_string($conn, $auto);
            @mysqli_query($conn, "UPDATE pengaturan SET singkatan='$safe' WHERE id='" . (int)($r['id'] ?? 0) . "'");
        }
        return $auto;
    }
    return '';
}

// Cek apakah kolom tertentu tersedia di tabel (toleransi jika kolom belum ada).
function sims_column_exists($conn, $col) {
    $q = @mysqli_query($conn, "SHOW COLUMNS FROM pengaturan LIKE '$col'");
    return $q && mysqli_num_rows($q) > 0;
}

function sims_default_format_nomor($jenis = 'keluar', $conn = null) {
    $abbrev = $conn ? sims_get_singkatan($conn) : '';
    return $jenis === 'sk'
        ? '{nomor}/' . $abbrev . '/SK/{romawi}/{tahun}'
        : '{nomor}/' . $abbrev . '/{romawi}/{tahun}';
}

function sims_apply_school_abbreviation($format, $conn) {
    $abbrev = sims_get_singkatan($conn);
    $format = trim((string)$format);
    if ($format === '') {
        return sims_default_format_nomor('keluar', $conn);
    }
    // Format lama {nomor}/{romawi}/{tahun}: sisipkan singkatan sebelum bulan.
    if (preg_match('/^\{nomor(?::\d{1,2})?\}\/\{romawi\}\/\{tahun\}$/i', $format)) {
        $format = preg_replace('/\/(?=\{romawi\})/i', '/' . $abbrev, $format, 1);
    }
    return $format;
}

function sims_normalize_format_nomor($format, $default = null) {
    if ($default === null) {
        global $conn;
        $default = sims_default_format_nomor('keluar', isset($conn) ? $conn : null);
    }
    $format = trim((string)$format);
    if ($format === '' || !preg_match('/\{nomor(?::\d{1,2})?\}/i', $format)) {
        return $default;
    }
    return substr($format, 0, 255);
}

function sims_render_nomor_surat($format, $nomor, $tgl_surat) {
    global $conn;
    $format = sims_apply_school_abbreviation($format, $conn);
    $format = sims_normalize_format_nomor($format);
    $ts = strtotime((string)$tgl_surat);
    if ($ts === false) {
        $ts = time();
    }
    $bulan = (int)date('n', $ts);
    $tahun = date('Y', $ts);
    $romawi = to_romawi($bulan);

    $result = preg_replace_callback('/\{nomor(?::(\d{1,2}))?\}/i', function ($m) use ($nomor) {
        $pad = (isset($m[1]) && $m[1] !== '') ? max(1, (int)$m[1]) : 3;
        return str_pad((string)((int)$nomor), $pad, '0', STR_PAD_LEFT);
    }, $format);
    $result = str_ireplace(['{romawi}', '{bulan}', '{tahun}'], [$romawi, sprintf('%02d', $bulan), $tahun], $result);

    return $result;
}

function sims_extract_nomor_surat($no_surat, $format, $tgl_surat = null) {
    $no_surat = trim((string)$no_surat);
    $format = trim((string)$format);
    if ($no_surat === '' || $format === '') {
        return 0;
    }

    $parts = preg_split('/(\{nomor(?::\d{1,2})?\}|\{romawi\}|\{bulan\}|\{tahun\})/i', $format, -1, PREG_SPLIT_DELIM_CAPTURE);
    $regex = '';
    $has_capture = false;
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        if (preg_match('/^\{nomor(?::\d{1,2})?\}$/i', $part)) {
            if (!$has_capture) {
                $regex .= '(\d+)';
                $has_capture = true;
            } else {
                $regex .= '\d+';
            }
        } elseif (preg_match('/^\{romawi\}$/i', $part)) {
            $regex .= '[IVXLCDM]+';
        } elseif (preg_match('/^\{bulan\}$/i', $part)) {
            $regex .= '\d{1,2}';
        } elseif (preg_match('/^\{tahun\}$/i', $part)) {
            $regex .= '\d{4}';
        } else {
            $regex .= preg_quote($part, '/');
        }
    }

    if ($has_capture && preg_match('/^' . $regex . '$/i', $no_surat, $m)) {
        return (int)$m[1];
    }

    // Fallback untuk data lama yang formatnya diawali nomor urut.
    if (preg_match('/^(\d+)\//', $no_surat, $m)) {
        return (int)$m[1];
    }

    return 0;
}

function sims_next_nomor_surat($conn, $table, $format, $tgl_surat) {
    if (!in_array($table, ['surat_keluar', 'surat_keputusan'], true)) {
        return 1;
    }
    $ts = strtotime((string)$tgl_surat);
    if ($ts === false) {
        $ts = time();
    }
    $tahun = mysqli_real_escape_string($conn, date('Y', $ts));
    $max = 0;
    $q = @mysqli_query($conn, "SELECT no_surat FROM `$table` WHERE YEAR(tgl_surat) = '$tahun'");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $n = sims_extract_nomor_surat($r['no_surat'], $format, $tgl_surat);
            if ($n > $max) {
                $max = $n;
            }
        }
    }
    return $max + 1;
}

function sims_get_format_nomor($conn, $field, $default) {
    $format = '';
    $q = @mysqli_query($conn, "SELECT * FROM pengaturan LIMIT 1");
    if ($q && ($r = mysqli_fetch_assoc($q))) {
        if (isset($r[$field])) {
            $format = trim((string)$r[$field]);
        }
    }
    if ($format === '') {
        $format = $default;
    }

    // Format lama tanpa singkatan wajib diperbaiki sebelum dipakai.
    $abbrev = sims_get_singkatan($conn);
    if ($abbrev !== '' && preg_match('/^\{nomor(?::\d{1,2})?\}\/\{romawi\}\/\{tahun\}$/i', $format)) {
        $format = preg_replace('/\/(?=\{romawi\})/i', '/' . $abbrev, $format, 1);
        $safe = mysqli_real_escape_string($conn, $format);
        $column = $field === 'format_nomor_sk' ? 'format_nomor_sk' : 'format_nomor_surat';
        if (sims_column_exists($conn, $column)) {
            @mysqli_query($conn, "UPDATE pengaturan SET `$column`='$safe'");
        }
    }
    return $format;
}

// Terapkan format baru ke semua nomor lama. Urutan nomor tetap dari bagian pertama.
function sims_sync_all_nomor_surat($conn, $table, $format) {
    if (!in_array($table, ['surat_keluar', 'surat_keputusan'], true)) {
        return;
    }
    $q = @mysqli_query($conn, "SELECT id, no_surat, tgl_surat FROM `$table`");
    if (!$q) {
        return;
    }
    while ($row = mysqli_fetch_assoc($q)) {
        $seq = sims_extract_nomor_surat($row['no_surat'], $format, $row['tgl_surat']);
        if ($seq <= 0 && preg_match('/^(\d+)\//', (string)$row['no_surat'], $m)) {
            $seq = (int)$m[1];
        }
        if ($seq <= 0) {
            continue;
        }
        $new_no = sims_render_nomor_surat($format, $seq, $row['tgl_surat']);
        if ($new_no !== $row['no_surat']) {
            $safe = mysqli_real_escape_string($conn, $new_no);
            $id = (int)$row['id'];
            @mysqli_query($conn, "UPDATE `$table` SET no_surat='$safe' WHERE id=$id");
        }
    }
}

// Function to properly format names with academic titles
function properCaseName($name) {
    // Convert to lowercase first
    $name = strtolower($name);
    
    // Capitalize first letter of each word
    $name = ucwords($name);
    
    // Fix MI (Madrasah Ibtidaiyah) to uppercase - replace all variations
    $name = str_ireplace('mi', 'MI', $name);
    $name = str_ireplace('Mi', 'MI', $name);
    
    // Fix common academic titles capitalization - handle both with and without spaces
    $replacements = array(
        'S. Pd. I' => 'S.Pd.I',
        'S. Pd' => 'S.Pd',
        'S. Ag' => 'S.Ag',
        'S. E' => 'S.E',
        'S. Kom' => 'S.Kom',
        'S. T' => 'S.T',
        'S. Sos' => 'S.Sos',
        'S. Psi' => 'S.Psi',
        'M. Pd' => 'M.Pd',
        'M. Pd. I' => 'M.Pd.I',
        'M. Ag' => 'M.Ag',
        'M. E' => 'M.E',
        'M. Kom' => 'M.Kom',
        'M. T' => 'M.T',
        'M. Si' => 'M.Si',
        'Dr.' => 'Dr.',
        'Prof.' => 'Prof.',
        'Hj.' => 'Hj.',
        'H.' => 'H.',
        // Also fix if already without spaces but wrong case
        'S.pd.i' => 'S.Pd.I',
        'S.pd' => 'S.Pd',
        'S.ag' => 'S.Ag',
        'S.e' => 'S.E',
        'S.kom' => 'S.Kom',
        'S.t' => 'S.T',
        'S.sos' => 'S.Sos',
        'S.psi' => 'S.Psi',
        'M.pd' => 'M.Pd',
        'M.pd.i' => 'M.Pd.I',
        'M.ag' => 'M.Ag',
        'M.e' => 'M.E',
        'M.kom' => 'M.Kom',
        'M.t' => 'M.T',
        'M.si' => 'M.Si',
    );
    
    foreach ($replacements as $key => $value) {
        $name = str_ireplace($key, $value, $name);
    }
    
    return $name;
}

function tgl_indo($tanggal){
	$bulan = array (
		1 =>   'Januari',
		'Februari',
		'Maret',
		'April',
		'Mei',
		'Juni',
		'Juli',
		'Agustus',
		'September',
		'Oktober',
		'November',
		'Desember'
	);
	$pecahkan = explode('-', $tanggal);
	
	// variabel pecahkan 0 = tanggal
	// variabel pecahkan 1 = bulan
	// variabel pecahkan 2 = tahun
 
	return $pecahkan[2] . ' ' . $bulan[ (int)$pecahkan[1] ] . ' ' . $pecahkan[0];
}

function hari_indo($tanggal){
    $hari = array ( 1 =>    'Senin',
        'Selasa',
        'Rabu',
        'Kamis',
        'Jumat',
        'Sabtu',
        'Minggu'
    );
    $num = date('N', strtotime($tanggal));
    return $hari[$num];
}

function getInitials($name) {
    $words = explode(" ", $name);
    $initials = "";
    foreach ($words as $w) {
        if (!empty($w)) {
            $initials .= $w[0];
        }
    }
    return strtoupper(substr($initials, 0, 2));
}

function getAvatarColor($name) {
    $colors = ['#F44336', '#E91E63', '#9C27B0', '#673AB7', '#3F51B5', '#2196F3', '#03A9F4', '#00BCD4', '#009688', '#4CAF50', '#8BC34A', '#CDDC39', '#FFC107', '#FF9800', '#FF5722', '#795548', '#9E9E9E', '#607D8B'];
    $index = abs(crc32($name)) % count($colors);
    return $colors[$index];
}

function log_activity($user_id, $type, $description) {
    global $conn;
    static $has_timestamp_column = null;
    $user_id = mysqli_real_escape_string($conn, $user_id);
    $type = mysqli_real_escape_string($conn, $type);
    $description = mysqli_real_escape_string($conn, $description);

    // Cek apakah user_id masih ada di tabel users
    $check_user = mysqli_query($conn, "SELECT id FROM users WHERE id='$user_id'");
    if (mysqli_num_rows($check_user) > 0) {
        if ($has_timestamp_column === null) {
            $check_col = @mysqli_query($conn, "SHOW COLUMNS FROM activity_log LIKE 'timestamp'");
            $has_timestamp_column = $check_col && mysqli_num_rows($check_col) > 0;
        }
        if ($has_timestamp_column) {
            $ts = mysqli_real_escape_string($conn, date('Y-m-d H:i:s'));
            $query = "INSERT INTO activity_log (user_id, activity_type, description, timestamp) VALUES ('$user_id', '$type', '$description', '$ts')";
            @mysqli_query($conn, $query);
        } else {
            $query = "INSERT INTO activity_log (user_id, activity_type, description) VALUES ('$user_id', '$type', '$description')";
            @mysqli_query($conn, $query);
        }
    }
}

function time_ago($timestamp) {
    $time_ago = strtotime($timestamp);
    $current_time = time();
    $time_difference = $current_time - $time_ago;
    $seconds = $time_difference;
    $minutes      = round($seconds / 60);
    $hours        = round($seconds / 3600);
    $days         = round($seconds / 86400);
    $weeks        = round($seconds / 604800);
    $months       = round($seconds / 2629440);
    $years        = round($seconds / 31553280);

    if ($seconds <= 60) {
        return "Baru saja";
    } else if ($minutes <= 60) {
        if ($minutes == 1) {
            return "satu menit yang lalu";
        } else {
            return "$minutes menit yang lalu";
        }
    } else if ($hours <= 24) {
        if ($hours == 1) {
            return "satu jam yang lalu";
        } else {
            return "$hours jam yang lalu";
        }
    } else if ($days <= 7) {
        if ($days == 1) {
            return "kemarin";
        } else {
            return "$days hari yang lalu";
        }
    } else if ($weeks <= 4.3) {
        if ($weeks == 1) {
            return "satu minggu yang lalu";
        } else {
            return "$weeks minggu yang lalu";
        }
    } else if ($months <= 12) {
        if ($months == 1) {
            return "satu bulan yang lalu";
        } else {
            return "$months bulan yang lalu";
        }
    } else {
        if ($years == 1) {
            return "satu tahun yang lalu";
        } else {
            return "$years tahun yang lalu";
        }
    }
}

// CSRF Protection Functions
function generate_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token($token) {
    if (isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token)) {
        return true;
    }
    return false;
}

// Auto delete logs older than 24 hours
mysqli_query($conn, "DELETE FROM activity_log WHERE timestamp < NOW() - INTERVAL 1 DAY");
