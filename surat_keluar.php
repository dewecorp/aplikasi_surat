<?php
require_once 'session_init.php';
include 'config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Enable Error Reporting for Debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

$lampiran_column = null;
$q_lampiran_col = @mysqli_query($conn, "SHOW COLUMNS FROM surat_keluar LIKE 'lampiran'");
if ($q_lampiran_col && mysqli_num_rows($q_lampiran_col) > 0) {
    $lampiran_column = 'lampiran';
} else {
    $q_file_col = @mysqli_query($conn, "SHOW COLUMNS FROM surat_keluar LIKE 'file'");
    if ($q_file_col && mysqli_num_rows($q_file_col) > 0) {
        $lampiran_column = 'file';
    }
}
if ($lampiran_column === null) {
    @mysqli_query($conn, "ALTER TABLE surat_keluar ADD COLUMN lampiran varchar(255) NULL");
    $q_lampiran_col2 = @mysqli_query($conn, "SHOW COLUMNS FROM surat_keluar LIKE 'lampiran'");
    if ($q_lampiran_col2 && mysqli_num_rows($q_lampiran_col2) > 0) {
        $lampiran_column = 'lampiran';
    }
}

// Format nomor surat dari Pengaturan
$format_nomor_surat = sims_get_format_nomor($conn, 'format_nomor_surat', sims_default_format_nomor('keluar', $conn));
// Sinkronkan surat lama jika fungsi tersedia di config terbaru.
if (function_exists('sims_sync_all_nomor_surat')) {
    sims_sync_all_nomor_surat($conn, 'surat_keluar', $format_nomor_surat);
}

