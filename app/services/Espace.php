<?php
// Remplace src/drive.js (Google Drive) : les documents (CV, certificats, lettres envoyées) sont
// copiés dans un répertoire sur l'espace web de l'hébergeur (chez Strato, via l'API
// candidate-TGS-API : routes /fichiers/*), au lieu de Google Drive. Plus simple : aucun compte à
// connecter, aucun jeton à renouveler — le même jeton secret que pour les données JSON sert ici.
// Règle de fusion volontairement simple et sûre : le plus récent gagne ; rien n'est jamais
// supprimé automatiquement (ni ici, ni en ligne) pour éviter toute perte de document.
declare(strict_types=1);

require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/distant.php';
require_once __DIR__ . '/Phases.php';
require_once __DIR__ . '/Envoi.php';

function fichierEtatEspace(): string { global $config; return $config['dossierData'] . '/espace-etat.json'; }
function fichierVerrouEspace(): string { global $config; return $config['dossierData'] . '/espace-sync.lock'; }

function lireEtatEspace(): array
{
    return lireJson(fichierEtatEspace(), ['actif' => false, 'etape' => '', 'fait' => 0, 'total' => 0, 'derniere' => null, 'journal' => []]);
}
function ecrireEtatEspace(array $e): void { ecrireJson(fichierEtatEspace(), $e); }
function noterEspace(string $message, string $niveau = 'info'): void
{
    $e = lireEtatEspace();
    $e['journal'][] = ['date' => gmdate('Y-m-d\TH:i:s.v\Z'), 'niveau' => $niveau, 'message' => $message];
    if (count($e['journal']) > 80) $e['journal'] = array_slice($e['journal'], -80);
    ecrireEtatEspace($e);
}
function etatEspace(): array
{
    global $config;
    $e = lireEtatEspace();
    return [
        'auto' => !empty($config['espaceAuto']),
        'synchro' => ['actif' => $e['actif'], 'etape' => $e['etape'], 'fait' => $e['fait'], 'total' => $e['total'], 'derniere' => $e['derniere'], 'journal' => array_slice($e['journal'], -12)],
    ];
}

function syncEspaceEnCours(): bool { return file_exists(fichierVerrouEspace()); }
function occupeEspace(): bool { return (bool)phaseEnCours() || progressionEnvoi()['actif']; }

// ---------- Fichiers locaux concernés : documents candidats + copies des lettres envoyées ----------
// Arborescence imposée sur l'espace web : un dossier "APP" à la racine du webspace (à côté de
// "installation" et "candidate-TGS-API", pas dedans — c'est l'API distante qui place déjà tout sous
// APP/, donc les chemins ici n'ont pas besoin de ce préfixe), avec "candidats", "cliniques" (réservé
// — les données cliniques restent centralisées en base, pas en fichiers) et "maquettes_document".

// Dans quel sous-dossier (perso/candidatures/demande de visa) ranger un document du candidat, d'après
// son nom — perso = BAC, certificat de langue, CV et fiche : tous les documents du candidat, pour
// que les deux postes (plusieurs secrétaires) partagent exactement les mêmes dossiers candidats.
function sousDossierEspacePourDocument(string $nomFichier): ?string
{
    // Même détection que pour l'affichage des documents (anciens et nouveaux noms : Abitur, Sprachzertifikat...).
    return typeDeFichier($nomFichier) !== null ? 'perso' : null;
}

