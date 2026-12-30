<?php
// Port de src/candidats.js : scan du dossier des candidats, CRUD, documents, gel/archive/suppression.
declare(strict_types=1);

require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/distant.php';
require_once __DIR__ . '/Cliniques.php';
require_once __DIR__ . '/Extraction.php';
require_once __DIR__ . '/ImagePdf.php';
require_once __DIR__ . '/AccesCandidats.php';

const EXTENSIONS_DOC = ['.pdf', '.docx', '.txt'];
// « traduction » (BAC traduit) est obligatoire pour qu'un dossier soit complet ; « bac » (non
// traduit) est désormais facultatif, mais reste affiché séparément (voir plus bas).
// « fiche » est facultative : sans elle, l'IA s'appuie sur le CV et les informations saisies.
const TYPES_DOC = ['traduction', 'langue', 'cv'];
const LIBELLES_DOC = ['bac' => 'BACC', 'langue' => 'Langue', 'cv' => 'CV', 'fiche' => 'Fiche', 'traduction' => 'Traduction du BACC', 'passeport' => 'Passeport'];

// À la création d'un candidat : prépare tout de suite ses 3 sous-dossiers de travail sur l'espace
// web (demandé par le patron), même si aucun document n'est encore déposé. Ne bloque jamais la
// création du candidat si l'espace en ligne est momentanément injoignable.
const SOUS_DOSSIERS_ESPACE_CANDIDAT = ['perso', 'candidatures', 'demande de visa'];
function creerSousDossiersEspaceCandidat(string $nomDossier): void
{
    foreach (SOUS_DOSSIERS_ESPACE_CANDIDAT as $sd) {
        try {
            $chemin = "candidats/$nomDossier/$sd/.conserver";
            televerserFichierDistant($chemin, '');
            supprimerFichierDistant($chemin);
        } catch (Throwable $e) { /* espace en ligne injoignable pour l'instant : pas bloquant */ }
    }
}

// Ordre important : « traduction » avant « bac », « fiche » avant le reste.
const MOTS_CLES_DOC = [
    ['traduction', ['traduction', 'translation', 'ubersetzung', 'uebersetzung']],
    ['fiche', ['fiche']],
    ['langue', ['certificat', 'langue', 'goethe', 'telc', 'osd', 'delf', 'tcf', 'sprachzertifikat']],
    ['cv', ['cv', 'curriculum', 'lebenslauf']],
    ['passeport', ['passeport', 'passport', 'reisepass']],
    ['bac', ['bac', 'baccalaureat', 'diplome', 'abitur']],
];

function typeDeFichier(string $nomFichier): ?string
{
    $ext = strtolower('.' . pathinfo($nomFichier, PATHINFO_EXTENSION));
    if (!in_array($ext, EXTENSIONS_DOC, true)) return null;
    $base = pathinfo($nomFichier, PATHINFO_FILENAME);
    $jetons = array_values(array_filter(preg_split('/[^a-z0-9]+/', sansAccents($base))));
    foreach (MOTS_CLES_DOC as [$type, $mots]) {
        foreach ($jetons as $j) foreach ($mots as $m) if (str_starts_with($j, $m)) return $type;
    }
    return null;
}

function dossierRedactions(): string { global $config; return $config['dossierData'] . '/redactions'; }
function fichierRedaction(string $id): string { return dossierRedactions() . "/$id.json"; }
function lireRedaction(string $id): ?array { return lireJson(fichierRedaction($id), null); }
function ecrireRedaction(string $id, array $r): void { ecrireJson(fichierRedaction($id), $r); }

function fichierMetaCandidats(): string { global $config; return $config['dossierData'] . '/candidats-meta.json'; }
function lireMetaCandidats(): array { return lireJson(fichierMetaCandidats(), []); }
function ecrireMetaCandidats(array $m): void { ecrireJson(fichierMetaCandidats(), $m); }

const STATUTS_CANDIDAT = ['actif' => 'Actif', 'presente' => 'Candidaté', 'gele' => 'Gelé', 'archive' => 'Archivé'];

const CHAMPS_INFOS = [
    ['nom', 'Nom'], ['prenom', 'Prénom'], ['sexe', 'Sexe'], ['naissance', 'Date de naissance'], ['nationalite', 'Nationalité'],
    ['niveauLangue', 'Niveau de langue'], ['adresse', 'Adresse'], ['telephone', 'Téléphone'], ['email', 'E-mail'], ['motivation', 'Motivation'],
    ['experiences', 'Expérience en matière de soins'],
    ['immigration', "Assistance technique pour la procédure d'immigration"],
    ['placeEcole', "Disponibilité d'une place dans une école de formation"],
    ['placeClinique', "Disponibilité d'une place dans une clinique"],
];

