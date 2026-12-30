<?php
// Signature (image) d'un candidat. Inutilisable sans l'accord attesté. Jamais montrée au modèle d'IA.
declare(strict_types=1);

require_once __DIR__ . '/Modeles.php';

final class Signatures
{
    private static function fichier(string $id): string { return $GLOBALS['config']['dossierData'] . "/signatures/$id.json"; }

    public static function lire(string $candidatId): ?array { return lireJson(self::fichier($candidatId), null); }
    public static function utilisable(string $candidatId): bool { $s = self::lire($candidatId); return !empty($s['image']) && !empty($s['accord']['date']); }
    public static function etat(string $candidatId): array
    {
        $s = self::lire($candidatId);
        return ['presente' => !empty($s['image']), 'accord' => $s['accord'] ?? null];
    }
    public static function png(string $candidatId): string
    {
        $s = self::lire($candidatId);
        if (empty($s['image'])) throw new ErreurDocument("La signature de ce candidat n'est pas enregistrée.", 404);
        return (string)base64_decode($s['image']);
    }

    public static function enregistrer(string $candidatId, string $octets, bool $accord, array $auteur): void
    {
        if (!$accord) throw new ErreurDocument("Cochez la case : sans l'accord du candidat, sa signature ne peut pas être enregistrée.");
        if (strlen($octets) > 5 * 1024 * 1024) throw new ErreurDocument('Cette image est trop lourde (5 Mo au plus).');
        $type = typeImage($octets);
        $dim = $type ? @getimagesizefromstring($octets) : false;
        if (!$dim || $dim[0] * $dim[1] > 40_000_000) throw new ErreurDocument("Ce fichier n'est pas une image JPG ou PNG utilisable.");
        $src = @imagecreatefromstring($octets);
        if (!$src) throw new ErreurDocument("Cette image est illisible.");
        // Image refaite à neuf : taille raisonnable, fond transparent conservé, aucune donnée cachée de la photo.
        $k = min(1, 1000 / imagesx($src), 500 / imagesy($src));
        [$l, $h] = [max(1, (int)round(imagesx($src) * $k)), max(1, (int)round(imagesy($src) * $k))];
        $dst = imagecreatetruecolor($l, $h);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $l, $h, imagesx($src), imagesy($src));
        ob_start();
        imagepng($dst, null, 9);
        ecrireJson(self::fichier($candidatId), ['image' => base64_encode((string)ob_get_clean()), 'accord' => ['date' => gmdate('c'), 'par' => $auteur['nom']]]);
    }
    public static function supprimer(string $candidatId): void
    {
        if (self::lire($candidatId) !== null) ecrireJson(self::fichier($candidatId), null);
    }
}
