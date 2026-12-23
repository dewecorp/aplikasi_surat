<?php
require_once 'session_init.php';
include 'config.php';

// Format nomor surat keputusan dari Pengaturan
$format_nomor_sk = sims_get_format_nomor($conn, 'format_nomor_sk', sims_default_format_nomor('sk', $conn));
// Sinkronkan SK lama jika fungsi tersedia di config terbaru.
if (function_exists('sims_sync_all_nomor_surat')) {
    sims_sync_all_nomor_surat($conn, 'surat_keputusan', $format_nomor_sk);
}

// Migration: Check and add created_at column if not exists
$q_check_col = @mysqli_query($conn, "SHOW COLUMNS FROM surat_keputusan LIKE 'created_at'");
if ($q_check_col && mysqli_num_rows($q_check_col) === 0) {
    @mysqli_query($conn, "ALTER TABLE surat_keputusan ADD COLUMN created_at datetime DEFAULT CURRENT_TIMESTAMP");
    // Populate existing created_at with tgl_surat for historical data
    @mysqli_query($conn, "UPDATE surat_keputusan SET created_at = CAST(tgl_surat AS datetime) WHERE created_at IS NULL OR created_at = '0000-00-00 00:00:00'");
} else {
    // If it exists but is timestamp (which often auto-updates), convert to datetime for stability
    $col_info = mysqli_fetch_assoc($q_check_col);
    if (stripos($col_info['Type'], 'timestamp') !== false) {
        @mysqli_query($conn, "ALTER TABLE surat_keputusan MODIFY COLUMN created_at datetime DEFAULT CURRENT_TIMESTAMP");
    }
}

// Sync Logic: Run only if requested to avoid heavy load on every page view
if (isset($_GET['sync_all'])) {
    $q_all = mysqli_query($conn, "SELECT id, tgl_surat, no_surat FROM surat_keputusan");
    while ($r_all = mysqli_fetch_assoc($q_all)) {
        $id_all = $r_all['id'];
        $tgl_all = $r_all['tgl_surat'];
        $old_no_all = $r_all['no_surat'];
        
        $tahun_all = date('Y', strtotime($tgl_all));
        $romawi_all = to_romawi(date('n', strtotime($tgl_all)));
        
        $seq_all = sims_extract_nomor_surat($old_no_all, $format_nomor_sk, $tgl_all);
        if ($seq_all > 0) {
            $new_no_all = sims_render_nomor_surat($format_nomor_sk, $seq_all, $tgl_all);
            if ($new_no_all !== $old_no_all) {
                mysqli_query($conn, "UPDATE surat_keputusan SET no_surat = '" . mysqli_real_escape_string($conn, $new_no_all) . "' WHERE id = '" . mysqli_real_escape_string($conn, $id_all) . "'");
            }
        }
    }
    header("Location: surat_keputusan.php?synced=true");
    exit();
}

