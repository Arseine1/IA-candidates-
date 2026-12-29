<?php
// Script de routage pour le serveur de développement intégré (php -S) : sert les fichiers
// statiques existants directement, sinon passe par index.php (comme le ferait .htaccess sous Apache).
$chemin = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$fichier = __DIR__ . $chemin;
if ($chemin !== '/' && file_exists($fichier) && !is_dir($fichier)) {
    return false; // le serveur intégré sert le fichier lui-même
}
require __DIR__ . '/index.php';
