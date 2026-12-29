@echo off
chcp 65001 >nul
title Candidatures IA
cd /d "%~dp0"

set "OLLAMA_EXE=%LOCALAPPDATA%\Programs\Ollama\ollama.exe"
if not exist "%OLLAMA_EXE%" (
  where ollama >nul 2>nul
  if errorlevel 1 (
    echo Ollama n'est pas installe. Relancez l'installation.
    timeout /t 5
    exit /b 1
  )
  set "OLLAMA_EXE=ollama"
)

echo Démarrage d'Ollama (l'IA)...
start "Ollama" /min "%OLLAMA_EXE%" serve

echo Démarrage de la tâche de fond (phases, réponses, synchro Drive)...
start "Candidatures IA - tache de fond" "%~dp0php\php.exe" "%~dp0cli\boucle.php"

echo Démarrage du site...
start "Candidatures IA - serveur" "%~dp0php\php.exe" -S 127.0.0.1:8080 -t "%~dp0public" "%~dp0public\router.php"

timeout /t 2 /nobreak >nul
start "" http://127.0.0.1:8080/

echo.
echo Candidatures IA est lancé : http://127.0.0.1:8080/
echo Laissez les fenêtres "tâche de fond" et "serveur" ouvertes tant que vous utilisez l'application.
echo Cette fenêtre-ci peut être fermée sans problème.
echo.
timeout /t 5
