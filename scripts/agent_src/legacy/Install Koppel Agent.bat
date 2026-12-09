@echo off
rem ===========================================================================
rem  KOPPEL PC MONITOR - one-click installer
rem  I-double click ito. Hihingi ng admin (UAC), tapos bubukas ang setup wizard.
rem ===========================================================================
set "DIR=%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath powershell.exe -Verb RunAs -ArgumentList '-NoProfile','-ExecutionPolicy','Bypass','-WindowStyle','Hidden','-File','%DIR%Setup-KoppelAgent.ps1'"