function listerLocauxEspace(): array
{
    global $config;
    $m = [];
    $ajouter = function ($rel, $abs) use (&$m) {
        if (!is_file($abs) || estTemporaireEspace($rel)) return;
        $m[$rel] = ['abs' => $abs, 'mtime' => filemtime($abs) * 1000];
    };
    // Lettres de motivation déjà envoyées : rangées dans "candidatures" du candidat concerné.
    $dl = $config['dossierData'] . '/lettres-envoyees';
    if (is_dir($dl)) foreach (scandir($dl) as $d) {
        if ($d === '.' || $d === '..' || !is_dir("$dl/$d")) continue;
        foreach (scandir("$dl/$d") as $f) if (str_ends_with(strtolower($f), '.pdf')) $ajouter("candidats/$d/candidatures/$f", "$dl/$d/$f");
    }
    // Formulaires remplis par l'assistant et rangés dans « demande de visa ».
    $dv = $config['dossierData'] . '/documents_visa';
    if (is_dir($dv)) foreach (scandir($dv) as $d) {
        if ($d === '.' || $d === '..' || !is_dir("$dv/$d")) continue;
        foreach (scandir("$dv/$d") as $f) if (str_ends_with(strtolower($f), '.pdf')) $ajouter("candidats/$d/demande de visa/$f", "$dv/$d/$f");
    }
    // Documents déposés sur le candidat (BAC, certificat de langue...) : rangés dans "perso".
    if (is_dir($config['dossierCandidats'])) foreach (scandir($config['dossierCandidats']) as $d) {
        if ($d === '.' || $d === '..' || str_starts_with($d, '.') || !is_dir($config['dossierCandidats'] . "/$d")) continue;
        foreach (scandir($config['dossierCandidats'] . "/$d") as $f) {
            if ($f === '.' || $f === '..' || str_starts_with($f, '.')) continue;
            $sousDossier = sousDossierEspacePourDocument($f);
            if ($sousDossier === null) continue;
            $ajouter("candidats/$d/$sousDossier/$f", $config['dossierCandidats'] . "/$d/$f");
        }
    }
    // Documents communs joints à chaque candidature (« Gewinnung und Integration… ») : data/maquettes_document.
    $dm = $config['dossierData'] . '/maquettes_document';
    if (is_dir($dm)) foreach (scandir($dm) as $f) {
        if ($f !== '.' && $f !== '..' && !str_starts_with($f, '.')) $ajouter("maquettes_document/$f", "$dm/$f");
    }
    return $m;
}
function cheminLocalEspace(string $rel): ?string
{
    global $config;
    if (preg_match('#^maquettes_document/([^/]+)$#', $rel, $m1)) return $config['dossierData'] . '/maquettes_document/' . $m1[1];
    if (!str_starts_with($rel, 'candidats/')) return null;
    if (!preg_match('#^candidats/([^/]+)/([^/]+)/(.+)$#', $rel, $m2)) return null;
    [, $candidat, $sousDossier, $fichier] = $m2;
    if ($sousDossier === 'candidatures') return $config['dossierData'] . "/lettres-envoyees/$candidat/$fichier";
    if ($sousDossier === 'perso') return $config['dossierCandidats'] . "/$candidat/$fichier";
    if ($sousDossier === 'demande de visa') return $config['dossierData'] . "/documents_visa/$candidat/$fichier";
    return null;
}
function ecrireLocalEspace(string $rel, string $contenu): void
{
    $abs = cheminLocalEspace($rel);
    if (!$abs) throw new Exception("Chemin inattendu : $rel");
    if (!is_dir(dirname($abs))) mkdir(dirname($abs), 0777, true);
    $tmp = "$abs.tmp" . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $contenu) === false) { @unlink($tmp); throw new Exception("Écriture impossible : $rel"); }
    // Sous Windows, rename échoue si le fichier est ouvert ailleurs : on efface alors le temporaire
    // (sinon il resterait dans le dossier du candidat et serait recopié sur l'espace en ligne).
    if (!@rename($tmp, $abs)) { @unlink($tmp); throw new Exception("Fichier occupé, réessayez plus tard : $rel"); }
}

// Fichier temporaire laissé par une écriture interrompue (ex. « CV.pdf.tmp034ab71e ») : jamais copié.
function estTemporaireEspace(string $rel): bool { return (bool)preg_match('/\.tmp[0-9a-f]{0,8}$/i', $rel); }

