<?php
// Port de src/config.js : réglages fusionnés .env + data/reglages.json (l'interface fait foi ensuite).
declare(strict_types=1);

require_once __DIR__ . '/stockage.php';

if (!defined('RACINE')) define('RACINE', dirname(__DIR__, 2)); // redéfini par les tests

function chargerEnv(string $fichier): array
{
    $valeurs = [];
    if (!file_exists($fichier)) return $valeurs;
    foreach (file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ligne) {
        $ligne = trim($ligne);
        if ($ligne === '' || str_starts_with($ligne, '#')) continue;
        if (!str_contains($ligne, '=')) continue;
        [$cle, $valeur] = explode('=', $ligne, 2);
        $valeurs[trim($cle)] = trim($valeur);
    }
    return $valeurs;
}

$GLOBALS['__env'] = chargerEnv(RACINE . '/.env');

function env(string $cle, string $defaut = ''): string
{
    $v = $GLOBALS['__env'][$cle] ?? null;
    return ($v === null || $v === '') ? $defaut : $v;
}
function nombreEnv(string $cle, $defaut)
{
    $v = env($cle, '');
    if ($v === '' || !is_numeric($v)) return $defaut;
    return $v + 0;
}
function cheminEnv(string $cle, string $defaut): string
{
    $v = env($cle, $defaut);
    return str_starts_with($v, '/') || preg_match('/^[A-Za-z]:/', $v) ? $v : RACINE . '/' . ltrim($v, './');
}

$config = [
    'port' => (int)nombreEnv('PORT', 3000),
    'dossierCandidats' => cheminEnv('DOSSIER_CANDIDATS', './candidats'),
    'fichierCliniques' => cheminEnv('FICHIER_CLINIQUES', './cliniques.xlsx'),
    'dossierData' => cheminEnv('DOSSIER_DATA', './data'),
    'dossierSortie' => cheminEnv('DOSSIER_SORTIE', './sortie'),

    'iaFournisseur' => 'ollama', // l'IA est toujours installée sur l'ordinateur : aucune IA en ligne
    'iaUrl' => env('IA_URL', ''),
    'iaModele' => env('IA_MODELE', 'llama3.1:8b'),
    'iaModeleSecours' => env('IA_MODELE_SECOURS', ''),
    'iaModeleReponses' => env('IA_MODELE_REPONSES', ''),
    'iaModeleAgent' => '', // assistant : vide = le même modèle que les lettres
    'agentOutilsDesactives' => [], // outils de l'assistant coupés par l'administrateur
    'iaTemperature' => (float)nombreEnv('IA_TEMPERATURE', 0.4),
    'iaDelaiSecondes' => (int)nombreEnv('IA_DELAI_SECONDES', 900), // IA locale sur processeur : ~6-7 min par lettre

    'modeEnvoi' => 'smtp',
    'smtpHote' => env('SMTP_HOTE', 'smtp.gmail.com'),
    'smtpPort' => (int)nombreEnv('SMTP_PORT', 465),
    'smtpSecurise' => strtolower(env('SMTP_SECURISE', 'true')) !== 'false',
    'smtpUtilisateur' => env('SMTP_UTILISATEUR', ''),
    'smtpMotDePasse' => env('SMTP_MOT_DE_PASSE', ''),
    'expediteurNom' => env('EXPEDITEUR_NOM', ''),
    'expediteurEmail' => env('EXPEDITEUR_EMAIL', ''),
    'repondreAuCandidat' => strtolower(env('REPONDRE_AU_CANDIDAT', 'false')) === 'true',

    'imapHote' => env('IMAP_HOTE', 'imap.gmail.com'),
    'imapPort' => (int)nombreEnv('IMAP_PORT', 993),

    'pauseSecondes' => (int)nombreEnv('PAUSE_SECONDES', 30),
    'limiteJour' => (int)nombreEnv('LIMITE_JOUR', 200),
    'verifMinutes' => (int)nombreEnv('VERIF_MINUTES', 30),

    'espaceAuto' => true, // copie automatique des documents (CV, lettres envoyées) sur l'espace en ligne : activée par défaut pour que plusieurs postes partagent les mêmes documents dès l'installation
];
$config['messagerie'] = preg_match('/gmail\.com$/i', $config['smtpHote']) ? 'gmail' : 'autre';

const SECRETS = ['smtpMotDePasse'];
const CLES = [
    'iaUrl', 'iaModele', 'iaModeleSecours', 'iaModeleReponses', 'iaModeleAgent', 'agentOutilsDesactives', 'iaTemperature', 'iaDelaiSecondes',
    'modeEnvoi', 'messagerie', 'smtpHote', 'smtpPort', 'smtpSecurise', 'smtpUtilisateur', 'smtpMotDePasse',
    'expediteurNom', 'expediteurEmail', 'repondreAuCandidat', 'imapHote', 'imapPort',
    'pauseSecondes', 'limiteJour', 'verifMinutes', 'dossierCandidats', 'espaceAuto',
];

