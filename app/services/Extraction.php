<?php
// Port de src/extraction.js : extraction de texte (PDF/DOCX/TXT) avec cache, et lecture de la fiche candidat.
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';

use Smalot\PdfParser\Parser as PdfParser;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;

const LIMITE_CARACTERES = 6000;

// Extrait le texte d'un document. Retourne ['texte' => ..., 'avertissement' => ...|null].
// Cache simple en mémoire (par requête) clé par chemin+date de modification+taille, comme côté Node.
function extraireTexte(string $fichier): array
{
    static $cache = [];
    $stat = stat($fichier);
    $cle = $fichier . '|' . $stat['mtime'] . '|' . $stat['size'];
    if (isset($cache[$cle])) return $cache[$cle];

    $ext = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
    $nom = basename($fichier);
    $texte = '';
    $avertissement = null;
    try {
        if ($ext === 'pdf') {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($fichier);
            $texte = $pdf->getText() ?? '';
        } elseif ($ext === 'docx') {
            $phpWord = WordIOFactory::load($fichier);
            $morceaux = [];
            foreach ($phpWord->getSections() as $section) {
                foreach ($section->getElements() as $element) {
                    if (method_exists($element, 'getText')) {
                        $t = $element->getText();
                        if (is_string($t)) $morceaux[] = $t;
                    } elseif (method_exists($element, 'getElements')) {
                        foreach ($element->getElements() as $sous) {
                            if (method_exists($sous, 'getText') && is_string($sous->getText())) $morceaux[] = $sous->getText();
                        }
                    }
                }
            }
            $texte = implode("\n", $morceaux);
        } elseif ($ext === 'txt') {
            $texte = file_get_contents($fichier);
        } else {
            $avertissement = "$nom : format non pris en charge";
        }
    } catch (Throwable $e) {
        $avertissement = "$nom : lecture impossible ({$e->getMessage()})";
    }
    $texte = preg_replace(['/^-- \d+ of \d+ --$/m', '/\r/', '/[ \t]+\n/', '/\n{3,}/'], ['', '', "\n", "\n\n"], (string)$texte);
    $texte = trim($texte);
    if (!$avertissement && mb_strlen($texte) < 15) {
        $texte = '';
        $avertissement = "$nom : document scanné, non lu par l'IA";
    }
    if (mb_strlen($texte) > LIMITE_CARACTERES) $texte = mb_substr($texte, 0, LIMITE_CARACTERES);
    $res = ['texte' => $texte, 'avertissement' => $avertissement];
    $cache[$cle] = $res;
    return $res;
}

// Lit une fiche « Libellé : valeur » (valeurs sur plusieurs lignes acceptées).
const CLES_FICHE = [
    ['prenom', '/^prenom/'],
    ['nom', '/^nom/'],
    ['sexe', '/^(sexe|genre|civilite)/'],
    ['naissance', '/naissance/'],
    ['nationalite', '/nationalite/'],
    ['niveauLangue', '/^niveau.*langue/'],
    ['adresse', '/^adresse/'],
    ['telephone', '/^(telephone|tel|portable|mobile)/'],
    ['email', '/^(e-?mail|mail|courriel)/'],
    ['motivation', '/^(motivation|pourquoi)/'],
    ['experiences', '/experience/'],
    ['immigration', '/immigration/'],
    ['placeEcole', '/place.*(ecole|formation)/'],
    ['placeClinique', '/place.*clinique/'],
    ['qualites', '/qualite/'],
    ['disponibilite', '/disponibilite/'],
];

function analyserFiche(string $texte, string $nomDossier = ''): array
{
    $info = [];
    $courant = null;
    foreach (explode("\n", $texte) as $brut) {
        $ligne = trim($brut);
        if ($ligne === '') continue;
        if (preg_match('/^([^:]{2,90}?)\s*:\s*(.*)$/', $ligne, $m)) {
            $sa = sansAccents(trim($m[1]));
            $cle = null;
            foreach (CLES_FICHE as [$k, $re]) if (preg_match($re, $sa)) { $cle = $k; break; }
            if ($cle) {
                $courant = $cle;
                $info[$courant] = (isset($info[$courant]) ? $info[$courant] . ' ' : '') . trim($m[2]);
                continue;
            }
        }
        if ($courant) $info[$courant] = trim(($info[$courant] ?? '') . ' ' . $ligne);
    }
    // Repli : « NOM Prénom » depuis le nom du dossier
    $mots = array_values(array_filter(preg_split('/\s+/', trim($nomDossier))));
    $majuscules = [];
    while (count($mots) && $mots[0] === mb_strtoupper($mots[0]) && preg_match('/[A-ZÀ-Ý]/u', $mots[0])) {
        $majuscules[] = array_shift($mots);
    }
    if (empty($info['nom'])) $info['nom'] = implode(' ', $majuscules) ?: $nomDossier;
    if (empty($info['prenom'])) $info['prenom'] = implode(' ', $mots);
    $info['nom'] = mb_strtoupper($info['nom']);
    $s = sansAccents($info['sexe'] ?? '');
    $info['feminin'] = (bool)preg_match('/^(f|femme|feminin|female|weiblich|w|mme|madame)\b/', $s);
    $info['masculin'] = (bool)preg_match('/^(m|h|homme|masculin|male|mannlich|monsieur)\b/', $s);
    return $info;
}
