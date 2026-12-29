<?php
// Port de src/cliniques.js : annuaire des cliniques (data/cliniques.json) + import Excel ponctuel.
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class ErreurClinique extends Exception
{
    public int $statusCode;
    public function __construct(string $message, int $status = 400) { parent::__construct($message); $this->statusCode = $status; }
}

function fichierCliniques(): string { global $config; return $config['dossierData'] . '/cliniques.json'; }
function emailValideClinique(?string $e): bool { return (bool)preg_match('/^[^\s@<>(),;:"]+@[^\s@<>(),;:"]+\.[^\s@<>(),;:"]{2,}$/', (string)$e); }
// Nettoie une cellule e-mail venue d'Excel avant validation : espace insécable (souvent collé par
// Excel/Word/Outlook, invisible mais rejeté par le contrôle strict ci-dessus) et plusieurs adresses
// dans la même cellule (« a@x.de; b@x.de » ou « a@x.de / b@x.de ») — on garde la première valide.
function nettoyerEmailClinique(string $e): string
{
    $e = str_replace("\xC2\xA0", ' ', $e); // espace insécable -> espace normal
    $e = trim($e);
    if (emailValideClinique($e)) return $e;
    foreach (preg_split('/[;,\/\s]+/', $e) as $morceau) {
        if (emailValideClinique($morceau)) return $morceau;
    }
    return $e; // rien de valide trouvé : on renvoie tel quel pour que le message d'erreur reste clair
}
function texteClinique($v): string { return $v === null ? '' : trim((string)$v); }

function chargerCliniques(): array
{
    $donnees = lireJson(fichierCliniques(), null);
    if ($donnees !== null) return $donnees;
    ecrireJson(fichierCliniques(), []);
    return [];
}
function sauverCliniques(array $liste): void { ecrireJson(fichierCliniques(), $liste); }

const CHAMPS_CLINIQUE = ['nom', 'email', 'ville', 'adresse', 'telephone', 'contact', 'notes'];
function nettoyerClinique(array $d = []): array
{
    $c = [];
    foreach (CHAMPS_CLINIQUE as $k) {
        $v = preg_replace('/\s+/', ' ', texteClinique($d[$k] ?? ''));
        $c[$k] = mb_substr($v, 0, $k === 'notes' ? 500 : 200);
    }
    $c['actif'] = !(($d['actif'] ?? null) === false || ($d['actif'] ?? null) === 'false');
    return $c;
}
function verifierClinique(array $c): void
{
    if ($c['nom'] === '') throw new ErreurClinique('Le nom de la clinique est obligatoire.');
    if ($c['email'] === '') throw new ErreurClinique("L'adresse e-mail est obligatoire.");
    if (!emailValideClinique($c['email'])) throw new ErreurClinique("L'adresse e-mail « {$c['email']} » n'est pas valide.");
}
function doublonClinique(array $liste, string $email, ?string $sauf = null): ?array
{
    foreach ($liste as $x) if ($x['id'] !== $sauf && mb_strtolower($x['email']) === mb_strtolower($email)) return $x;
    return null;
}

function lireCliniques(): array
{
    $cliniques = array_map(function ($c) {
        $c['actif'] = $c['actif'] !== false;
        $c['valide'] = emailValideClinique($c['email']);
        $c['erreur'] = $c['valide'] ? null : 'e-mail invalide';
        return $c;
    }, chargerCliniques());
    // Ordre alphabétique du nom, sans tenir compte des accents ni des majuscules.
    // La clé de tri est calculée une seule fois par clinique (et non à chaque comparaison : bien plus rapide).
    $cles = array_map(fn($c) => cleTriClinique((string)($c['nom'] ?? '')), $cliniques);
    $ordre = array_keys($cles);
    usort($ordre, fn($a, $b) => strnatcmp($cles[$a], $cles[$b]));
    $cliniques = array_map(fn($i) => $cliniques[$i], $ordre);
    return ['cliniques' => $cliniques, 'avertissements' => []];
}

