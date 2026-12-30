<?php
// Relève les dates, heures et nombres d'un texte français ou allemand sous une forme commune,
// pour vérifier que le modèle n'en a ni perdu, ni changé, ni inventé.
declare(strict_types=1);

final class Reperes
{
    private const MOIS = ['janvier' => 1, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6, 'juillet' => 7, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'decembre' => 12,
        'januar' => 1, 'februar' => 2, 'marz' => 3, 'april' => 4, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];

    // Petits nombres souvent écrits en lettres d'un côté et en chiffres de l'autre (« 6 mois », « sechs Monate »).
    private const EN_LETTRES = ['1' => 'un|une|ein|eine[mnrs]?', '2' => 'deux|zwei', '3' => 'trois|drei', '4' => 'quatre|vier', '5' => 'cinq|funf', '6' => 'six|sechs', '7' => 'sept|sieben', '8' => 'huit|acht', '9' => 'neuf|neun', '10' => 'dix|zehn', '11' => 'onze|elf', '12' => 'douze|zwolf'];

    /** @return string[] ex. « 24/12/2026 », « 10:30 », « 1200 » */
    public static function extraire(string $texte): array
    {
        $t = str_replace(["\u{a0}", "\u{202f}"], ' ', sansAccents($texte));
        $mois = implode('|', array_keys(self::MOIS));
        $l = [];
        $prendre = function (string $re, callable $forme) use (&$t, &$l) {
            $t = preg_replace_callback($re, function ($m) use (&$l, $forme) { $l[] = $forme($m); return ' ; '; }, $t);
        };
        $an = fn(string $a) => strlen($a) === 2 ? "20$a" : $a;
        $prendre('/\b(\d{4})-(\d{2})-(\d{2})\b/', fn($m) => "$m[3]/$m[2]/$m[1]");
        $prendre('#\b(\d{1,2})[./](\d{1,2})[./](\d{4}|\d{2})\b#', fn($m) => sprintf('%02d/%02d/%s', $m[1], $m[2], $an($m[3])));
        $prendre("/\\b(\\d{1,2})(?:er\\s+|\\.\\s*|\\s+)($mois)\\s+(\\d{4})\\b/", fn($m) => sprintf('%02d/%02d/%s', $m[1], self::MOIS[$m[2]], $m[3]));
        $prendre("/\\b(\\d{1,2})(?:er\\s+|\\.\\s*|\\s+)($mois)\\b/", fn($m) => sprintf('%02d/%02d', $m[1], self::MOIS[$m[2]]));
        $prendre("/\\b($mois)\\s+(\\d{4})\\b/", fn($m) => sprintf('%02d/%s', self::MOIS[$m[1]], $m[2]));
        $rond = fn(string $n) => preg_replace('/\.00?$/', '', $n); // 1340,00 = 1340
        $heure = fn($m) => sprintf('%02d:%02d', $m[1], (int)($m[2] ?? 0));
        $prendre('/\b(\d{1,2}):(\d{2})\b/', $heure);
        $prendre('/\b(\d{1,2})\.(\d{2})\s*uhr\b/', $heure);
        $prendre('/\b(\d{1,2})\s*(?:h|heures?|uhr)\s*(\d{2})?\b/', $heure);
        $prendre('#(?<!\d)\+?\d(?:[ /-]?\d){8,}\b#', fn($m) => preg_replace('/\D/', '', $m[0]));
        $prendre("/(?<![\\d.,])\\d{1,3}(?:[ .']\\d{3})+(?:,\\d+)?(?!\\d)/", fn($m) => $rond(str_replace([' ', '.', "'", ','], ['', '', '', '.'], $m[0])));
        $prendre('/\d+(?:[.,]\d+)?/', fn($m) => $rond(str_replace(',', '.', $m[0])));
        return $l;
    }

    // Présents dans $a mais pas dans $b (en tenant compte des répétitions si $compter).
    public static function absents(string $a, string $b, bool $compter = true): array
    {
        $dansB = self::extraire($b);
        if (!$compter) return array_values(array_unique(array_diff(self::extraire($a), $dansB)));
        $manque = [];
        foreach (self::extraire($a) as $x) {
            $i = array_search($x, $dansB, true);
            if ($i === false) $manque[] = $x; else unset($dansB[$i]);
        }
        return array_values(array_filter(array_unique($manque), fn($x) => !isset(self::EN_LETTRES[$x]) || !preg_match('/\b(?:' . self::EN_LETTRES[$x] . ')\b/', sansAccents($b))));
    }
}
