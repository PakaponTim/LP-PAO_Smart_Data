@echo off
chcp 65001 >nul
title LP-PAO Smart Data - One-Click Auto-Deploy to Production
powershell -ExecutionPolicy Bypass -File "%~dp0scripts\deploy_to_prod_ssh.ps1"
echo.
pause
