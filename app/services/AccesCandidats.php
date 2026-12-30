<?php
// Port de src/acces-candidats.js : accès Gmail (adresse + mot de passe d'application) par candidat.
// Reste uniquement sur cet ordinateur (data/acces-candidats.json), jamais renvoyé en clair à l'écran.
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';

function fichierAcces(): string { global $config; return $config['dossierData'] . '/acces-candidats.json'; }
function lireAccesTous(): array { return lireJson(fichierAcces(), []); }
function adresseAccesValide(string $e): bool { return (bool)preg_match('/^[^\s@<>(),;:"]+@[^\s@<>(),;:"]+\.[^\s@<>(),;:"]{2,}$/', $e); }

class ErreurAcces extends Exception
{
    public int $statusCode;
    public function __construct(string $message, int $status = 400) { parent::__construct($message); $this->statusCode = $status; }
}

function lireAcces(string $id): ?array { return lireAccesTous()[$id] ?? null; }
// Un mot de passe d'application Google fait exactement 16 lettres (affichées en 4 groupes de 4).
// Le mot de passe normal du compte Gmail est refusé par Gmail pour l'envoi : on le bloque ici.
function estAdresseGoogle(string $e): bool { return (bool)preg_match('/@(gmail|googlemail)\.com$/i', trim($e)); }
function motDePasseAppValide(string $mdp, string $email): bool
{
    if ($mdp === '') return false;
    return estAdresseGoogle($email) ? (bool)preg_match('/^[a-z]{16}$/', $mdp) : mb_strlen($mdp) >= 8;
}
const MESSAGE_MDP_APP = "Mot de passe d'application : il doit faire exactement 16 lettres (Google l'affiche en 4 groupes de 4, par exemple « abcd efgh ijkl mnop »). Ce n'est pas le mot de passe habituel du compte Gmail : créez-en un dans Compte Google → Sécurité → Mots de passe des applications.";
function accesPret(string $id): bool { $a = lireAcces($id); return !!($a['email'] ?? null) && motDePasseAppValide((string)($a['motDePasse'] ?? ''), (string)($a['email'] ?? '')); }
function emailEnvoi(string $id): string { return lireAcces($id)['email'] ?? ''; }

// Vue publique : jamais le mot de passe
function accesPublic(string $id): array
{
    $a = lireAcces($id);
    return [
        'email' => $a['email'] ?? '',
        'motDePasse' => !empty($a['motDePasse'] ?? ''),
        'motDePasseValide' => motDePasseAppValide((string)($a['motDePasse'] ?? ''), (string)($a['email'] ?? '')),
    ];
}

function definirAcces(string $id, array $d = []): array
{
    $tous = lireAccesTous();
    $ancien = $tous[$id] ?? ['email' => '', 'motDePasse' => ''];
    $nouveau = $ancien;
    if (array_key_exists('email', $d)) {
        $e = trim((string)$d['email']);
        if ($e !== '' && !adresseAccesValide($e)) throw new ErreurAcces("Adresse e-mail d'envoi : adresse non valide.");
        $nouveau['email'] = $e;
    }
    $mdp = preg_replace('/\s+/', '', (string)($d['motDePasse'] ?? ''));
    if ($mdp !== '') {
        if (estAdresseGoogle((string)$nouveau['email'])) $mdp = mb_strtolower($mdp);
        if (!motDePasseAppValide($mdp, (string)$nouveau['email'])) throw new ErreurAcces(MESSAGE_MDP_APP);
        $nouveau['motDePasse'] = $mdp;
    }
    $tous[$id] = $nouveau;
    ecrireJson(fichierAcces(), $tous);
    return accesPublic($id);
}

function supprimerAcces(string $id): void
{
    $tous = lireAccesTous();
    if (isset($tous[$id])) { unset($tous[$id]); ecrireJson(fichierAcces(), $tous); }
}

// Connexion d'envoi au nom du candidat (sa propre adresse Gmail + mot de passe d'application).
function transportCandidat(string $id): \PHPMailer\PHPMailer\PHPMailer
{
    global $config;
    $a = lireAcces($id);
    if (empty($a['email']) || empty($a['motDePasse'])) {
        throw new ErreurAcces("Ce candidat n'a pas de messagerie configurée : ajoutez son adresse et son mot de passe d'application dans sa fiche.", 409);
    }
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $config['smtpHote'];
    $mail->Port = $config['smtpPort'];
    $mail->SMTPAuth = true;
    $mail->Username = $a['email'];
    $mail->Password = $a['motDePasse'];
    $mail->SMTPSecure = $config['smtpSecurise'] ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->CharSet = 'UTF-8';
    // Retire l'en-tête « X-Mailer: PHPMailer » (signale un envoi automatisé par script à certains
    // filtres anti-spam) : une chaîne vide fait que PHPMailer n'ajoute pas cet en-tête du tout.
    $mail->XMailer = ' ';
    // Sans ça, PHPMailer prend le nom du PC (ex. « DESKTOP-MV6L7AE ») pour le Message-ID et pour se
    // présenter au serveur : un message « de gmail.com » forgé sur un PC inconnu = signal de spam.
    $mail->Hostname = substr(strrchr($a['email'], '@'), 1) ?: 'gmail.com';
    // Certificats livrés avec l'application : le php.ini embarqué pointait vers un fichier de XAMPP qui
    // n'existe que sur le PC de développement — sur les autres postes, la connexion sécurisée échouait.
    $mail->SMTPOptions = ['ssl' => ['cafile' => __DIR__ . '/../lib/cacert.pem', 'verify_peer' => true, 'verify_peer_name' => true]];
    return $mail;
}

// Vérifie que l'adresse et le mot de passe sont acceptés par la messagerie (sans envoyer d'e-mail).
function verifierAccesCandidat(string $id): array
{
    $mail = transportCandidat($id);
    if (essaiLocal()) return ['ok' => true, 'email' => lireAcces($id)['email']]; // version d'essai : aucune connexion
    try {
        if (!$mail->smtpConnect()) throw new ErreurAcces('Connexion refusée : vérifiez les identifiants.', 400);
        $mail->smtpClose();
        return ['ok' => true, 'email' => lireAcces($id)['email']];
    } catch (\PHPMailer\PHPMailer\Exception $e) {
        $msg = $mail->ErrorInfo . ' ' . $e->getMessage();
        if (preg_match('/Invalid login|Username and Password not accepted|535|AUTH/i', $msg)) {
            throw new ErreurAcces("Connexion refusée : vérifiez l'adresse et le mot de passe d'application (pas le mot de passe habituel de la messagerie), et que la validation en 2 étapes est active.", 400);
        }
        throw new ErreurAcces("Impossible de joindre la messagerie : {$e->getMessage()}", 502);
    }
}