function fichierReglages(): string
{
    global $config;
    return $config['dossierData'] . '/reglages.json';
}

// Réglages communs à tous les postes (base en ligne) : ce que l'administrateur règle sur une machine
// s'applique partout. Les autres (adresse de l'IA locale, dossier des candidats...) restent propres au poste.
const CLES_PARTAGEES = [
    'iaModele', 'iaModeleSecours', 'iaModeleReponses', 'iaModeleAgent', 'agentOutilsDesactives', 'iaTemperature', 'iaDelaiSecondes',
    'pauseSecondes', 'limiteJour', 'verifMinutes', 'espaceAuto',
];
function fichierReglagesPartages(): string { global $config; return $config['dossierData'] . '/reglages-partages.json'; }
function fichierCacheReglagesPartages(): string { global $config; return $config['dossierData'] . '/reglages-partages-cache.json'; }

function chargerReglages(): void
{
    global $config;
    $j = lireJson(fichierReglages(), null);
    if (is_array($j)) foreach (CLES as $k) if (isset($j[$k])) $config[$k] = $j[$k];
    chargerReglagesPartages();
}

// Copie locale relue en ligne au plus une fois par minute (pas un appel réseau à chaque page) ;
// hors ligne, on garde la dernière copie connue.
function chargerReglagesPartages(): void
{
    global $config;
    $cache = json_decode((string)@file_get_contents(fichierCacheReglagesPartages()), true);
    $valeurs = is_array($cache['valeurs'] ?? null) ? $cache['valeurs'] : null;
    if ($valeurs === null || time() - (int)($cache['lu'] ?? 0) > 60) {
        try {
            $valeurs = lireJson(fichierReglagesPartages(), null) ?? [];
            @file_put_contents(fichierCacheReglagesPartages(), json_encode(['lu' => time(), 'valeurs' => $valeurs]));
        } catch (Throwable $e) { /* base en ligne injoignable : dernière copie connue */ }
    }
    if (is_array($valeurs)) foreach (CLES_PARTAGEES as $k) if (array_key_exists($k, $valeurs)) $config[$k] = $valeurs[$k];
}
chargerReglages();

// Valeurs affichées dans l'interface : les secrets ne sortent jamais du serveur.
function reglagesPublics(): array
{
    global $config;
    $valeurs = [];
    foreach (CLES as $k) if (!in_array($k, SECRETS, true)) $valeurs[$k] = $config[$k];
    $secrets = [];
    foreach (SECRETS as $k) $secrets[$k] = !empty($config[$k]);
    return ['valeurs' => $valeurs, 'secrets' => $secrets];
}

class ErreurReglage extends Exception {}

function entierReglage($v, int $min, int $max, string $libelle): int
{
    if (!is_numeric($v) || $v < $min || $v > $max) throw new ErreurReglage("$libelle : indiquez un nombre entre $min et $max.");
    return (int)round((float)$v);
}
function adresseReglage($v, string $libelle, bool $obligatoire = false): string
{
    $s = trim((string)($v ?? ''));
    if ($s === '') { if ($obligatoire) throw new ErreurReglage("$libelle : champ obligatoire."); return ''; }
    if (!preg_match('/^[^\s@<>(),;:"]+@[^\s@<>(),;:"]+\.[^\s@<>(),;:"]{2,}$/', $s)) throw new ErreurReglage("$libelle : adresse e-mail non valide.");
    return $s;
}

