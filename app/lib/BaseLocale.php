<?php
// Version d'essai : remplace la base et l'espace en ligne par un dossier de cet ordinateur. Active seulement si
// la constante BASE_LOCALE est définie (app/lib/secrets.php de la version d'essai). Aucune donnée ne sort du poste :
// pas d'appel au serveur, et les e-mails sont écrits dans un dossier au lieu d'être envoyés.
declare(strict_types=1);

function essaiLocal(): bool { return defined('BASE_LOCALE') && BASE_LOCALE !== ''; }

final class BaseLocale
{
    // Même contrat que l'API en ligne : [stockage|fichiers]/[action].
    public static function appel(string $espace, string $action, array $corps): array
    {
        $verrou = self::verrou();
        try {
            return match ("$espace/$action") {
                'stockage/lire' => ['ok' => true, 'existe' => ($v = self::lire('cles', (string)$corps['cle'])) !== null, 'valeur' => $v],
                'stockage/lire-plusieurs' => ['ok' => true, 'valeurs' => array_combine($corps['cles'], array_map(fn($c) => self::lire('cles', (string)$c), $corps['cles']))],
                'stockage/ecrire' => ['ok' => self::ecrire('cles', (string)$corps['cle'], (string)$corps['valeur'])],
                'fichiers/televerser' => ['ok' => self::ecrire('fichiers', $corps['chemin'], $c = (string)base64_decode($corps['contenu'])), 'md5' => md5($c)],
                'fichiers/telecharger' => ['ok' => true, 'existe' => ($v = self::lire('fichiers', $corps['chemin'])) !== null, 'contenu' => base64_encode((string)$v)],
                'fichiers/liste' => ['ok' => true, 'fichiers' => self::liste()],
                'fichiers/supprimer' => ['ok' => self::supprimer($corps['chemin'])],
                default => throw new RuntimeException("Action inconnue en version d'essai : $espace/$action"),
            };
        } finally { fclose($verrou); }
    }

    // Garde l'e-mail complet (.eml, lisible dans Mail) au lieu de l'envoyer.
    public static function deposerEmail(string $message, string $destinataire): void
    {
        $d = self::dossier('../emails-non-envoyes');
        $nom = date('Y-m-d H.i.s') . ' ' . preg_replace('/[^\w.@-]/', '_', $destinataire) . ' ' . bin2hex(random_bytes(2));
        if (file_put_contents("$d/$nom.eml", $message) === false) throw new RuntimeException("L'e-mail n'a pas pu être écrit dans le dossier d'essai.");
    }

    private static function dossier(string $sous): string
    {
        $d = BASE_LOCALE . "/$sous";
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) throw new RuntimeException("Dossier d'essai impossible à créer : $d");
        return $d;
    }
    // Plusieurs processus écrivent en même temps (page ouverte, tâche de fond, assistant).
    private static function verrou()
    {
        $f = fopen(self::dossier('.') . '/verrou', 'c');
        if (!$f || !flock($f, LOCK_EX)) throw new RuntimeException("Base d'essai occupée.");
        return $f;
    }
    // Le nom d'origine est encodé : aucun chemin reçu ne sert de chemin réel.
    private static function chemin(string $sous, string $cle): string
    {
        $nom = rawurlencode($cle);
        if ($cle === '') throw new RuntimeException('Clé manquante.');
        return self::dossier($sous) . '/' . (strlen($nom) > 200 ? md5($cle) : $nom);
    }
    private static function lire(string $sous, string $cle): ?string
    {
        $f = self::chemin($sous, $cle);
        return is_file($f) ? (string)file_get_contents($f) : null;
    }
    private static function ecrire(string $sous, string $cle, string $contenu): bool
    {
        $f = self::chemin($sous, $cle);
        if (file_put_contents("$f.tmp", $contenu) !== strlen($contenu) || !rename("$f.tmp", $f)) throw new RuntimeException("Écriture impossible dans la base d'essai.");
        if ($sous === 'fichiers') {
            $noms = self::noms();
            $noms[basename($f)] = $cle;
            file_put_contents(self::dossier('.') . '/noms.json', json_encode($noms, JSON_UNESCAPED_UNICODE));
        }
        return true;
    }
    private static function noms(): array { return json_decode((string)@file_get_contents(self::dossier('.') . '/noms.json'), true) ?: []; }
    private static function liste(): array
    {
        $r = [];
        foreach (self::noms() as $nom => $cle) {
            $f = self::dossier('fichiers') . "/$nom";
            if (is_file($f)) $r[$cle] = ['md5' => md5_file($f), 'taille' => filesize($f), 'maj' => gmdate('Y-m-d\TH:i:s\Z', filemtime($f))];
        }
        return $r;
    }
    private static function supprimer(string $cle): bool
    {
        $f = self::chemin('fichiers', $cle);
        return !is_file($f) || unlink($f);
    }
}
