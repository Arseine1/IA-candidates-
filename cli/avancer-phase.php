<?php
// Exécute une phase (rédaction puis envoi) en arrière-plan (lancé en processus détaché par Phases::*).
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/lib/stockage.php';
require_once __DIR__ . '/../app/lib/config.php';
require_once __DIR__ . '/../app/services/AccesCandidats.php';
require_once __DIR__ . '/../app/services/Extraction.php';
require_once __DIR__ . '/../app/services/ImagePdf.php';
require_once __DIR__ . '/../app/services/Cliniques.php';
require_once __DIR__ . '/../app/services/Candidats.php';
require_once __DIR__ . '/../app/services/Ia.php';
require_once __DIR__ . '/../app/services/LettrePdf.php';
require_once __DIR__ . '/../app/services/Envoi.php';
require_once __DIR__ . '/../app/services/Phases.php';

$phaseId = $argv[1] ?? null;
$etape = $argv[2] ?? 'redaction';
if (!$phaseId) exit(1);
executerPhase($phaseId, $etape);