// ---------- Synchronisation ----------
function synchroniserEspace(): array
{
    if (syncEspaceEnCours()) throw new Exception('Une synchronisation est déjà en cours.');
    file_put_contents(fichierVerrouEspace(), '1');
    ecrireEtatEspace(array_merge(lireEtatEspace(), ['actif' => true, 'etape' => "Lecture de l'espace en ligne…", 'fait' => 0, 'total' => 0]));
    $bilan = ['envoyes' => 0, 'recus' => 0, 'erreurs' => 0];
    $debut = microtime(true);
    try {
        $distants = array_filter(listerFichiersDistants(), fn($rel) => !estTemporaireEspace((string)$rel), ARRAY_FILTER_USE_KEY);
        $locaux = listerLocauxEspace();
        $lectureSeule = occupeEspace();
        if ($lectureSeule) noterEspace('Une phase de candidature est en cours : les fichiers locaux ne sont pas remplacés pendant cette synchronisation.', 'alerte');

        $chemins = array_values(array_unique(array_merge(array_keys($locaux), array_keys($distants))));
        sort($chemins);
        $e = lireEtatEspace(); $e['total'] = count($chemins); $e['etape'] = 'Synchronisation des documents…'; ecrireEtatEspace($e);

        foreach ($chemins as $i => $rel) {
            $e = lireEtatEspace(); $e['fait'] = $i + 1; ecrireEtatEspace($e);
            $l = $locaux[$rel] ?? null;
            $d = $distants[$rel] ?? null;
            try {
                if ($l && $d) {
                    $bufL = file_get_contents($l['abs']);
                    if (md5($bufL) === ($d['md5'] ?? '')) continue;
                    $majDistante = strtotime($d['maj'] ?? '') * 1000;
                    if ($l['mtime'] > $majDistante) { televerserFichierDistant($rel, $bufL); $bilan['envoyes']++; }
                    elseif (!$lectureSeule) { ecrireLocalEspace($rel, telechargerFichierDistant($rel)); $bilan['recus']++; }
                } elseif ($l && !$d) {
                    televerserFichierDistant($rel, file_get_contents($l['abs']));
                    $bilan['envoyes']++;
                } elseif (!$l && $d && !$lectureSeule) {
                    ecrireLocalEspace($rel, telechargerFichierDistant($rel));
                    $bilan['recus']++;
                }
            } catch (Throwable $e2) {
                $bilan['erreurs']++;
                noterEspace("« $rel » : {$e2->getMessage()}", 'erreur');
            }
        }
        $resume = "{$bilan['envoyes']} envoyé(s), {$bilan['recus']} reçu(s)" . ($bilan['erreurs'] ? ", {$bilan['erreurs']} erreur(s)" : '');
        $derniere = array_merge(['date' => gmdate('Y-m-d\TH:i:s.v\Z'), 'ok' => $bilan['erreurs'] === 0, 'resume' => $resume, 'secondes' => (int)round(microtime(true) - $debut), 'fichiers' => count($chemins)], $bilan);
        $e = lireEtatEspace(); $e['derniere'] = $derniere; ecrireEtatEspace($e);
        noterEspace("Synchronisation terminée : $resume.", $bilan['erreurs'] ? 'alerte' : 'info');
        return $derniere;
    } catch (Throwable $e3) {
        $derniere = ['date' => gmdate('Y-m-d\TH:i:s.v\Z'), 'ok' => false, 'resume' => $e3->getMessage(), 'erreur' => $e3->getMessage()];
        $e = lireEtatEspace(); $e['derniere'] = $derniere; ecrireEtatEspace($e);
        noterEspace("Synchronisation interrompue : {$e3->getMessage()}", 'erreur');
        throw $e3;
    } finally {
        @unlink(fichierVerrouEspace());
        $e = lireEtatEspace(); $e['actif'] = false; $e['etape'] = ''; ecrireEtatEspace($e);
    }
}

function lancerSynchronisationEspace(): void
{
    if (syncEspaceEnCours()) throw new Exception('Une synchronisation est déjà en cours.');
    lancerProcessusDetache([cheminPhpCli(), RACINE . '/cli/synchroniser-espace.php']);
}

// Appelée par cli/tick.php : synchronise si la copie automatique est active et rien d'autre n'y touche.
function synchroniserEspaceSiDu(): void
{
    global $config;
    if (empty($config['espaceAuto']) || syncEspaceEnCours()) return;
    try { synchroniserEspace(); } catch (Throwable $e) { /* l'erreur est dans l'état affiché */ }
}