if (isset($_POST['add'])) {
    $nama_sk = mysqli_real_escape_string($conn, $_POST['nama_sk']);
    $tentang = mysqli_real_escape_string($conn, $_POST['tentang']);
    $menimbang = mysqli_real_escape_string($conn, $_POST['menimbang']);
    $mengingat = mysqli_real_escape_string($conn, $_POST['mengingat']);
    $memperhatikan = mysqli_real_escape_string($conn, $_POST['memperhatikan']);
    $menetapkan = !empty($_POST['menetapkan']) ? json_encode($_POST['menetapkan']) : NULL;
    $lampiran = mysqli_real_escape_string($conn, $_POST['lampiran']);
    
    // Get raw date for calculations
    $raw_tgl_surat = !empty($_POST['tgl_surat']) ? $_POST['tgl_surat'] : date('Y-m-d');
    $tgl_surat = mysqli_real_escape_string($conn, $raw_tgl_surat);
    
    $tahun = date('Y', strtotime($raw_tgl_surat));
    $bulan_num = date('n', strtotime($raw_tgl_surat));
    $romawi = to_romawi($bulan_num);

    // Handle file upload (optional)
    $file_lampiran_name = '';
    if (isset($_FILES['file_lampiran']) && $_FILES['file_lampiran']['error'] == 0) {
        $file_ext = pathinfo($_FILES['file_lampiran']['name'], PATHINFO_EXTENSION);
        if (strtolower($file_ext) === 'pdf') {
            $file_lampiran_name = 'Lampiran_SK_' . $nama_sk . '_' . $tahun . '.pdf';
            move_uploaded_file($_FILES['file_lampiran']['tmp_name'], 'uploads/' . $file_lampiran_name);
        }
    }

    $next_no = sims_next_nomor_surat($conn, 'surat_keputusan', $format_nomor_sk, $raw_tgl_surat);
    $no_surat = sims_render_nomor_surat($format_nomor_sk, $next_no, $raw_tgl_surat);

    $query = "INSERT INTO surat_keputusan (tgl_surat, no_surat, tentang, menimbang, mengingat, memperhatikan, menetapkan, lampiran, nama_sk, file_lampiran) VALUES ('$tgl_surat', '$no_surat', '$tentang', '$menimbang', '$mengingat', '$memperhatikan', '$menetapkan', '$lampiran', '$nama_sk', '$file_lampiran_name')";
    if (mysqli_query($conn, $query)) {
        log_activity($_SESSION['user_id'], 'create', 'Menambahkan surat keputusan no: ' . $no_surat);
        $_SESSION['success'] = "Data berhasil ditambahkan";
        header("Location: surat_keputusan.php");
        exit();
    } else {
        $_SESSION['error'] = "Gagal menambahkan data: " . mysqli_error($conn);
    }
}

if (isset($_POST['edit'])) {
    $id = mysqli_real_escape_string($conn, $_POST['id']);
    $nama_sk = mysqli_real_escape_string($conn, $_POST['nama_sk']);
    $tentang = mysqli_real_escape_string($conn, $_POST['tentang']);
    $menimbang = mysqli_real_escape_string($conn, $_POST['menimbang']);
    $mengingat = mysqli_real_escape_string($conn, $_POST['mengingat']);
    $memperhatikan = mysqli_real_escape_string($conn, $_POST['memperhatikan']);
    $menetapkan = !empty($_POST['menetapkan']) ? json_encode($_POST['menetapkan']) : NULL;
    $lampiran = mysqli_real_escape_string($conn, $_POST['lampiran']);
    
    // Get raw date for calculations
    $raw_tgl_surat = !empty($_POST['tgl_surat']) ? $_POST['tgl_surat'] : date('Y-m-d');
    $tgl_surat = mysqli_real_escape_string($conn, $raw_tgl_surat);
    
    $new_tahun = date('Y', strtotime($raw_tgl_surat));
    $new_bulan_romawi = to_romawi(date('n', strtotime($raw_tgl_surat)));

    // Update no_surat agar sesuai dengan tgl_surat yang baru (Bulan Romawi & Tahun)
    $q_current = mysqli_query($conn, "SELECT no_surat FROM surat_keputusan WHERE id='$id'");
    $d_current = mysqli_fetch_assoc($q_current);
    $old_no = $d_current['no_surat'];
    $seq = sims_extract_nomor_surat($old_no, $format_nomor_sk, $raw_tgl_surat);
    if ($seq <= 0) {
        $old_parts = explode('/', $old_no);
        $seq = (int)($old_parts[0] ?? 0);
    }
    $new_no_surat = sims_render_nomor_surat($format_nomor_sk, $seq, $raw_tgl_surat);

    // Handle file upload (only if new file is uploaded)
    $file_lampiran_update = '';
    if (isset($_FILES['file_lampiran']) && $_FILES['file_lampiran']['error'] == 0) {
        $file_ext = pathinfo($_FILES['file_lampiran']['name'], PATHINFO_EXTENSION);
        if (strtolower($file_ext) === 'pdf') {
            $file_lampiran_name = 'Lampiran_SK_' . $nama_sk . '_' . $new_tahun . '.pdf';
            if (move_uploaded_file($_FILES['file_lampiran']['tmp_name'], 'uploads/' . $file_lampiran_name)) {
                $file_lampiran_update = ", file_lampiran='$file_lampiran_name'";
            }
        }
    }

    $no_surat_esc = mysqli_real_escape_string($conn, $new_no_surat);
    $query = "UPDATE surat_keputusan SET no_surat='$no_surat_esc', tgl_surat='$tgl_surat', tentang='$tentang', menimbang='$menimbang', mengingat='$mengingat', memperhatikan='$memperhatikan', menetapkan='$menetapkan', lampiran='$lampiran', nama_sk='$nama_sk' $file_lampiran_update WHERE id='$id'";
    if (mysqli_query($conn, $query)) {
        // Ambil no_surat untuk log
        $q_log = mysqli_query($conn, "SELECT no_surat FROM surat_keputusan WHERE id='$id'");
        $d_log = mysqli_fetch_assoc($q_log);
        log_activity($_SESSION['user_id'], 'update', 'Mengubah surat keputusan no: ' . $d_log['no_surat']);

        $_SESSION['success'] = "Data berhasil diperbarui";
        header("Location: surat_keputusan.php");
        exit();
    } else {
        $_SESSION['error'] = "Gagal memperbarui data: " . mysqli_error($conn);
    }
}

