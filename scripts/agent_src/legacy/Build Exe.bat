@echo off
rem ===========================================================================
rem  Gawing .exe ang Koppel PC Monitor setup. Patakbuhin SA WINDOWS (may internet
rem  sa unang beses para sa ps2exe). Output: KoppelPCMonitor-Setup.exe
rem ===========================================================================
set "DIR=%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "%DIR%Build-Exe.ps1"
echo.
pause
