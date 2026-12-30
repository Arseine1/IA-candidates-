<?php
// Stockage centralisé : certains fichiers data/*.json sont lus/écrits sur la base en ligne (chez
// Strato, via l'API candidate-TGS-API) au lieu de rester uniquement sur cet ordinateur — demandé
// explicitement, y compris pour les comptes et les mots de passe d'application des candidats.
// Les documents eux-mêmes (CV, PDF...) restent exclusivement sur cet ordinateur : seules les
// données JSON passent par ici.
declare(strict_types=1);

require_once __DIR__ . '/ConnexionSure.php';

if (!defined('URL_PASSERELLE_DISTANTE')) define('URL_PASSERELLE_DISTANTE', 'https://candidate-ai.linkzumpflegetalent.de/');
// La clé d'accès à la base en ligne n'est pas écrite ici : elle est dans app/lib/secrets.php,
// un fichier propre à chaque installation qui ne part jamais sur GitHub (modèle : secrets.exemple.php).
if (is_file(__DIR__ . '/secrets.php')) require_once __DIR__ . '/secrets.php';
require_once __DIR__ . '/BaseLocale.php';
require_once __DIR__ . '/XmlWriterSecours.php';
if (!defined('JETON_DISTANT')) define('JETON_DISTANT', (string)(getenv('JETON_DISTANT') ?: ''));

// Fichiers centralisés sur la base en ligne (chemin relatif à data/, sans "data/").
const FICHIERS_CENTRALISES = [
    'candidats-meta.json', 'cliniques.json', 'phases.json', 'envois.json', 'reponses.json',
    'utilisateurs.json', 'acces-candidats.json', 'phase-courante.json', 'phase-arret.json', 'reglages-partages.json',
];

// Retourne la « clé » distante si ce fichier doit être centralisé, sinon null (reste local).
function cleDistante(string $fichierAbsolu): ?string
{
    global $config;
    $racine = str_replace('\\', '/', rtrim($config['dossierData'] ?? '', '/\\'));
    $rel = str_replace('\\', '/', $fichierAbsolu);
    if (!str_starts_with($rel, $racine . '/')) return null;
    $rel = substr($rel, strlen($racine) + 1);
    if (in_array($rel, FICHIERS_CENTRALISES, true)) return $rel;
    if (preg_match('#^(redactions|signatures)/[^/]+\.json$#', $rel)) return $rel;
    return null;
}

// Un seul « canal » HTTP réutilisé pour tous les appels de cette requête (évite de rouvrir une
// connexion à chaque lecture/écriture — c'est l'essentiel de la lenteur ressentie).
function canalDistant()
{
    static $ch = null;
    if ($ch === null) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_ENCODING => '', // accepte la compression gzip du serveur (décompressée automatiquement)
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Jeton: ' . JETON_DISTANT, 'X-Compression: gzip'],
        ]);
    }
    return $ch;
}

// L'hébergement met parfois plusieurs secondes à accepter une connexion (mesuré : jusqu'à 5,5 s).
// On retente donc plusieurs fois, en laissant un peu plus de temps à chaque fois. Les programmes de
// fond (phases, envois) peuvent patienter près d'une minute ; une page ouverte par la secrétaire
// n'attend que quelques secondes, pour ne pas rester figée.
function attentesAvantNouvelEssai(): array
{
    return PHP_SAPI === 'cli' ? [2, 5, 10, 20] : [1, 3];
}
// Faut-il retenter ? Oui pour une coupure réseau, une réponse illisible ou une erreur du serveur
// (5xx) ; non pour un refus net (4xx : jeton refusé, route absente...), qui ne changera pas.
function erreurPassagere($rep, int $statut, $j): bool
{
    return $rep === false || $statut === 0 || $statut >= 500 || ($statut < 300 && !is_array($j));
}

function appelDistant(string $action, array $corps = [], int $essai = 1): array
{
    if (essaiLocal()) return BaseLocale::appel('stockage', $action, $corps);
    $ch = canalDistant();
    curl_setopt_array($ch, optionsConnexionSure(URL_PASSERELLE_DISTANTE . "stockage/$action") + [
        CURLOPT_POSTFIELDS => json_encode($corps),
    ]);
    $rep = curl_exec($ch);
    $statut = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $erreur = curl_error($ch);
    if (erreurCertificat(curl_errno($ch))) throw new ErreurCertificat(MESSAGE_CERTIFICAT);
    // Réponse compressée dont l'indication s'est perdue en route : on la décompresse nous-mêmes.
    if (is_string($rep) && str_starts_with($rep, "\x1f\x8b")) { $dec = @gzdecode($rep); if ($dec !== false) $rep = $dec; }
    $j = $rep === false ? null : json_decode($rep, true);
    if ($rep === false || !is_array($j) || $statut >= 300) {
        // Accroc réseau passager (hébergement partagé, parfois lent) : on patiente puis on retente.
        $attentes = attentesAvantNouvelEssai();
        if (erreurPassagere($rep, (int)$statut, $j) && $essai <= count($attentes)) {
            sleep($attentes[$essai - 1]);
            return appelDistant($action, $corps, $essai + 1);
        }
        throw new RuntimeException($rep === false ? "Base en ligne injoignable : $erreur" : "Base en ligne : réponse invalide ($statut).");
    }
    return $j;
}

