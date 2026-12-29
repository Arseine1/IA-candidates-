<?php
// Port de src/statistiques.js : agrégats envois/réponses, export Excel (3 feuilles).
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/Envoi.php';
require_once __DIR__ . '/Reponses.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const ACCUSE_RECEPTION = 'Accusé de réception';
function jourDe(string $iso): string { return date('Y-m-d', strtotime($iso)); }
function lundiDe(string $iso): string
{
    $t = strtotime($iso);
    $jourSemaine = (int)date('N', $t); // 1 (lundi) .. 7 (dimanche)
    return date('Y-m-d', $t - ($jourSemaine - 1) * 86400);
}
function tauxReponse(int $rep, int $delivres): int { return $delivres > 0 ? (int)round(($rep / $delivres) * 100) : 0; }

function chiffresGroupe(array $envois, array $parEnvoi): array
{
    $envoyes = array_values(array_filter($envois, fn($e) => $e['statut'] === 'envoye'));
    $invalides = count(array_filter($envoyes, fn($e) => !empty($e['adresseInvalide'])));
    $delivres = count($envoyes) - $invalides;
    $avecReponse = count(array_filter($envoyes, fn($e) => count(array_filter($parEnvoi[$e['id']] ?? [], fn($r) => $r['categorie'] !== ACCUSE_RECEPTION))));
    $entretiens = count(array_filter($envoyes, fn($e) => count(array_filter($parEnvoi[$e['id']] ?? [], fn($r) => $r['categorie'] === 'Entretien proposé'))));
    return ['envoyes' => count($envoyes), 'invalides' => $invalides, 'delivres' => $delivres, 'reponses' => $avecReponse, 'taux' => tauxReponse($avecReponse, $delivres), 'entretiens' => $entretiens, 'erreurs' => count($envois) - count($envoyes)];
}

function calculerStatistiques(array $filtres = []): array
{
    $envois = lireEnvois();
    if (!empty($filtres['phase'])) {
        $ph = $filtres['phase'];
        $envois = array_values(array_filter($envois, fn($e) => $ph === 'hors-phase' ? empty($e['phase']) : ($e['phase'] ?? null) === $ph));
    }
    if (!empty($filtres['candidat'])) $envois = array_values(array_filter($envois, fn($e) => $e['candidat'] === $filtres['candidat']));
    if (!empty($filtres['du'])) $envois = array_values(array_filter($envois, fn($e) => jourDe($e['date']) >= $filtres['du']));
    if (!empty($filtres['au'])) $envois = array_values(array_filter($envois, fn($e) => jourDe($e['date']) <= $filtres['au']));
    $ids = array_map(fn($e) => $e['id'], $envois);
    $reponses = array_values(array_filter(lireReponses(), fn($r) => in_array($r['envoiId'], $ids, true)));
    $parEnvoi = [];
    foreach ($reponses as $r) $parEnvoi[$r['envoiId']][] = $r;

    $total = chiffresGroupe($envois, $parEnvoi);

    $parCandidatGroupes = [];
    foreach ($envois as $e) $parCandidatGroupes[$e['candidat']][] = $e;
    $parCandidat = [];
    foreach ($parCandidatGroupes as $id => $liste) {
        $rep = array_values(array_filter($reponses, fn($r) => count(array_filter($liste, fn($e) => $e['id'] === $r['envoiId']))));
        usort($rep, fn($a, $b) => strcmp($b['date'], $a['date']));
        $derniere = null;
        if ($rep) {
            $clinique = null;
            foreach ($liste as $e) if ($e['id'] === $rep[0]['envoiId']) { $clinique = $e['clinique']; break; }
            $derniere = ['categorie' => $rep[0]['categorie'], 'date' => $rep[0]['date'], 'clinique' => $clinique];
        }
        $triee = $liste; usort($triee, fn($a, $b) => strcmp($a['date'], $b['date']));
        $detail = array_map(function ($e) use ($parEnvoi) {
            $r = $parEnvoi[$e['id']] ?? [];
            usort($r, fn($a, $b) => strcmp($b['date'], $a['date']));
            $principale = null;
            foreach ($r as $x) if ($x['categorie'] !== ACCUSE_RECEPTION) { $principale = $x; break; }
            $principale = $principale ?? ($r[0] ?? null);
            return [
                'envoiId' => $e['id'], 'clinique' => $e['clinique'], 'email' => $e['email'], 'date' => $e['date'], 'statut' => $e['statut'], 'erreur' => $e['erreur'] ?? null,
                'adresseInvalide' => !empty($e['adresseInvalide']), 'lettre' => !empty($e['fichierLettre']),
                'reponse' => $principale ? ['categorie' => $principale['categorie'], 'resume' => $principale['resume'], 'date' => $principale['date'], 'saisieManuelle' => $principale['saisieManuelle']] : null,
            ];
        }, $triee);
        $parCandidat[] = array_merge(['candidat' => $id, 'nom' => $liste[0]['candidatNom'] ?? $id], chiffresGroupe($liste, $parEnvoi), ['derniere' => $derniere, 'detail' => $detail]);
    }
    usort($parCandidat, fn($a, $b) => strcoll($a['nom'], $b['nom']));

    $parCliniqueGroupes = [];
    foreach ($envois as $e) $parCliniqueGroupes[mb_strtolower($e['email'])][] = $e;
    $parClinique = [];
    foreach ($parCliniqueGroupes as $email => $liste) {
        $parClinique[] = array_merge(['email' => $email, 'nom' => $liste[0]['clinique']], chiffresGroupe($liste, $parEnvoi));
    }
    usort($parClinique, fn($a, $b) => $b['taux'] <=> $a['taux'] ?: $b['reponses'] <=> $a['reponses'] ?: strcoll($a['nom'], $b['nom']));

    $semaines = [];
    foreach ($envois as $e) if ($e['statut'] === 'envoye') { $s = lundiDe($e['date']); $semaines[$s] = $semaines[$s] ?? ['semaine' => $s, 'envoyes' => 0, 'reponses' => 0]; $semaines[$s]['envoyes']++; }
    foreach ($parEnvoi as $liste) {
        $vraies = array_values(array_filter($liste, fn($r) => $r['categorie'] !== ACCUSE_RECEPTION));
        usort($vraies, fn($a, $b) => strcmp($a['date'], $b['date']));
        if ($vraies) { $s = lundiDe($vraies[0]['date']); $semaines[$s] = $semaines[$s] ?? ['semaine' => $s, 'envoyes' => 0, 'reponses' => 0]; $semaines[$s]['reponses']++; }
    }
    ksort($semaines);
    $parSemaine = array_values($semaines);

    $parCategorie = array_fill_keys(CATEGORIES_REPONSE, 0);
    foreach ($reponses as $r) $parCategorie[$r['categorie']] = ($parCategorie[$r['categorie']] ?? 0) + 1;

    return ['total' => $total, 'parCandidat' => $parCandidat, 'parClinique' => $parClinique, 'parSemaine' => $parSemaine, 'parCategorie' => $parCategorie];
}

