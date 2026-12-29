<?php
// Passerelle entre le logiciel « Candidatures IA » et la base MySQL de l'hébergement.
// À déposer sur l'hébergement web avec config.php et .htaccess (voir LISEZMOI.txt).
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function repondre(int $code, array $donnees): void {
    http_response_code($code);
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') repondre(405, ['erreur' => 'Méthode non autorisée.']);
require __DIR__ . '/config.php';

// --- Jeton secret (chaque appel) ---
$jeton = $_SERVER['HTTP_X_JETON'] ?? '';
if (!is_string($jeton) || $jeton === '' || !hash_equals(JETON, $jeton)) {
    sleep(1); // ralentit les essais au hasard
    repondre(401, ['erreur' => 'Jeton refusé.']);
}

// --- Corps de la requête (20 Mo maximum) ---
$brut = file_get_contents('php://input', false, null, 0, 20 * 1024 * 1024 + 1);
if ($brut === false || strlen($brut) > 20 * 1024 * 1024) repondre(413, ['erreur' => 'Requête trop volumineuse.']);
$req = json_decode($brut, true);
if (!is_array($req)) repondre(400, ['erreur' => 'Requête illisible.']);
$action = (string)($req['action'] ?? '');

// --- Seules ces clés sont acceptées (même liste blanche que le logiciel) ---
function cle_valide($cle): bool {
    if (!is_string($cle) || strlen($cle) > 190) return false;
    if (preg_match('#^data/(cliniques|phases|envois|reponses|candidats-meta)\.json$#', $cle)) return true;
    return (bool)preg_match('#^data/redactions/[A-Za-z0-9_.\-]{1,120}\.json$#', $cle);
}

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOTE . ';port=' . (defined('DB_PORT') ? DB_PORT : 3306) . ';dbname=' . DB_NOM . ';charset=utf8mb4',
        DB_UTILISATEUR, DB_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $pdo->exec("CREATE TABLE IF NOT EXISTS donnees_app (
        cle VARCHAR(190) NOT NULL PRIMARY KEY,
        valeur LONGTEXT NOT NULL,
        hash CHAR(32) NOT NULL,
        maj DATETIME(3) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS donnees_app_historique (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        cle VARCHAR(190) NOT NULL,
        valeur LONGTEXT NOT NULL,
        hash CHAR(32) NOT NULL,
        maj DATETIME(3) NOT NULL,
        INDEX (cle, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    switch ($action) {
        case 'ping':
            repondre(200, ['ok' => true, 'version' => 1, 'base' => DB_NOM]);

        case 'lister':
            $lignes = $pdo->query('SELECT cle, hash, DATE_FORMAT(maj, "%Y-%m-%dT%H:%i:%s.%fZ") AS maj FROM donnees_app ORDER BY cle')->fetchAll();
            repondre(200, ['ok' => true, 'elements' => $lignes]);

        case 'lire':
            $cle = $req['cle'] ?? null;
            if (!cle_valide($cle)) repondre(400, ['erreur' => 'Clé non autorisée.']);
            $st = $pdo->prepare('SELECT valeur, hash FROM donnees_app WHERE cle = ?');
            $st->execute([$cle]);
            $l = $st->fetch();
            if (!$l) repondre(404, ['erreur' => 'Introuvable.']);
            repondre(200, ['ok' => true, 'valeur' => $l['valeur'], 'hash' => $l['hash']]);

        case 'ecrire':
            $cle = $req['cle'] ?? null;
            $valeur = $req['valeur'] ?? null;
            if (!cle_valide($cle)) repondre(400, ['erreur' => 'Clé non autorisée.']);
            if (!is_string($valeur) || json_decode($valeur) === null && trim($valeur) !== 'null') repondre(400, ['erreur' => 'Valeur : JSON attendu.']);
            $hash = md5($valeur);
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT valeur, hash, maj FROM donnees_app WHERE cle = ? FOR UPDATE');
            $st->execute([$cle]);
            $ancien = $st->fetch();
            if ($ancien && $ancien['hash'] === $hash) { $pdo->commit(); repondre(200, ['ok' => true, 'hash' => $hash, 'inchange' => true]); }
            if ($ancien) {
                $pdo->prepare('INSERT INTO donnees_app_historique (cle, valeur, hash, maj) VALUES (?, ?, ?, ?)')
                    ->execute([$cle, $ancien['valeur'], $ancien['hash'], $ancien['maj']]);
                // on garde les 30 dernières versions de chaque élément
                $pdo->prepare('DELETE FROM donnees_app_historique WHERE cle = ? AND id <= (SELECT id FROM (SELECT id FROM donnees_app_historique WHERE cle = ? ORDER BY id DESC LIMIT 1 OFFSET 30) t)')
                    ->execute([$cle, $cle]);
            }
            $pdo->prepare('INSERT INTO donnees_app (cle, valeur, hash, maj) VALUES (?, ?, ?, NOW(3)) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), hash = VALUES(hash), maj = VALUES(maj)')
                ->execute([$cle, $valeur, $hash]);
            $pdo->commit();
            repondre(200, ['ok' => true, 'hash' => $hash]);

        default:
            repondre(400, ['erreur' => 'Action inconnue.']);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[passerelle] ' . $e->getMessage());
    repondre(500, ['erreur' => 'Erreur côté base de données (voir le journal de l\'hébergement).']);
}