if (isset($_GET['delete'])) {
    $id = mysqli_real_escape_string($conn, $_GET['delete']);
    
    // Ambil no_surat untuk log
    $q_del = mysqli_query($conn, "SELECT no_surat FROM surat_keputusan WHERE id='$id'");
    $d_del = mysqli_fetch_assoc($q_del);
    $no_surat_del = $d_del['no_surat'];

    $query = "DELETE FROM surat_keputusan WHERE id='$id'";
    if (mysqli_query($conn, $query)) {
        log_activity($_SESSION['user_id'], 'delete', 'Menghapus surat keputusan no: ' . $no_surat_del);
        $_SESSION['success'] = "Data berhasil dihapus";
        header("Location: surat_keputusan.php");
        exit();
    } else {
        $_SESSION['error'] = "Gagal menghapus data: " . mysqli_error($conn);
    }
}

if (isset($_POST['copy'])) {
    $copy_id = mysqli_real_escape_string($conn, $_POST['copy_id']);
    $nama_sk = mysqli_real_escape_string($conn, $_POST['nama_sk']);
    $raw_tgl_surat = !empty($_POST['tgl_surat']) ? $_POST['tgl_surat'] : date('Y-m-d');
    $tgl_surat = mysqli_real_escape_string($conn, $raw_tgl_surat);

    // Generate nomor surat - reset per year
    $tahun = date('Y', strtotime($raw_tgl_surat));
    $bulan_num = date('n', strtotime($raw_tgl_surat));
    $romawi = to_romawi($bulan_num);

    // Handle file upload (optional)
    $file_lampiran_name = '';
    if (isset($_FILES['file_lampiran']) && $_FILES['file_lampiran']['error'] == 0) {
        $file_ext = pathinfo($_FILES['file_lampiran']['name'], PATHINFO_EXTENSION);
        if (strtolower($file_ext) === 'pdf') {
            $file_lampiran_name = 'Lampiran_SK_' . $nama_sk . '_' . $tahun . '.pdf';
            move_uploaded_file($_FILES['file_lampiran']['tmp_name'], 'uploads/' . $file_lampiran_name);
        }
    }
    
    // Count total SK this year and get the latest one
    $q_count = mysqli_query($conn, "SELECT COUNT(*) as total FROM surat_keputusan WHERE YEAR(tgl_surat) = '$tahun'");
    $count_row = mysqli_fetch_assoc($q_count);
    $total_sk = $count_row['total'] ?? 0;
    
    // Get the latest SK number for that specific year to determine next number
    $q_last_no = mysqli_query($conn, "SELECT no_surat FROM surat_keputusan WHERE YEAR(tgl_surat) = '$tahun' ORDER BY CAST(SUBSTRING_INDEX(no_surat, '/', 1) AS UNSIGNED) DESC LIMIT 1");
    
    if ($q_last_no && mysqli_num_rows($q_last_no) > 0) {
        $last_no_row = mysqli_fetch_assoc($q_last_no);
        $seq_copy = sims_extract_nomor_surat($last_no_row['no_surat'], $format_nomor_sk, $raw_tgl_surat);
        if ($seq_copy > 0) {
            $next_no_copy = $seq_copy + 1;
        } else {
            $old_parts_copy = explode('/', $last_no_row['no_surat']);
            $next_no_copy = (int)($old_parts_copy[0] ?? 0) + 1;
        }
    } else {
        $next_no_copy = 1;
    }
    $no_surat = sims_render_nomor_surat($format_nomor_sk, $next_no_copy, $raw_tgl_surat);

    $query = "INSERT INTO surat_keputusan (tgl_surat, no_surat, tentang, menimbang, mengingat, memperhatikan, menetapkan, lampiran, nama_sk, file_lampiran) SELECT '$tgl_surat', '$no_surat', tentang, menimbang, mengingat, memperhatikan, menetapkan, lampiran, '$nama_sk', '$file_lampiran_name' FROM surat_keputusan WHERE id='$copy_id'";
    if (mysqli_query($conn, $query)) {
        log_activity($_SESSION['user_id'], 'create', 'Menyalin surat keputusan ke no: ' . $no_surat);
        $_SESSION['success'] = "Data berhasil dicopy";
        header("Location: surat_keputusan.php");
        exit();
    } else {
        $_SESSION['error'] = "Gagal menyalin data: " . mysqli_error($conn);
    }
}

