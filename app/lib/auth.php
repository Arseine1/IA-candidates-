<?php
// Port de src/auth.js : comptes et connexion. Rôles admin / travailleur.
// Différence par rapport à Node : la limitation des essais est stockée dans un fichier
// (data/essais-connexion.json), car un process Apache ne garde rien en mémoire entre deux requêtes.
declare(strict_types=1);

require_once __DIR__ . '/stockage.php';
require_once __DIR__ . '/config.php';

const ROLES = ['admin' => 'Administrateur', 'travailleur' => 'Travailleur'];
const DUREE_SESSION = 12 * 3600; // secondes
const NOM_COOKIE = 'candidatures_session';

function fichierUtilisateurs(): string { global $config; return $config['dossierData'] . '/utilisateurs.json'; }
function fichierSessions(): string { global $config; return $config['dossierData'] . '/sessions.json'; }
function fichierEssais(): string { global $config; return $config['dossierData'] . '/essais-connexion.json'; }

function lireUtilisateurs(): array { return lireJson(fichierUtilisateurs(), []); }
function ecrireUtilisateurs(array $l): void { ecrireJson(fichierUtilisateurs(), $l); }

class ErreurAuth extends Exception
{
    public int $statusCode;
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message);
        $this->statusCode = $status;
    }
}

function aDesUtilisateurs(): bool { return count(lireUtilisateurs()) > 0; }

function hacherMotDePasse(string $mdp): string
{
    return password_hash($mdp, PASSWORD_ARGON2ID);
}
function verifierMotDePasse(string $mdp, string $hash): bool
{
    return password_verify($mdp, $hash);
}
function publique(?array $u): ?array
{
    if (!$u) return null;
    return ['id' => $u['id'], 'nom' => $u['nom'], 'role' => $u['role'], 'actif' => $u['actif'] ?? true, 'creeLe' => $u['creeLe']];
}

function controlerMotDePasse(string $mdp): void
{
    if (mb_strlen($mdp) < 8) throw new ErreurAuth('Le mot de passe doit contenir au moins 8 caractères.');
}

function creerUtilisateur(array $d): array
{
    $n = trim(preg_replace('/\s+/', ' ', (string)($d['nom'] ?? '')));
    if (mb_strlen($n) < 2 || mb_strlen($n) > 60) throw new ErreurAuth("Le nom d'utilisateur doit faire entre 2 et 60 caractères.");
    $role = $d['role'] ?? null;
    if (!isset(ROLES[$role])) throw new ErreurAuth('Choisissez le type de compte.');
    controlerMotDePasse((string)($d['motDePasse'] ?? ''));
    $liste = lireUtilisateurs();
    foreach ($liste as $u) if (mb_strtolower($u['nom']) === mb_strtolower($n)) throw new ErreurAuth('Ce nom d\'utilisateur existe déjà.', 409);
    $u = [
        'id' => bin2hex(random_bytes(16)),
        'nom' => $n,
        'role' => $role,
        'hash' => hacherMotDePasse((string)$d['motDePasse']),
        'actif' => true,
        'creeLe' => gmdate('Y-m-d\TH:i:s.v\Z'),
    ];
    $liste[] = $u;
    ecrireUtilisateurs($liste);
    return publique($u);
}

function listerUtilisateurs(): array { return array_map('publique', lireUtilisateurs()); }

function dernierAdminActif(array $liste, string $id): bool
{
    foreach ($liste as $u) if ($u['id'] !== $id && $u['role'] === 'admin' && ($u['actif'] ?? true)) return false;
    return true;
}

function modifierUtilisateur(string $id, array $d, string $par): array
{
    $liste = lireUtilisateurs();
    $idx = null;
    foreach ($liste as $i => $u) if ($u['id'] === $id) { $idx = $i; break; }
    if ($idx === null) throw new ErreurAuth('Compte introuvable.', 404);
    $u = $liste[$idx];

    if (isset($d['role']) && $d['role'] !== $u['role']) {
        if (!isset(ROLES[$d['role']])) throw new ErreurAuth('Type de compte inconnu.');
        if ($u['role'] === 'admin' && dernierAdminActif($liste, $id)) throw new ErreurAuth('Il doit toujours rester au moins un administrateur actif.', 409);
        $u['role'] = $d['role'];
    }
    if (isset($d['actif']) && (bool)$d['actif'] !== (bool)($u['actif'] ?? true)) {
        if ($d['actif'] === false && $u['id'] === $par) throw new ErreurAuth('Vous ne pouvez pas désactiver votre propre compte.', 409);
        if ($d['actif'] === false && $u['role'] === 'admin' && dernierAdminActif($liste, $id)) throw new ErreurAuth('Il doit toujours rester au moins un administrateur actif.', 409);
        $u['actif'] = (bool)$d['actif'];
        if (!$u['actif']) fermerSessionsDe($id);
    }
    if (isset($d['motDePasse']) && $d['motDePasse'] !== '') {
        controlerMotDePasse((string)$d['motDePasse']);
        $u['hash'] = hacherMotDePasse((string)$d['motDePasse']);
        fermerSessionsDe($id);
    }
    $liste[$idx] = $u;
    ecrireUtilisateurs($liste);
    return publique($u);
}

