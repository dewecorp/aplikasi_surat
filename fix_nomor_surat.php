<?php
include 'config.php';

// Ambil singkatan sekolah dari pengaturan (jangan hardcode)
$abbrev = sims_get_singkatan($conn);
if ($abbrev === null || $abbrev === '') {
    $fmt = sims_get_format_nomor($conn, 'format_nomor_surat', null);
    if (is_string($fmt) && preg_match('#^\{nomor\}/([^/]+)/#', $fmt, $m)) {
        $abbrev = trim($m[1]);
    }
}
if ($abbrev === null || $abbrev === '') {
    $abbrev = '';
}

// Update semua nomor surat yang berformat SP ke format singkatan sekolah
$query = "UPDATE surat_keputusan SET no_surat = REPLACE(no_surat, '/MI.SP/', '/" . $abbrev . "/') WHERE no_surat LIKE '%/MI.SP/%'";

if (mysqli_query($conn, $query)) {
    $affected = mysqli_affected_rows($conn);
    echo "<h3>Berhasil memperbarui nomor surat!</h3>";
    echo "<p>Jumlah data yang diperbarui: <strong>" . $affected . "</strong></p>";
    echo "<p><a href='surat_keputusan.php'>Kembali ke halaman Surat Keputusan</a></p>";
} else {
    echo "<h3>Gagal memperbarui nomor surat</h3>";
    echo "<p>Error: " . mysqli_error($conn) . "</p>";
}
?>