class ErreurCandidat extends Exception
{
    public int $statusCode;
    public function __construct(string $message, int $status = 400) { parent::__construct($message); $this->statusCode = $status; }
}

// Scanne le dossier des candidats.
function listerCandidats(): array
{
    global $config;
    $racine = $config['dossierCandidats'];
    if (!is_dir($racine)) return [];
    // Un seul aller-retour vers la base en ligne pour tout ce que la liste va lire, y compris la lettre
    // de CHAQUE candidat (avant : un appel par candidat, ~0,2 s chacun, soit ~7 s pour la liste).
    $clesRedactions = [];
    foreach (scandir($racine) as $n) {
        if ($n !== '.' && $n !== '..' && !str_starts_with($n, '.') && is_dir("$racine/$n")) $clesRedactions[] = 'redactions/' . slug($n) . '.json';
    }
    precharger(array_merge(['candidats-meta.json', 'envois.json', 'cliniques.json', 'acces-candidats.json'], $clesRedactions));
    $candidats = [];
    $vus = [];
    $metas = lireMetaCandidats();
    $modeActuel = 'smtp';
    $envois = lireJson($config['dossierData'] . '/envois.json', []);
    // Réponses par candidat, même règle que les statistiques : une clinique qui a répondu compte une
    // fois (même si elle a écrit plusieurs mails), et les accusés de réception ne comptent pas.
    $candidatDeLEnvoi = [];
    foreach ($envois as $e) if (($e['statut'] ?? '') === 'envoye') $candidatDeLEnvoi[$e['id']] = $e['candidat'] ?? '';
    $envoisAvecReponse = [];
    foreach (lireJson($config['dossierData'] . '/reponses.json', []) as $r) {
        if (($r['categorie'] ?? '') === 'Accusé de réception' || !isset($candidatDeLEnvoi[$r['envoiId'] ?? ''])) continue;
        $envoisAvecReponse[$candidatDeLEnvoi[$r['envoiId']]][$r['envoiId']] = true;
    }
    $actives = [];
    try { $actives = array_values(array_filter(lireCliniques()['cliniques'], fn($k) => $k['valide'] && $k['actif'])); } catch (Throwable $e) { /* liste illisible : on ignore */ }

    $dossiers = array_values(array_filter(scandir($racine), fn($n) => $n !== '.' && $n !== '..' && !str_starts_with($n, '.') && is_dir("$racine/$n")));
    foreach ($dossiers as $nomEntree) {
        $dossier = "$racine/$nomEntree";
        $documents = [];
        $fichiers = array_values(array_filter(scandir($dossier), fn($f) => $f !== '.' && $f !== '..'));
        sort($fichiers);
        foreach ($fichiers as $f) {
            $type = typeDeFichier($f);
            if ($type && empty($documents[$type]) && is_file("$dossier/$f")) $documents[$type] = $f;
        }
        $id = slug($nomEntree);
        while (in_array($id, $vus, true)) $id .= '-2';
        $vus[] = $id;
        $manquants = array_values(array_filter(TYPES_DOC, fn($t) => empty($documents[$t])));
        $red = lireRedaction($id);
        $etat = 'Document manquant';
        if (!count($manquants)) {
            $etat = ($red['statut'] ?? null) === 'validee' ? 'Lettre validée' : ($red ? 'Lettre générée' : 'Lettre à générer');
        }
        $meta = $metas[$id] ?? [];
        $dejaEnvoyes = array_map(fn($e) => mb_strtolower($e['email']),
            array_values(array_filter($envois, fn($e) => ($e['candidat'] ?? null) === $id && $e['statut'] === 'envoye' && $e['mode'] === $modeActuel)));
        $duMode = array_values(array_filter($envois, fn($e) => ($e['candidat'] ?? null) === $id && $e['statut'] === 'envoye' && $e['mode'] === $modeActuel));
        $restantes = count(array_filter($actives, fn($k) => !in_array(mb_strtolower($k['email']), $dejaEnvoyes, true)));
        $situation = in_array($meta['statut'] ?? null, ['archive', 'gele'], true) ? $meta['statut']
            : (count($actives) && !$restantes ? 'presente' : 'actif');
        $docsSortie = [];
        foreach (array_merge(TYPES_DOC, ['fiche', 'bac', 'passeport']) as $t) {
            $docsSortie[$t] = ['present' => !empty($documents[$t]), 'fichier' => $documents[$t] ?? null];
        }
        $dates = array_map(fn($e) => $e['date'], $duMode);
        sort($dates);
        $candidats[] = [
            'id' => $id,
            'nom' => $meta['nom'] ?? $nomEntree,
            'nomDossier' => $nomEntree,
            'situation' => $situation,
            'situationLibelle' => STATUTS_CANDIDAT[$situation],
            'motifStatut' => in_array($situation, ['gele', 'archive'], true) ? ($meta['statutMotif'] ?? '') : '',
            'dateStatut' => in_array($situation, ['gele', 'archive'], true) ? ($meta['statutDate'] ?? null) : null,
            'dossier' => $dossier,
            'documents' => $docsSortie,
            'manquants' => array_map(fn($t) => LIBELLES_DOC[$t], array_values($manquants)),
            'etat' => $etat,
            'statut' => $red['statut'] ?? null,
            'aRegenerer' => !empty($red['aRegenerer']),
            'acces' => accesPublic($id),
            'accesPret' => accesPret($id),
            'candidatures' => count($duMode),
            'cliniquesContactees' => count(array_unique(array_map(fn($e) => mb_strtolower($e['email']), $duMode))),
            'cliniquesActives' => count($actives),
            'cliniquesRestantes' => $restantes,
            'dernierEnvoi' => end($dates) ?: null,
            'envois' => count(array_filter($envois, fn($e) => ($e['candidat'] ?? null) === $id && $e['statut'] === 'envoye')),
            'reponses' => count($envoisAvecReponse[$id] ?? []),
        ];
    }
    usort($candidats, fn($a, $b) => strcoll($a['nom'], $b['nom']));
    return $candidats;
}