function exporterExcelStatistiques(?string $phase = null): string
{
    global $config;
    $envois = array_values(array_filter(lireEnvois(), fn($e) => !$phase || ($phase === 'hors-phase' ? empty($e['phase']) : ($e['phase'] ?? null) === $phase)));
    $ids = array_map(fn($e) => $e['id'], $envois);
    $reponses = array_values(array_filter(lireReponses(), fn($r) => !$phase || in_array($r['envoiId'], $ids, true)));
    $stats = calculerStatistiques($phase ? ['phase' => $phase] : []);
    $dateFr = fn($iso) => $iso ? date('d/m/Y H:i', strtotime($iso)) : '';
    $nomEnvoi = function ($id) use ($envois) { foreach ($envois as $e) if ($e['id'] === $id) return $e; return []; };

    $feuilleEnvois = array_merge(
        [['Date', 'Candidat', 'Clinique', 'E-mail', 'Mode', 'Statut', 'Adresse invalide', 'Erreur', 'Identifiant du message']],
        array_map(fn($e) => [$dateFr($e['date']), $e['candidatNom'] ?? $e['candidat'], $e['clinique'], $e['email'], $e['mode'], $e['statut'] === 'envoye' ? 'envoyé' : 'erreur', !empty($e['adresseInvalide']) ? 'oui' : '', $e['erreur'] ?? '', $e['messageId'] ?? ''], $envois)
    );
    $feuilleReponses = array_merge(
        [['Date', 'Candidat', 'Clinique', 'Expéditeur', 'Objet', 'Catégorie', 'Résumé', 'Saisie manuelle']],
        array_map(function ($r) use ($nomEnvoi, $dateFr) { $e = $nomEnvoi($r['envoiId']); return [$dateFr($r['date']), $e['candidatNom'] ?? '', $e['clinique'] ?? '', $r['expediteur'], $r['objet'], $r['categorie'], $r['resume'], !empty($r['saisieManuelle']) ? 'oui' : '']; }, $reponses)
    );
    $feuilleCandidats = array_merge(
        [['Candidat', 'Envoyés', 'Adresses invalides', 'Délivrés', 'Réponses', 'Taux de réponse (%)', 'Entretiens', 'Dernière réponse']],
        array_map(fn($c) => [$c['nom'], $c['envoyes'], $c['invalides'], $c['delivres'], $c['reponses'], $c['taux'], $c['entretiens'], $c['derniere'] ? "{$c['derniere']['categorie']} – {$c['derniere']['clinique']}" : ''], $stats['parCandidat']),
        [[]],
        [['TOTAL', $stats['total']['envoyes'], $stats['total']['invalides'], $stats['total']['delivres'], $stats['total']['reponses'], $stats['total']['taux'], $stats['total']['entretiens'], '']]
    );

    $classeur = new Spreadsheet();
    $classeur->removeSheetByIndex(0);
    foreach ([['Envois', $feuilleEnvois], ['Réponses', $feuilleReponses], ['Par candidat', $feuilleCandidats]] as [$nom, $lignes]) {
        $f = $classeur->createSheet();
        $f->setTitle($nom);
        $f->fromArray($lignes, null, 'A1');
        $classeur->setActiveSheetIndex(0);
    }
    $classeur->setActiveSheetIndex(0);

    if (!is_dir($config['dossierSortie'])) mkdir($config['dossierSortie'], 0777, true);
    $fichier = $config['dossierSortie'] . '/resultats-' . date('Y-m-d') . ($phase ? '-phase-' . mb_substr($phase, 0, 8) : '') . '.xlsx';
    (new Xlsx($classeur))->save($fichier);
    return $fichier;
}
