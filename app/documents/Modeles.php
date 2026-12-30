<?php
// Modèles de documents PDF ajoutés par les utilisateurs. La fiche du modèle (zones à remplir) est dans la base
// en ligne ; le PDF de fond, préparé par le navigateur, est un fichier de « maquettes_document ».
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../services/Candidats.php';

class ErreurDocument extends RuntimeException
{
    public function __construct(string $message, public int $statusCode = 400) { parent::__construct($message); }
}

final class ModelesDocuments
{
    public const CATEGORIES = ['visa' => 'demande de visa', 'candidature' => 'candidatures'];
    public const TAILLE_MAX = 20 * 1024 * 1024;
    private const CLE = 'modeles-documents.json';
    private const TYPES = ['texte', 'case', 'signature'];

    // La base en ligne est partagée entre les postes : on relit toujours la dernière version avant d'écrire.
    private static function lire(bool $frais = false): array
    {
        $vide = ['modeles' => [], 'champs' => []];
        return array_merge($vide, ($frais ? lireJsonDistantFrais(self::CLE, $vide) : lireJsonDistant(self::CLE, $vide)) ?? []);
    }

    public static function lister(bool $archives = false): array
    {
        $l = array_values(array_filter(self::lire()['modeles'], fn($m) => $archives || empty($m['archive'])));
        usort($l, fn($a, $b) => strcoll($a['nom'], $b['nom']));
        return $l;
    }
    public static function trouver(string $id): array
    {
        return self::lire()['modeles'][$id] ?? throw new ErreurDocument('Modèle introuvable.', 404);
    }

    // Modèles dont le nom contient tous les mots demandés ; le nom exact l'emporte.
    public static function chercher(string $texte): array
    {
        $mots = fn(string $s) => array_values(array_diff(array_filter(preg_split('/[^\p{L}\p{N}]+/u', sansAccents($s))), ['le', 'la', 'les', 'l', 'un', 'une', 'de', 'du', 'des', 'd', 'formulaire', 'document', 'modele', 'pdf']));
        $voulus = $mots($texte);
        $trouves = [];
        foreach (self::lister() as $m) {
            $nom = $mots($m['nom']);
            if ($m['id'] === $texte || sansAccents(trim($texte)) === sansAccents($m['nom'])) return [$m];
            if ($voulus && !array_filter($voulus, fn($v) => !array_filter($nom, fn($n) => str_starts_with($n, $v)))) $trouves[] = $m;
        }
        return $trouves;
    }

    public static function creer(string $nom, string $categorie, string $pdf, array $zones, array $auteur): array
    {
        $pages = self::controlerPdf($pdf);
        $m = ['id' => bin2hex(random_bytes(8)), 'version' => 1, 'archive' => false, 'creeLe' => gmdate('c'), 'par' => $auteur['nom'], 'pages' => $pages, 'md5' => md5($pdf)]
            + self::controler($nom, $categorie, $zones, count($pages));
        $m['fichier'] = "modele-{$m['id']}.pdf";
        // D'abord le fichier (vérifié), puis la fiche : un modèle listé a toujours son PDF.
        if (televerserFichierDistant("maquettes_document/{$m['fichier']}", $pdf) !== $m['md5']) throw new ErreurDocument("Le modèle n'a pas été copié correctement sur l'espace en ligne. Réessayez.", 502);
        self::ecrireLocal($m['fichier'], $pdf);
        self::ecrire($m);
        return $m;
    }

    public static function modifier(string $id, string $nom, string $categorie, array $zones): array
    {
        $m = self::trouver($id);
        $m = array_merge($m, self::controler($nom, $categorie, $zones, count($m['pages']), $id), ['version' => $m['version'] + 1, 'modifieLe' => gmdate('c')]);
        self::ecrire($m);
        return $m;
    }
    public static function archiver(string $id, bool $archive): void
    {
        self::ecrire(array_merge(self::trouver($id), ['archive' => $archive]));
    }