// Valide et enregistre un ensemble de réglages. $patch peut être partiel.
// Pour un secret, une valeur vide signifie « inchangé » ; effacer:['smtpMotDePasse'] le supprime.
function enregistrerReglages(array $patch = []): array
{
    global $config;
    $n = [];
    foreach (CLES as $k) $n[$k] = $config[$k];
    foreach (CLES as $k) {
        if (!array_key_exists($k, $patch)) continue;
        if (in_array($k, SECRETS, true) && trim((string)$patch[$k]) === '') continue;
        $n[$k] = $patch[$k];
    }
    foreach (($patch['effacer'] ?? []) as $k) if (in_array($k, SECRETS, true)) $n[$k] = '';

    // L'IA est toujours installée sur l'ordinateur : aucune adresse extérieure n'est acceptée.
    $n['iaUrl'] = trim((string)($n['iaUrl'] ?? ''));
    if ($n['iaUrl'] !== '') {
        $hote = parse_url($n['iaUrl'], PHP_URL_HOST) ?? '';
        if (!in_array($hote, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new ErreurReglage("Adresse du service d'IA : elle doit rester sur cet ordinateur (localhost).");
        }
    }
    $n['iaModele'] = mb_substr(trim((string)($n['iaModele'] ?? '')), 0, 120);
    $n['iaModeleSecours'] = mb_substr(trim((string)($n['iaModeleSecours'] ?? '')), 0, 120);
    $n['iaModeleReponses'] = mb_substr(trim((string)($n['iaModeleReponses'] ?? '')), 0, 120);
    $n['iaModeleAgent'] = mb_substr(trim((string)($n['iaModeleAgent'] ?? '')), 0, 120);
    $n['agentOutilsDesactives'] = array_values(array_unique(array_filter((array)($n['agentOutilsDesactives'] ?? []), fn($o) => is_string($o) && preg_match('/^[a-z_]{1,60}$/', $o))));
    if ($n['iaModele'] === '') throw new ErreurReglage("Choisissez le modèle d'IA qui écrit les lettres.");
    $t = $n['iaTemperature'] ?? null;
    if (!is_numeric($t) || $t < 0 || $t > 1) throw new ErreurReglage('Style de rédaction : valeur non valide.');
    $n['iaTemperature'] = round((float)$t * 100) / 100;
    $n['iaDelaiSecondes'] = entierReglage($n['iaDelaiSecondes'], 10, 3600, "Temps d'attente de l'IA");

    $n['modeEnvoi'] = 'smtp';
    if (!in_array($n['messagerie'], ['gmail', 'autre'], true)) throw new ErreurReglage('Choisissez votre messagerie.');
    $n['smtpUtilisateur'] = adresseReglage($n['smtpUtilisateur'], "Adresse e-mail de la messagerie");
    $n['smtpMotDePasse'] = preg_replace('/\s+/', '', (string)($n['smtpMotDePasse'] ?? ''));
    $n['expediteurNom'] = mb_substr(trim((string)($n['expediteurNom'] ?? '')), 0, 100);
    $n['expediteurEmail'] = adresseReglage($n['expediteurEmail'], "Adresse d'expédition");
    $n['repondreAuCandidat'] = $n['repondreAuCandidat'] === true || $n['repondreAuCandidat'] === 'true';
    if ($n['messagerie'] === 'gmail') {
        $n['smtpHote'] = 'smtp.gmail.com'; $n['smtpPort'] = 465; $n['smtpSecurise'] = true;
        $n['imapHote'] = 'imap.gmail.com'; $n['imapPort'] = 993;
    } else {
        $n['smtpHote'] = trim((string)($n['smtpHote'] ?? ''));
        $n['imapHote'] = trim((string)($n['imapHote'] ?? ''));
        if ($n['smtpHote'] === '') throw new ErreurReglage("Serveur d'envoi : champ obligatoire pour une autre messagerie.");
        $n['smtpPort'] = entierReglage($n['smtpPort'], 1, 65535, "Port d'envoi");
        $n['imapPort'] = entierReglage($n['imapPort'], 1, 65535, "Port de réception");
        $n['smtpSecurise'] = $n['smtpSecurise'] === true || $n['smtpSecurise'] === 'true';
    }
    $n['pauseSecondes'] = entierReglage($n['pauseSecondes'], 0, 600, 'Délai entre deux e-mails');
    $n['limiteJour'] = entierReglage($n['limiteJour'], 1, 2000, "Nombre maximum d'e-mails par jour et par candidat");
    $n['verifMinutes'] = entierReglage($n['verifMinutes'], 1, 1440, 'Lecture des réponses');

    $dossier = trim((string)($n['dossierCandidats'] ?? ''));
    if ($dossier === '') throw new ErreurReglage('Dossier des candidats : champ obligatoire.');
    $n['dossierCandidats'] = str_starts_with($dossier, '/') || preg_match('/^[A-Za-z]:/', $dossier) ? $dossier : RACINE . '/' . ltrim($dossier, './');
    if (!is_dir($n['dossierCandidats']) && !@mkdir($n['dossierCandidats'], 0777, true)) {
        throw new ErreurReglage('Dossier des candidats : impossible de l\'utiliser, vérifiez l\'emplacement.');
    }

    $n['espaceAuto'] = $n['espaceAuto'] === true || $n['espaceAuto'] === 'true';

    foreach ($n as $k => $v) $config[$k] = $v;
    if (!is_dir($config['dossierData'])) mkdir($config['dossierData'], 0777, true);
    $aEcrire = [];
    foreach (CLES as $k) $aEcrire[$k] = $config[$k];
    ecrireJson(fichierReglages(), $aEcrire);
    $partages = [];
    foreach (CLES_PARTAGEES as $k) $partages[$k] = $config[$k];
    try {
        ecrireJson(fichierReglagesPartages(), $partages);
        @file_put_contents(fichierCacheReglagesPartages(), json_encode(['lu' => time(), 'valeurs' => $partages]));
    } catch (Throwable $e) {
        throw new ErreurReglage("Réglages enregistrés sur ce poste, mais pas transmis aux autres postes (base en ligne injoignable) : réessayez d'enregistrer dans un instant.");
    }
    return reglagesPublics();
}
