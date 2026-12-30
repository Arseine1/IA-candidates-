<?php
// Bilan d'activité sur une période. Tous les chiffres viennent des envois et réponses enregistrés, jamais du modèle.
declare(strict_types=1);

final class Rapports
{
    private const MOIS = ['janvier', 'fevrier', 'mars', 'avril', 'mai', 'juin', 'juillet', 'aout', 'septembre', 'octobre', 'novembre', 'decembre'];

    /** @return ?array{0:string,1:string} du, au (AAAA-MM-JJ), ou null si aucune période n'est reconnue */
    public static function periode(string $texte, ?DateTimeImmutable $jour = null): ?array
    {
        $j = ($jour ?? new DateTimeImmutable('today'))->setTime(0, 0);
        $t = str_replace('’', "'", sansAccents($texte));
        $f = fn(DateTimeImmutable $a, DateTimeImmutable $b) => [$a->format('Y-m-d'), $b->format('Y-m-d')];
        $mois = implode('|', self::MOIS);
        $dates = [];
        if (preg_match_all("#\\b(\\d{1,2})(?:[./-](\\d{1,2})|(?:er)?\\s+($mois))(?:[./\\s-]+(\\d{4}))?\\b#", $t, $l, PREG_SET_ORDER)) {
            foreach ($l as $m) {
                $mo = $m[2] !== '' ? (int)$m[2] : array_search($m[3], self::MOIS, true) + 1;
                $a = (int)($m[4] ?? 0);
                $dates[] = [$a, $mo, (int)$m[1]];
            }
            if (count($dates) >= 2) {
                [$d, $e] = $dates;
                $e[0] = $e[0] ?: (int)$j->format('Y');
                $d[0] = $d[0] ?: ($d[1] > $e[1] ? $e[0] - 1 : $e[0]);
                if (checkdate($d[1], $d[2], $d[0]) && checkdate($e[1], $e[2], $e[0])) { $r = [sprintf('%04d-%02d-%02d', ...$d), sprintf('%04d-%02d-%02d', ...$e)]; sort($r); return $r; }
                return null;
            }
        }
        if (preg_match('/\b(\d{1,3}) derniers jours\b/', $t, $m)) return $f($j->modify('-' . max(0, (int)$m[1] - 1) . ' days'), $j);
        if (str_contains($t, "aujourd'hui")) return $f($j, $j);
        if (preg_match('/\bhier\b/', $t)) return $f($j->modify('-1 day'), $j->modify('-1 day'));
        $lundi = $j->modify('-' . ((int)$j->format('N') - 1) . ' days');
        if (preg_match('/semaine (derniere|passee|precedente)/', $t)) return $f($lundi->modify('-7 days'), $lundi->modify('-1 day'));
        if (preg_match('/\bsemaine\b/', $t)) return $f($lundi, $lundi->modify('+6 days'));
        $premier = $j->modify('first day of this month');
        if (preg_match("/(?<!\\p{L})($mois)(?!\\p{L})(?:\\s+(\\d{4}))?/u", $t, $m)) {
            $mo = array_search($m[1], self::MOIS, true) + 1;
            $a = isset($m[2]) ? (int)$m[2] : (int)$j->format('Y') - ($mo > (int)$j->format('n') ? 1 : 0); // « décembre » dit en janvier : celui qui vient de finir
            $d = new DateTimeImmutable(sprintf('%04d-%02d-01', $a, $mo));
            return $f($d, $d->modify('last day of this month'));
        }
        if (preg_match('/mois (dernier|passe|precedent)/', $t)) return $f($premier->modify('-1 month'), $premier->modify('-1 day'));
        if (preg_match('/\b(mois|mensuel)\b/', $t)) return $f($premier, $premier->modify('last day of this month'));
        if (preg_match('/annee (derniere|passee|precedente)|\ban dernier\b/', $t)) { $a = (int)$j->format('Y') - 1; return ["$a-01-01", "$a-12-31"]; }
        if (preg_match('/\b(20\d\d)\b/', $t, $m)) return ["$m[1]-01-01", "$m[1]-12-31"];
        if (preg_match('/\b(annee|annuel)\b/', $t)) return [$j->format('Y') . '-01-01', $j->format('Y') . '-12-31'];
        return null;
    }
    public static function jour(string $iso): string { return date('d/m/Y', strtotime($iso)); }

