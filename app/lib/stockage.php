<?php
// Port exact de src/stockage.js (Node) : lecture/écriture atomique des fichiers JSON, et utilitaires de texte.
declare(strict_types=1);

require_once __DIR__ . '/distant.php';

function lireJson(string $fichier, $defaut)
{
    $cle = cleDistante($fichier);
    if ($cle !== null) return lireJsonDistant($cle, $defaut);

    if (!file_exists($fichier)) return $defaut;
    $brut = @file_get_contents($fichier);
    if ($brut === false) return $defaut;
    $d = json_decode($brut, true);
    if ($d === null && trim($brut) !== 'null' && trim($brut) !== '') {
        throw new RuntimeException("Fichier de données illisible : $fichier");
    }
    return $d ?? $defaut;
}

// Écriture « atomique » : on écrit dans un fichier temporaire puis on renomme.
// (Les fichiers centralisés — voir distant.php — sont écrits sur la base en ligne à la place.)
function ecrireJson(string $fichier, $donnees): void
{
    $cle = cleDistante($fichier);
    if ($cle !== null) { ecrireJsonDistant($cle, $donnees); return; }

    $dossier = dirname($fichier);
    if (!is_dir($dossier)) mkdir($dossier, 0777, true);
    $tmp = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp'; // nom unique : deux pages peuvent écrire en même temps
    file_put_contents($tmp, json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, $fichier);
}

// Texte venu de l'extérieur (mails des cliniques) : souvent en ISO-8859-1 / Windows-1252 au lieu
// d'UTF-8. Un texte mal codé fait échouer les expressions régulières : on le convertit d'abord.
function versUtf8(string $s, string $charset = ''): string
{
    $charset = strtoupper(trim($charset));
    if ($charset !== '' && !in_array($charset, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII', 'DEFAULT'], true)) {
        $converti = @mb_convert_encoding($s, 'UTF-8', $charset === 'ISO-8859-1' || $charset === 'LATIN1' ? 'Windows-1252' : $charset);
        if (is_string($converti) && mb_check_encoding($converti, 'UTF-8')) return $converti;
    }
    if (mb_check_encoding($s, 'UTF-8')) return $s;
    return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}

// Retire les accents — port exact du JS : s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
// (contrairement à iconv TRANSLIT, ceci NE transforme PAS ß/Ł/Ø etc., comme le fait Node).
function sansAccents(?string $s): string
{
    $s = versUtf8((string)($s ?? ''));
    $nfd = Normalizer::normalize($s, Normalizer::FORM_D);
    if ($nfd === false) $nfd = $s;
    $sansDiacritiques = preg_replace('/[\x{0300}-\x{036f}]/u', '', $nfd) ?? $nfd;
    return mb_strtolower($sansDiacritiques, 'UTF-8');
}

function slug(?string $s): string
{
    $s = sansAccents($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim($s, '-');
    return $s !== '' ? $s : 'sans-nom';
}

function echapperHtml(?string $s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Chemin du véritable exécutable PHP en ligne de commande, pour lancer un script en tâche de fond.
// Sous Apache (mod_php), PHP_BINARY pointe vers httpd.exe (Apache lui-même), pas vers php.exe : on
// ne peut donc pas s'y fier pour lancer un script PHP séparé — il faut un chemin connu à côté.
function cheminPhpCli(): string
{
    if (stripos(PHP_BINARY, 'php') !== false) return PHP_BINARY; // déjà le bon binaire (php -S, CLI)
    $racine = dirname(__DIR__, 2); // dossier du projet (app/lib/.. /..)
    foreach (["$racine/php/php.exe", 'C:/xampp/php/php.exe'] as $candidat) {
        if (is_file($candidat)) return $candidat;
    }
    return PHP_BINARY; // dernier recours
}
