<?php
// Rédige en arrière-plan, une par une, les lettres mises en file d'attente depuis « Gérer les candidats »
// (lancé en processus détaché par ajouterFileRedaction). Un seul exemplaire tourne à la fois (verrou).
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

set_time_limit(0);
$verrou = fopen($config['dossierData'] . '/file-redaction.lock', 'c');
if (!$verrou || !flock($verrou, LOCK_EX | LOCK_NB)) exit(0); // déjà en marche

$attente = 0;
while (count($file = lireFileRedaction())) {
    // Pas deux rédactions en même temps (les phases ne rédigent plus) : on laisse passer une rédaction lancée
    // depuis la fiche d'un candidat (au plus 30 min d'attente pour celle-ci, au cas où elle serait bloquée).
    if (progressionIA()['actif'] && $attente < 1800) { sleep(10); $attente += 10; continue; }
    $attente = 0;
    $id = $file[0];
    try {
        $c = trouverCandidat($id);
        if ($c && !count($c['manquants']) && !in_array($c['situation'], ['gele', 'archive'], true)) redigerEtEnregistrerLettre($c);
    } catch (Throwable $e) { /* erreur affichée dans le bandeau de l'IA ; on passe au suivant */ }
    retirerFileRedaction($id);
}
