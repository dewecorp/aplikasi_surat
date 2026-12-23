# Script Commit & Push SIMS
# File .zip, .sql, .bat tidak ikut commit/push (juga ada di .gitignore)

$repoUrl = "https://github.com/dewecorp/aplikasi_surat.git"
$branch = "main"

Write-Host "=== Memulai Proses Commit & Push ===" -ForegroundColor Cyan

# 1. Cek & Inisialisasi Git
if (-not (Test-Path ".git")) {
    Write-Host "Inisialisasi repository Git..."
    git init
    git branch -M $branch
}

# 2. Konfigurasi Remote
$currentRemote = git remote get-url origin 2>$null
if ($LASTEXITCODE -ne 0) {
    Write-Host "Menambahkan remote origin..."
    git remote add origin $repoUrl
} elseif ($currentRemote -ne $repoUrl) {
    Write-Host "Mengupdate remote origin..."
    git remote set-url origin $repoUrl
}

# 3. Git Add & Commit
Write-Host "Menambahkan file ke staging..."
git add .
git reset HEAD -- "*.zip" "*.sql" 2>$null | Out-Null
git rm --cached --ignore-unmatch "*.bat" 2>$null | Out-Null

$customMsg = Read-Host "Masukkan pesan commit (kosongkan untuk default timestamp)"
$timestamp = Get-Date -Format "yyyy-MM-dd HH:mm:ss"

if ([string]::IsNullOrWhiteSpace($customMsg)) {
    $message = "Update: $timestamp"
} else {
    $message = "$customMsg ($timestamp)"
}

Write-Host "Melakukan commit: $message"
git commit -m "$message"

# 4. Git Push
Write-Host "Mengirim ke GitHub ($repoUrl)..."
git push -u origin $branch

Write-Host "=== Selesai! ===" -ForegroundColor Green