function cleTriClinique(string $s): string
{
    // Noms importés avec des codes HTML (&quot; …) : on les décode, puis on ignore guillemets et ponctuation.
    $s = mb_strtolower(html_entity_decode(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
    $s = strtr($s, [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
    ]);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

function ajouterClinique(array $donnees): array
{
    $c = nettoyerClinique($donnees);
    verifierClinique($c);
    $liste = chargerCliniques();
    $existante = doublonClinique($liste, $c['email']);
    if ($existante) throw new ErreurClinique("Cette adresse e-mail est déjà utilisée par « {$existante['nom']} ».", 409);
    $clinique = array_merge(['id' => bin2hex(random_bytes(16))], $c, ['creeLe' => gmdate('Y-m-d\TH:i:s.v\Z')]);
    $liste[] = $clinique;
    sauverCliniques($liste);
    return $clinique;
}

function modifierClinique(string $id, array $donnees): array
{
    $liste = chargerCliniques();
    $i = null;
    foreach ($liste as $idx => $x) if ($x['id'] === $id) { $i = $idx; break; }
    if ($i === null) throw new ErreurClinique('Clinique introuvable.', 404);
    $c = nettoyerClinique($donnees);
    verifierClinique($c);
    $existante = doublonClinique($liste, $c['email'], $id);
    if ($existante) throw new ErreurClinique("Cette adresse e-mail est déjà utilisée par « {$existante['nom']} ».", 409);
    $liste[$i] = array_merge($liste[$i], $c);
    sauverCliniques($liste);
    return $liste[$i];
}

function supprimerClinique(string $id): array
{
    $liste = chargerCliniques();
    $clinique = null;
    foreach ($liste as $x) if ($x['id'] === $id) { $clinique = $x; break; }
    if (!$clinique) throw new ErreurClinique('Clinique introuvable.', 404);
    sauverCliniques(array_values(array_filter($liste, fn($x) => $x['id'] !== $id)));
    return $clinique;
}

const COLONNES_CLINIQUE = [
    'nom' => ['nom', 'clinique', 'etablissement', 'name', 'klinik'],
    'email' => ['e-mail', 'email', 'mail', 'adresse mail', 'adresse e-mail', 'adresse email'],
    'ville' => ['ville', 'stadt'],
    'contact' => ['contact', 'ansprechpartner'],
    'adresse' => ['adresse', 'anschrift'],
    'telephone' => ['telephone', 'tel', 'telefon'],
];
function normaliserEntete(string $s): string { return trim(preg_replace('/\s+/', ' ', sansAccents($s))); }

// Lecture d'un fichier Excel (import ponctuel), depuis des octets bruts.
function lireExcelCliniques(string $octets): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'clin') . '.xlsx';
    file_put_contents($tmp, $octets);
    try {
        $classeur = IOFactory::load($tmp);
    } catch (Throwable $e) {
        @unlink($tmp);
        throw new ErreurClinique("Fichier Excel illisible : {$e->getMessage()}");
    }
    @unlink($tmp);
    $feuille = $classeur->getActiveSheet();
    $lignes = $feuille->toArray(null, true, false, false);
    if (!count($lignes)) throw new ErreurClinique('Le fichier Excel est vide.');
    $entetes = array_map(fn($h) => normaliserEntete((string)($h ?? '')), $lignes[0]);
    $index = [];
    foreach (COLONNES_CLINIQUE as $cle => $noms) {
        $index[$cle] = -1;
        foreach ($entetes as $i => $h) if (in_array($h, $noms, true)) { $index[$cle] = $i; break; }
    }
    if ($index['nom'] < 0 || $index['email'] < 0) throw new ErreurClinique('Colonnes introuvables : la première ligne doit contenir « Nom » et « E-mail ».');
    $valeur = fn($l, $cle) => $index[$cle] >= 0 ? trim((string)($l[$index[$cle]] ?? '')) : '';
    $resultat = [];
    for ($i = 1; $i < count($lignes); $i++) {
        $l = $lignes[$i];
        $x = ['ligne' => $i + 1, 'nom' => $valeur($l, 'nom'), 'email' => nettoyerEmailClinique($valeur($l, 'email')), 'ville' => $valeur($l, 'ville'), 'contact' => $valeur($l, 'contact'), 'adresse' => $valeur($l, 'adresse'), 'telephone' => $valeur($l, 'telephone')];
        // La ligne d'exemple du modèle n'est jamais importée.
        if (mb_stripos($x['nom'], 'Exemple :') === 0 || mb_strtolower($x['email']) === 'bewerbung@klinik-beispiel.de') continue;
        if ($x['nom'] || $x['email'] || $x['ville'] || $x['contact']) $resultat[] = $x;
    }
    return $resultat;
}

// Import : ajoute les nouvelles cliniques, ignore les doublons et les e-mails invalides.
function importerExcelCliniques(string $octets): array
{
    $lignes = lireExcelCliniques($octets);
    if (!count($lignes)) throw new ErreurClinique('Le fichier ne contient aucune clinique : remplissez au moins une ligne sous les en-têtes (Nom et E-mail), puis importez-le à nouveau.');
    $liste = chargerCliniques();
    $ajoutees = 0;
    $ignorees = [];
    foreach ($lignes as $l) {
        if (!emailValideClinique($l['email'])) { $ignorees[] = "Ligne {$l['ligne']} ({$l['nom']}" . ($l['nom'] ? '' : 'sans nom') . ") : e-mail invalide « {$l['email']} »"; continue; }
        if (doublonClinique($liste, $l['email'])) { $ignorees[] = "Ligne {$l['ligne']} : {$l['email']} existe déjà"; continue; }
        $liste[] = array_merge(['id' => bin2hex(random_bytes(16))], nettoyerClinique(array_merge($l, ['actif' => true])), ['creeLe' => gmdate('Y-m-d\TH:i:s.v\Z')]);
        $ajoutees++;
    }
    if ($ajoutees) sauverCliniques($liste);
    return ['ajoutees' => $ajoutees, 'ignorees' => $ignorees];
}

// Fichier modèle à remplir pour importer des cliniques.
function genererModeleCliniques(): string
{
    $classeur = new Spreadsheet();
    $feuille = $classeur->getActiveSheet();
    $feuille->setTitle('Cliniques');
    $feuille->fromArray([
        ['Nom', 'E-mail', 'Ville', 'Contact', 'Adresse', 'Téléphone'],
        ['Exemple : Klinik Beispiel (à remplacer ou supprimer)', 'bewerbung@klinik-beispiel.de', 'Hamburg', 'Frau Schmidt', 'Musterstraße 1, 20095 Hamburg', '+49 40 000000'],
    ], null, 'A1');
    foreach (['A' => 48, 'B' => 34, 'C' => 18, 'D' => 18, 'E' => 34, 'F' => 18] as $col => $w) $feuille->getColumnDimension($col)->setWidth($w);

    $aide = $classeur->createSheet();
    $aide->setTitle('Mode d’emploi');
    $aide->fromArray([
        ['Mode d’emploi'],
        ['1. Remplissez la feuille « Cliniques » : une clinique par ligne, sans toucher à la première ligne (les titres).'],
        ['2. Seuls le Nom et l’E-mail sont obligatoires. Ville, Contact (nom de la personne à qui s’adresser), Adresse et Téléphone sont facultatifs.'],
        ['3. Supprimez la ligne d’exemple avant d’importer.'],
        ['4. Enregistrez le fichier, puis dans le logiciel : Cliniques, Importer un fichier Excel.'],
        ['Les cliniques déjà présentes (même adresse e-mail) et les lignes sans adresse valide sont ignorées.'],
    ], null, 'A1');
    $aide->getColumnDimension('A')->setWidth(110);
    $classeur->setActiveSheetIndex(0);

    $tmp = tempnam(sys_get_temp_dir(), 'modele') . '.xlsx';
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($classeur))->save($tmp);
    $octets = file_get_contents($tmp);
    @unlink($tmp);
    return $octets;
}
