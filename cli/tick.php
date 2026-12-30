<?php
// Point d'entrée du Planificateur de tâches Windows (toutes les 1 minute) : remplace les boucles de fond
// permanentes de Node (ici, il n'y a pas de process qui tourne en continu sous Apache classique).
// À chaque passage :
//  1. Si une phase est restée bloquée (processus détaché mort sans finir), on la relance.
//  2. On vérifie les boîtes mail (IMAP) si l'intervalle réglé (VERIF_MINUTES) est dépassé.
//  3. On synchronise l'espace documents en ligne si la copie automatique est active et que rien n'y touche.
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
require_once __DIR__ . '/../app/services/Reponses.php';
require_once __DIR__ . '/../app/services/Espace.php';

global $config;

// 0) Assistant : reprend une demande laissée en plan par un arrêt brutal.
try {
    require_once __DIR__ . '/../app/agent/amorce.php';
    reprendreAgentSiBesoin();
} catch (Throwable $e) { /* ne doit jamais empêcher les phases et la synchronisation */ }

// 0 bis) Documents remplis : brouillons oubliés effacés, copies Google Drive en attente retentées.
try {
    require_once __DIR__ . '/../app/documents/Enregistrement.php';
    Brouillons::purger();
    Courriels::purger();
    Enregistrement::reprendreCopies();
} catch (Throwable $e) { /* même règle : retenté au prochain passage */ }

// 1) Phase bloquée : "phase-courante.json" pointe sur une phase en_cours, mais sans jeton de progression
//    récent (aucune écriture au journal depuis plus de 5 minutes) -> le processus détaché est mort.
$idCourante = phaseEnCours();
if ($idCourante) {
    $p = trouverPhase($idCourante);
    if ($p && $p['statut'] === 'en_cours') {
        // Dernier signe de vie = journal OU dernier e-mail envoyé (le journal reste muet pendant les envois).
        $silenceDepuis = time() - derniereActivitePhase($p);
        if ($silenceDepuis > 300 && memePostePhase($p)) {
            noterPhase($idCourante, "Reprise automatique : le traitement précédent s'était arrêté de façon inattendue.", 'alerte');
            lancerProcessusDetache([PHP_BINARY, RACINE . '/cli/avancer-phase.php', $idCourante, 'redaction']);
        }
    } else {
        definirPhaseCourante(null); // incohérent (phase déjà terminée) : on libère le verrou
    }
} else {
    // 1 bis) Phase coupée par une perte de connexion (statut « interrompue », compteur repriseAuto) :
    //        on la relance d'elle-même, sur le poste qui la faisait tourner, au plus 10 fois et
    //        pendant 6 heures. Une phase interrompue parce que le logiciel a été fermé n'a pas ce
    //        compteur : elle attend que la secrétaire clique sur « Reprendre ».
    foreach (array_reverse(lirePhases()) as $p) {
        $n = (int)($p['repriseAuto'] ?? 0);
        if ($p['statut'] !== 'interrompue' || $n < 1 || $n > 10 || !empty($p['gelee']) || !memePostePhase($p)) continue;
        if (!$p['fin'] || time() - strtotime($p['fin']) > 6 * 3600 || time() - strtotime($p['fin']) < 60) continue;
        try {
            reprendrePhase($p['id']);
            noterPhase($p['id'], "Reprise automatique après la coupure de connexion (tentative $n).", 'alerte');
        } catch (Throwable $e) { /* connexion toujours absente ou autre travail en cours : prochain passage */ }
        break;
    }
}

// 2) Vérification automatique des réponses (toutes les VERIF_MINUTES).
$etatReponses = lireEtatReponses();
$derniere = $etatReponses['derniereVerification'] ?? null;
$minutesEcoulees = $derniere ? (time() - strtotime($derniere)) / 60 : 999999;
if ($minutesEcoulees >= max(1, $config['verifMinutes'])) {
    try { verifierBoite(); } catch (Throwable $e) { /* déjà notée dans data/etat.json */ }
}

// 3) Synchronisation automatique de l'espace documents.
synchroniserEspaceSiDu();
