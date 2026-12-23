<?php
// Helper sekali pakai: perbaiki permission file/folder assets agar bisa diakses web server.
// Hapus file ini setelah berhasil.
$token = 'sims-perms-2026';
if (!isset($_GET['token']) || $_GET['token'] !== $token) {
    http_response_code(403);
    exit("Forbidden\n");
}

header('Content-Type: text/plain; charset=utf-8');
$root = __DIR__ . '/assets';
echo "Root: " . __DIR__ . "\n";
echo "Assets: {$root}\n";

if (!is_dir($root)) {
    exit("Folder assets tidak ditemukan.\n");
}

$dirs = 0;
$files = 0;
$errors = 0;

$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($it as $path => $info) {
    $mode = $info->isDir() ? 0755 : 0644;
    if (!@chmod($path, $mode)) {
        $errors++;
    }
    if ($info->isDir()) {
        $dirs++;
    } else {
        $files++;
    }
}
@chmod($root, 0755);

$target = $root . '/vendor/fontawesome-free/css/all.min.css';
echo "Dirs: {$dirs}, Files: {$files}, Errors: {$errors}\n";
echo "Target: " . (is_file($target) ? "OK" : "MISSING") . "\n";
echo "Perm target: " . (is_file($target) ? substr(sprintf('%o', fileperms($target)), -4) : '-') . "\n";
echo "Perm css dir: " . (is_dir(dirname($target)) ? substr(sprintf('%o', fileperms(dirname($target))), -4) : '-') . "\n";

if (is_file($target)) {
    @unlink(__FILE__);
    echo "Script ini sudah dihapus.\n";
}
