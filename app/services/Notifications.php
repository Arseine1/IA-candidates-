<?php
// Cloche de notifications : chaque réponse de clinique et chaque fin de phase de candidature.
// Rien de nouveau n'est enregistré : la liste est calculée à partir des réponses et des phases
// (données partagées entre les postes). Ce qui a déjà été vu est retenu par chaque poste.
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';

const NOTIF_JOURS = 30;   // on ne remonte pas plus loin
const NOTIF_MAX = 60;     // nombre d'éléments renvoyés au plus

function listerNotifications(): array
{
    global $config;
    $d = $config['dossierData'];
    $limite = time() - NOTIF_JOURS * 86400;
    $liste = [];

    $envois = [];
    $parPhase = [];
    foreach (lireJson("$d/envois.json", []) as $e) {
        $envois[$e['id']] = $e;
        if (!empty($e['phase'])) $parPhase[$e['phase']][$e['statut'] ?? ''] = ($parPhase[$e['phase']][$e['statut'] ?? ''] ?? 0) + 1;
    }
    foreach (lireJson("$d/reponses.json", []) as $r) {
        $t = strtotime((string)($r['date'] ?? ''));
        if (!$t || $t < $limite) continue;
        $e = $envois[$r['envoiId'] ?? ''] ?? null;
        $candidat = $e['candidatNom'] ?? 'Candidat';
        $clinique = $e['clinique'] ?? ($r['expediteur'] ?? 'une clinique');
        $liste[] = [
            'id' => 'r-' . $r['id'],
            'type' => 'reponse',
            'date' => gmdate('Y-m-d\TH:i:s\Z', $t),
            'titre' => "Réponse de $clinique",
            'texte' => $candidat,
            'categorie' => $r['categorie'] ?? 'Autre',
            'candidat' => $e['candidat'] ?? null,
        ];
    }

    $libelles = [
        'terminee' => 'Phase terminée',
        'terminee_erreurs' => 'Phase terminée avec des erreurs',
        'arretee' => 'Phase arrêtée',
        'interrompue' => 'Phase interrompue',
    ];
    foreach (lireJson("$d/phases.json", []) as $p) {
        $statut = $p['statut'] ?? '';
        if (!isset($libelles[$statut]) || empty($p['fin'])) continue;
        $t = strtotime((string)$p['fin']);
        if (!$t || $t < $limite) continue;
        // Compté dans les envois eux-mêmes : les compteurs de la phase repartent de zéro à une relance.
        $envoyes = $parPhase[$p['id']]['envoye'] ?? 0;
        $erreurs = $parPhase[$p['id']]['erreur'] ?? 0;
        $nb = count($p['candidats'] ?? []);
        $texte = ($p['nom'] ?? 'Phase') . " · $nb candidat" . ($nb > 1 ? 's' : '') . " · $envoyes mail" . ($envoyes > 1 ? 's' : '') . ' envoyé' . ($envoyes > 1 ? 's' : '');
        if ($erreurs) $texte .= ", $erreurs en erreur";
        $liste[] = [
            // la fin fait partie de l'identifiant : une phase relancée puis terminée à nouveau renotifie
            'id' => 'p-' . $p['id'] . '-' . $t,
            'type' => 'phase',
            'date' => gmdate('Y-m-d\TH:i:s\Z', $t),
            'titre' => $libelles[$statut],
            'texte' => $texte,
            'statut' => $statut,
            'phase' => $p['id'],
        ];
    }

    usort($liste, fn($a, $b) => strcmp($b['date'], $a['date']));
    return array_slice($liste, 0, NOTIF_MAX);
}
