<?php
// Lance une synchronisation de l'espace documents (fichiers en ligne) en arrière-plan (processus détaché).
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/lib/stockage.php';
require_once __DIR__ . '/../app/lib/config.php';
require_once __DIR__ . '/../app/services/Candidats.php';
require_once __DIR__ . '/../app/services/Extraction.php';
require_once __DIR__ . '/../app/services/ImagePdf.php';
require_once __DIR__ . '/../app/services/AccesCandidats.php';
require_once __DIR__ . '/../app/services/Cliniques.php';
require_once __DIR__ . '/../app/services/Ia.php';
require_once __DIR__ . '/../app/services/LettrePdf.php';
require_once __DIR__ . '/../app/services/Envoi.php';
require_once __DIR__ . '/../app/services/Phases.php';
require_once __DIR__ . '/../app/services/Espace.php';

try { synchroniserEspace(); } catch (Throwable $e) { /* l'erreur est déjà dans l'état affiché */ }