function changerMotDePasse(string $id, string $ancien, string $nouveau): void
{
    $liste = lireUtilisateurs();
    $idx = null;
    foreach ($liste as $i => $u) if ($u['id'] === $id) { $idx = $i; break; }
    if ($idx === null || !verifierMotDePasse($ancien, $liste[$idx]['hash'])) throw new ErreurAuth('Le mot de passe actuel est incorrect.', 403);
    controlerMotDePasse($nouveau);
    $liste[$idx]['hash'] = hacherMotDePasse($nouveau);
    ecrireUtilisateurs($liste);
}

// ---------- Connexion (avec freinage contre les essais répétés, stocké en fichier) ----------
function verifier(string $nom, string $motDePasse): array
{
    $cle = mb_strtolower(trim($nom));
    $fp = fopen(fichierEssais(), 'c+');
    flock($fp, LOCK_EX);
    $essais = json_decode(stream_get_contents($fp) ?: '{}', true) ?: [];
    $e = $essais[$cle] ?? null;
    if ($e && $e['jusqua'] > time()) {
        flock($fp, LOCK_UN); fclose($fp);
        throw new ErreurAuth('Trop d\'essais : patientez ' . ($e['jusqua'] - time()) . ' secondes.', 429);
    }
    $u = null;
    foreach (lireUtilisateurs() as $candidat) if (mb_strtolower($candidat['nom']) === $cle) { $u = $candidat; break; }
    $bon = $u && ($u['actif'] ?? true) && verifierMotDePasse($motDePasse, $u['hash']);
    if (!$bon) {
        $n = ($e['echecs'] ?? 0) + 1;
        $essais[$cle] = ['echecs' => $n, 'jusqua' => $n >= 5 ? time() + 60 : 0];
        rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($essais)); flock($fp, LOCK_UN); fclose($fp);
        throw new ErreurAuth('Nom d\'utilisateur ou mot de passe incorrect.', 401);
    }
    unset($essais[$cle]);
    rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($essais)); flock($fp, LOCK_UN); fclose($fp);
    return publique($u);
}

// ---------- Sessions (stockées en fichier : persistent entre les requêtes, contrairement à Node) ----------
function lireSessions(): array { return lireJson(fichierSessions(), []); }
function ecrireSessions(array $s): void { ecrireJson(fichierSessions(), $s); }

function ouvrirSession(array $u): string
{
    $jeton = bin2hex(random_bytes(32));
    $sessions = lireSessions();
    $sessions[$jeton] = ['id' => $u['id'], 'expire' => time() + DUREE_SESSION];
    ecrireSessions($sessions);
    return $jeton;
}

function utilisateurDepuisJeton(?string $jeton): ?array
{
    if (!$jeton) return null;
    $sessions = lireSessions();
    $s = $sessions[$jeton] ?? null;
    if (!$s) return null;
    if ($s['expire'] < time()) { unset($sessions[$jeton]); ecrireSessions($sessions); return null; }
    $u = null;
    foreach (lireUtilisateurs() as $candidat) if ($candidat['id'] === $s['id']) { $u = $candidat; break; }
    if (!$u || ($u['actif'] ?? true) === false) { unset($sessions[$jeton]); ecrireSessions($sessions); return null; }
    $sessions[$jeton]['expire'] = time() + DUREE_SESSION; // la session se prolonge tant qu'on travaille
    ecrireSessions($sessions);
    return publique($u);
}

function fermerSession(string $jeton): void
{
    $sessions = lireSessions();
    unset($sessions[$jeton]);
    ecrireSessions($sessions);
}

function fermerSessionsDe(string $id, ?string $sauf = null): void
{
    $sessions = lireSessions();
    foreach ($sessions as $j => $s) if ($s['id'] === $id && $j !== $sauf) unset($sessions[$j]);
    ecrireSessions($sessions);
}

function jetonDepuisRequete(): ?string
{
    $brut = $_COOKIE[NOM_COOKIE] ?? null;
    if ($brut && preg_match('/^[a-f0-9]{64}$/', $brut)) return $brut;
    return null;
}

function envoyerCookieSession(string $jeton): void
{
    setcookie(NOM_COOKIE, $jeton, ['expires' => time() + DUREE_SESSION, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
}
function effacerCookieSession(): void
{
    setcookie(NOM_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
}
