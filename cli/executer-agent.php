<?php
// Traite les demandes faites à l'assistant, une par une (lancé en processus détaché). Un seul exemplaire à la fois.
declare(strict_types=1);
require_once __DIR__ . '/../app/agent/amorce.php';

set_time_limit(0);
$memoire = memoireAgent();
do {
    $verrou = fopen(dossierAgent() . '/executeur.lock', 'c');
    if (!$verrou || !flock($verrou, LOCK_EX | LOCK_NB)) exit(0); // déjà en marche
    // Verrou obtenu : une tâche encore « en cours » vient d'un processus mort, elle est reprise en premier.
    while ($t = $memoire->taches(null, ['en_cours'])[0] ?? $memoire->taches(null, ['en_attente'])[0] ?? null) {
        $cache = &cacheDistantParRequete();
        $cache = []; // données et réglages relus à chaque tâche : ce processus peut durer longtemps
        chargerReglages();
        try { orchestrateurAgent()->traiter($t['id']); } catch (Throwable $e) {
            // Assistant mal installé (fichier manquant...) : la tâche échoue, elle ne bloque pas les suivantes.
            error_log("Assistant : $e");
            $memoire->modifierTache($t['id'], function (&$t) use ($e) { $t['etat'] = 'echouee'; $t['erreur'] = $e instanceof RuntimeException ? $e->getMessage() : "Une erreur imprévue s'est produite."; });
        }
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
} while ($memoire->taches(null, ['en_attente'])); // demande arrivée juste avant de rendre le verrou