    public static function calculer(string $du, string $au, ?array $candidat = null): array
    {
        $id = $candidat['id'] ?? null;
        $s = calculerStatistiques(['du' => $du, 'au' => $au, 'candidat' => $id]);
        $dans = fn(string $date) => jourDe($date) >= $du && jourDe($date) <= $au;
        $envois = array_column(lireEnvois(), null, 'id');
        $recues = array_filter(lireReponses(), fn($r) => $dans($r['date']) && isset($envois[$r['envoiId']]) && ($id === null || $envois[$r['envoiId']]['candidat'] === $id));
        $t = $s['total'];
        return ['du' => $du, 'au' => $au, 'titre' => 'Bilan du ' . self::jour($du) . ' au ' . self::jour($au) . ($candidat ? " : {$candidat['nom']}" : ''),
            'chiffres' => [['Candidatures envoyées', $t['envoyes']], ['Adresses invalides', $t['invalides']], ['Envois en erreur', $t['erreurs']], ['Candidatures ayant reçu une réponse', $t['reponses'] . ($t['delivres'] ? " ({$t['taux']} %)" : '')], ['Entretiens proposés', $t['entretiens']],
                ['Réponses arrivées pendant la période', count($recues)], ['E-mails écrits aux cliniques', count(array_filter(Courriels::envoyes($id), fn($x) => $dans($x['date'])))],
                ['Formulaires remplis', count(array_filter(Enregistrement::lister($id), fn($x) => $dans($x['date'])))]],
            'candidats' => array_map(fn($c) => [$c['nom'], (string)$c['envoyes'], (string)$c['reponses'], (string)$c['entretiens'], $c['derniere'] ? "{$c['derniere']['categorie']} ({$c['derniere']['clinique']})" : '–'], $s['parCandidat']),
            'categories' => array_values(array_map(fn($k, $n) => [$k, (string)$n], array_keys(array_filter($s['parCategorie'])), array_filter($s['parCategorie']))),
            'total' => $t, 'recues' => count($recues)];
    }

    public static function pdf(array $b): string
    {
        $p = new TCPDF();
        $p->setPrintHeader(false);
        $p->setFooterFont(['freesans', '', 8]);
        $p->SetMargins(18, 18, 18);
        $p->SetAutoPageBreak(true, 20);
        $p->SetTitle($b['titre']);
        $p->AddPage();
        $p->SetFont('freesans', '', 10);
        $e = fn($x) => echapperHtml((string)$x);
        $table = fn(array $tetes, array $largeurs, array $lignes) => '<table cellpadding="5" border="0">' . ($tetes ? '<thead><tr style="background-color:#0f766e;color:#ffffff;font-weight:bold">' . implode('', array_map(fn($x, $l) => "<td width=\"$l%\">{$e($x)}</td>", $tetes, $largeurs)) . '</tr></thead>' : '')
            . implode('', array_map(fn($ligne, $i) => '<tr nobr="true" style="background-color:' . ($i % 2 ? '#f1f5f4' : '#ffffff') . '">' . implode('', array_map(fn($x, $l) => "<td width=\"$l%\">{$e($x)}</td>", $ligne, $largeurs)) . '</tr>', $lignes, array_keys($lignes))) . '</table>';
        $h = "<h1 style=\"color:#0f766e;font-size:18pt\">{$e($b['titre'])}</h1><p style=\"color:#475467\">Établi le " . date('d/m/Y à H:i') . '</p>' . $table([], [70, 30], $b['chiffres']);
        if ($b['candidats']) $h .= '<h2 style="font-size:13pt">Par candidat</h2>' . $table(['Candidat', 'Envoyées', 'Avec réponse', 'Entretiens', 'Dernière réponse'], [28, 12, 15, 13, 32], $b['candidats']);
        if ($b['categories']) $h .= '<h2 style="font-size:13pt">Réponses à ces candidatures</h2>' . $table(['Type de réponse', 'Nombre'], [70, 30], $b['categories']);
        $p->writeHTML($h . '<p style="color:#475467;font-size:8.5pt">Les réponses et entretiens sont ceux des candidatures envoyées pendant la période, même s\'ils sont arrivés après.</p>');
        return $p->Output('', 'S');
    }
}
