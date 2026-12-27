param(
    [string]$BackupFile = "backups\source_backup.zip"
)

$ErrorActionPreference = "Stop"

$root = (Get-Location).ProviderPath
if ([System.IO.Path]::IsPathRooted($BackupFile)) {
    $backupPath = $BackupFile
} else {
    $backupPath = Join-Path $root $BackupFile
}

$backupDir = Split-Path -Parent $backupPath
if (-not (Test-Path -LiteralPath $backupDir)) {
    New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
}

if (Test-Path -LiteralPath $backupPath) {
    Remove-Item -LiteralPath $backupPath -Force
}

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

# Direktori yang tidak ikut dibackup.
# vendor SENGAJA disertakan karena ZIP ini dipakai sebagai bahan upload
# hosting untuk client (supaya dependensi PHP tidak hilang saat instalasi).
# node_modules: build-time saja (aset sudah ter-build), cache/sessions/tmp/
# temp/backups/.git: runtime, sesi, atau arsip lama.
$excludePattern = '(?i)(^|[\\/])(\.git|backups|node_modules|sessions|cache|tmp|temp)([\\/]|$)'

# Ekstensi yang datanya sudah terkompresi / binary. Menyimpannya mentah jauh
# lebih cepat daripada men-DEFLATE ulang dan ukurannya nyaris tidak berubah.
$storeExt = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::OrdinalIgnoreCase)
@(
    '.jpg', '.jpeg', '.jpe', '.png', '.gif', '.webp', '.bmp', '.ico', '.tif', '.tiff',
    '.zip', '.gz', '.tgz', '.rar', '.7z', '.bz2', '.xz', '.tarball',
    '.mp3', '.mp4', '.m4a', '.m4v', '.mov', '.avi', '.mkv', '.webm', '.ogg', '.ogv', '.wav', '.flac',
    '.woff', '.woff2', '.ttf', '.otf', '.eot',
    '.pdf', '.docx', '.xlsx', '.pptx', '.doc', '.xls', '.ppt',
    '.jar', '.apk', '.dll', '.exe', '.so'
) | ForEach-Object { [void]$storeExt.Add($_) }

# File besar (>4 MB) disimpan mentah: kompresi umumnya lambat & untungnya kecil.
$largeThreshold = 4MB
$fastLevel = [System.IO.Compression.CompressionLevel]::Fastest
$storeLevel = [System.IO.Compression.CompressionLevel]::NoCompression

$zip = [System.IO.Compression.ZipFile]::Open($backupPath, [System.IO.Compression.ZipArchiveMode]::Create)
$fileCount = 0
$storedCount = 0

try {
    $rootPrefix = $root.TrimEnd('\', '/')
    Get-ChildItem -LiteralPath $root -Force -Recurse -File | ForEach-Object {
        $relativePath = $_.FullName.Substring($rootPrefix.Length).TrimStart('\', '/')

        if ($relativePath -match $excludePattern) {
            return
        }

        $entryName = $relativePath -replace '\\', '/'
        $ext = [System.IO.Path]::GetExtension($_.Name)
        $useStore = ($storeExt.Contains($ext)) -or ($_.Length -ge $largeThreshold)
        $level = if ($useStore) { $storeLevel } else { $fastLevel }

        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
            $zip,
            $_.FullName,
            $entryName,
            $level
        ) | Out-Null
        $script:fileCount++
        if ($useStore) { $script:storedCount++ }
    }
} finally {
    $zip.Dispose()
}

if ($fileCount -eq 0) {
    throw "No files were added to the backup."
}

$backup = Get-Item -LiteralPath $backupPath
if ($backup.Length -le 0) {
    throw "Backup file is empty."
}

Write-Host "Backup created: $($backup.FullName) ($($backup.Length) bytes, $fileCount files, $storedCount stored without recompression)"