function trouverCandidat(string $id): ?array
{
    foreach (listerCandidats() as $c) if ($c['id'] === $id) return $c;
    return null;
}

function cheminDocument(array $candidat, string $type): ?string
{
    $f = $candidat['documents'][$type]['fichier'] ?? null;
    return $f ? $candidat['dossier'] . '/' . $f : null;
}

// ---------- Création de candidats et dépôt de documents depuis l'interface ----------
const NOMS_FICHIERS_DOC = [
    'bac' => 'Abitur', 'langue' => 'Sprachzertifikat', 'cv' => 'Tabellarischer Lebenslauf', 'fiche' => 'fiche',
    'traduction' => 'Abitur_Uebersetzung', 'passeport' => 'Reisepass',
];

function nettoyerNomCandidat(?string $s): string
{
    $s = (string)($s ?? '');
    $s = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]/', '', $s);
    $s = preg_replace('/\s+/', ' ', $s);
    return trim($s, " .\t\n\r\0\x0B");
}
function dansDossierCandidats(string $chemin): bool
{
    global $config;
    $racine = rtrim(realpath($config['dossierCandidats']) ?: $config['dossierCandidats'], '/\\');
    $cible = str_starts_with($chemin, $racine) ? $chemin : $racine . DIRECTORY_SEPARATOR . ltrim(str_replace($racine, '', $chemin), '/\\');
    return str_starts_with(str_replace('\\', '/', $cible), str_replace('\\', '/', $racine) . '/') || str_replace('\\', '/', $cible) === str_replace('\\', '/', $racine);
}

// Le 3e élément (optionnel) marque un champ comme facultatif : les 3 derniers (immigration,
// placeEcole, placeClinique) ne sont plus obligatoires pour créer un candidat.
const NIVEAUX_LANGUE = ['B1', 'B2'];

const CHAMPS_FICHE_CREATION = [
    ['sexe', 'Sexe', false], ['naissance', 'Date de naissance', false], ['nationalite', 'Nationalité', false], ['niveauLangue', 'Niveau de langue', false], ['adresse', 'Adresse', false],
    ['telephone', 'Téléphone', true], ['email', 'E-mail', false], ['motivation', 'Motivation', false], ['experiences', 'Expérience en matière de soins', false],
    ['immigration', "Assistance technique pour la procédure d'immigration", true],
    ['placeEcole', "Disponibilité d'une place dans une école de formation", true],
    ['placeClinique', "Disponibilité d'une place dans une clinique", true],
];