// Handle Add
if (isset($_POST['add'])) {
    if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
        die("CSRF Token Verification Failed");
    }
    $tgl_surat = mysqli_real_escape_string($conn, $_POST['tgl_surat']);
    $jenis_surat = mysqli_real_escape_string($conn, $_POST['jenis_surat']);
    
    // Prepare variables based on Type
    $penerima_list = [];
    
    if ($jenis_surat == 'Tugas') {
        if (isset($_POST['penerima']) && is_array($_POST['penerima'])) {
            $penerima_list = $_POST['penerima'];
        } else {
             $penerima_list[] = $_POST['penerima'];
        }
        
        $perihal = mysqli_real_escape_string($conn, $_POST['nama_kegiatan']);
        $acara_tempat = mysqli_real_escape_string($conn, $_POST['lokasi_kegiatan']);
        $acara_waktu = mysqli_real_escape_string($conn, $_POST['waktu_kegiatan']);
        
        $durasi = $_POST['durasi_kegiatan'];
        if ($durasi == '1') {
            $acara_hari_tanggal = $_POST['tgl_kegiatan_single'];
        } else {
            $acara_hari_tanggal = $_POST['tgl_kegiatan_start'] . ' s.d ' . $_POST['tgl_kegiatan_end'];
        }
        
        $keperluan = NULL;
        $keterangan = NULL;
        $pembuka_surat = NULL;
        $isi_surat = NULL;
        $penutup_surat = NULL;
        
    } else {
        // Standard mapping for other types
        $penerima_list[] = $_POST['penerima'];
        $perihal = mysqli_real_escape_string($conn, $_POST['perihal']);
        
        $acara_hari_tanggal = !empty($_POST['acara_hari_tanggal']) ? $_POST['acara_hari_tanggal'] : NULL;
        $acara_waktu = !empty($_POST['acara_waktu']) ? $_POST['acara_waktu'] : NULL;
        $acara_tempat = !empty($_POST['acara_tempat']) ? mysqli_real_escape_string($conn, $_POST['acara_tempat']) : NULL;
        $keperluan = !empty($_POST['keperluan']) ? mysqli_real_escape_string($conn, $_POST['keperluan']) : NULL;
        $keterangan = !empty($_POST['keterangan']) ? mysqli_real_escape_string($conn, $_POST['keterangan']) : NULL;
        $pembuka_surat = !empty($_POST['pembuka_surat']) ? mysqli_real_escape_string($conn, $_POST['pembuka_surat']) : NULL;
        $isi_surat = !empty($_POST['isi_surat']) ? mysqli_real_escape_string($conn, $_POST['isi_surat']) : NULL;
        $penutup_surat = !empty($_POST['penutup_surat']) ? mysqli_real_escape_string($conn, $_POST['penutup_surat']) : NULL;
    }

    // Special handling for Tugas: Merge recipients into one letter
    if ($jenis_surat == 'Tugas') {
        $merged_penerima = implode('; ', $penerima_list);
        $penerima_list = [$merged_penerima];
    }

    // Fields for Surat Pindah
    $nis_siswa = !empty($_POST['nis_siswa']) ? mysqli_real_escape_string($conn, $_POST['nis_siswa']) : NULL;
    $tempat_lahir_siswa = !empty($_POST['tempat_lahir_siswa']) ? mysqli_real_escape_string($conn, $_POST['tempat_lahir_siswa']) : NULL;
    $tgl_lahir_siswa = !empty($_POST['tgl_lahir_siswa']) ? mysqli_real_escape_string($conn, $_POST['tgl_lahir_siswa']) : NULL;
    $jenis_kelamin_siswa = !empty($_POST['jenis_kelamin_siswa']) ? mysqli_real_escape_string($conn, $_POST['jenis_kelamin_siswa']) : NULL;
    $kelas_siswa = !empty($_POST['kelas_siswa']) ? mysqli_real_escape_string($conn, $_POST['kelas_siswa']) : NULL;
    $nama_wali = !empty($_POST['nama_wali']) ? mysqli_real_escape_string($conn, $_POST['nama_wali']) : NULL;
    $pekerjaan_wali = !empty($_POST['pekerjaan_wali']) ? mysqli_real_escape_string($conn, $_POST['pekerjaan_wali']) : NULL;
    $alamat_wali = !empty($_POST['alamat_wali']) ? mysqli_real_escape_string($conn, $_POST['alamat_wali']) : NULL;
    $tujuan_pindah = !empty($_POST['tujuan_pindah']) ? mysqli_real_escape_string($conn, $_POST['tujuan_pindah']) : NULL;

    // Set default perihal for Surat Pindah
    if ($jenis_surat == 'Keterangan Pindah') {
        $perihal = 'Surat Keterangan Pindah';
    }

    $lampiran_pdf = null;
    if (in_array($jenis_surat, ['Undangan', 'Pemberitahuan'], true) && isset($_FILES['lampiran_pdf']) && ($_FILES['lampiran_pdf']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($lampiran_column === null) {
            $_SESSION['error'] = "Kolom lampiran belum tersedia di database.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
        if (($_FILES['lampiran_pdf']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            $_SESSION['error'] = "Gagal upload lampiran.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
        $ext = strtolower(pathinfo($_FILES['lampiran_pdf']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            $_SESSION['error'] = "Lampiran harus berupa PDF.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
        $target_dir = "uploads/lampiran/";
        if (!is_dir($target_dir)) {
            mkdir($target_dir, 0777, true);
        }
        $lampiran_pdf = time() . '_' . uniqid() . '.pdf';
        $target_file = $target_dir . $lampiran_pdf;
        if (!move_uploaded_file($_FILES['lampiran_pdf']['tmp_name'], $target_file)) {
            $_SESSION['error'] = "Gagal menyimpan lampiran.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
    }

    $success_count = 0;
    foreach ($penerima_list as $penerima_name) {
        $penerima = mysqli_real_escape_string($conn, $penerima_name);
        
        // Generate Nomor Surat sesuai format dari Pengaturan, urutan otomatis per tahun
        $next_no = sims_next_nomor_surat($conn, 'surat_keluar', $format_nomor_surat, $tgl_surat);
        $no_surat = sims_render_nomor_surat($format_nomor_surat, $next_no, $tgl_surat);
        $no_surat_sql = mysqli_real_escape_string($conn, $no_surat);
    
        $query = "INSERT INTO surat_keluar (
                    tgl_surat, no_surat, jenis_surat, perihal, penerima, 
                    acara_hari_tanggal, acara_waktu, acara_tempat, keperluan, keterangan, 
                    pembuka_surat, isi_surat, penutup_surat,
                    nis_siswa, tempat_lahir_siswa, tgl_lahir_siswa, jenis_kelamin_siswa,
                    kelas_siswa, nama_wali, pekerjaan_wali, alamat_wali, tujuan_pindah" . ($lampiran_column ? ", $lampiran_column" : "") . "
                  ) VALUES (
                    '$tgl_surat', '$no_surat_sql', '$jenis_surat', '$perihal', '$penerima', " . 
                  ($acara_hari_tanggal ? "'$acara_hari_tanggal'" : "NULL") . ", " . 
                  ($acara_waktu ? "'$acara_waktu'" : "NULL") . ", " . 
                  ($acara_tempat ? "'$acara_tempat'" : "NULL") . ", " . 
                  ($keperluan ? "'$keperluan'" : "NULL") . ", " . 
                  ($keterangan ? "'$keterangan'" : "NULL") . ", " . 
                  ($pembuka_surat ? "'$pembuka_surat'" : "NULL") . ", " . 
                  ($isi_surat ? "'$isi_surat'" : "NULL") . ", " . 
                  ($penutup_surat ? "'$penutup_surat'" : "NULL") . ", " .
                  ($nis_siswa ? "'$nis_siswa'" : "NULL") . ", " .
                  ($tempat_lahir_siswa ? "'$tempat_lahir_siswa'" : "NULL") . ", " .
                  ($tgl_lahir_siswa ? "'$tgl_lahir_siswa'" : "NULL") . ", " .
                  ($jenis_kelamin_siswa ? "'$jenis_kelamin_siswa'" : "NULL") . ", " .
                  ($kelas_siswa ? "'$kelas_siswa'" : "NULL") . ", " .
                  ($nama_wali ? "'$nama_wali'" : "NULL") . ", " .
                  ($pekerjaan_wali ? "'$pekerjaan_wali'" : "NULL") . ", " .
                  ($alamat_wali ? "'$alamat_wali'" : "NULL") . ", " .
                  ($tujuan_pindah ? "'$tujuan_pindah'" : "NULL") .
                  ($lampiran_column ? (", " . ($lampiran_pdf ? "'" . mysqli_real_escape_string($conn, $lampiran_pdf) . "'" : "NULL")) : "") .
                  ")";
        
        if (mysqli_query($conn, $query)) {
            log_activity($_SESSION['user_id'], 'create', 'Membuat surat keluar no: ' . $no_surat);
            $success_count++;
        } else {
            // DEBUG: Log Error
            file_put_contents('debug_add_error.txt', mysqli_error($conn) . "\nSQL: " . $query);
            $_SESSION['error'] = "Gagal DB: " . mysqli_error($conn);
        }
    }

    if ($success_count > 0) {
        $_SESSION['success'] = "Berhasil membuat $success_count surat keluar";
    } elseif (!isset($_SESSION['error'])) {
        $_SESSION['error'] = "Gagal membuat surat.";
    }
    session_write_close();
    header("Location: surat_keluar.php");
    exit();
}

// Handle Edit
if (isset($_POST['edit'])) {
    // DEBUG: Log POST data
    file_put_contents('debug_surat_keluar.txt', print_r($_POST, true));

    $id = $_POST['id'];
    $tgl_surat = $_POST['tgl_surat'];
    
    // Handle Perihal based on Type
    $jenis_surat_edit = isset($_POST['jenis_surat']) ? $_POST['jenis_surat'] : '';
    if ($jenis_surat_edit == 'Keterangan Pindah') {
        $perihal = 'Surat Keterangan Pindah';
    } else {
        $perihal = isset($_POST['perihal']) ? mysqli_real_escape_string($conn, $_POST['perihal']) : '';
    }
    
    // Handle Penerima (String or Array)
    $penerima_input = isset($_POST['penerima']) ? $_POST['penerima'] : '';
    
    // Fix: Validasi dan Format Penerima
    if (is_array($penerima_input)) {
        // Hapus nilai kosong
        $penerima_input = array_filter($penerima_input, function($v) { return !empty(trim($v)); });
        
        if (empty($penerima_input)) {
             $_SESSION['error'] = "Penerima tidak boleh kosong!";
             session_write_close();
             header("Location: surat_keluar.php");
             exit();
        }
        $penerima = mysqli_real_escape_string($conn, implode('; ', $penerima_input));
    } else {
        if (trim($penerima_input) == '') {
             $_SESSION['error'] = "Penerima tidak boleh kosong!";
             session_write_close();
             header("Location: surat_keluar.php");
             exit();
        }
        $penerima = mysqli_real_escape_string($conn, $penerima_input);
    }
    
    // Additional fields
    $acara_hari_tanggal = !empty($_POST['acara_hari_tanggal']) ? $_POST['acara_hari_tanggal'] : NULL;
    
    // Logic for Tugas Date (Override acara_hari_tanggal if durasi is set)
    if (isset($_POST['durasi_kegiatan'])) {
        $durasi = $_POST['durasi_kegiatan'];
        if ($durasi == '1') {
             $acara_hari_tanggal = $_POST['tgl_kegiatan_single'];
        } else {
             $acara_hari_tanggal = $_POST['tgl_kegiatan_start'] . ' s.d ' . $_POST['tgl_kegiatan_end'];
        }
    }

    $acara_waktu = !empty($_POST['acara_waktu']) ? $_POST['acara_waktu'] : NULL;
    $acara_tempat = !empty($_POST['acara_tempat']) ? mysqli_real_escape_string($conn, $_POST['acara_tempat']) : NULL;
    $keperluan = !empty($_POST['keperluan']) ? mysqli_real_escape_string($conn, $_POST['keperluan']) : NULL;
    $keterangan = !empty($_POST['keterangan']) ? mysqli_real_escape_string($conn, $_POST['keterangan']) : NULL;
    $pembuka_surat = !empty($_POST['pembuka_surat']) ? mysqli_real_escape_string($conn, $_POST['pembuka_surat']) : NULL;
    $isi_surat = !empty($_POST['isi_surat']) ? mysqli_real_escape_string($conn, $_POST['isi_surat']) : NULL;
    $penutup_surat = !empty($_POST['penutup_surat']) ? mysqli_real_escape_string($conn, $_POST['penutup_surat']) : NULL;

    $lampiran_set_sql = '';
    $lampiran_old = null;
    if (in_array($jenis_surat_edit, ['Undangan', 'Pemberitahuan'], true) && $lampiran_column !== null && isset($_FILES['lampiran_pdf']) && ($_FILES['lampiran_pdf']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($_FILES['lampiran_pdf']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            $_SESSION['error'] = "Gagal upload lampiran.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
        $ext = strtolower(pathinfo($_FILES['lampiran_pdf']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            $_SESSION['error'] = "Lampiran harus berupa PDF.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
        $target_dir = "uploads/lampiran/";
        if (!is_dir($target_dir)) {
            mkdir($target_dir, 0777, true);
        }
        $lampiran_new = time() . '_' . uniqid() . '.pdf';
        $target_file = $target_dir . $lampiran_new;
        if (!move_uploaded_file($_FILES['lampiran_pdf']['tmp_name'], $target_file)) {
            $_SESSION['error'] = "Gagal menyimpan lampiran.";
            session_write_close();
            header("Location: surat_keluar.php");
            exit();
        }
        $q_old = mysqli_query($conn, "SELECT $lampiran_column AS lampiran_old FROM surat_keluar WHERE id='" . mysqli_real_escape_string($conn, $id) . "' LIMIT 1");
        if ($q_old) {
            $d_old = mysqli_fetch_assoc($q_old);
            $lampiran_old = $d_old['lampiran_old'] ?? null;
        }
        $lampiran_set_sql = ", $lampiran_column='" . mysqli_real_escape_string($conn, $lampiran_new) . "'";
    }

    // Fields for Surat Pindah
    $nis_siswa = !empty($_POST['nis_siswa']) ? mysqli_real_escape_string($conn, $_POST['nis_siswa']) : NULL;
    $tempat_lahir_siswa = !empty($_POST['tempat_lahir_siswa']) ? mysqli_real_escape_string($conn, $_POST['tempat_lahir_siswa']) : NULL;
    $tgl_lahir_siswa = !empty($_POST['tgl_lahir_siswa']) ? $_POST['tgl_lahir_siswa'] : NULL;
    $jenis_kelamin_siswa = !empty($_POST['jenis_kelamin_siswa']) ? $_POST['jenis_kelamin_siswa'] : NULL;
    $kelas_siswa = !empty($_POST['kelas_siswa']) ? mysqli_real_escape_string($conn, $_POST['kelas_siswa']) : NULL;
    $nama_wali = !empty($_POST['nama_wali']) ? mysqli_real_escape_string($conn, $_POST['nama_wali']) : NULL;
    $pekerjaan_wali = !empty($_POST['pekerjaan_wali']) ? mysqli_real_escape_string($conn, $_POST['pekerjaan_wali']) : NULL;
    $alamat_wali = !empty($_POST['alamat_wali']) ? mysqli_real_escape_string($conn, $_POST['alamat_wali']) : NULL;
    $tujuan_pindah = !empty($_POST['tujuan_pindah']) ? mysqli_real_escape_string($conn, $_POST['tujuan_pindah']) : NULL;

    // Format nomor terbaru diterapkan saat surat lama diedit.
    $q_old_no = @mysqli_query($conn, "SELECT no_surat FROM surat_keluar WHERE id='" . mysqli_real_escape_string($conn, $id) . "' LIMIT 1");
    $old_no_data = $q_old_no ? mysqli_fetch_assoc($q_old_no) : null;
    $seq_edit = $old_no_data ? sims_extract_nomor_surat($old_no_data['no_surat'], $format_nomor_surat, $tgl_surat) : 0;
    if ($seq_edit <= 0 && $old_no_data && preg_match('/^(\\d+)\\//', $old_no_data['no_surat'], $m_edit)) {
        $seq_edit = (int)$m_edit[1];
    }
    $new_no_edit = sims_render_nomor_surat($format_nomor_surat, $seq_edit, $tgl_surat);
    $new_no_edit = mysqli_real_escape_string($conn, $new_no_edit);

    $query = "UPDATE surat_keluar SET no_surat='$new_no_edit', 
              tgl_surat='$tgl_surat', 
              perihal='$perihal', 
              penerima='$penerima',
              acara_hari_tanggal=" . ($acara_hari_tanggal ? "'$acara_hari_tanggal'" : "NULL") . ",
              acara_waktu=" . ($acara_waktu ? "'$acara_waktu'" : "NULL") . ",
              acara_tempat=" . ($acara_tempat ? "'$acara_tempat'" : "NULL") . ",
              keperluan=" . ($keperluan ? "'$keperluan'" : "NULL") . ",
              keterangan=" . ($keterangan ? "'$keterangan'" : "NULL") . ",
              pembuka_surat=" . ($pembuka_surat ? "'$pembuka_surat'" : "NULL") . ",
              isi_surat=" . ($isi_surat ? "'$isi_surat'" : "NULL") . ",
              penutup_surat=" . ($penutup_surat ? "'$penutup_surat'" : "NULL") . ",
              nis_siswa=" . ($nis_siswa ? "'$nis_siswa'" : "NULL") . ",
              tempat_lahir_siswa=" . ($tempat_lahir_siswa ? "'$tempat_lahir_siswa'" : "NULL") . ",
              tgl_lahir_siswa=" . ($tgl_lahir_siswa ? "'$tgl_lahir_siswa'" : "NULL") . ",
              jenis_kelamin_siswa=" . ($jenis_kelamin_siswa ? "'$jenis_kelamin_siswa'" : "NULL") . ",
              kelas_siswa=" . ($kelas_siswa ? "'$kelas_siswa'" : "NULL") . ",
              nama_wali=" . ($nama_wali ? "'$nama_wali'" : "NULL") . ",
              pekerjaan_wali=" . ($pekerjaan_wali ? "'$pekerjaan_wali'" : "NULL") . ",
              alamat_wali=" . ($alamat_wali ? "'$alamat_wali'" : "NULL") . ",
              tujuan_pindah=" . ($tujuan_pindah ? "'$tujuan_pindah'" : "NULL") .
              $lampiran_set_sql . "
              WHERE id='$id'";

    if (mysqli_query($conn, $query)) {
        // Ambil no surat untuk log
        $q_log = mysqli_query($conn, "SELECT no_surat FROM surat_keluar WHERE id='$id'");
        $d_log = mysqli_fetch_assoc($q_log);
        log_activity($_SESSION['user_id'], 'update', 'Mengubah surat keluar no: ' . $d_log['no_surat']);

        $_SESSION['success'] = "Surat keluar berhasil diubah";

        if ($lampiran_old && $lampiran_column) {
            $q_left = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM surat_keluar WHERE $lampiran_column='" . mysqli_real_escape_string($conn, $lampiran_old) . "'");
            $d_left = $q_left ? mysqli_fetch_assoc($q_left) : null;
            if ($d_left && (int)($d_left['cnt'] ?? 0) === 0) {
                $p = 'uploads/lampiran/' . $lampiran_old;
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
        }
    } else {
        file_put_contents('debug_edit_error.txt', mysqli_error($conn) . "\nSQL: " . $query);
        $_SESSION['error'] = "Gagal mengubah surat: " . mysqli_error($conn);
    }
    session_write_close();
    header("Location: surat_keluar.php");
    exit();
}

// Handle Delete
if (isset($_GET['delete'])) {
    $id = $_GET['delete'];
    $lampiran_del = null;
    $q_del = mysqli_query($conn, "SELECT no_surat" . ($lampiran_column ? ", $lampiran_column AS lampiran" : "") . " FROM surat_keluar WHERE id='" . mysqli_real_escape_string($conn, $id) . "' LIMIT 1");
    $d_del = mysqli_fetch_assoc($q_del);
    $no_surat_del = $d_del['no_surat'];
    if ($lampiran_column) {
        $lampiran_del = $d_del['lampiran'] ?? null;
    }

    if (mysqli_query($conn, "DELETE FROM surat_keluar WHERE id='$id'")) {
        log_activity($_SESSION['user_id'], 'delete', 'Menghapus surat keluar no: ' . $no_surat_del);
        $_SESSION['success'] = "Surat keluar berhasil dihapus";
        if ($lampiran_del && $lampiran_column) {
            $q_left = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM surat_keluar WHERE $lampiran_column='" . mysqli_real_escape_string($conn, $lampiran_del) . "'");
            $d_left = $q_left ? mysqli_fetch_assoc($q_left) : null;
            if ($d_left && (int)($d_left['cnt'] ?? 0) === 0) {
                $p = 'uploads/lampiran/' . $lampiran_del;
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
        }
    } else {
        $_SESSION['error'] = "Gagal menghapus surat";
    }
    session_write_close();
    header("Location: surat_keluar.php");
    exit();
}

include 'template/header.php';
include 'template/sidebar.php';

// Filter Logic
$where = "WHERE 1=1";
if (isset($_GET['filter_tahun']) && !empty($_GET['filter_tahun'])) {
    $ft = $_GET['filter_tahun'];
    $where .= " AND YEAR(tgl_surat) = '$ft'";
}
if (isset($_GET['filter_bulan']) && !empty($_GET['filter_bulan'])) {
    $fb = $_GET['filter_bulan'];
    $where .= " AND MONTH(tgl_surat) = '$fb'";
}
if (isset($_GET['filter_penerima']) && !empty($_GET['filter_penerima'])) {
    $fp = $_GET['filter_penerima'];
    $where .= " AND penerima LIKE '%$fp%'";
}
if (isset($_GET['filter_tanggal']) && !empty($_GET['filter_tanggal'])) {
    $ftgl = $_GET['filter_tanggal'];
    $where .= " AND tgl_surat = '$ftgl'";
}

?>

<div class="container-fluid px-5">
    <style>
        /* Fix Dropdown Truncation */
        .bootstrap-select .dropdown-menu {
            margin-left: 0 !important;
            padding-left: 0 !important;
            left: 0 !important;
            min-width: 100% !important;
            box-sizing: border-box !important;
        }
        .bootstrap-select .dropdown-menu ul {
            padding-left: 0 !important;
            margin-left: 0 !important;
        }
        .bootstrap-select .dropdown-menu li {
            list-style: none !important;
            margin-left: 0 !important;
            padding-left: 0 !important;
        }
        .bootstrap-select .dropdown-menu li a {
            padding-left: 15px !important;
            padding-right: 15px !important;
            margin-left: 0 !important;
            display: block !important;
            width: 100% !important;
        }
        .bootstrap-select .dropdown-menu .text {
            display: inline-block !important;
            white-space: normal !important; /* Allow wrapping if needed */
        }
    </style>
    
        <div class="block-header">
            <h2>Surat Keluar</h2>
        </div>

        <div class="row">
            <div class="col-12">
                <div class="card shadow mb-4">
                    <div class="card-header py-3">
                        <div class="mt-2 d-flex flex-wrap">
                            <button type="button" class="btn btn-primary mr-2 mb-2" data-toggle="modal" data-target="#modalUndangan"><i class="fas fa-plus"></i> Surat Undangan</button>
                            <button type="button" class="btn btn-info mr-2 mb-2" data-toggle="modal" data-target="#modalPemberitahuan"><i class="fas fa-plus"></i> Surat Pemberitahuan</button>
                            <button type="button" class="btn btn-warning mr-2 mb-2" data-toggle="modal" data-target="#modalTugas"><i class="fas fa-plus"></i> Surat Tugas</button>
                            <button type="button" class="btn btn-success mb-2" data-toggle="modal" data-target="#modalPindah"><i class="fas fa-plus"></i> Surat Pindah</button>
                        </div>
                    </div>
                    <div class="card-body">
                        <!-- Filter -->
                        <form method="GET" class="row clearfix" id="filterSuratKeluar" data-autosubmit="1">
                            <div class="col-sm-2">
                                <div class="form-group">
                                    <div class="form-line">
                                        <select class="form-control" name="filter_tahun">
                                            <option value="">-- Tahun --</option>
                                            <?php
                                            $q_tahun = mysqli_query($conn, "SELECT DISTINCT YEAR(tgl_surat) as tahun FROM surat_keluar ORDER BY tahun DESC");
                                            while($r_tahun = mysqli_fetch_assoc($q_tahun)){
                                                $selected = (isset($_GET['filter_tahun']) && $_GET['filter_tahun'] == $r_tahun['tahun']) ? 'selected' : '';
                                                echo "<option value='".$r_tahun['tahun']."' $selected>".$r_tahun['tahun']."</option>";
                                            }
                                            ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-2">
                                <div class="form-group">
                                    <select class="form-control" name="filter_bulan">
                                        <option value="">-- Bulan --</option>
                                        <?php
                                        $bulan_indo = [
                                            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                                            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                                            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
                                        ];
                                        for($i=1;$i<=12;$i++): ?>
                                            <option value="<?php echo $i; ?>" <?php echo (isset($_GET['filter_bulan']) && $_GET['filter_bulan'] == $i) ? 'selected' : ''; ?>><?php echo $bulan_indo[$i]; ?></option>
                                        <?php endfor; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-sm-3">
                                <div class="form-group">
                                    <div class="form-line">
                                        <select class="form-control" name="filter_penerima">
                                            <option value="">-- Penerima --</option>
                                            <?php
                                            $q_penerima = mysqli_query($conn, "SELECT DISTINCT penerima FROM surat_keluar ORDER BY penerima ASC");
                                            while($r_penerima = mysqli_fetch_assoc($q_penerima)){
                                                $selected = (isset($_GET['filter_penerima']) && $_GET['filter_penerima'] == $r_penerima['penerima']) ? 'selected' : '';
                                                echo "<option value='".htmlspecialchars($r_penerima['penerima'])."' $selected>".htmlspecialchars($r_penerima['penerima'])."</option>";
                                            }
                                            ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-2">
                                <div class="form-group">
                                    <div class="form-line">
                                        <input type="date" class="form-control" name="filter_tanggal" value="<?php echo isset($_GET['filter_tanggal']) ? $_GET['filter_tanggal'] : ''; ?>">
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-3">
                                <a href="export_surat_keluar_excel.php?<?php echo http_build_query($_GET); ?>" target="_blank" class="btn btn-success" title="Export Excel"><i class="fas fa-file-excel"></i></a>
                                <a href="export_surat_keluar_print.php?<?php echo http_build_query($_GET); ?>" target="_blank" class="btn btn-warning" title="Cetak PDF"><i class="fas fa-print"></i></a>
                            </div>
                        </form>

                        <div class="table-responsive">
                            <table class="table table-bordered table-striped table-hover js-basic-example dataTable">
                                <thead>
                                    <tr>
                                        <th>No</th>
                                        <th>Tanggal</th>
                                        <th>Nomor Surat</th>
                                        <th>Perihal</th>
                                        <th>Penerima</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    // Pre-fetch Guru data
                                    $guru_data = [];
                                    $q_guru_all = mysqli_query($conn, "SELECT nama FROM guru ORDER BY nama ASC");
                                    while($r_g = mysqli_fetch_assoc($q_guru_all)) {
                                        $guru_data[] = $r_g['nama'];
                                    }

                                    $no = 1;
                                    $query = mysqli_query($conn, "SELECT * FROM surat_keluar $where ORDER BY id DESC");
                                    while ($row = mysqli_fetch_assoc($query)) :
                                    ?>
                                        <tr>
                                            <td><?php echo $no++; ?></td>
                                            <td><?php echo tgl_indo($row['tgl_surat']); ?></td>
                                            <td><?php echo htmlspecialchars($row['no_surat']); ?></td>
                                            <td><?php echo htmlspecialchars($row['perihal']); ?></td>
                                            <td><?php echo htmlspecialchars($row['penerima']); ?></td>
                                            <td>
                                                <div class="btn-group">
                                                    <?php if (in_array($row['jenis_surat'], ['Undangan', 'Pemberitahuan'])): ?>
                                                        <button type="button" class="btn btn-sm btn-info dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                                            <i class="fas fa-print"></i> Cetak
                                                        </button>
                                                        <div class="dropdown-menu">
                                                            <a class="dropdown-item" href="<?php echo htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8'); ?>print_surat_keluar.php?id=<?php echo $row['id']; ?>&mode=portrait" target="_blank">1 Halaman 1 Surat (Portrait)</a>
                                                            <a class="dropdown-item" href="<?php echo htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8'); ?>print_surat_keluar.php?id=<?php echo $row['id']; ?>&mode=landscape" target="_blank">1 Halaman 2 Surat (Landscape)</a>
                                                        </div>
                                                    <?php else: ?>
                                                        <a href="<?php echo htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8'); ?>print_surat_keluar.php?id=<?php echo $row['id']; ?>" target="_blank" class="btn btn-sm btn-info">
                                                            <i class="fas fa-eye"></i> Lihat
                                                        </a>
                                                    <?php endif; ?>
                                                    <button type="button" class="btn btn-sm btn-warning" data-toggle="modal" data-target="#editModal<?php echo $row['id']; ?>" title="Edit">
                                                        <i class="fas fa-edit"></i> Edit
                                                    </button>
                                                    <a href="javascript:void(0);" onclick="confirmDelete('surat_keluar.php?delete=<?php echo $row['id']; ?>')" class="btn btn-sm btn-danger">
                                                        <i class="fas fa-trash"></i> Hapus
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>

                                        <!-- Edit Modal -->
                                        <div class="modal fade" id="editModal<?php echo $row['id']; ?>" role="dialog">
                                            <div class="modal-dialog" role="document">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h4 class="modal-title">Edit <?php echo $row['jenis_surat']; ?></h4>
                                                    </div>
                                                    <form method="POST" enctype="multipart/form-data">
                                                        <div class="modal-body">
                                                            <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                                                            <input type="hidden" name="id" value="<?php echo $row['id']; ?>">
                                                            <input type="hidden" name="jenis_surat" value="<?php echo $row['jenis_surat']; ?>">
                                                            
                                                            <!-- Common Fields -->
                                                            <label>Tanggal Surat</label>
                                                            <div class="form-group">
                                                                <div class="form-line">
                                                                    <input type="date" class="form-control" name="tgl_surat" value="<?php echo $row['tgl_surat']; ?>" required>
                                                                </div>
                                                            </div>
                                                            <?php if ($row['jenis_surat'] != 'Keterangan Pindah'): ?>
                                                                <label><?php echo ($row['jenis_surat'] == 'Tugas') ? 'Nama Kegiatan' : 'Perihal'; ?></label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="perihal" class="form-control no-resize" required><?php echo htmlspecialchars($row['perihal']); ?></textarea>
                                                                    </div>
                                                                </div>
                                                            <?php endif; ?>
                                                            <label>
                                                                <?php 
                                                                if ($row['jenis_surat'] == 'Tugas') echo 'Ditugaskan Kepada';
                                                                elseif ($row['jenis_surat'] == 'Keterangan Pindah') echo 'Nama Siswa / Penerima';
                                                                else echo 'Penerima';
                                                                ?>
                                                            </label>
                                                            <div class="form-group">
                                                                <div class="form-line">
                                                                    <?php if ($row['jenis_surat'] == 'Tugas'): ?>
                                                                        <?php
                                                                        // Handle multiple selection for Edit
                                                                        $selected_penerima = [];
                                                                        if (strpos($row['penerima'], ';') !== false) {
                                                                            $parts = explode(';', $row['penerima']);
                                                                            $selected_penerima = array_map('trim', $parts);
                                                                        } else {
                                                                            // Legacy Comma Handling
                                                                            
                                                                            // 1. Fuzzy Match: Check if Master Name exists in the Saved String
                                                                            foreach($guru_data as $g_nama) {
                                                                                if (strpos($row['penerima'], $g_nama) !== false) {
                                                                                    $selected_penerima[] = $g_nama;
                                                                                }
                                                                            }
                                                                            
                                                                            // 2. Prefix Match: Split Saved String by comma and check if parts match start of Master Name
                                                                            $parts = explode(',', $row['penerima']);
                                                                            $parts = array_map('trim', $parts);
                                                                            
                                                                            foreach ($parts as $part) {
                                                                                if (empty($part)) continue;
                                                                                foreach ($guru_data as $g_nama) {
                                                                                    // Check if Master Name starts with the Part (Case insensitive)
                                                                                    if (stripos($g_nama, $part) === 0) {
                                                                                        $selected_penerima[] = $g_nama;
                                                                                    }
                                                                                }
                                                                            }
                                                                            
                                                                            // Remove duplicates
                                                                            $selected_penerima = array_unique($selected_penerima);
                                                                        }
                                        ?>
                                        <div style="max-height: 200px; overflow-y: auto; border: 1px solid #ddd; padding: 10px;">
                                            <?php foreach($guru_data as $index => $g_nama): ?>
                                                <div class="demo-checkbox">
                                                    <input type="checkbox" id="md_checkbox_<?php echo $row['id']; ?>_<?php echo $index; ?>" name="penerima[]" value="<?php echo htmlspecialchars($g_nama); ?>" class="filled-in chk-col-blue" <?php echo (in_array($g_nama, $selected_penerima)) ? 'checked' : ''; ?> />
                                                    <label for="md_checkbox_<?php echo $row['id']; ?>_<?php echo $index; ?>"><?php echo htmlspecialchars($g_nama); ?></label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                                                    <?php else: ?>
                                                                        <input type="text" class="form-control" name="penerima" value="<?php echo htmlspecialchars($row['penerima']); ?>" required>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </div>

                                                            <!-- Type Specific Fields -->
                                                            <?php if ($row['jenis_surat'] == 'Undangan'): ?>
                                                                <label>Hari/Tanggal Acara</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="date" class="form-control" name="acara_hari_tanggal" value="<?php echo $row['acara_hari_tanggal']; ?>">
                                                                    </div>
                                                                </div>
                                                                <label>Waktu Acara</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="time" class="form-control" name="acara_waktu" value="<?php echo $row['acara_waktu']; ?>">
                                                                    </div>
                                                                </div>
                                                                <label>Tempat Acara</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="acara_tempat" value="<?php echo htmlspecialchars($row['acara_tempat']); ?>">
                                                                    </div>
                                                                </div>
                                                                <label>Keperluan</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="keperluan" class="form-control no-resize"><?php echo htmlspecialchars($row['keperluan']); ?></textarea>
                                                                    </div>
                                                                </div>
                                                                <label>Keterangan</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="keterangan" class="form-control ckeditor"><?php echo $row['keterangan']; ?></textarea>
                                                                    </div>
                                                                </div>
                                                                <label>Lampiran (PDF)</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="file" class="form-control" name="lampiran_pdf" accept="application/pdf">
                                                                    </div>
                                                                    <?php $lampiran_current = !empty($row['lampiran']) ? $row['lampiran'] : (!empty($row['file']) ? $row['file'] : ''); ?>
                                                                    <?php if (!empty($lampiran_current) && file_exists('uploads/lampiran/' . $lampiran_current)): ?>
                                                                        <small class="text-muted d-block mt-2">
                                                                            Lampiran saat ini:
                                                                            <a href="lampiran_preview.php?file=<?php echo rawurlencode($lampiran_current); ?>" target="_blank"><?php echo htmlspecialchars($lampiran_current); ?></a>
                                                                        </small>
                                                                    <?php endif; ?>
                                                                </div>

                                                            <?php elseif ($row['jenis_surat'] == 'Pemberitahuan'): ?>
                                                                <label>Pembuka Surat</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="pembuka_surat" class="form-control no-resize" rows="4"><?php echo htmlspecialchars($row['pembuka_surat']); ?></textarea>
                                                                    </div>
                                                                </div>
                                                                <label>Isi Surat</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="isi_surat" class="form-control ckeditor"><?php echo !empty($row['isi_surat']) ? $row['isi_surat'] : $row['keterangan']; ?></textarea>
                                                                    </div>
                                                                </div>
                                                                <label>Penutup Surat</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="penutup_surat" class="form-control no-resize" rows="4"><?php echo htmlspecialchars($row['penutup_surat']); ?></textarea>
                                                                    </div>
                                                                </div>
                                                                <label>Lampiran (PDF)</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="file" class="form-control" name="lampiran_pdf" accept="application/pdf">
                                                                    </div>
                                                                    <?php $lampiran_current = !empty($row['lampiran']) ? $row['lampiran'] : (!empty($row['file']) ? $row['file'] : ''); ?>
                                                                    <?php if (!empty($lampiran_current) && file_exists('uploads/lampiran/' . $lampiran_current)): ?>
                                                                        <small class="text-muted d-block mt-2">
                                                                            Lampiran saat ini:
                                                                            <a href="lampiran_preview.php?file=<?php echo rawurlencode($lampiran_current); ?>" target="_blank"><?php echo htmlspecialchars($lampiran_current); ?></a>
                                                                        </small>
                                                                    <?php endif; ?>
                                                                </div>

                                                            <?php elseif ($row['jenis_surat'] == 'Tugas'): ?>
                                                                <label>Lokasi Kegiatan</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="acara_tempat" value="<?php echo htmlspecialchars($row['acara_tempat']); ?>">
                                                                    </div>
                                                                </div>
                                                                <label>Waktu Kegiatan</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="acara_waktu" value="<?php echo htmlspecialchars($row['acara_waktu']); ?>">
                                                                    </div>
                                                                </div>
                                                                
                                                                <label>Durasi Kegiatan</label>
                                                                <div class="form-group">
                                                                    <?php 
                                                                    $is_single = (strpos($row['acara_hari_tanggal'], ' s.d ') === false);
                                                                    ?>
                                                                    <input name="durasi_kegiatan" type="radio" id="radio_1_<?php echo $row['id']; ?>" value="1" <?php echo $is_single ? 'checked' : ''; ?> class="with-gap radio-col-blue durasi-radio" data-id="<?php echo $row['id']; ?>" />
                                                                    <label for="radio_1_<?php echo $row['id']; ?>">1 Hari</label>
                                                                    <input name="durasi_kegiatan" type="radio" id="radio_2_<?php echo $row['id']; ?>" value="more" <?php echo !$is_single ? 'checked' : ''; ?> class="with-gap radio-col-blue durasi-radio" data-id="<?php echo $row['id']; ?>" />
                                                                    <label for="radio_2_<?php echo $row['id']; ?>">Lebih dari 1 Hari</label>
                                                                </div>

                                                                <div id="date_single_<?php echo $row['id']; ?>" style="<?php echo $is_single ? '' : 'display:none;'; ?>">
                                                                    <label>Tanggal Kegiatan</label>
                                                                    <div class="form-group">
                                                                        <div class="form-line">
                                                                            <input type="date" class="form-control" name="tgl_kegiatan_single" value="<?php echo $is_single ? $row['acara_hari_tanggal'] : ''; ?>">
                                                                        </div>
                                                                    </div>
                                                                </div>

                                                                <div id="date_range_<?php echo $row['id']; ?>" style="<?php echo !$is_single ? '' : 'display:none;'; ?>">
                                                                    <?php
                                                                    $start_date = '';
                                                                    $end_date = '';
                                                                    if (!$is_single) {
                                                                        $dates = explode(' s.d ', $row['acara_hari_tanggal']);
                                                                        $start_date = isset($dates[0]) ? $dates[0] : '';
                                                                        $end_date = isset($dates[1]) ? $dates[1] : '';
                                                                    }
                                                                    ?>
                                                                    <div class="row clearfix">
                                                                        <div class="col-sm-6">
                                                                            <label>Mulai Tanggal</label>
                                                                            <div class="form-group">
                                                                                <div class="form-line">
                                                                                    <input type="date" class="form-control" name="tgl_kegiatan_start" value="<?php echo $start_date; ?>">
                                                                                </div>
                                                                            </div>
                                                                        </div>
                                                                        <div class="col-sm-6">
                                                                            <label>Sampai Tanggal</label>
                                                                            <div class="form-group">
                                                                                <div class="form-line">
                                                                                    <input type="date" class="form-control" name="tgl_kegiatan_end" value="<?php echo $end_date; ?>">
                                                                                </div>
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                </div>

                                                            <?php elseif ($row['jenis_surat'] == 'Keterangan Pindah'): ?>
                                                                <div class="row clearfix">
                                                                    <div class="col-sm-6">
                                                                        <label>NIS / NISN</label>
                                                                        <div class="form-group">
                                                                            <div class="form-line">
                                                                                <input type="text" class="form-control" name="nis_siswa" value="<?php echo htmlspecialchars($row['nis_siswa']); ?>">
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                    <div class="col-sm-6">
                                                                        <label>Jenis Kelamin</label>
                                                                        <div class="form-group">
                                                                            <input name="jenis_kelamin_siswa" type="radio" id="radio_jk_1_<?php echo $row['id']; ?>" value="Laki-Laki" class="with-gap radio-col-blue" <?php echo ($row['jenis_kelamin_siswa'] == 'Laki-Laki') ? 'checked' : ''; ?> />
                                                                            <label for="radio_jk_1_<?php echo $row['id']; ?>">Laki-Laki</label>
                                                                            <input name="jenis_kelamin_siswa" type="radio" id="radio_jk_2_<?php echo $row['id']; ?>" value="Perempuan" class="with-gap radio-col-blue" <?php echo ($row['jenis_kelamin_siswa'] == 'Perempuan') ? 'checked' : ''; ?> />
                                                                            <label for="radio_jk_2_<?php echo $row['id']; ?>">Perempuan</label>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                                <div class="row clearfix">
                                                                    <div class="col-sm-6">
                                                                        <label>Tempat Lahir</label>
                                                                        <div class="form-group">
                                                                            <div class="form-line">
                                                                                <input type="text" class="form-control" name="tempat_lahir_siswa" value="<?php echo htmlspecialchars($row['tempat_lahir_siswa']); ?>">
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                    <div class="col-sm-6">
                                                                        <label>Tanggal Lahir</label>
                                                                        <div class="form-group">
                                                                            <div class="form-line">
                                                                                <input type="date" class="form-control" name="tgl_lahir_siswa" value="<?php echo $row['tgl_lahir_siswa']; ?>">
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                                <label>Kelas</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="kelas_siswa" value="<?php echo htmlspecialchars($row['kelas_siswa']); ?>">
                                                                    </div>
                                                                </div>
                                                                
                                                                <h5 class="m-t-20">Data Orang Tua / Wali</h5>
                                                                <label>Nama Orang Tua / Wali</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="nama_wali" value="<?php echo htmlspecialchars($row['nama_wali']); ?>">
                                                                    </div>
                                                                </div>
                                                                <label>Pekerjaan</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="pekerjaan_wali" value="<?php echo htmlspecialchars($row['pekerjaan_wali']); ?>">
                                                                    </div>
                                                                </div>
                                                                <label>Alamat</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <textarea name="alamat_wali" class="form-control no-resize" rows="2"><?php echo htmlspecialchars($row['alamat_wali']); ?></textarea>
                                                                    </div>
                                                                </div>
                                                                
                                                                <h5 class="m-t-20">Tujuan Pindah</h5>
                                                                <label>Pindah ke Sekolah (SD/MI)</label>
                                                                <div class="form-group">
                                                                    <div class="form-line">
                                                                        <input type="text" class="form-control" name="tujuan_pindah" value="<?php echo htmlspecialchars($row['tujuan_pindah']); ?>">
                                                                    </div>
                                                                </div>
                                                            <?php endif; ?>

                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="submit" name="edit" class="btn btn-primary">SIMPAN</button>
                                                            <button type="button" class="btn btn-danger" data-dismiss="modal">TUTUP</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
</div>

<!-- Modal Surat Undangan -->
<div class="modal fade" id="modalUndangan" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title">Buat Surat Undangan</h4>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                    <input type="hidden" name="jenis_surat" value="Undangan">
                    <label>Tanggal Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="date" class="form-control" name="tgl_surat" required>
                        </div>
                    </div>
                    <label>Perihal</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="perihal" class="form-control no-resize" required></textarea>
                        </div>
                    </div>
                    <label>Penerima</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="penerima" required>
                        </div>
                    </div>
                    <label>Hari/Tanggal Acara</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="date" class="form-control" name="acara_hari_tanggal">
                        </div>
                    </div>
                    <label>Waktu Acara</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="time" class="form-control" name="acara_waktu">
                        </div>
                    </div>
                    <label>Tempat Acara</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="acara_tempat">
                        </div>
                    </div>
                    <label>Keperluan</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="keperluan" class="form-control no-resize"></textarea>
                        </div>
                    </div>
                    <label>Keterangan</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="keterangan" class="form-control ckeditor"></textarea>
                        </div>
                    </div>
                    <label>Lampiran (PDF)</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="file" class="form-control" name="lampiran_pdf" accept="application/pdf">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="add" class="btn btn-success"><i class="fas fa-save"></i> SIMPAN</button>
                    <button type="button" class="btn btn-danger" data-dismiss="modal"><i class="fas fa-times"></i> TUTUP</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Surat Pemberitahuan -->
<div class="modal fade" id="modalPemberitahuan" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title">Buat Surat Pemberitahuan</h4>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                    <input type="hidden" name="jenis_surat" value="Pemberitahuan">
                    <label>Tanggal Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="date" class="form-control" name="tgl_surat" required>
                        </div>
                    </div>
                    <label>Perihal</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="perihal" class="form-control no-resize" required></textarea>
                        </div>
                    </div>
                    <label>Penerima</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="penerima" required>
                        </div>
                    </div>
                    <label>Pembuka Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="pembuka_surat" class="form-control no-resize" rows="4">Assalamu'alaikum Wr. Wb.

Dengan ini kami memberitahukan bahwa:</textarea>
                        </div>
                    </div>
                    <label>Isi Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="isi_surat" class="form-control ckeditor"></textarea>
                        </div>
                    </div>
                    <label>Penutup Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="penutup_surat" class="form-control no-resize" rows="4">Demikian pemberitahuan ini kami sampaikan. Atas perhatian dan kerjasamanya kami ucapkan terima kasih.

Wassalamu'alaikum Wr. Wb.</textarea>
                        </div>
                    </div>
                    <label>Lampiran (PDF)</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="file" class="form-control" name="lampiran_pdf" accept="application/pdf">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="add" class="btn btn-success"><i class="fas fa-save"></i> SIMPAN</button>
                    <button type="button" class="btn btn-danger" data-dismiss="modal"><i class="fas fa-times"></i> TUTUP</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Surat Tugas -->
<div class="modal fade" id="modalTugas" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title">Buat Surat Tugas</h4>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                    <input type="hidden" name="jenis_surat" value="Tugas">
                    <label>Tanggal Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="date" class="form-control" name="tgl_surat" required>
                        </div>
                    </div>
                    
                    <label>Nama Kegiatan</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="nama_kegiatan" class="form-control no-resize" required placeholder="Contoh: Mengikuti Kegiatan Workshop..."></textarea>
                        </div>
                    </div>
                    
                    <label>Ditugaskan Kepada</label>
                    <div class="form-group">
                        <div class="form-line">
                            <div style="max-height: 200px; overflow-y: auto; border: 1px solid #ddd; padding: 10px;">
                                <?php
                                foreach($guru_data as $index => $g_nama) {
                                    echo '<div class="demo-checkbox">
                                            <input type="checkbox" id="add_checkbox_'.$index.'" name="penerima[]" value="'.htmlspecialchars($g_nama).'" class="filled-in chk-col-blue" />
                                            <label for="add_checkbox_'.$index.'">'.htmlspecialchars($g_nama).'</label>
                                          </div>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>
                    
                    <label>Lokasi Kegiatan</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="lokasi_kegiatan" required>
                        </div>
                    </div>

                    <label>Waktu Kegiatan</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="waktu_kegiatan" placeholder="Contoh: 08.00 WIB - Selesai" required>
                        </div>
                    </div>

                    <label>Durasi Kegiatan</label>
                    <div class="form-group">
                        <input name="durasi_kegiatan" type="radio" id="radio_1" value="1" checked class="with-gap radio-col-blue" />
                        <label for="radio_1">1 Hari</label>
                        <input name="durasi_kegiatan" type="radio" id="radio_2" value="more" class="with-gap radio-col-blue" />
                        <label for="radio_2">Lebih dari 1 Hari</label>
                    </div>

                    <div id="date_single">
                        <label>Tanggal Kegiatan</label>
                        <div class="form-group">
                            <div class="form-line">
                                <input type="date" class="form-control" name="tgl_kegiatan_single">
                            </div>
                        </div>
                    </div>

                    <div id="date_range" style="display: none;">
                        <div class="row clearfix">
                            <div class="col-sm-6">
                                <label>Mulai Tanggal</label>
                                <div class="form-group">
                                    <div class="form-line">
                                        <input type="date" class="form-control" name="tgl_kegiatan_start">
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <label>Sampai Tanggal</label>
                                <div class="form-group">
                                    <div class="form-line">
                                        <input type="date" class="form-control" name="tgl_kegiatan_end">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
                <div class="modal-footer">
                    <button type="submit" name="add" class="btn btn-success"><i class="fas fa-save"></i> SIMPAN</button>
                    <button type="button" class="btn btn-danger" data-dismiss="modal"><i class="fas fa-times"></i> TUTUP</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Surat Pindah -->
<div class="modal fade" id="modalPindah" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title">Buat Surat Keterangan Pindah</h4>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                    <input type="hidden" name="jenis_surat" value="Keterangan Pindah">
                    <label>Tanggal Surat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="date" class="form-control" name="tgl_surat" required>
                        </div>
                    </div>
                    <!-- Perihal dihilangkan untuk Surat Pindah (Default di PHP) -->
                    <label>Nama Siswa</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="penerima" required>
                        </div>
                    </div>
                    <div class="row clearfix">
                        <div class="col-sm-6">
                            <label>NIS / NISN</label>
                            <div class="form-group">
                                <div class="form-line">
                                    <input type="text" class="form-control" name="nis_siswa">
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6">
                            <label>Jenis Kelamin</label>
                            <div class="form-group">
                                <input name="jenis_kelamin_siswa" type="radio" id="radio_jk_1" value="Laki-Laki" class="with-gap radio-col-blue" />
                                <label for="radio_jk_1">Laki-Laki</label>
                                <input name="jenis_kelamin_siswa" type="radio" id="radio_jk_2" value="Perempuan" class="with-gap radio-col-blue" />
                                <label for="radio_jk_2">Perempuan</label>
                            </div>
                        </div>
                    </div>
                    <div class="row clearfix">
                        <div class="col-sm-6">
                            <label>Tempat Lahir</label>
                            <div class="form-group">
                                <div class="form-line">
                                    <input type="text" class="form-control" name="tempat_lahir_siswa">
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6">
                            <label>Tanggal Lahir</label>
                            <div class="form-group">
                                <div class="form-line">
                                    <input type="date" class="form-control" name="tgl_lahir_siswa">
                                </div>
                            </div>
                        </div>
                    </div>
                    <label>Kelas</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="kelas_siswa" placeholder="Contoh: II (Dua)">
                        </div>
                    </div>
                    
                    <h5 class="m-t-20">Data Orang Tua / Wali</h5>
                    <label>Nama Orang Tua / Wali</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="nama_wali">
                        </div>
                    </div>
                    <label>Pekerjaan</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="pekerjaan_wali">
                        </div>
                    </div>
                    <label>Alamat</label>
                    <div class="form-group">
                        <div class="form-line">
                            <textarea name="alamat_wali" class="form-control no-resize" rows="2"></textarea>
                        </div>
                    </div>
                    
                    <h5 class="m-t-20">Tujuan Pindah</h5>
                    <label>Pindah ke Sekolah (SD/MI)</label>
                    <div class="form-group">
                        <div class="form-line">
                            <input type="text" class="form-control" name="tujuan_pindah">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="add" class="btn btn-success"><i class="fas fa-save"></i> SIMPAN</button>
                    <button type="button" class="btn btn-danger" data-dismiss="modal"><i class="fas fa-times"></i> TUTUP</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include 'template/footer.php'; ?>
<script src="https://cdn.ckeditor.com/4.22.1/standard/ckeditor.js"></script>
<script>
    // Disable CKEditor Security Notification (Quick Fix)
    // Peringatan ini muncul karena versi LTS berbayar tersedia.
    // Untuk penggunaan internal dengan akses terbatas, risiko dapat diterima.
    window.CKEDITOR_BASEPATH = 'https://cdn.ckeditor.com/4.22.1/standard/';
</script>
<style>
    /* Sembunyikan notifikasi banner CKEditor secara paksa */
    .cke_notification_warning { display: none !important; }
</style>
<script>
    // Config CKEditor to ignore version check
    CKEDITOR.config.versionCheck = false;

    function ensureCkeditorId(textarea) {
        if (textarea.id) return textarea.id;
        var $ta = $(textarea);
        var modalId = $ta.closest('.modal').attr('id') || 'page';
        var name = $ta.attr('name') || 'field';
        var index = $ta.closest('.modal').find('textarea[name="' + name + '"]').index(textarea);
        textarea.id = 'cke_' + modalId + '_' + name + '_' + index;
        return textarea.id;
    }

    function initCkeditor(context) {
        $(context).find('textarea.ckeditor').each(function () {
            if (!$(this).is(':visible')) return;
            var id = ensureCkeditorId(this);
            if (CKEDITOR.instances[id]) return;
            CKEDITOR.replace(id);
        });
    }

    $(function () {
        initCkeditor(document);
    });

    // Fix CKEditor in Bootstrap Modal (Support BS3 and BS4)
    $.fn.modal.Constructor.prototype.enforceFocus = function() {
        // Disabled to allow CKEditor dialogs to work
    };
    
    // For Bootstrap 4 support
    if ($.fn.modal.Constructor.prototype._enforceFocus) {
        $.fn.modal.Constructor.prototype._enforceFocus = function() {
            // Disabled to allow CKEditor dialogs to work
        };
    }

    // Toggle Date Logic for Surat Tugas (Add Modal)
    $('#modalTugas input[name="durasi_kegiatan"]').on('change', function() {
        if ($(this).val() == '1') {
            $('#date_single').show();
            $('#date_range').hide();
            $('#modalTugas input[name="tgl_kegiatan_single"]').prop('required', true);
            $('#modalTugas input[name="tgl_kegiatan_start"]').prop('required', false);
            $('#modalTugas input[name="tgl_kegiatan_end"]').prop('required', false);
        } else {
            $('#date_single').hide();
            $('#date_range').show();
            $('#modalTugas input[name="tgl_kegiatan_single"]').prop('required', false);
            $('#modalTugas input[name="tgl_kegiatan_start"]').prop('required', true);
            $('#modalTugas input[name="tgl_kegiatan_end"]').prop('required', true);
        }
    });
    // Initialize required state
    $('#modalTugas input[name="tgl_kegiatan_single"]').prop('required', true);

    // Dynamic Date Logic for Edit Modals
    $(document).on('change', '.durasi-radio', function() {
        var id = $(this).data('id');
        var val = $(this).val();
        if (val == '1') {
            $('#date_single_' + id).show();
            $('#date_range_' + id).hide();
            $('#date_single_' + id + ' input').prop('required', true);
            $('#date_range_' + id + ' input').prop('required', false);
        } else {
            $('#date_single_' + id).hide();
            $('#date_range_' + id).show();
            $('#date_single_' + id + ' input').prop('required', false);
            $('#date_range_' + id + ' input').prop('required', true);
        }
    });

    // Fix: Re-initialize/Refresh Selectpicker on Modal Show to ensure it renders correctly and value is linked
    $('.modal').on('shown.bs.modal', function () {
        // Destroy first to ensure clean state, then re-initialize
        // $(this).find('select.selectpicker').selectpicker('destroy'); 
        // Note: Destroy might remove the button, so just refresh is usually safer if already initialized
        $(this).find('select.selectpicker').selectpicker('refresh');
        initCkeditor(this);
    });

    (function () {
        var form = document.getElementById('filterSuratKeluar');
        if (!form) return;
        var timer = null;
        var submit = function () {
            if (form.dataset.submitting) return;
            form.dataset.submitting = '1';
            form.submit();
        };
        form.addEventListener('change', function (e) {
            if (!e.target || !e.target.name) return;
            clearTimeout(timer);
            timer = setTimeout(submit, 150);
        });
        form.addEventListener('keyup', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                submit();
            }
        });
    })();

    // Validasi form sebelum submit
     $('form').on('submit', function() {
         var jenis = $(this).find('input[name="jenis_surat"]').val();
         if (jenis == 'Tugas') {
             // Cek apakah ada checkbox yang dicentang
             var checked = $(this).find('input[name="penerima[]"]:checked').length;
             if (checked === 0) {
                 alert('Mohon pilih setidaknya satu penerima tugas!');
                 return false; // Prevent submit
             }
         }
     });
</script>
