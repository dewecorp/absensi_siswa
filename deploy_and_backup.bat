@echo off
setlocal enabledelayedexpansion

echo ==========================================
echo      DEPLOY AND BACKUP SCRIPT
echo      Target: https://github.com/dewecorp/absensi_siswa
echo ==========================================
echo.

:: 0. Cleanup Temporary Files
echo [Cleanup] Removing temporary debug/check/test/fix files...
del /q "debug*.php" 2>nul
del /q "check*.php" 2>nul
del /q "test*.php" 2>nul
del /q "fix*.php" 2>nul
del /q "kepala\debug*.php" 2>nul
del /q "kepala\check*.php" 2>nul
del /q "kepala\cek*.php" 2>nul
echo Done.
echo.

:: 0. Check Git Installation
where git >nul 2>nul
if %errorlevel% neq 0 (
    echo Error: Git is not installed or not in PATH.
    pause
    exit /b 1
)

:: 1. Initialize Git if needed
if not exist ".git" (
    echo [Init] Initializing Git repository...
    git init
)

:: Detect current branch (fallback to main when detached/unborn)
set "BRANCH="
for /f "delims=" %%B in ('git rev-parse --abbrev-ref HEAD 2^>nul') do set "BRANCH=%%B"
if not defined BRANCH set "BRANCH=main"
if /i "!BRANCH!"=="HEAD" set "BRANCH=main"
echo [Config] Active branch: !BRANCH!

:: 2. Configure Remote (As requested by user)
echo [Config] Configuring remote 'origin'...
git remote remove origin >nul 2>nul
git remote add origin https://github.com/dewecorp/absensi_siswa
if %errorlevel% neq 0 (
    echo Warning: Could not set remote. It might already exist correctly.
)

:: 3. Cleanup stale lock files
if exist ".git\index.lock" (
    echo [Cleanup] Found stale git lock file. Removing...
    del /f /q ".git\index.lock"
)

:: 4. Create ZIP Backup before commit/deploy
echo [Backup] Preparing backup...

:: Keep one latest backup only so the backups directory does not grow forever
set "BACKUP_DIR=backups"
if not exist "%BACKUP_DIR%" mkdir "%BACKUP_DIR%"
set "BACKUP_FILE=%BACKUP_DIR%\source_backup.zip"

if exist "%BACKUP_FILE%" (
    echo [Backup] Removing previous backup: %BACKUP_FILE%
    del /f /q "%BACKUP_FILE%"
)

echo [Backup] Creating ZIP (fast mode): %BACKUP_FILE%

:: Create backup using PowerShell/.NET so it works even when tar is unavailable on hosting/local Windows
powershell -NoProfile -ExecutionPolicy Bypass -File "scripts\create_backup.ps1" -BackupFile "%BACKUP_FILE%"

if errorlevel 1 (
    echo.
    echo Error: Backup failed. Commit and push cancelled.
    goto :error
)

if not exist "%BACKUP_FILE%" (
    echo.
    echo Error: Backup file was not created. Commit and push cancelled.
    goto :error
)

for %%A in ("%BACKUP_FILE%") do set "BACKUP_SIZE=%%~zA"
if "%BACKUP_SIZE%"=="0" (
    echo.
    echo Error: Backup file is empty. Commit and push cancelled.
    goto :error
)

echo.
echo [Success] Backup saved to: %BACKUP_FILE% (%BACKUP_SIZE% bytes)
echo.

:: 5. Add all changes
echo [Git] Adding changes...
git add .
if %errorlevel% neq 0 (
    echo Error: Failed to add changes.
    goto :error
)
echo.

:: Check status
echo Changes to be committed:
git status --short
echo.

:: Safety net: never commit database dumps or archives (they may contain secrets)
set "SENSITIVE_FILES="
for /f "delims=" %%F in ('git diff --cached --name-only ^| findstr /I /C:".sql" /C:".zip" /C:".rar" /C:".tar.gz" /C:"backups/updates"') do set "SENSITIVE_FILES=!SENSITIVE_FILES!%%F "
if defined SENSITIVE_FILES (
    echo.
    echo Error: Sensitive backup files are staged and would be pushed:
    echo   !SENSITIVE_FILES!
    echo Remove them from the index ^(git reset HEAD ^<file^>^) and add an ignore rule.
    echo Commit and push cancelled.
    goto :error
)

:: Check if there are changes to commit
git diff --cached --quiet
if %errorlevel% equ 0 (
    echo No changes to commit. Proceeding to sync...
    goto :sync_updates
)

:: 6. Commit changes
:get_message
echo.
set "commit_msg="
set /p "commit_msg=Enter commit message (Press Enter for 'Update'): "
if "!commit_msg!"=="" set "commit_msg=Update"

echo.
echo    Commit Message: "!commit_msg!"
echo.
set /p "confirm=Are you sure you want to commit with this message? (Y/N): "
if /i "!confirm!" neq "y" (
    echo.
    echo Cancelled. Please re-enter message.
    goto :get_message
)

echo [Git] Committing changes...
git commit -m "!commit_msg!"
if !errorlevel! neq 0 (
    echo Error: Commit failed.
    goto :error
)

:sync_updates
:: 7. Pull (Rebase) and Push
echo [Git] Pulling latest changes (rebase) from !BRANCH!...
call git pull --rebase origin !BRANCH!
if errorlevel 1 (
    echo Warning: Pull failed. You might need to resolve conflicts manually.
    set /p "continue=Continue anyway? (Y/N): "
    if /i "!continue!" neq "y" goto :error
)

echo Pushing to GitHub (Branch: !BRANCH!)...
call git push -u origin !BRANCH!
if errorlevel 1 (
    echo.
    echo ========================================================
    echo ERROR: PUSH FAILED
    echo ========================================================
    goto :error
)

echo.
echo [Git] Push successful.
echo.

echo.
echo ==========================================
echo      SUCCESS! DEPLOYED AND BACKED UP
echo ==========================================
pause
exit /b 0

:error
echo.
echo ==========================================
echo      OPERATION FAILED
echo ==========================================
pause
exit /b 1
