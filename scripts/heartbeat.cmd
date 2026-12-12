@echo off
"D:\laragon\bin\php\php-8.4.27-Win32-vs17-x64\php.exe" "%~dp0heartbeat.php" >> "%~dp0..\cache\heartbeat.log" 2>&1
