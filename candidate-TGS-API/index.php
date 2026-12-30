<?php
// API CRUD (une route par table) pour la base « Candidate TGS », avec le micro-framework Flight.
// À déposer dans le MÊME dossier que Flight.php, Engine.php, autoload.php (déjà en ligne).
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// Si quelque chose casse plus bas, on veut un message JSON clair au lieu d'une page blanche (erreur 500 muette).
set_exception_handler(function (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'erreur' => 'Erreur serveur : ' . $e->getMessage(),
        'fichier' => basename($e->getFile()),
        'ligne' => $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
});
set_error_handler(function ($niveau, $message, $fichier, $ligne) {
    throw new ErrorException($message, 0, $niveau, $fichier, $ligne);
});
// Filet pour les erreurs vraiment fatales (ex. "Cannot redeclare class") que les handlers ci-dessus ne voient pas.
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        http_response_code(500);
        echo json_encode([
            'erreur' => 'Erreur fatale : ' . $e['message'],
            'fichier' => basename($e['file']),
            'ligne' => $e['line'],
        ], JSON_UNESCAPED_UNICODE);
    }
});

require __DIR__ . '/config.php';
require __DIR__ . '/autoload.php'; // charge Flight.php, Engine.php etc. automatiquement quand besoin

// --- HTTPS obligatoire, une fois tous les postes à jour (réglage EXIGER_HTTPS dans config.php) ---
// Certains hébergeurs terminent le HTTPS sur un serveur placé devant : ils l'indiquent par X-Forwarded-Proto.
$enHttps = (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
if (defined('EXIGER_HTTPS') && EXIGER_HTTPS && !$enHttps) {
    http_response_code(403);
    echo json_encode(['erreur' => "Connexion non sécurisée refusée : mettez l'application à jour."], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Jeton secret obligatoire sur CHAQUE appel (en-tête HTTP X-Jeton) ---
$jeton = $_SERVER['HTTP_X_JETON'] ?? '';
if (!is_string($jeton) || $jeton === '' || !hash_equals(JETON_API, $jeton)) {
    sleep(1); // ralentit les essais au hasard
    http_response_code(401);
    echo json_encode(['erreur' => 'Jeton refusé.']);
    exit;
}

// --- Connexion à la base (une seule, réutilisée pour tous les appels) ---
function bdd(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOTE . ';port=' . DB_PORT . ';dbname=' . DB_NOM . ';charset=utf8mb4',
            DB_UTILISATEUR, DB_MOT_DE_PASSE,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
    }
    return $pdo;
}

// --- Lit le corps JSON de la requête (POST/PUT) ---
function corpsJson(): array {
    $brut = file_get_contents('php://input');
    $d = json_decode($brut, true);
    return is_array($d) ? $d : [];
}

// --- Tables autorisées et leurs colonnes (liste blanche : sécurité contre l'injection de colonnes) ---
// Remarque : « utilisateurs » et « acces_candidats » (comptes, mots de passe) ne sont volontairement
// PAS exposées ici, même en lecture — elles restent uniquement sur l'ordinateur du bureau.
const TABLES = [
    'candidats'     => ['pk' => 'id',          'auto' => false, 'colonnes' => ['id','nom','prenom','sexe','naissance','nationalite','adresse','telephone','email','motivation','experiences','immigration','place_ecole','place_clinique','statut','dossier']],
    'redactions'    => ['pk' => 'candidat_id', 'auto' => false, 'colonnes' => ['candidat_id','objet','corps','lettre','statut','validation_auto','a_regenerer','fournisseur','modele','avertissements','valide_le']],
    'cliniques'     => ['pk' => 'id',          'auto' => false, 'colonnes' => ['id','nom','email','ville','adresse','telephone','contact','notes','actif','valide']],
    'phases'        => ['pk' => 'id',          'auto' => false, 'colonnes' => ['id','nom','mode','statut','gelee','renvoyer','debut','fin']],
    'phase_journal' => ['pk' => 'id',          'auto' => true,  'colonnes' => ['phase_id','niveau','message']],
    'envois'        => ['pk' => 'id',          'auto' => false, 'colonnes' => ['id','candidat_id','clinique_id','phase_id','email','message_id','mode','statut','erreur','fichier_lettre']],
    'reponses'      => ['pk' => 'id',          'auto' => false, 'colonnes' => ['id','envoi_id','expediteur','objet','extrait','categorie','resume','saisie_manuelle','message_id']],
];

function tableOu404(string $nom): array {
    if (!isset(TABLES[$nom])) {
        Flight::json(['erreur' => "Table « $nom » inconnue ou non exposée par cette API."], 404);
        Flight::stop();
    }
    return TABLES[$nom];
}

// --- Accueil : vérifier que l'API tourne ---
Flight::route('GET /', function () {
    Flight::json(['ok' => true, 'message' => 'API Candidate TGS en ligne.', 'tables' => array_keys(TABLES)]);
});

// --- Liste toutes les lignes d'une table ---
Flight::route('GET /@table', function ($table) {
    tableOu404($table);
    $lignes = bdd()->query("SELECT * FROM `$table`")->fetchAll();
    Flight::json(['ok' => true, 'donnees' => $lignes]);
});

// --- Lit une seule ligne ---
Flight::route('GET /@table/@id', function ($table, $id) {
    $def = tableOu404($table);
    $st = bdd()->prepare("SELECT * FROM `$table` WHERE `{$def['pk']}` = ?");
    $st->execute([$id]);
    $ligne = $st->fetch();
    if (!$ligne) { Flight::json(['erreur' => 'Introuvable.'], 404); return; }
    Flight::json(['ok' => true, 'donnees' => $ligne]);
});

// --- Crée une ligne ---
Flight::route('POST /@table', function ($table) {
    $def = tableOu404($table);
    $champs = array_intersect_key(corpsJson(), array_flip($def['colonnes']));
    if (!$def['auto'] && !isset($champs[$def['pk']])) {
        Flight::json(['erreur' => "Le champ « {$def['pk']} » est obligatoire."], 400); return;
    }
    if (empty($champs)) { Flight::json(['erreur' => 'Aucune donnée valide envoyée.'], 400); return; }
    $colonnes = array_keys($champs);
    $marqueurs = implode(',', array_fill(0, count($colonnes), '?'));
    try {
        $st = bdd()->prepare("INSERT INTO `$table` (`" . implode('`,`', $colonnes) . "`) VALUES ($marqueurs)");
        $st->execute(array_values($champs));
    } catch (PDOException $e) {
        Flight::json(['erreur' => 'Insertion refusée : ' . $e->getMessage()], 400); return;
    }
    $id = $def['auto'] ? bdd()->lastInsertId() : $champs[$def['pk']];
    Flight::json(['ok' => true, $def['pk'] => $id], 201);
});

// --- Modifie une ligne ---
Flight::route('PUT /@table/@id', function ($table, $id) {
    $def = tableOu404($table);
    $champs = array_intersect_key(corpsJson(), array_flip($def['colonnes']));
    unset($champs[$def['pk']]); // la clé ne se change pas par cette route
    if (empty($champs)) { Flight::json(['erreur' => 'Aucune donnée valide envoyée.'], 400); return; }
    $colonnes = array_keys($champs);
    $set = implode(',', array_map(fn($c) => "`$c` = ?", $colonnes));
    try {
        $st = bdd()->prepare("UPDATE `$table` SET $set WHERE `{$def['pk']}` = ?");
        $st->execute([...array_values($champs), $id]);
    } catch (PDOException $e) {
        Flight::json(['erreur' => 'Modification refusée : ' . $e->getMessage()], 400); return;
    }
    if ($st->rowCount() === 0) { Flight::json(['erreur' => 'Introuvable ou rien à changer.'], 404); return; }
    Flight::json(['ok' => true]);
});

// --- Supprime une ligne ---
Flight::route('DELETE /@table/@id', function ($table, $id) {
    $def = tableOu404($table);
    $st = bdd()->prepare("DELETE FROM `$table` WHERE `{$def['pk']}` = ?");
    $st->execute([$id]);
    if ($st->rowCount() === 0) { Flight::json(['erreur' => 'Introuvable.'], 404); return; }
    Flight::json(['ok' => true]);
});

// --- Stockage générique (fichier JSON <-> ligne en base), pour centraliser toutes les données
// de l'application PHP locale sur cette base, y compris les comptes et mots de passe des candidats
// (demandé explicitement : rien ne reste uniquement en local). Une clé = un nom de fichier
// (ex. "cliniques.json", "redactions/talompa-arseine.json").
// Réponse JSON compressée (gzip) quand l'appelant l'accepte : la liste des cliniques (~900 Ko) devient
// environ 7 fois plus légère, donc bien plus rapide à recevoir. Les anciennes versions de l'application
// ne demandent pas de compression : elles reçoivent la réponse normale, comme avant.
function repondreJsonCompresse(array $donnees): void {
    $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // En-tête standard OU en-tête propre à l'application (certains hébergeurs retirent le premier en route).
    $accepte = stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false
        || strtolower((string)($_SERVER['HTTP_X_COMPRESSION'] ?? '')) === 'gzip';
    if (!$accepte || !function_exists('gzencode') || strlen($json) < 2048) { Flight::json($donnees); return; }
    $gz = gzencode($json, 6);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Encoding: gzip');
    header('Vary: Accept-Encoding');
    header('Content-Length: ' . strlen($gz));
    echo $gz;
    exit;
}
// Diagnostic : ce que le serveur sait faire et ce qu'il reçoit (aucune donnée sensible).
Flight::route('POST /stockage/diagnostic', function () {
    Flight::json([
        'ok' => true, 'php' => PHP_VERSION, 'zlib' => function_exists('gzencode'),
        'acceptEncoding' => (string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'xCompression' => (string)($_SERVER['HTTP_X_COMPRESSION'] ?? ''),
    ]);
});
function assurerTableStockage(): void {
    bdd()->exec("CREATE TABLE IF NOT EXISTS stockage_json (
        cle VARCHAR(190) NOT NULL PRIMARY KEY,
        valeur LONGTEXT NOT NULL,
        maj DATETIME(3) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
Flight::route('POST /stockage/lire', function () {
    assurerTableStockage();
    $cle = (string)(corpsJson()['cle'] ?? '');
    if ($cle === '') { Flight::json(['erreur' => 'Clé manquante.'], 400); return; }
    $st = bdd()->prepare('SELECT valeur FROM stockage_json WHERE cle = ?');
    $st->execute([$cle]);
    $l = $st->fetch();
    if (!$l) { Flight::json(['ok' => true, 'existe' => false, 'valeur' => null]); return; }
    repondreJsonCompresse(['ok' => true, 'existe' => true, 'valeur' => $l['valeur']]);
});
// Lecture groupée : plusieurs clés en UN seul aller-retour (ex. toutes les lettres des candidats),
// au lieu d'un appel par clé — c'est ce qui rendait la liste des candidats lente (~7 s).
Flight::route('POST /stockage/lire-plusieurs', function () {
    assurerTableStockage();
    $cles = array_values(array_unique(array_filter(array_map('strval', (array)(corpsJson()['cles'] ?? [])), fn($c) => $c !== '')));
    if (!$cles) { Flight::json(['ok' => true, 'valeurs' => new stdClass()]); return; }
    if (count($cles) > 500) { Flight::json(['erreur' => 'Trop de clés (500 au plus).'], 400); return; }
    $valeurs = array_fill_keys($cles, null); // clé absente en base => null
    $st = bdd()->prepare('SELECT cle, valeur FROM stockage_json WHERE cle IN (' . implode(',', array_fill(0, count($cles), '?')) . ')');
    $st->execute($cles);
    foreach ($st->fetchAll() as $l) $valeurs[$l['cle']] = $l['valeur'];
    repondreJsonCompresse(['ok' => true, 'valeurs' => $valeurs]);
});
Flight::route('POST /stockage/ecrire', function () {
    assurerTableStockage();
    $corps = corpsJson();
    $cle = (string)($corps['cle'] ?? '');
    $valeur = (string)($corps['valeur'] ?? '');
    if ($cle === '') { Flight::json(['erreur' => 'Clé manquante.'], 400); return; }
    $st = bdd()->prepare('INSERT INTO stockage_json (cle, valeur, maj) VALUES (?, ?, NOW(3)) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), maj = VALUES(maj)');
    $st->execute([$cle, $valeur]);
    Flight::json(['ok' => true]);
});
Flight::route('POST /stockage/liste', function () {
    assurerTableStockage();
    $lignes = bdd()->query('SELECT cle, maj FROM stockage_json ORDER BY cle')->fetchAll();
    Flight::json(['ok' => true, 'elements' => $lignes]);
});

// --- Stockage de documents (CV, certificats, lettres envoyées...) : de vrais fichiers sur le
// disque de cet hébergement, dans un répertoire protégé — remplace Google Drive. Le « manifeste »
// (taille/empreinte/date de chaque fichier) est gardé dans stockage_json pour une liste rapide
// sans avoir à relire chaque fichier.
// Dossier "APP_AI_candidates" à la racine de l'espace web, au même niveau que
// "installation_AI_candidates" (demandé par le patron) — index.php est déjà à la racine du site,
// pas dans un sous-dossier "candidate-TGS-API", donc pas de "/.." ici.
const RACINE_FICHIERS = __DIR__ . '/APP_AI_candidates';
function cheminFichierSur(string $rel): string {
    if (!is_dir(RACINE_FICHIERS)) {
        mkdir(RACINE_FICHIERS, 0775, true);
        file_put_contents(RACINE_FICHIERS . '/.htaccess', "Require all denied\nDeny from all\nOrder deny,allow\nDeny from all\n");
    }
    $rel = str_replace('\\', '/', $rel);
    foreach (explode('/', $rel) as $p) {
        if ($p === '' || $p === '.' || $p === '..') throw new InvalidArgumentException('Chemin refusé.');
    }
    return RACINE_FICHIERS . '/' . $rel;
}
function manifesteFichiers(): array {
    assurerTableStockage();
    $st = bdd()->prepare('SELECT valeur FROM stockage_json WHERE cle = ?');
    $st->execute(['__manifeste_fichiers__']);
    $l = $st->fetch();
    return $l ? (json_decode($l['valeur'], true) ?: []) : [];
}
function enregistrerManifesteFichiers(array $m): void {
    assurerTableStockage();
    $st = bdd()->prepare('INSERT INTO stockage_json (cle, valeur, maj) VALUES (?, ?, NOW(3)) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), maj = VALUES(maj)');
    $st->execute(['__manifeste_fichiers__', json_encode($m)]);
}

Flight::route('POST /fichiers/televerser', function () {
    $corps = corpsJson();
    $rel = (string)($corps['chemin'] ?? '');
    $contenu = $rel !== '' ? base64_decode((string)($corps['contenu'] ?? ''), true) : false;
    if ($rel === '' || $contenu === false) { Flight::json(['erreur' => 'Chemin ou contenu invalide.'], 400); return; }
    try { $abs = cheminFichierSur($rel); } catch (Throwable $e) { Flight::json(['erreur' => $e->getMessage()], 400); return; }
    if (!is_dir(dirname($abs))) mkdir(dirname($abs), 0775, true);
    file_put_contents($abs, $contenu);
    $m = manifesteFichiers();
    $m[$rel] = ['md5' => md5($contenu), 'taille' => strlen($contenu), 'maj' => gmdate('Y-m-d\TH:i:s.v\Z')];
    enregistrerManifesteFichiers($m);
    Flight::json(['ok' => true, 'md5' => $m[$rel]['md5']]);
});
Flight::route('POST /fichiers/telecharger', function () {
    $rel = (string)(corpsJson()['chemin'] ?? '');
    try { $abs = cheminFichierSur($rel); } catch (Throwable $e) { Flight::json(['erreur' => $e->getMessage()], 400); return; }
    if (!is_file($abs)) { Flight::json(['ok' => true, 'existe' => false, 'contenu' => null]); return; }
    Flight::json(['ok' => true, 'existe' => true, 'contenu' => base64_encode(file_get_contents($abs))]);
});
Flight::route('POST /fichiers/liste', function () {
    Flight::json(['ok' => true, 'fichiers' => manifesteFichiers()]);
});
Flight::route('POST /fichiers/supprimer', function () {
    $rel = (string)(corpsJson()['chemin'] ?? '');
    try { $abs = cheminFichierSur($rel); } catch (Throwable $e) { Flight::json(['erreur' => $e->getMessage()], 400); return; }
    if (is_file($abs)) @unlink($abs);
    $m = manifesteFichiers();
    unset($m[$rel]);
    enregistrerManifesteFichiers($m);
    Flight::json(['ok' => true]);
});

Flight::start();
