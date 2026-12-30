<?php
// Copie des documents dans Google Drive. Droit « drive.file » : l'application ne voit que ce qu'elle a créé.
// Les identifiants et jetons restent dans data/drive.json, sur ce poste ; ils ne sont jamais affichés ni envoyés à l'IA.
declare(strict_types=1);

require_once __DIR__ . '/Modeles.php';
require_once __DIR__ . '/../lib/ConnexionSure.php';

if (!defined('URL_GOOGLE_AUTORISATION')) define('URL_GOOGLE_AUTORISATION', 'https://accounts.google.com/o/oauth2/v2/auth');
if (!defined('URL_GOOGLE_JETON')) define('URL_GOOGLE_JETON', 'https://oauth2.googleapis.com/token');
if (!defined('URL_GOOGLE_DRIVE')) define('URL_GOOGLE_DRIVE', 'https://www.googleapis.com');

final class Drive
{
    private const DROIT = 'https://www.googleapis.com/auth/drive.file';
    private const RACINE = 'Candidatures IA';
    private const DOSSIER = 'application/vnd.google-apps.folder';

    private static function fichier(): string { return $GLOBALS['config']['dossierData'] . '/drive.json'; }
    private static function lire(): array { return json_decode((string)@file_get_contents(self::fichier()), true) ?: []; }
    private static function ecrire(array $d): void
    {
        $f = self::fichier();
        if (!is_dir(dirname($f))) mkdir(dirname($f), 0777, true);
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($d));
        @chmod($tmp, 0600);
        rename($tmp, $f);
    }

    public static function connecte(): bool { return !empty(self::lire()['renouvellement']); }
    // Pour l'écran : aucun secret.
    public static function etat(): array
    {
        $d = self::lire();
        return ['identifiants' => !empty($d['client']), 'connecte' => !empty($d['renouvellement']), 'compte' => $d['compte'] ?? '', 'erreur' => $d['erreur'] ?? ''];
    }

    // ---------- Connexion (OAuth 2.0 avec PKCE) ----------
    public static function enregistrerIdentifiants(string $client, string $secret): void
    {
        [$client, $secret] = [trim($client), trim($secret)];
        if (!preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/', $client)) throw new ErreurDocument("L'identifiant client doit se terminer par « .apps.googleusercontent.com ».");
        if (!preg_match('/^[\x21-\x7e]{10,200}$/', $secret)) throw new ErreurDocument('Le code secret du client est invalide.');
        self::ecrire(['client' => $client, 'secret' => $secret]);
    }
    public static function adresseConnexion(string $retour): string
    {
        $d = self::lire();
        if (empty($d['client'])) throw new ErreurDocument("Enregistrez d'abord l'identifiant et le code secret Google.");
        // Google n'accepte ce type de connexion que vers l'ordinateur lui-même.
        if (!in_array(parse_url($retour, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) throw new ErreurDocument('Connectez Google Drive depuis l\'ordinateur où l\'application est installée (adresse « localhost »).');
        $preuve = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $d['demande'] = ['etat' => bin2hex(random_bytes(16)), 'preuve' => $preuve, 'retour' => $retour, 'expire' => time() + 600];
        self::ecrire($d);
        return URL_GOOGLE_AUTORISATION . '?' . http_build_query(['client_id' => $d['client'], 'redirect_uri' => $retour, 'response_type' => 'code', 'scope' => self::DROIT, 'access_type' => 'offline', 'prompt' => 'consent',
            'state' => $d['demande']['etat'], 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $preuve, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);
    }
    public static function terminerConnexion(string $etat, string $code): void
    {
        $d = self::lire();
        $q = $d['demande'] ?? null;
        unset($d['demande']); // une demande ne sert qu'une fois
        self::ecrire($d);
        if (!$q || $q['expire'] < time() || !hash_equals($q['etat'], $etat)) throw new ErreurDocument('Cette demande de connexion a expiré. Recommencez.');
        if ($code === '') throw new ErreurDocument('La connexion à Google Drive a été refusée ou annulée.');
        [$s, $j] = self::http('POST', URL_GOOGLE_JETON, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['client_id' => $d['client'], 'client_secret' => $d['secret'], 'code' => $code,
            'code_verifier' => $q['preuve'], 'grant_type' => 'authorization_code', 'redirect_uri' => $q['retour']]));
        if ($s !== 200 || empty($j['refresh_token'])) throw new ErreurDocument("Google a refusé la connexion. Vérifiez l'identifiant et le code secret, puis recommencez.", 502);
        if (!str_contains((string)($j['scope'] ?? self::DROIT), 'drive.file')) throw new ErreurDocument("L'accès à Google Drive n'a pas été coché. Recommencez et acceptez cet accès.");
        self::ecrire(['client' => $d['client'], 'secret' => $d['secret'], 'renouvellement' => $j['refresh_token'], 'acces' => $j['access_token'], 'expire' => time() + (int)($j['expires_in'] ?? 0) - 60]);
        [$s, $j] = self::drive('GET', '/drive/v3/about?fields=user(emailAddress)');
        if ($s === 200) self::ecrire(['compte' => (string)($j['user']['emailAddress'] ?? '')] + self::lire());
    }
    public static function deconnecter(): void
    {
        $d = self::lire();
        self::ecrire(array_intersect_key($d, ['client' => 1, 'secret' => 1]));
    }

    private static function jeton(bool $neuf = false): string
    {
        $d = self::lire();
        if (empty($d['renouvellement'])) throw new ErreurDocument("Google Drive n'est pas connecté : l'administrateur peut le faire dans les Réglages.", 409);
        if (!$neuf && ($d['expire'] ?? 0) > time()) return $d['acces'];
        [$s, $j] = self::http('POST', URL_GOOGLE_JETON, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['client_id' => $d['client'], 'client_secret' => $d['secret'], 'refresh_token' => $d['renouvellement'], 'grant_type' => 'refresh_token']));
        if ($s === 200 && !empty($j['access_token'])) {
            unset($d['erreur']);
            self::ecrire(['acces' => $j['access_token'], 'expire' => time() + (int)($j['expires_in'] ?? 0) - 60] + $d);
            return $j['access_token'];
        }
        if (in_array($j['error'] ?? '', ['invalid_grant', 'invalid_client', 'unauthorized_client'], true)) {
            $m = "L'accès à Google Drive a expiré ou a été retiré : l'administrateur doit le reconnecter dans les Réglages.";
            self::ecrire(['erreur' => $m] + $d);
            throw new ErreurDocument($m, 502);
        }
        throw new ErreurDocument('Google Drive est injoignable.', 502);
    }

    // ---------- Fichiers ----------
    // Dépose un document, ou retrouve celui déjà déposé si une coupure a eu lieu juste après l'envoi.
    public static function deposer(string $documentId, string $nom, string $pdf, string $candidatId, string $candidatNom, string $categorie): array
    {
        $parent = self::dossier(self::dossier(self::dossier(null, self::RACINE, 'racine'), $candidatNom, "candidat:$candidatId"), $categorie, "categorie:$candidatId:$categorie");
        $f = self::chercher("appProperties has { key='document' and value='$documentId' }")[0] ?? null;
        if (!$f) {
            $limite = 'm' . bin2hex(random_bytes(12));
            $corps = "--$limite\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . json_encode(['name' => $nom, 'parents' => [$parent], 'appProperties' => ['document' => $documentId]], JSON_UNESCAPED_UNICODE)
                . "\r\n--$limite\r\nContent-Type: application/pdf\r\n\r\n$pdf\r\n--$limite--";
            [$s, $f] = self::drive('POST', '/upload/drive/v3/files?uploadType=multipart&fields=id,webViewLink,md5Checksum', ["Content-Type: multipart/related; boundary=$limite"], $corps);
            if ($s !== 200) throw self::erreur($s, $f);
        }
        if (($f['md5Checksum'] ?? '') !== md5($pdf)) throw new ErreurDocument('La copie dans Google Drive est incorrecte.', 502);
        return ['id' => $f['id'], 'lien' => $f['webViewLink'] ?? ''];
    }

    public static function lister(string $candidatId, string $candidatNom): array
    {
        $dossier = self::chercher("mimeType='" . self::DOSSIER . "' and appProperties has { key='dossier' and value='" . self::cle("candidat:$candidatId") . "' }")[0] ?? null;
        if (!$dossier) return [];
        $l = [];
        foreach (self::chercher("'{$dossier['id']}' in parents and mimeType='" . self::DOSSIER . "'") as $sous) {
            foreach (self::chercher("'{$sous['id']}' in parents") as $f) $l[] = ['nom' => $f['name'], 'categorie' => $sous['name'], 'lien' => $f['webViewLink'] ?? '', 'date' => $f['createdTime'] ?? ''];
        }
        return $l;
    }

    // Un dossier est reconnu par sa marque (et non par son nom) : le renommer ou le déplacer dans Drive ne crée pas de doublon.
    private static function dossier(?string $parent, string $nom, string $marque): string
    {
        $cle = self::cle($marque);
        $f = self::chercher("mimeType='" . self::DOSSIER . "' and appProperties has { key='dossier' and value='$cle' }")[0] ?? null;
        if ($f) return $f['id'];
        [$s, $f] = self::drive('POST', '/drive/v3/files?fields=id', ['Content-Type: application/json'], json_encode(['name' => $nom, 'mimeType' => self::DOSSIER, 'appProperties' => ['dossier' => $cle]] + ($parent ? ['parents' => [$parent]] : []), JSON_UNESCAPED_UNICODE));
        if ($s !== 200) throw self::erreur($s, $f);
        return $f['id'];
    }
    private static function cle(string $marque): string { return substr(hash('sha256', $marque), 0, 32); } // Google limite la longueur de ces marques

    private static function chercher(string $q): array
    {
        [$s, $j] = self::drive('GET', '/drive/v3/files?' . http_build_query(['q' => "$q and trashed=false", 'fields' => 'files(id,name,webViewLink,md5Checksum,createdTime)', 'orderBy' => 'createdTime', 'pageSize' => 200]));
        if ($s !== 200) throw self::erreur($s, $j);
        return $j['files'] ?? [];
    }
    private static function erreur(int $s, array $j): ErreurDocument
    {
        $raison = $j['error']['errors'][0]['reason'] ?? '';
        return new ErreurDocument(match (true) {
            $raison === 'storageQuotaExceeded' => 'Google Drive est plein.',
            in_array($raison, ['accessNotConfigured', 'SERVICE_DISABLED'], true) => "L'API Google Drive n'est pas activée dans le projet Google (voir le guide).",
            default => "Google Drive a répondu par une erreur ($s).",
        }, 502);
    }

    private static function drive(string $methode, string $chemin, array $entetes = [], ?string $corps = null): array
    {
        $r = self::http($methode, URL_GOOGLE_DRIVE . $chemin, [...$entetes, 'Authorization: Bearer ' . self::jeton()], $corps);
        return $r[0] === 401 ? self::http($methode, URL_GOOGLE_DRIVE . $chemin, [...$entetes, 'Authorization: Bearer ' . self::jeton(true)], $corps) : $r;
    }
    private static function http(string $methode, string $url, array $entetes, ?string $corps): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, optionsConnexionSure($url) + [CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $entetes] + ($corps === null ? [] : [CURLOPT_POSTFIELDS => $corps]));
        $r = curl_exec($ch);
        if ($r === false) throw erreurCertificat(curl_errno($ch)) ? new ErreurCertificat(MESSAGE_CERTIFICAT) : new ErreurDocument('Google Drive est injoignable.', 502);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string)$r, true) ?: []];
    }
}