// Cache le temps d'UNE requête web : si le même fichier est lu plusieurs fois pendant qu'une page
// se construit (fréquent : cliniques.json, envois.json...), on ne le redemande pas à chaque fois.
function &cacheDistantParRequete(): array
{
    static $cache = [];
    return $cache;
}

function lireJsonDistant(string $cle, $defaut)
{
    $cache = &cacheDistantParRequete();
    if (array_key_exists($cle, $cache)) return $cache[$cle] ?? $defaut;
    $r = appelDistant('lire', ['cle' => $cle]);
    if (empty($r['existe'])) { $cache[$cle] = null; return $defaut; }
    $d = json_decode((string)$r['valeur'], true);
    $cache[$cle] = $d;
    return $d ?? $defaut;
}

// Précharge plusieurs fichiers en UN SEUL aller-retour (au lieu d'un par fichier) : à appeler en
// tête d'une page qui va avoir besoin de plusieurs fichiers centralisés (ex. candidats + cliniques
// + envois), pour que les lireJson() suivants trouvent déjà la réponse en cache.
function precharger(array $cles): void
{
    $cache = &cacheDistantParRequete();
    $aDemander = array_values(array_filter($cles, fn($c) => !array_key_exists($c, $cache)));
    if (!count($aDemander)) return;
    try {
        $r = appelDistant('lire-plusieurs', ['cles' => $aDemander]);
        foreach ($r['valeurs'] ?? [] as $cle => $brut) {
            $cache[$cle] = $brut === null ? null : (json_decode((string)$brut, true));
        }
    } catch (Throwable $e) {
        // La route groupée n'est pas encore en ligne sur le serveur (ou indisponible) : pas grave,
        // chaque fichier sera simplement lu un par un, comme avant cette optimisation.
    }
}

// Comme lireJsonDistant(), mais ignore le cache par requête : nécessaire pour un contrôle répété
// dans un même processus de longue durée (ex. arrêt d'une phase depuis un AUTRE poste que celui qui
// la rédige), où le cache normal ne verrait jamais un changement fait entre-temps ailleurs.
function lireJsonDistantFrais(string $cle, $defaut)
{
    $r = appelDistant('lire', ['cle' => $cle]);
    $cache = &cacheDistantParRequete();
    if (empty($r['existe'])) { $cache[$cle] = null; return $defaut; }
    $d = json_decode((string)$r['valeur'], true);
    $cache[$cle] = $d;
    return $d ?? $defaut;
}

function ecrireJsonDistant(string $cle, $donnees): void
{
    appelDistant('ecrire', ['cle' => $cle, 'valeur' => json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $cache = &cacheDistantParRequete();
    $cache[$cle] = $donnees; // on garde la copie qu'on vient d'envoyer : pas besoin de la redemander
}

// ---------- Documents (CV, certificats, lettres envoyées...) : stockés comme de vrais fichiers
// dans un répertoire sur l'espace web de l'hébergeur (route /fichiers/*), pas dans la base ni sur
// Google Drive. Même canal HTTP que ci-dessus, mais avec un délai plus long (fichiers plus lourds).
function appelFichierDistant(string $action, array $corps = [], int $delai = 90, int $essai = 1): array
{
    if (essaiLocal()) return BaseLocale::appel('fichiers', $action, $corps);
    $ch = canalDistant();
    curl_setopt_array($ch, optionsConnexionSure(URL_PASSERELLE_DISTANTE . "fichiers/$action") + [
        CURLOPT_POSTFIELDS => json_encode($corps),
        CURLOPT_TIMEOUT => $delai,
    ]);
    $rep = curl_exec($ch);
    $statut = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $erreur = curl_error($ch);
    if (erreurCertificat(curl_errno($ch))) throw new ErreurCertificat(MESSAGE_CERTIFICAT);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30); // remis au délai normal pour les appels suivants (données JSON)
    $j = $rep === false ? null : json_decode($rep, true);
    if ($rep === false || !is_array($j) || $statut >= 300) {
        $attentes = attentesAvantNouvelEssai();
        if (erreurPassagere($rep, (int)$statut, $j) && $essai <= count($attentes)) {
            sleep($attentes[$essai - 1]);
            return appelFichierDistant($action, $corps, $delai, $essai + 1);
        }
        throw new RuntimeException($rep === false ? "Espace en ligne injoignable : $erreur" : "Espace en ligne : réponse invalide ($statut).");
    }
    return $j;
}

function televerserFichierDistant(string $chemin, string $contenu): string
{
    $r = appelFichierDistant('televerser', ['chemin' => $chemin, 'contenu' => base64_encode($contenu)]);
    return (string)($r['md5'] ?? '');
}
function telechargerFichierDistant(string $chemin): string
{
    $r = appelFichierDistant('telecharger', ['chemin' => $chemin]);
    if (empty($r['existe'])) throw new RuntimeException("« $chemin » n'existe plus en ligne.");
    return base64_decode((string)($r['contenu'] ?? ''));
}
// Retourne [chemin => ['md5' => ..., 'taille' => ..., 'maj' => iso]] pour tous les documents en ligne.
function listerFichiersDistants(): array
{
    return appelFichierDistant('liste', [], 30)['fichiers'] ?? [];
}
function supprimerFichierDistant(string $chemin): void
{
    appelFichierDistant('supprimer', ['chemin' => $chemin], 20);
}
