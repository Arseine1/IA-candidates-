<?php
// Mise à jour de l'application depuis l'interface (bouton « Mettre à jour »), sans terminal : télécharge
// la dernière version publiée sur l'espace web et remplace le code de l'application sur ce poste. Les
// données propres à ce poste (candidats, documents, réglages) et le moteur PHP embarqué (qui n'a pas
// besoin d'être remplacé et serait de toute façon verrouillé tant qu'il tourne) ne sont jamais touchés.
declare(strict_types=1);

require_once __DIR__ . '/../lib/ConnexionSure.php';
require_once __DIR__ . '/SignatureMaj.php';

const URL_ZIP_MISE_A_JOUR = 'https://candidate-ai.linkzumpflegetalent.de/installation_AI%20canditates/candidatures-ia.zip';
const FICHIER_CLE_PUBLIQUE_MAJ = __DIR__ . '/../lib/cle-maj.pub.pem';
const ELEMENTS_PROTEGES_MAJ = ['data', 'candidats', '.env', 'php'];

// Version installée sur ce poste (app/version.json, livré dans le zip et augmenté à chaque nouvelle version).
function versionApplication(?string $racine = null): array
{
    $f = ($racine ?? realpath(__DIR__ . '/../../')) . '/app/version.json';
    $v = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return ['version' => (string)($v['version'] ?? '?'), 'date' => (string)($v['date'] ?? '')];
}

function mettreAJourApplication(): array
{
    if (function_exists('essaiLocal') && essaiLocal()) throw new RuntimeException("La version d'essai ne se met pas à jour toute seule : installez le nouveau fichier.");
    set_time_limit(0);
    $racine = realpath(__DIR__ . '/../../');
    if (!$racine) throw new RuntimeException("Dossier de l'application introuvable.");

    $zipChemin = sys_get_temp_dir() . '/candidatures-ia-maj-' . bin2hex(random_bytes(8)) . '.zip';
    try {
        telechargerFichierMaj(URL_ZIP_MISE_A_JOUR . '.sig', "$zipChemin.sig");
        telechargerFichierMaj(URL_ZIP_MISE_A_JOUR, $zipChemin);
        $clePublique = (string)@file_get_contents(FICHIER_CLE_PUBLIQUE_MAJ);
        return installerMiseAJour($zipChemin, (string)file_get_contents("$zipChemin.sig"), $clePublique, $racine);
    } finally {
        @unlink($zipChemin);
        @unlink("$zipChemin.sig");
    }
}