    // PDF de fond ; un poste qui ne l'a pas encore le télécharge.
    public static function pdf(array $m): string
    {
        $local = self::dossierLocal() . '/' . $m['fichier'];
        $pdf = is_file($local) ? (string)file_get_contents($local) : '';
        if (md5($pdf) !== $m['md5']) {
            $pdf = telechargerFichierDistant("maquettes_document/{$m['fichier']}");
            if (md5($pdf) !== $m['md5']) throw new ErreurDocument("Le PDF du modèle « {$m['nom']} » est abîmé : ajoutez ce modèle de nouveau.", 500);
            self::ecrireLocal($m['fichier'], $pdf);
        }
        return $pdf;
    }

    // ---------- Informations ajoutées par l'utilisateur (numéro de passeport, lieu de naissance...) ----------
    public static function champs(): array { return array_values(self::lire()['champs']); }
    public static function ajouterChamp(string $libelle): array
    {
        $libelle = trim(preg_replace('/\s+/', ' ', $libelle));
        if (mb_strlen($libelle) < 2 || mb_strlen($libelle) > 60) throw new ErreurDocument('Donnez un nom de 2 à 60 caractères à cette information.');
        $d = self::lire(true);
        foreach ([...array_map(fn($c) => $c[1], CHAMPS_INFOS), ...array_column($d['champs'], 'libelle')] as $l) {
            if (sansAccents($l) === sansAccents($libelle)) throw new ErreurDocument("L'information « $l » existe déjà.", 409);
        }
        $c = ['id' => slug($libelle) . '-' . bin2hex(random_bytes(2)), 'libelle' => $libelle];
        $d['champs'][$c['id']] = $c;
        ecrireJsonDistant(self::CLE, $d);
        return $c;
    }

