@echo off
chcp 65001 >nul
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "D:\LP-PAO_Smart_Data\stop_all_3_services.ps1"