function telechargerFichierMaj(string $url, string $destination): void
{
    $f = fopen($destination, 'wb');
    if (!$f) throw new RuntimeException('Mise à jour : impossible d\'écrire dans le dossier temporaire.');
    $ch = curl_init();
    curl_setopt_array($ch, optionsConnexionSure($url) + [CURLOPT_FILE => $f, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 900]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $statut = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($f);
    if ($ok && $statut === 200) return;
    @unlink($destination);
    if (erreurCertificat($errno)) throw new ErreurCertificat(MESSAGE_CERTIFICAT);
    throw new RuntimeException($errno
        ? 'Impossible de télécharger la dernière version (vérifiez la connexion Internet).'
        : 'La mise à jour est absente ou incomplète sur le serveur (' . $statut . '). Prévenez l\'administrateur.');
}

// Installe un zip déjà téléchargé. La signature est vérifiée AVANT d'ouvrir le zip : tant qu'elle n'est
// pas bonne, rien de ce qu'il contient n'est lu ni copié.
function installerMiseAJour(string $zipChemin, string $signature, string $clePublique, string $racine): array
{
    if (!verifierSignatureMaj($zipChemin, $signature, $clePublique)) {
        throw new RuntimeException("Mise à jour refusée : sa signature n'est pas valide. Rien n'a été modifié. Prévenez l'administrateur.");
    }
    $zip = new ZipArchive();
    if ($zip->open($zipChemin) !== true) throw new RuntimeException('Le fichier téléchargé est invalide ou incomplet. Réessayez.');
    $extraitChemin = sys_get_temp_dir() . '/candidatures-ia-maj-extrait-' . bin2hex(random_bytes(8));
    mkdir($extraitChemin, 0700, true);
    try {
        extraireZipMaj($zip, $extraitChemin);
        $zip->close();
        $avant = versionApplication($racine);
        $nouvelle = versionApplication($extraitChemin);
        if ($nouvelle['version'] === '?') throw new RuntimeException('Mise à jour refusée : elle n\'indique pas sa version. Rien n\'a été modifié.');
        // Un ancien zip reste correctement signé : sans ce contrôle, il ramènerait des défauts déjà corrigés.
        if ($avant['version'] !== '?' && version_compare($nouvelle['version'], $avant['version'], '<')) {
            throw new RuntimeException("Mise à jour refusée : la version proposée ({$nouvelle['version']}) est plus ancienne que celle installée ({$avant['version']}). Rien n'a été modifié.");
        }
        copierSaufElementsProteges($extraitChemin, $racine);
        return ['avant' => $avant, 'version' => $nouvelle];
    } finally {
        supprimerDossierMaj($extraitChemin);
    }
}

// On ÉCRASE les fichiers un par un, sans jamais rien supprimer : sous Windows, un fichier en cours
// d'utilisation (ex. public/index.php, qui exécute justement cette mise à jour) supprimé ne peut plus
// être recopié et disparaît à la fin de la requête — l'application ne démarrait alors plus (404).
// Un fichier qu'on ne peut pas écraser garde simplement sa version actuelle.
function copierSaufElementsProteges(string $source, string $dest): void
{
    $echecs = [];
    foreach (scandir($source) as $nom) {
        if ($nom === '.' || $nom === '..' || in_array($nom, ELEMENTS_PROTEGES_MAJ, true)) continue;
        copierElementMaj($source . '/' . $nom, $dest . '/' . $nom, $nom, $echecs);
    }
    // Les points d'entrée tournent pendant la mise à jour et ne changent quasiment jamais : on les tolère.
    $echecs = array_values(array_diff($echecs, ['public/index.php', 'public/router.php']));
    if ($echecs) {
        throw new RuntimeException('Mise à jour incomplète : ' . count($echecs) . ' fichier(s) utilisé(s) n\'ont pas pu être remplacés (' . implode(', ', array_slice($echecs, 0, 5)) . '). Fermez l\'application et utilisez la commande de mise à jour dans le terminal.');
    }
}

function copierElementMaj(string $source, string $dest, string $relatif, array &$echecs): void
{
    if (is_dir($source)) {
        if (!is_dir($dest)) mkdir($dest, 0777, true);
        foreach (scandir($source) as $nom) {
            if ($nom === '.' || $nom === '..') continue;
            copierElementMaj("$source/$nom", "$dest/$nom", "$relatif/$nom", $echecs);
        }
        return;
    }
    if (is_file($dest) && md5_file($dest) === md5_file($source)) return; // inchangé
    if (!@copy($source, $dest)) $echecs[] = str_replace('\\', '/', $relatif);
}

// Le zip est fabriqué sous Windows : ses chemins utilisent « \ » (ex. « app\version.json »).
// ZipArchive::extractTo() créerait alors sur Mac des fichiers nommés littéralement « app\version.json »
// au lieu du dossier app/ : on extrait donc fichier par fichier en remettant des « / ».
function extraireZipMaj(ZipArchive $zip, string $dest): void
{
    $windows = stripos(PHP_OS, 'WIN') === 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $nom = (string)$zip->getNameIndex($i);
        $relatif = ltrim(str_replace('\\', '/', $nom), '/');
        if ($relatif === '' || preg_match('#(^|/)\.\.(/|$)#', $relatif)) continue; // jamais en dehors du dossier
        if (!$windows && (str_starts_with($relatif, 'php/') || str_ends_with(strtolower($relatif), '.bat'))) continue; // inutiles sur Mac
        $cible = $dest . '/' . $relatif;
        if (str_ends_with($relatif, '/')) { if (!is_dir($cible)) mkdir($cible, 0777, true); continue; }
        if (!is_dir(dirname($cible))) mkdir(dirname($cible), 0777, true);
        $flux = $zip->getStream($nom);
        if ($flux === false) throw new RuntimeException("Fichier illisible dans la mise à jour : $relatif");
        $sortie = fopen($cible, 'wb');
        stream_copy_to_stream($flux, $sortie);
        fclose($sortie);
        fclose($flux);
    }
}

function supprimerDossierMaj(string $dossier): void
{
    if (!is_dir($dossier)) return;
    foreach (scandir($dossier) as $nom) {
        if ($nom === '.' || $nom === '..') continue;
        $chemin = $dossier . '/' . $nom;
        if (is_dir($chemin)) supprimerDossierMaj($chemin); else @unlink($chemin);
    }
    @rmdir($dossier);
}
