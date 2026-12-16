@echo off
chcp 65001 >nul
cd /d "%~dp0"
where node >nul 2>nul || (
  echo.
  echo  Node.js nao foi encontrado neste PC.
  echo  Instale em https://nodejs.org e tente de novo.
  echo.
  pause
  exit /b
)
start "Servidor VencerDigital" cmd /k node servidor.mjs
timeout /t 1 >nul
start "" http://localhost:4600
exit /b