    // ---------- Contrôles ----------
    public static function controlerPdf(string $pdf): array
    {
        if (!str_starts_with($pdf, '%PDF-')) throw new ErreurDocument("Ce fichier n'est pas un PDF valide.");
        if (strlen($pdf) > self::TAILLE_MAX) throw new ErreurDocument('Ce PDF dépasse 20 Mo.');
        try {
            $f = new \setasign\Fpdi\Tcpdf\Fpdi('P', 'pt');
            $n = $f->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($pdf));
            $pages = [];
            for ($i = 1; $i <= $n; $i++) { $t = $f->getTemplateSize($f->importPage($i)); $pages[] = ['l' => round($t['width'], 2), 'h' => round($t['height'], 2)]; }
        } catch (Throwable $e) { throw new ErreurDocument("Ce PDF ne peut pas être utilisé comme modèle. Ouvrez-le, imprimez-le « en PDF », puis ajoutez le fichier obtenu."); }
        if (!$pages) throw new ErreurDocument('Ce PDF ne contient aucune page.');
        return $pages;
    }

    public static function controler(string $nom, string $categorie, array $zones, int $nbPages, ?string $id = null): array
    {
        $nom = nettoyerNomCandidat($nom);
        if (mb_strlen($nom) < 2 || mb_strlen($nom) > 80) throw new ErreurDocument('Donnez au modèle un nom de 2 à 80 caractères.');
        if (!isset(self::CATEGORIES[$categorie])) throw new ErreurDocument('Choisissez où ranger le document.');
        foreach (self::lister() as $m) if ($m['id'] !== $id && sansAccents($m['nom']) === sansAccents($nom)) throw new ErreurDocument("Un modèle s'appelle déjà « {$m['nom']} ».", 409);
        if (!$zones) throw new ErreurDocument('Ajoutez au moins une zone à remplir.');
        if (count($zones) > 500) throw new ErreurDocument('Ce modèle a trop de zones (500 au plus).');
        $propres = [];
        foreach (array_values($zones) as $i => $z) $propres[] = self::controlerZone((array)$z, "z$i", $nbPages);
        return ['nom' => $nom, 'categorie' => $categorie, 'zones' => $propres];
    }

    private static function controlerZone(array $z, string $id, int $nbPages): array
    {
        $texte = fn(string $k, int $max) => is_scalar($z[$k] ?? '') ? mb_substr(trim((string)($z[$k] ?? '')), 0, $max) : '';
        $r = ['id' => $id, 'page' => (int)($z['page'] ?? 0), 'nom' => $texte('nom', 120), 'type' => $texte('type', 20), 'source' => $texte('source', 80)];
        $ou = $r['nom'] !== '' ? "« {$r['nom']} »" : "de la page {$r['page']}";
        if ($r['page'] < 1 || $r['page'] > $nbPages) throw new ErreurDocument("Zone $ou : page inconnue.");
        if (!in_array($r['type'], self::TYPES, true)) throw new ErreurDocument("Zone $ou : type inconnu.");
        foreach (['x', 'y', 'l', 'h'] as $k) {
            if (!is_numeric($z[$k] ?? null) || !is_finite((float)$z[$k])) throw new ErreurDocument("Zone $ou : position invalide.");
            $r[$k] = round((float)$z[$k], 5);
        }
        if ($r['x'] < 0 || $r['y'] < 0 || $r['l'] <= 0 || $r['h'] <= 0 || $r['x'] + $r['l'] > 1.001 || $r['y'] + $r['h'] > 1.001) throw new ErreurDocument("Zone $ou : elle dépasse de la page.");
        if (empty($z['confirme'])) throw new ErreurDocument("Zone $ou : indiquez ou confirmez ce qu'elle doit contenir.");
        $r['confirme'] = true;
        if ($r['type'] === 'signature') $r['source'] = 'signature';
        elseif (!self::sourceConnue($r['source'])) throw new ErreurDocument("Zone $ou : choisissez ce qu'elle doit contenir.");
        $r['obligatoire'] = $r['source'] !== 'vide' && !empty($z['obligatoire']);
        $r['format'] = in_array($z['format'] ?? '', Valeurs::FORMATS_DATE, true) ? $z['format'] : '';
        $r['texte'] = $texte('texte', 1000);
        $r['question'] = $texte('question', 200);
        $r['coche'] = $texte('coche', 200);
        if ($r['source'] === 'fixe' && $r['type'] === 'texte' && $r['texte'] === '') throw new ErreurDocument("Zone $ou : écrivez le texte fixe.");
        if ($r['source'] === 'question' && $r['question'] === '') throw new ErreurDocument("Zone $ou : écrivez la question à poser.");
        if ($r['type'] === 'case' && !in_array($r['source'], ['fixe', 'vide'], true) && $r['coche'] === '') throw new ErreurDocument("Zone $ou : indiquez pour quelle valeur cocher la case.");
        $r['multiligne'] = !empty($z['multiligne']);
        $r['peigne'] = max(0, min(60, (int)($z['peigne'] ?? 0)));
        $r['taille'] = is_numeric($z['taille'] ?? null) && $z['taille'] >= 6 && $z['taille'] <= 24 ? (float)$z['taille'] : 0;
        $r['correspondances'] = [];
        foreach (array_slice((array)($z['correspondances'] ?? []), 0, 30, true) as $de => $vers) {
            if (is_scalar($vers) && trim((string)$de) !== '' && trim((string)$vers) !== '') $r['correspondances'][mb_substr(trim((string)$de), 0, 100)] = mb_substr(trim((string)$vers), 0, 200);
        }
        return $r;
    }
    private static function sourceConnue(string $s): bool
    {
        if (in_array($s, ['fixe', 'date', 'question', 'vide', 'nomComplet'], true)) return true;
        if (str_starts_with($s, 'info:')) return in_array(substr($s, 5), array_column(CHAMPS_INFOS, 0), true);
        return str_starts_with($s, 'perso:') && isset(self::lire()['champs'][substr($s, 6)]);
    }

    private static function ecrire(array $m): void
    {
        $d = self::lire(true);
        $d['modeles'][$m['id']] = $m;
        ecrireJsonDistant(self::CLE, $d);
    }
    private static function dossierLocal(): string { return $GLOBALS['config']['dossierData'] . '/maquettes_document'; }
    private static function ecrireLocal(string $fichier, string $pdf): void
    {
        if (!is_dir(self::dossierLocal())) mkdir(self::dossierLocal(), 0777, true);
        file_put_contents(self::dossierLocal() . "/$fichier", $pdf, LOCK_EX);
    }
}