// Crée le dossier « NOM Prénom » (et fiche.txt si des informations sont données).
function creerCandidatService(string $nom, string $prenom, array $fiche = []): array
{
    global $config;
    $n = mb_strtoupper(nettoyerNomCandidat($nom));
    $p = nettoyerNomCandidat($prenom);
    if ($n === '' || $p === '') throw new ErreurCandidat('Le nom et le prénom sont obligatoires.');
    $nomDossier = "$n $p";
    $dossier = $config['dossierCandidats'] . '/' . $nomDossier;
    if (!dansDossierCandidats($dossier)) throw new ErreurCandidat('Nom de candidat invalide.');
    if (is_dir($dossier)) throw new ErreurCandidat("Le candidat « $nomDossier » existe déjà.", 409);
    // Tous les champs de la fiche sont obligatoires, sauf ceux marqués facultatifs ci-dessus (ou si
    // un fichier « Fiche » est déposé à la place : dans ce cas $fiche arrive volontairement vide
    // depuis le formulaire).
    // Le niveau de langue est demandé dans tous les cas, même avec un fichier « Fiche » : il arrive
    // alors seul dans $fiche et il est rangé dans les informations du candidat (pas dans fiche.txt,
    // qui serait en conflit avec le fichier déposé).
    $seulNiveau = count($fiche) === 1 && isset($fiche['niveauLangue']);
    if (count($fiche) && !$seulNiveau) {
        foreach (CHAMPS_FICHE_CREATION as [$cle, $lib, $facultatif]) {
            if (!$facultatif && trim((string)($fiche[$cle] ?? '')) === '') throw new ErreurCandidat("$lib : champ obligatoire.");
        }
    }
    if (count($fiche) && !in_array(trim((string)($fiche['niveauLangue'] ?? '')), NIVEAUX_LANGUE, true)) {
        throw new ErreurCandidat('Niveau de langue : choisissez B1 ou B2.');
    }
    mkdir($dossier, 0777, true);
    creerSousDossiersEspaceCandidat($nomDossier);
    $lignes = [];
    foreach (CHAMPS_FICHE_CREATION as [$cle, $lib]) {
        $v = trim((string)($fiche[$cle] ?? ''));
        if ($v === '') continue;
        $v = preg_replace('/\s*\n\s*/', ' ', $v);
        $v = mb_substr(trim($v), 0, $cle === 'motivation' ? 400 : 1500);
        $lignes[] = "$lib : $v";
    }
    if (count($lignes) && !$seulNiveau) {
        file_put_contents($dossier . '/fiche.txt', implode("\n", array_merge(["Nom : $n", "Prénom : $p"], $lignes)) . "\n");
    }
    foreach (listerCandidats() as $c) {
        if ($c['nom'] !== $nomDossier) continue;
        if ($seulNiveau) {
            $metas = lireMetaCandidats();
            $metas[$c['id']]['infos'] = array_merge($metas[$c['id']]['infos'] ?? [], ['niveauLangue' => trim($fiche['niveauLangue'])]);
            ecrireMetaCandidats($metas);
        }
        return $c;
    }
    throw new ErreurCandidat('Candidat créé mais introuvable (erreur interne).', 500);
}

