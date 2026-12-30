<?php
// Documents préparés mais pas encore acceptés : gardés sur ce poste, effacés après la réponse ou au bout de 7 jours.
declare(strict_types=1);

require_once __DIR__ . '/Remplisseur.php';

final class Brouillons
{
    private const DUREE = 7 * 86400;
    public static function dossier(): string { $d = $GLOBALS['config']['dossierData'] . '/brouillons'; if (!is_dir($d)) mkdir($d, 0777, true); return $d; }
    private static function chemin(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) throw new ErreurDocument('Document préparé introuvable.', 404);
        return self::dossier() . "/$id";
    }

    // Prépare un document : renvoie ['brouillon' => ...] ou ['manques' => ..., 'liste' => ...] s'il faut d'abord compléter.
    public static function preparer(array $modele, array $candidat, array $reponses, string $auteur): array
    {
        if (!empty($modele['archive'])) throw new ErreurDocument("Le modèle « {$modele['nom']} » a été retiré.", 409);
        $v = Valeurs::reunir($modele, $candidat, $reponses);
        if ($v['manques']) return ['manques' => $v['manques'], 'liste' => $v['liste']];
        return ['brouillon' => self::creer($modele, $candidat, $v, $reponses, $auteur)];
    }

    // $valeurs : résultat de Valeurs::reunir, sans manque.
    public static function creer(array $modele, array $candidat, array $valeurs, array $reponses, string $auteur): array
    {
        $r = Remplisseur::remplir(ModelesDocuments::pdf($modele), $valeurs['zones'], array_filter($valeurs['zones'], fn($z) => $z['type'] === 'signature') ? Signatures::png($candidat['id']) : null);
        if ($r['pages'] !== count($modele['pages'])) throw new ErreurDocument('Le document produit est incomplet. Rien n\'a été enregistré.', 500);
        $id = bin2hex(random_bytes(12));
        $b = ['id' => $id, 'candidat' => ['id' => $candidat['id'], 'nom' => $candidat['nom'], 'dossier' => $candidat['nomDossier']], 'modele' => ['id' => $modele['id'], 'nom' => $modele['nom'], 'version' => $modele['version']],
            'categorie' => $modele['categorie'], 'liste' => $valeurs['liste'], 'alertes' => array_merge($r['problemes'], $valeurs['alertes']), 'reponses' => $reponses, 'auteur' => $auteur, 'cree' => time(), 'empreinte' => hash('sha256', $r['pdf'])];
        file_put_contents(self::chemin($id) . '.pdf', $r['pdf']);
        self::ecrire($b);
        return $b;
    }
    public static function lire(string $id, ?string $auteur = null): array
    {
        $b = json_decode((string)@file_get_contents(self::chemin($id) . '.json'), true);
        if (!is_array($b) || ($auteur !== null && $b['auteur'] !== $auteur)) throw new ErreurDocument('Ce document préparé n\'existe plus. Demandez-le de nouveau.', 404);
        return $b;
    }
    // Octets du PDF, seulement s'ils sont identiques à ceux qui ont été préparés et montrés.
    public static function pdf(array $b): string
    {
        $pdf = (string)@file_get_contents(self::chemin($b['id']) . '.pdf');
        if (!hash_equals($b['empreinte'], hash('sha256', $pdf))) throw new ErreurDocument("Le document préparé a été modifié depuis l'aperçu : il n'a pas été enregistré. Demandez-le de nouveau.", 409);
        return $pdf;
    }
    public static function ecrire(array $b): void { file_put_contents(self::chemin($b['id']) . '.json', json_encode($b, JSON_UNESCAPED_UNICODE), LOCK_EX); }
    public static function supprimer(string $id): void { foreach (['.pdf', '.json'] as $e) if (is_file(self::chemin($id) . $e)) unlink(self::chemin($id) . $e); }

    public static function purger(): void
    {
        foreach (scandir(self::dossier()) as $f) {
            $c = self::dossier() . "/$f";
            if (is_file($c) && preg_match('/^(envoi-)?[a-f0-9]{24}\.(pdf|json)$/', $f) && time() - filemtime($c) > self::DUREE) unlink($c);
        }
    }
}
