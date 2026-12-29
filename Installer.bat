@echo off
chcp 65001 >nul
title Candidatures IA - Installation
cd /d "%~dp0"

echo ============================================
echo  Installation de Candidatures IA
echo ============================================
echo.

set "OLLAMA_EXE=%LOCALAPPDATA%\Programs\Ollama\ollama.exe"
if not exist "%OLLAMA_EXE%" (
  where ollama >nul 2>nul
  if errorlevel 1 (
    echo Ollama (l'intelligence artificielle qui redige les lettres) n'est pas installe.
    echo.
    echo Un onglet va s'ouvrir dans votre navigateur : telechargez et installez Ollama pour Windows,
    echo puis relancez ce fichier (Installer.bat) une fois l'installation terminee.
    echo.
    start "" https://ollama.com/download/windows
    pause
    exit /b 0
  )
  set "OLLAMA_EXE=ollama"
)

echo Ollama est installe. Telechargement du modele d'IA (llama3.1:8b, plusieurs Go,
echo cela peut prendre longtemps selon la connexion Internet)...
echo.
"%OLLAMA_EXE%" pull llama3.1:8b
if errorlevel 1 (
  echo.
  echo Le telechargement du modele a echoue. Verifiez la connexion Internet et relancez ce fichier.
  pause
  exit /b 1
)

echo.
echo ============================================
echo  Installation terminee !
echo  Vous pouvez maintenant utiliser Demarrer.bat pour lancer l'application.
echo ============================================
pause
