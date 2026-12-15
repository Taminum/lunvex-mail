@echo off
setlocal
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0lunvex-mail.ps1" %*
exit /b %ERRORLEVEL%
