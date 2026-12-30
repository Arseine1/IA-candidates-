<?php
// Ce qui attend l'utilisateur aujourd'hui : calculé à la demande, rien n'est envoyé ni modifié.
declare(strict_types=1);

final class AFaire
{
    private const CLE = 'a-faire.json'; // lignes marquées « Fait », communes à tous les postes
    private const JOURS_REPONSES = 45;
    private const SANS_SUITE = ['Refus', 'Accusé de réception'];

    public static function lister(): array
    {
        $faits = lireJsonDistant(self::CLE, []) ?? [];
        $suivis = [];
        foreach (listerCandidats() as $c) if (!in_array($c['situation'], ['gele', 'archive'], true)) $suivis[$c['id']] = $c;
        $l = [];
        $ajouter = function (string $id, string $genre, array $c, string $texte, ?string $dire = null) use (&$l, $faits) {
            if (!isset($faits[$id])) $l[] = ['id' => $id, 'genre' => $genre, 'candidat' => $c['id'], 'nom' => $c['nom'], 'texte' => $texte, 'dire' => $dire];
        };
        $envois = array_column(lireEnvois(), null, 'id');
        $derniers = [];
        foreach (Courriels::envoyes() as $x) $derniers[$x['envoiId']] = max($derniers[$x['envoiId']] ?? 0, strtotime($x['date']));
        $reponses = lireReponses();
        usort($reponses, fn($a, $b) => strcmp($b['date'], $a['date']));
        foreach ($reponses as $r) {
            $e = $envois[$r['envoiId']] ?? null;
            $c = $suivis[$e['candidat'] ?? ''] ?? null;
            $quand = strtotime($r['date']);
            if (!$c || in_array($r['categorie'], self::SANS_SUITE, true) || $quand < time() - self::JOURS_REPONSES * 86400 || ($derniers[$e['id']] ?? 0) > $quand) continue;
            $ajouter("reponse:{$r['id']}", 'Réponse à traiter', $c, "{$e['clinique']} : {$r['categorie']}, reçue le " . date('d/m/Y', $quand), "Prépare un e-mail de {$c['nom']} à {$e['clinique']} : ");
        }
        $remplis = [];
        foreach (Enregistrement::lister() as $d) $remplis[$d['candidat']][] = $d;
        $visa = [];
        foreach ($suivis as $c) {
            $v = Visa::etat($c, $remplis[$c['id']] ?? []);
            foreach ($v['pieces'] as $p) {
                if (in_array($p['code'], ['expire', 'bientot'], true)) $ajouter("visa:{$c['id']}:{$p['id']}:{$p['code']}:{$p['fin']}", $p['etat'], $c, "{$p['libelle']} : fin le " . date('d/m/Y', strtotime($p['fin'])));
            }
            $manque = $v['ouvert'] ? array_column(array_filter($v['pieces'], fn($p) => $p['code'] === 'manquant'), 'libelle') : [];
            if ($manque) $visa[] = [$c, $manque];
        }
        foreach ($visa as [$c, $manque]) $ajouter("visa:{$c['id']}:" . substr(md5(implode('|', $manque)), 0, 10), 'Dossier de visa', $c, count($manque) . ' pièce(s) manquante(s) : ' . implode(', ', array_slice($manque, 0, 4)) . (count($manque) > 4 ? '…' : ''), "Où en est le dossier de visa de {$c['nom']} ?");
        foreach ($suivis as $c) if ($c['manquants']) $ajouter("dossier:{$c['id']}:" . substr(md5(implode('|', $c['manquants'])), 0, 10), 'Documents manquants', $c, implode(', ', $c['manquants']));
        return $l;
    }

    public static function marquer(string $id, bool $fait, string $par): void
    {
        if (!preg_match('/^(reponse|visa|dossier):[\p{L}\p{N}:._-]{1,150}$/u', $id)) throw new ErreurDocument('Ligne inconnue.', 404);
        $l = array_filter(lireJsonDistantFrais(self::CLE, []) ?? [], fn($x) => strtotime($x['date']) > time() - 400 * 86400);
        if ($fait) $l[$id] = ['date' => gmdate('c'), 'par' => $par]; else unset($l[$id]);
        ecrireJsonDistant(self::CLE, $l);
    }
}