// Ambil data surat keputusan - sorted by creation date DESC, then by ID DESC for same creation times
$tahun_filter = isset($_GET['tahun']) && $_GET['tahun'] != '' ? "WHERE YEAR(tgl_surat) = '" . mysqli_real_escape_string($conn, $_GET['tahun']) . "'" : "";
$query = mysqli_query($conn, "SELECT * FROM surat_keputusan $tahun_filter ORDER BY created_at DESC, id DESC");

include 'template/header.php';
?>
<style>
    /* Toolbar + DataTables: rapi di ponsel */
    .sk-surat-keputusan .sk-toolbar-row {
        gap: 0.75rem;
    }
    .sk-surat-keputusan .sk-toolbar-filter-wrap {
        display: flex;
        justify-content: center;
        align-items: center;
    }
    @media (max-width: 767.98px) {
        .sk-surat-keputusan .sk-toolbar-col-btn,
        .sk-surat-keputusan .sk-toolbar-filter-wrap {
            width: 100%;
            max-width: 100%;
        }
        .sk-surat-keputusan .sk-toolbar-row .sk-btn-add {
            width: 100%;
        }
        .sk-surat-keputusan .sk-toolbar-row .sk-filter-year {
            width: 100%;
            max-width: none;
        }
        .sk-surat-keputusan .dataTables_wrapper .row:first-child > [class^="col-"] {
            flex: 0 0 100%;
            max-width: 100%;
        }
        .sk-surat-keputusan .dataTables_wrapper .dataTables_length,
        .sk-surat-keputusan .dataTables_wrapper .dataTables_filter {
            text-align: left !important;
            margin-bottom: 0.5rem;
        }
        .sk-surat-keputusan .dataTables_wrapper .dataTables_filter label {
            display: flex;
            flex-direction: column;
            align-items: stretch;
            width: 100%;
            margin-bottom: 0;
        }
        .sk-surat-keputusan .dataTables_wrapper .dataTables_filter input {
            width: 100% !important;
            margin-left: 0 !important;
            margin-top: 0.25rem;
        }
        .sk-surat-keputusan .dataTables_wrapper .dataTables_length select {
            margin-left: 0.35rem;
        }
    }
    @media (min-width: 768px) {
        .sk-surat-keputusan .sk-toolbar-row {
            flex-direction: row !important;
            justify-content: space-between !important;
            align-items: center !important;
        }
        .sk-surat-keputusan .sk-toolbar-filter-wrap {
            justify-content: flex-end;
        }
        .sk-surat-keputusan .sk-toolbar-row .sk-filter-year {
            width: auto;
            min-width: 10rem;
            max-width: 14rem;
        }
        /* Desktop: area konten memakai lebar sisa; kolom Aksi tidak remuk */
        .sk-surat-keputusan .table-responsive {
            overflow-x: auto;
        }
        .sk-surat-keputusan table.sk-table-sk {
            width: 100% !important;
            table-layout: auto;
        }
        .sk-surat-keputusan table.sk-table-sk th:last-child,
        .sk-surat-keputusan table.sk-table-sk td:last-child {
            white-space: nowrap;
            vertical-align: middle;
        }
        .sk-surat-keputusan table.sk-table-sk td:last-child .btn {
            white-space: nowrap;
        }
        .sk-surat-keputusan .dataTables_wrapper {
            width: 100%;
        }
    }
