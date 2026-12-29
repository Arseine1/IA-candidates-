<?php
// Mise à jour de l'application depuis l'interface (bouton « Mettre à jour »), sans terminal : télécharge
// la dernière version publiée sur l'espace web et remplace le code de l'application sur ce poste. Les
// données propres à ce poste (candidats, documents, réglages) et le moteur PHP embarqué (qui n'a pas
// besoin d'être remplacé et serait de toute façon verrouillé tant qu'il tourne) ne sont jamais touchés.
declare(strict_types=1);

const URL_ZIP_MISE_A_JOUR = 'http://candidate-ai.linkzumpflegetalent.de/installation_AI%20canditates/candidatures-ia.zip';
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
    set_time_limit(0);
    $racine = realpath(__DIR__ . '/../../');
    if (!$racine) throw new RuntimeException("Dossier de l'application introuvable.");

    $zipChemin = sys_get_temp_dir() . '/candidatures-ia-maj-' . uniqid() . '.zip';
    $extraitChemin = sys_get_temp_dir() . '/candidatures-ia-maj-extrait-' . uniqid();

    $contexte = stream_context_create(['http' => ['timeout' => 180]]);
    $contenu = @file_get_contents(URL_ZIP_MISE_A_JOUR, false, $contexte);
    if ($contenu === false || strlen($contenu) < 1000) {
        throw new RuntimeException('Impossible de télécharger la dernière version (vérifiez la connexion Internet).');
    }
    file_put_contents($zipChemin, $contenu);

    $zip = new ZipArchive();
    if ($zip->open($zipChemin) !== true) {
        @unlink($zipChemin);
        throw new RuntimeException('Le fichier téléchargé est invalide ou incomplet. Réessayez.');
    }
    mkdir($extraitChemin, 0777, true);
    extraireZipMaj($zip, $extraitChemin);
    $zip->close();
    @unlink($zipChemin);

    try {
        $avant = versionApplication($racine);
        $nouvelle = versionApplication($extraitChemin);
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
