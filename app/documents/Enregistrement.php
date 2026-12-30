<?php
// Enregistre un document accepté : espace en ligne (référence), copie locale, puis Google Drive.
// Chaque étape peut être rejouée sans créer de doublon : le nom du fichier est fixé une fois pour toutes.
declare(strict_types=1);

require_once __DIR__ . '/Brouillons.php';
require_once __DIR__ . '/Drive.php';
require_once __DIR__ . '/../services/Phases.php';
require_once __DIR__ . '/../services/Espace.php';

final class Enregistrement
{
    private const CLE = 'documents-remplis.json';
    private const ESSAIS_DRIVE = 200;

    public static function lister(?string $candidatId = null): array
    {
        $l = array_reverse(array_values(lireJsonDistant(self::CLE, []) ?? []));
        return $candidatId === null ? $l : array_values(array_filter($l, fn($d) => $d['candidat'] === $candidatId));
    }
    public static function trouver(string $id): array
    {
        return (lireJsonDistant(self::CLE, []) ?? [])[$id] ?? throw new ErreurDocument('Document introuvable.', 404);
    }

    public static function enregistrer(string $brouillonId, string $empreinte, array $auteur): array
    {
        // Un double clic ou deux onglets ne doivent pas enregistrer deux fois : une seule opération à la fois.
        return self::seul(function () use ($brouillonId, $empreinte, $auteur) {
        $deja = (lireJsonDistantFrais(self::CLE, []) ?? [])[$brouillonId] ?? null;
        try { $b = Brouillons::lire($brouillonId); } catch (ErreurDocument $e) { if ($deja) return $deja; throw $e; }
        if (!hash_equals($b['empreinte'], $empreinte)) throw new ErreurDocument("Ce n'est pas le document montré à l'aperçu : rien n'a été enregistré.", 409);
        $pdf = Brouillons::pdf($b);
        if (empty($b['chemin'])) {
            $b['chemin'] = self::cheminLibre($b);
            Brouillons::ecrire($b); // avant tout envoi : une reprise écrira au même endroit
        }
        if (televerserFichierDistant($b['chemin'], $pdf) !== md5($pdf)) throw new ErreurDocument("La copie sur l'espace en ligne est incorrecte. Réessayez.", 502);
        ecrireLocalEspace($b['chemin'], $pdf);
        $d = ['id' => $b['id'], 'candidat' => $b['candidat']['id'], 'candidatNom' => $b['candidat']['nom'], 'dossier' => $b['candidat']['dossier'], 'modele' => $b['modele'], 'categorie' => $b['categorie'], 'chemin' => $b['chemin'],
            'nom' => basename($b['chemin']), 'md5' => md5($pdf), 'date' => gmdate('c'), 'par' => $auteur['nom'], 'poste' => gethostname(), 'drive' => $deja['drive'] ?? ['etat' => Drive::connecte() ? 'attente' : 'non_connecte', 'essais' => 0]];
        self::ecrire($d);
        if ($d['drive']['etat'] === 'attente') $d = self::copierDrive($d);
        Brouillons::supprimer($b['id']);
        return $d;
        });
    }
    // Verrou commun aux enregistrements et aux copies Drive de ce poste. Sans attente : renvoie null si c'est occupé.
    private static function seul(callable $fn, bool $attendre = true): mixed
    {
        $v = fopen(Brouillons::dossier() . '/verrou', 'c');
        if (!$v) throw new RuntimeException('Dossier de données inaccessible.');
        if (!flock($v, $attendre ? LOCK_EX : LOCK_EX | LOCK_NB)) return null;
        try { return $fn(); } finally { flock($v, LOCK_UN); fclose($v); }
    }

    public static function pdf(array $d): string
    {
        $local = cheminLocalEspace($d['chemin']);
        $pdf = $local && is_file($local) ? (string)file_get_contents($local) : '';
        return md5($pdf) === $d['md5'] ? $pdf : telechargerFichierDistant($d['chemin']);
    }

    // Une copie Drive ratée ne fait pas perdre le document : elle est retentée par la tâche de fond.
    private static function copierDrive(array $d): array
    {
        try {
            $f = Drive::deposer($d['id'], $d['nom'], self::pdf($d), $d['candidat'], $d['candidatNom'], ModelesDocuments::CATEGORIES[$d['categorie']]);
            $d['drive'] = ['etat' => 'ok', 'id' => $f['id'], 'lien' => $f['lien'], 'essais' => $d['drive']['essais'] + 1];
        } catch (Throwable $e) {
            $essais = $d['drive']['essais'] + 1;
            $d['drive'] = ['etat' => $essais >= self::ESSAIS_DRIVE ? 'echec' : 'attente', 'essais' => $essais, 'dernier' => time(), 'erreur' => $e instanceof ErreurDocument ? $e->getMessage() : 'Google Drive est injoignable.'];
        }
        self::ecrire($d);
        return $d;
    }
    // Relance les copies Drive en attente de ce poste, de plus en plus espacées.
    public static function reprendreCopies(bool $toutDeSuite = false): int
    {
        if (!Drive::connecte()) return 0;
        return (int)self::seul(function () use ($toutDeSuite) {
        $n = 0;
        foreach (self::lister() as $d) {
            if ($d['poste'] !== gethostname() || !in_array($d['drive']['etat'], $toutDeSuite ? ['attente', 'non_connecte', 'echec'] : ['attente'], true)) continue;
            if (!$toutDeSuite && time() - ($d['drive']['dernier'] ?? 0) < min(3600, 60 * 2 ** min(6, $d['drive']['essais']))) continue;
            if (self::copierDrive($d)['drive']['etat'] === 'ok') $n++; else break; // Drive en panne : inutile d'insister sur les autres
        }
        return $n;
        }, $toutDeSuite);
    }

    // Nom avec le modèle, la date et, si besoin, un numéro : un document existant n'est jamais écrasé.
    private static function cheminLibre(array $b): string
    {
        $dossier = "candidats/{$b['candidat']['dossier']}/" . ModelesDocuments::CATEGORIES[$b['categorie']];
        $pris = array_map('mb_strtolower', array_keys(listerFichiersDistants()));
        for ($i = 1;; $i++) {
            $c = "$dossier/{$b['modele']['nom']} " . date('Y-m-d') . ($i > 1 ? " ($i)" : '') . '.pdf';
            if (!in_array(mb_strtolower($c), $pris, true) && !file_exists((string)cheminLocalEspace($c))) return $c;
        }
    }
    private static function ecrire(array $d): void
    {
        $l = lireJsonDistantFrais(self::CLE, []);
        $l[$d['id']] = $d;
        ecrireJsonDistant(self::CLE, $l);
    }
}
