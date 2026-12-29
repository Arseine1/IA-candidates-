<?php
// Exécute une file d'envoi en arrière-plan (lancé en processus détaché par Envoi::lancerEnvoi()).
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/lib/stockage.php';
require_once __DIR__ . '/../app/lib/config.php';
require_once __DIR__ . '/../app/services/AccesCandidats.php';
require_once __DIR__ . '/../app/services/Extraction.php';
require_once __DIR__ . '/../app/services/ImagePdf.php';
require_once __DIR__ . '/../app/services/Cliniques.php';
require_once __DIR__ . '/../app/services/Candidats.php';
require_once __DIR__ . '/../app/services/LettrePdf.php';
require_once __DIR__ . '/../app/services/Envoi.php';

$fichierJob = $argv[1] ?? null;
if (!$fichierJob || !file_exists($fichierJob)) exit(1);
$job = json_decode(file_get_contents($fichierJob), true);
@unlink($fichierJob);
executerFileEnvoi($job);