// Enregistre (ou remplace) un document du candidat sous un nom reconnu automatiquement.
function enregistrerDocumentService(array $candidat, string $type, string $extension, string $contenu): string
{
    if (!isset(NOMS_FICHIERS_DOC[$type])) throw new ErreurCandidat('Type de document inconnu.');
    $ext = strtolower($extension);
    if (!in_array($ext, EXTENSIONS_DOC, true) && !in_array($ext, EXTENSIONS_IMAGE, true)) {
        throw new ErreurCandidat('Format non accepté : utilisez un fichier PDF, DOCX, TXT ou une image (JPG, PNG).');
    }
    if ($contenu === '') throw new ErreurCandidat('Le fichier est vide.');
    if (in_array($ext, EXTENSIONS_IMAGE, true)) {
        if ($type === 'fiche') throw new ErreurCandidat("La fiche doit être un texte (PDF, Word ou TXT) : une image ne peut pas être lue pour écrire la lettre. Remplissez la fiche dans le formulaire du candidat.");
        if (!typeImage($contenu)) throw new ErreurCandidat("Ce fichier n'est pas une image JPG ou PNG valide.");
        try { $contenu = imageEnPdf($contenu); } catch (Throwable $e) { throw new ErreurCandidat("Cette image n'a pas pu être convertie en PDF : essayez une autre photo."); }
        $ext = '.pdf';
    }
    if ($ext === '.pdf' && substr($contenu, 0, 5) !== '%PDF-') throw new ErreurCandidat("Ce fichier n'est pas un PDF valide.");
    if ($ext === '.docx' && substr($contenu, 0, 2) !== 'PK') throw new ErreurCandidat("Ce fichier n'est pas un document Word (.docx) valide.");
    $nom = NOMS_FICHIERS_DOC[$type] . $ext;
    $cible = $candidat['dossier'] . '/' . $nom;
    if (!dansDossierCandidats($cible)) throw new ErreurCandidat('Chemin invalide.');
    $ancien = $candidat['documents'][$type]['fichier'] ?? null;
    file_put_contents($cible, $contenu);
    if ($ancien && $ancien !== $nom && dansDossierCandidats($candidat['dossier'] . '/' . $ancien)) {
        @unlink($candidat['dossier'] . '/' . $ancien);
    }
    // Copie tout de suite sur l'espace web (perso = tous les documents du candidat) : immédiat à
    // chaque dépôt, pas besoin d'attendre une synchro périodique, pour que plusieurs postes partagent
    // les mêmes dossiers candidats. Ne bloque jamais l'enregistrement si l'espace en ligne est
    // momentanément injoignable.
    if (in_array($type, ['bac', 'langue', 'cv', 'fiche', 'traduction', 'passeport'], true)) {
        try { televerserFichierDistant('candidats/' . ($candidat['nomDossier'] ?? $candidat['nom']) . "/perso/$nom", $contenu); } catch (Throwable $e) { /* pas bloquant */ }
    }
    return $nom;
}

// ---------- Modifier, geler, archiver, supprimer ----------
function modifierCandidatService(string $id, array $donnees = []): array
{
    $c = trouverCandidat($id);
    if (!$c) throw new ErreurCandidat('Candidat introuvable.', 404);
    $nom = mb_strtoupper(nettoyerNomCandidat($donnees['nom'] ?? ''));
    $prenom = nettoyerNomCandidat($donnees['prenom'] ?? '');
    if ($nom === '' || $prenom === '') throw new ErreurCandidat('Le nom et le prénom sont obligatoires.');
    $affiche = "$nom $prenom";
    foreach (listerCandidats() as $x) {
        if ($x['id'] !== $id && mb_strtolower($x['nom']) === mb_strtolower($affiche)) {
            throw new ErreurCandidat("Un autre candidat s'appelle déjà « $affiche ».", 409);
        }
    }
    $infos = [];
    foreach (CHAMPS_INFOS as [$k, ]) {
        $v = preg_replace('/\s+/', ' ', trim((string)($donnees[$k] ?? '')));
        $v = mb_substr($v, 0, $k === 'motivation' ? 400 : 1500);
        if ($v !== '') $infos[$k] = $v;
    }
    $infos['nom'] = $nom;
    $infos['prenom'] = $prenom;
    $metas = lireMetaCandidats();
    $change = json_encode($metas[$id]['infos'] ?? []) !== json_encode($infos);
    $metas[$id] = array_merge($metas[$id] ?? [], ['nom' => $affiche, 'infos' => $infos]);
    ecrireMetaCandidats($metas);
    $r = lireRedaction($id);
    if ($r && $change) {
        $r['statut'] = 'generee';
        $r['aRegenerer'] = true;
        unset($r['dateValidation'], $r['validationAuto']);
        ecrireRedaction($id, $r);
    }
    return ['candidat' => trouverCandidat($id), 'lettreAReviser' => (bool)($r && $change)];
}

function changerStatutCandidat(string $id, string $situation, string $motif = ''): array
{
    if (!in_array($situation, ['actif', 'gele', 'archive'], true)) throw new ErreurCandidat('Statut inconnu.');
    if (!trouverCandidat($id)) throw new ErreurCandidat('Candidat introuvable.', 404);
    $motif = mb_substr(trim($motif), 0, 500);
    if ($situation !== 'actif' && $motif === '') throw new ErreurCandidat($situation === 'gele' ? 'Indiquez le motif du gel.' : "Indiquez le motif de l'archivage.");
    $metas = lireMetaCandidats();
    $metas[$id] = $metas[$id] ?? [];
    if ($situation === 'actif') {
        unset($metas[$id]['statut'], $metas[$id]['statutMotif'], $metas[$id]['statutDate']);
    } else {
        $metas[$id]['statut'] = $situation;
        $metas[$id]['statutMotif'] = $motif;
        $metas[$id]['statutDate'] = gmdate('Y-m-d\TH:i:s\Z');
    }
    ecrireMetaCandidats($metas);
    return trouverCandidat($id);
}

