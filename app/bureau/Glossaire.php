<?php
// Termes imposés à la traduction, communs à tous les postes et modifiables par l'administrateur.
declare(strict_types=1);

final class Glossaire
{
    private const CLE = 'glossaire.json';
    private const DEFAUT = [
        ['formation professionnelle', 'Ausbildung'], ['formation en soins infirmiers', 'Pflegeausbildung'], ['infirmier diplômé', 'Pflegefachmann'], ['infirmière diplômée', 'Pflegefachfrau'],
        ['aide-soignant', 'Pflegehilfskraft'], ['contrat de formation', 'Ausbildungsvertrag'], ['rémunération de formation', 'Ausbildungsvergütung'], ['place de formation', 'Ausbildungsplatz'],
        ['période d\'essai', 'Probezeit'], ['entretien d\'embauche', 'Vorstellungsgespräch'], ['lettre de motivation', 'Motivationsschreiben'], ['curriculum vitae', 'Lebenslauf'], ['baccalauréat', 'Abitur'],
        ['relevé de notes', 'Notenübersicht'], ['certificat de travail', 'Arbeitszeugnis'], ['certificat de langue', 'Sprachzertifikat'], ['acte de naissance', 'Geburtsurkunde'], ['extrait de casier judiciaire', 'Führungszeugnis'],
        ['passeport', 'Reisepass'], ['titre de séjour', 'Aufenthaltstitel'], ['demande de visa', 'Visumantrag'], ['assurance maladie', 'Krankenversicherung'], ['reconnaissance du diplôme', 'Anerkennung des Abschlusses'],
        ['attestation de logement', 'Wohnungsgeberbestätigung'], ['prise en charge', 'Verpflichtungserklärung'], ['heure allemande', 'deutsche Zeit'], ['maison de retraite', 'Seniorenheim'],
    ];

    /** @return array<array{0:string,1:string}> [français, allemand] */
    public static function lire(): array { return lireJsonDistant(self::CLE, null) ?? self::DEFAUT; }

    // Une ligne par terme : « français = allemand ».
    public static function enTexte(): string { return implode("\n", array_map(fn($x) => "$x[0] = $x[1]", self::lire())); }
    public static function enregistrer(string $texte): void
    {
        $l = [];
        foreach (preg_split('/\R/u', trim($texte)) as $n => $ligne) {
            if (trim($ligne) === '') continue;
            $x = array_map('trim', explode('=', $ligne));
            if (count($x) !== 2 || $x[0] === '' || $x[1] === '' || mb_strlen($ligne) > 200) throw new ErreurDocument('Glossaire, ligne ' . ($n + 1) . ' : écrivez « français = allemand ».');
            $l[] = $x;
        }
        if (count($l) > 500) throw new ErreurDocument('Le glossaire est limité à 500 termes.');
        ecrireJsonDistant(self::CLE, $l);
    }

    // Termes présents dans le texte, les plus longs d'abord (« contrat de formation » l'emporte sur « formation »).
    /** @return array<array{0:string,1:string}> [terme trouvé, terme imposé] */
    public static function pour(string $texte, string $vers): array
    {
        $paires = array_map(fn($x) => $vers === 'allemand' ? $x : [$x[1], $x[0]], self::lire());
        usort($paires, fn($a, $b) => mb_strlen($b[0]) <=> mb_strlen($a[0]));
        $t = self::normal($texte);
        $l = [];
        foreach ($paires as $p) {
            $re = '/(?<!\p{L})' . self::motif($p[0], '\p{L}{0,3}') . '(?!\p{L})/u';
            $t = preg_replace($re, ' ; ', $t, -1, $n);
            if ($n) $l[] = $p;
        }
        return $l;
    }
    public static function contient(string $texte, string $terme): bool { return (bool)preg_match('/' . self::motif($terme, '\p{L}*') . '/u', self::normal($texte)); }

    private static function normal(string $t): string { return str_replace('’', "'", sansAccents($t)); }
    private static function motif(string $terme, string $suffixe): string
    {
        return implode($suffixe . '\s+', array_map(fn($m) => preg_quote($m, '/'), preg_split('/\s+/', self::normal($terme)))) . $suffixe;
    }
}