</style>

<div class="container-fluid sk-surat-keputusan px-2 px-sm-3 px-lg-5">
    <div class="block-header">
        <h2>Surat Keputusan</h2>
    </div>

    <?php if (isset($_GET['synced'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            Semua nomor surat telah disinkronkan dengan tanggalnya.
            <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
    <?php endif; ?>

    <div class="row clearfix">
        <div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
            <div class="card">
                <div class="header">
                    <div class="d-flex flex-column flex-md-row align-items-center justify-content-md-between w-100 sk-toolbar-row mx-0">
                        <div class="mb-2 mb-md-0 text-center text-md-left sk-toolbar-col-btn">
                            <button type="button" class="btn btn-primary sk-btn-add d-md-inline-block" data-toggle="modal" data-target="#addModal">
                                <i class="fas fa-plus"></i> Tambah Surat Keputusan
                            </button>
                        </div>
                        <div class="text-center text-md-right sk-toolbar-filter-wrap">
                            <select id="filterTahun" class="form-control sk-filter-year d-inline-block" onchange="filterByTahun()">
                                <option value="">Semua Tahun</option>
                                <?php
                                // Get available years
                                $q_tahun = mysqli_query($conn, "SELECT DISTINCT YEAR(tgl_surat) as tahun FROM surat_keputusan ORDER BY tahun DESC");
                                while ($row_tahun = mysqli_fetch_assoc($q_tahun)) {
                                    $tahun = $row_tahun['tahun'];
                                    $selected = (isset($_GET['tahun']) && $_GET['tahun'] == $tahun) ? 'selected' : '';
                                    echo "<option value='$tahun' $selected>$tahun</option>";
                                }
                                ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-hover js-basic-example dataTable sk-table-sk">
                            <thead>
                                <tr>
                                    <th data-orderable="false">No</th>
                                    <th>Tanggal Pembuatan</th>
                                    <th>Tanggal Surat</th>
                                    <th>Nomor Surat</th>
                                    <th>Nama SK</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $no = 1;
                                while ($row = mysqli_fetch_assoc($query)) :
                                ?>
                                    <tr>
                                        <td><?php echo $no++; ?></td>
                                        <td><?php echo tgl_indo(date('Y-m-d', strtotime($row['created_at']))); ?></td>
                                        <td><?php echo tgl_indo($row['tgl_surat']); ?></td>
                                        <td><?php echo $row['no_surat']; ?></td>
                                        <td><?php echo $row['nama_sk'] ?? '-'; ?></td>
                                        <td style="white-space: nowrap;">
                                            <div class="btn-group">
                                                <a href="print_surat_keputusan.php?id=<?php echo $row['id']; ?>" target="_blank" class="btn btn-sm btn-success">Cetak</a>
                                                <button type="button" class="btn btn-sm btn-info copy-btn" data-id="<?php echo $row['id']; ?>"><i class="fas fa-copy"></i> Copy</button>
                                                <button type="button" class="btn btn-sm btn-warning edit-btn" data-id="<?php echo $row['id']; ?>">Edit</button>
                                                <a href="javascript:void(0);" class="btn btn-sm btn-danger" onclick="confirmDelete('surat_keputusan.php?delete=<?php echo $row['id']; ?>')">Hapus</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Add Modal -->
<div class="modal fade" id="addModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Tambah Surat Keputusan</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <form action="" method="POST" enctype="multipart/form-data">
                    <div class="form-group">
                        <label for="tgl_surat">Tanggal Surat</label>
                        <input type="date" id="tgl_surat" name="tgl_surat" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="nama_sk">Nama SK (untuk filename)</label>
                        <input type="text" id="nama_sk" name="nama_sk" class="form-control" placeholder="Contoh: Penetapan_KKTP_2025" required>
                        <small class="text-muted">Akan menjadi: SK_Penetapan_KKTP_2025_2026.pdf</small>
                    </div>
                    <div class="form-group">
                        <label for="tentang">SK Tentang</label>
                        <textarea id="tentang" name="tentang" class="form-control ckeditor"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="menimbang">Menimbang</label>
                        <textarea id="menimbang" name="menimbang" class="form-control ckeditor"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="mengingat">Mengingat</label>
                        <textarea id="mengingat" name="mengingat" class="form-control ckeditor"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="memperhatikan">Memperhatikan</label>
                        <textarea id="memperhatikan" name="memperhatikan" class="form-control ckeditor"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Menetapkan</label>
                        <div id="menetapkan-fields">
                            <div class="input-group mb-2">
                                <textarea name="menetapkan[]" class="form-control" placeholder="Pertama" rows="3"></textarea>
                                <div class="input-group-append">
                                    <button type="button" class="btn btn-danger remove-field">Hapus</button>
                                </div>
                            </div>
                        </div>
                        <button type="button" id="add-menetapkan-field" class="btn btn-sm btn-info">Tambah Field</button>
                    </div>
                    <div class="form-group">
                        <label for="lampiran">Lampiran</label>
                        <textarea id="lampiran" name="lampiran" class="form-control ckeditor"></textarea>
                        <small class="text-muted">Ketik konten lampiran di editor</small>
                    </div>
                    
                    <div class="form-group">
                        <label for="file_lampiran">Upload File Lampiran (PDF) - Opsional</label>
                        <input type="file" id="file_lampiran" name="file_lampiran" class="form-control-file" accept=".pdf">
                        <small class="text-muted">Upload file PDF jika sudah ada file jadi (lewati jika ingin ketik di editor)</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                        <button type="submit" name="add" class="btn btn-primary">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Copy Modal -->
<div class="modal fade" id="copyModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Copy Surat Keputusan</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <form action="" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="copy_id" id="copy_id">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i> Copy SK ini dengan tahun berbeda. Semua konten akan disalin otomatis.
                    </div>
                    <div class="form-group">
                        <label for="copy_nama_sk">Nama SK (untuk filename)</label>
                        <input type="text" id="copy_nama_sk" name="nama_sk" class="form-control" placeholder="Contoh: Penetapan_KKTP_2027" required>
                        <small class="form-text text-muted">Gunakan nama yang berbeda dari SK asli</small>
                    </div>
                    <div class="form-group">
                        <label>Tanggal Surat</label>
                        <input type="date" name="tgl_surat" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        <small class="form-text text-muted">Tanggal akan menentukan nomor surat & tahun</small>
                    </div>
                    <div class="form-group">
                        <label>File Lampiran (Optional)</label>
                        <input type="file" name="file_lampiran" class="form-control" accept=".pdf">
                        <small class="form-text text-muted">Upload file baru atau kosongkan untuk menggunakan file yang sama</small>
                    </div>
                    <hr>
                    <h6>Content yang akan di-copy:</h6>
                    <ul>
                        <li>SK Tentang ✓</li>
                        <li>Menimbang ✓</li>
                        <li>Mengingat ✓</li>
                        <li>Memperhatikan ✓</li>
                        <li>Menetapkan ✓</li>
                        <li>Lampiran Text ✓</li>
                    </ul>
                    <button type="submit" name="copy" class="btn btn-primary mt-3"><i class="fas fa-copy"></i> Copy SK</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div class="modal fade" id="editModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Edit Surat Keputusan</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <form action="" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="id" id="edit_id">
                    <div class="form-group">
                        <label for="edit_tgl_surat">Tanggal Surat</label>
                        <input type="date" id="edit_tgl_surat" name="tgl_surat" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_nama_sk">Nama SK (untuk filename)</label>
                        <input type="text" id="edit_nama_sk" name="nama_sk" class="form-control" placeholder="Contoh: Penetapan_KKTP_2025" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_tentang">SK Tentang</label>
                        <textarea id="edit_tentang" name="tentang" class="form-control ckeditor-edit"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="edit_menimbang">Menimbang</label>
                        <textarea id="edit_menimbang" name="menimbang" class="form-control ckeditor-edit"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="edit_mengingat">Mengingat</label>
                        <textarea id="edit_mengingat" name="mengingat" class="form-control ckeditor-edit"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="edit_memperhatikan">Memperhatikan</label>
                        <textarea id="edit_memperhatikan" name="memperhatikan" class="form-control ckeditor-edit"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Menetapkan</label>
                        <div id="edit-menetapkan-fields">
                            <!-- Fields will be populated by JS -->
                        </div>
                        <button type="button" id="edit-add-menetapkan-field" class="btn btn-sm btn-info">Tambah Field</button>
                    </div>
                    <div class="form-group">
                        <label for="edit_lampiran">Lampiran</label>
                        <textarea id="edit_lampiran" name="lampiran" class="form-control ckeditor-edit"></textarea>
                    </div>
                    
                    <div class="form-group">
                        <label for="edit_file_lampiran">Upload File Lampiran (PDF) - Opsional</label>
                        <input type="file" id="edit_file_lampiran" name="file_lampiran" class="form-control-file" accept=".pdf">
                        <small class="text-muted" id="edit_file_current">Biarkan kosong jika tidak ingin mengganti file.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                        <button type="submit" name="edit" class="btn btn-primary">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Gunakan CKEditor 4 Full Build -->
<script src="https://cdn.ckeditor.com/4.16.2/full/ckeditor.js"></script>
<script>
    // Konfigurasi Global CKEditor
    if (typeof CKEDITOR !== 'undefined') {
        CKEDITOR.config.versionCheck = false;
        CKEDITOR.config.removePlugins = 'exportpdf';
    }

    // Tunggu sampai DOM benar-benar siap
    document.addEventListener("DOMContentLoaded", function() {
        // Karena jQuery dimuat di footer, kita cek keberadaannya
        var checkJQuery = setInterval(function() {
            if (typeof jQuery !== 'undefined') {
                clearInterval(checkJQuery);
                initPage();
            }
        }, 100);

        function initPage() {
            var $ = jQuery;

            // Handle Copy button click
            $('.copy-btn').on('click', function() {
                var id = $(this).data('id');
                $('#copy_id').val(id);
                $('#copyModal').modal('show');
            });

            // Handle Edit button click
            $('.edit-btn').on('click', function() {
                var id = $(this).data('id');
                $.ajax({
                    url: 'get_sk_data.php',
                    type: 'GET',
                    data: { id: id },
                    dataType: 'json',
                    success: function(data) {
                        $('#editModal').data('sk-data', data);
                        $('#editModal').modal('show');
                    },
                    error: function(xhr, status, error) {
                        swal("Gagal!", "Terjadi kesalahan saat mengambil data.", "error");
                    }
                });
            });

            // Inisialisasi CKEditor untuk form tambah
            $('.ckeditor').each(function() {
                var editorId = $(this).attr('id');
                if (editorId && !CKEDITOR.instances[editorId]) {
                    CKEDITOR.replace(editorId);
                }
            });

            // Add Menetapkan Field Logic
            function createMenetapkanField(containerId, value = '', index = null) {
                var container = document.getElementById(containerId);
                if (!container) return;
                if (index === null) index = container.children.length;
                var placeholders = ['Pertama', 'Kedua', 'Ketiga', 'Keempat', 'Kelima'];
                var placeholder = placeholders[index] || 'Berikutnya';
                
                var newField = document.createElement('div');
                newField.className = 'input-group mb-2';
                newField.innerHTML = `
                    <textarea name="menetapkan[]" class="form-control" placeholder="${placeholder}" rows="3">${value}</textarea>
                    <div class="input-group-append">
                        <button type="button" class="btn btn-danger remove-field">Hapus</button>
                    </div>
                `;
                container.appendChild(newField);
            }

            $('#add-menetapkan-field').on('click', function() { createMenetapkanField('menetapkan-fields'); });
            $('#edit-add-menetapkan-field').on('click', function() { createMenetapkanField('edit-menetapkan-fields'); });
            $(document).on('click', '.remove-field', function() { $(this).closest('.input-group').remove(); });

            $('form').on('submit', function() {
                for (var instanceName in CKEDITOR.instances) {
                    if (CKEDITOR.instances.hasOwnProperty(instanceName)) {
                        CKEDITOR.instances[instanceName].updateElement();
                    }
                }
            });

            $('#editModal').on('hidden.bs.modal', function () {
                ['edit_tentang', 'edit_menimbang', 'edit_mengingat', 'edit_memperhatikan', 'edit_lampiran'].forEach(function(editorId) {
                    if (CKEDITOR.instances[editorId]) {
                        CKEDITOR.instances[editorId].destroy(true);
                    }
                });
            });

            $('#editModal').on('shown.bs.modal', function () {
                var data = $(this).data('sk-data');
                if (!data) return;

                $('#edit_id').val(data.id);
                $('#edit_tgl_surat').val(data.tgl_surat || '');
                $('#edit_nama_sk').val(data.nama_sk || '');
                
                if (data.file_lampiran) {
                    $('#edit_file_current').text('File saat ini: ' + data.file_lampiran);
                } else {
                    $('#edit_file_current').text('Biarkan kosong jika tidak ingin mengganti file.');
                }
                
                $('#edit_tentang').val(data.tentang || '');
                $('#edit_menimbang').val(data.menimbang || '');
                $('#edit_mengingat').val(data.mengingat || '');
                $('#edit_memperhatikan').val(data.memperhatikan || '');
                $('#edit_lampiran').val(data.lampiran || '');
                
                $('#edit-menetapkan-fields').empty();
                if (data.menetapkan) {
                    try {
                        var menetapkan = JSON.parse(data.menetapkan);
                        if (Array.isArray(menetapkan)) {
                            menetapkan.forEach(function(val, idx) {
                                createMenetapkanField('edit-menetapkan-fields', val, idx);
                            });
                        } else { createMenetapkanField('edit-menetapkan-fields', '', 0); }
                    } catch (e) { createMenetapkanField('edit-menetapkan-fields', '', 0); }
                } else { createMenetapkanField('edit-menetapkan-fields', '', 0); }

                function replaceEditorWithDelay(editorId, data, delay) {
                    setTimeout(function() {
                        if (CKEDITOR.instances[editorId]) {
                            CKEDITOR.instances[editorId].destroy(true);
                        }
                        var editor = CKEDITOR.replace(editorId);
                        editor.on('instanceReady', function() {
                            this.setData(data);
                        });
                    }, delay);
                }
                
                replaceEditorWithDelay('edit_tentang', data.tentang || '', 0);
                replaceEditorWithDelay('edit_menimbang', data.menimbang || '', 50);
                replaceEditorWithDelay('edit_mengingat', data.mengingat || '', 100);
                replaceEditorWithDelay('edit_memperhatikan', data.memperhatikan || '', 150);
                replaceEditorWithDelay('edit_lampiran', data.lampiran || '', 200);
            });

            // DataTable init
            if ($.fn.DataTable.isDataTable('.js-basic-example')) {
                $('.js-basic-example').DataTable().destroy();
            }
            
            $('.js-basic-example').DataTable({
                ordering: false,
                columnDefs: [
                    { orderable: false, targets: [0, 5] }
                ]
            });
            
            var urlParams = new URLSearchParams(window.location.search);
            if (urlParams.has('tahun')) {
                $('#filterTahun').val(urlParams.get('tahun'));
            }
        }
    });

    function filterByTahun() {
        var tahun = document.getElementById('filterTahun').value;
        var currentUrl = window.location.href.split('?')[0];
        if (tahun) {
            window.location.href = currentUrl + '?tahun=' + tahun;
        } else {
            window.location.href = currentUrl;
        }
    }
</script>

<?php include 'template/footer.php'; ?>