// Supprime un candidat : son dossier est déplacé dans data/corbeille (récupérable).
function supprimerCandidatService(string $id): array
{
    global $config;
    $c = trouverCandidat($id);
    if (!$c) throw new ErreurCandidat('Candidat introuvable.', 404);
    if (!dansDossierCandidats($c['dossier'])) throw new ErreurCandidat('Dossier invalide.');
    $corbeille = $config['dossierData'] . '/corbeille';
    if (!is_dir($corbeille)) mkdir($corbeille, 0777, true);
    $horodatage = str_replace(':', '-', gmdate('Y-m-d\TH-i-s.v\Z'));
    $cible = $corbeille . '/' . basename($c['dossier']) . '__' . $horodatage;
    if (!@rename($c['dossier'], $cible)) {
        copierDossierRecursif($c['dossier'], $cible);
        supprimerDossierRecursif($c['dossier']);
    }
    if (file_exists(fichierRedaction($id))) {
        copy(fichierRedaction($id), $cible . '/redaction.json');
        @unlink(fichierRedaction($id));
    }
    supprimerAcces($id);
    // Un futur candidat du même nom ne doit pas hériter de cette signature.
    $signature = $config['dossierData'] . "/signatures/$id.json";
    if (lireJson($signature, null) !== null) ecrireJson($signature, null);
    $metas = lireMetaCandidats();
    unset($metas[$id]);
    ecrireMetaCandidats($metas);
    return ['corbeille' => $cible, 'nom' => $c['nom']];
}

function copierDossierRecursif(string $src, string $dst): void
{
    mkdir($dst, 0777, true);
    foreach (scandir($src) as $f) {
        if ($f === '.' || $f === '..') continue;
        $s = "$src/$f"; $d = "$dst/$f";
        if (is_dir($s)) copierDossierRecursif($s, $d); else copy($s, $d);
    }
}
function supprimerDossierRecursif(string $dir): void
{
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = "$dir/$f";
        if (is_dir($p)) supprimerDossierRecursif($p); else @unlink($p);
    }
    @rmdir($dir);
}

// Lit tous les documents d'un candidat. Retourne textes, infos de fiche et avertissements.
function lireDossierCandidat(array $candidat): array
{
    $textes = [];
    $documents = [];
    $avertissements = [];
    foreach (['fiche', 'cv', 'bac', 'langue'] as $type) {
        $chemin = cheminDocument($candidat, $type);
        if (!$chemin) continue;
        $r = extraireTexte($chemin);
        $textes[$type] = $r['texte'];
        $documents[] = ['type' => $type, 'libelle' => LIBELLES_DOC[$type], 'fichier' => $candidat['documents'][$type]['fichier'], 'caracteres' => mb_strlen($r['texte']), 'scanne' => $r['texte'] === ''];
        if ($r['avertissement']) $avertissements[] = $r['avertissement'];
    }
    $fiche = analyserFiche($textes['fiche'] ?? '', $candidat['nomDossier'] ?? $candidat['nom']);
    $infos = lireMetaCandidats()[$candidat['id']]['infos'] ?? null;
    if ($infos) {
        $lignes = [];
        foreach (CHAMPS_INFOS as [$k, $lib]) if (!empty($infos[$k])) $lignes[] = "$lib : {$infos[$k]}";
        if (count($lignes)) {
            $textes['fiche'] = trim(($textes['fiche'] ?? '') . "\n\nINFORMATIONS MISES À JOUR (elles priment sur tout ce qui précède) :\n" . implode("\n", $lignes));
            $sur = analyserFiche(implode("\n", $lignes), '');
            foreach (CHAMPS_INFOS as [$k, ]) if (!empty($infos[$k])) $fiche[$k] = $sur[$k] ?? $infos[$k];
            if (!empty($infos['sexe'])) { $fiche['feminin'] = $sur['feminin']; $fiche['masculin'] = $sur['masculin']; }
        }
    }
    return ['textes' => $textes, 'fiche' => $fiche, 'documents' => $documents, 'avertissements' => $avertissements];
}
