<?php
// Écrit les valeurs sur le PDF de fond, aux positions choisies dans le modèle.
declare(strict_types=1);

require_once __DIR__ . '/Valeurs.php';

final class PdfRempli extends \setasign\Fpdi\Tcpdf\Fpdi
{
    // Pas de mention « Powered by TCPDF » cachée dans un document officiel (le constructeur la réactive).
    public function __construct(...$a) { parent::__construct(...$a); $this->tcpdflink = false; }
}

final class Remplisseur
{
    private const POLICE = 'freesans'; // proche d'Arial, avec les accents français, allemands et d'Europe centrale
    private const TAILLE_MIN = 6.0;

    // Renvoie ['pdf' => octets, 'problemes' => textes trop longs...]. $signature : octets PNG ou null.
    public static function remplir(string $fond, array $zones, ?string $signature): array
    {
        $problemes = [];
        $p = new PdfRempli('P', 'pt', 'A4', true, 'UTF-8', false);
        $p->setPrintHeader(false);
        $p->setPrintFooter(false);
        $p->SetMargins(0, 0, 0);
        $p->SetAutoPageBreak(false);
        $p->setCellPaddings(0, 0, 0, 0);
        $p->SetCreator('Candidatures IA');
        $n = $p->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($fond));
        for ($i = 1; $i <= $n; $i++) {
            $t = $p->importPage($i);
            $d = $p->getTemplateSize($t);
            $p->AddPage($d['orientation'], [$d['width'], $d['height']]);
            $p->useTemplate($t);
            foreach ($zones as $z) {
                if ($z['page'] !== $i) continue;
                [$x, $y, $l, $h] = [$z['x'] * $d['width'], $z['y'] * $d['height'], $z['l'] * $d['width'], $z['h'] * $d['height']];
                if ($z['type'] === 'case') self::croix($p, $x, $y, $l, $h);
                elseif ($z['type'] === 'signature') { if ($signature !== null) $p->Image('@' . $signature, $x, $y, $l, $h, 'PNG', '', '', false, 300, '', false, false, 0, 'CM'); }
                elseif (!self::texte($p, $z, $x, $y, $l, $h)) $problemes[] = "« {$z['valeur']} » ne tient pas dans la zone" . ($z['nom'] !== '' ? " « {$z['nom']} »" : '') . " (page $i).";
            }
        }
        return ['pdf' => $p->Output('', 'S'), 'problemes' => $problemes, 'pages' => $n];
    }

    private static function croix(PdfRempli $p, float $x, float $y, float $l, float $h): void
    {
        $c = min($l, $h) * 0.6;
        [$cx, $cy] = [$x + $l / 2, $y + $h / 2];
        $p->SetDrawColor(0, 0, 0);
        $p->SetLineWidth(max(0.8, $c / 8));
        $p->Line($cx - $c / 2, $cy - $c / 2, $cx + $c / 2, $cy + $c / 2);
        $p->Line($cx - $c / 2, $cy + $c / 2, $cx + $c / 2, $cy - $c / 2);
    }

    // Réduit la police jusqu'à ce que le texte tienne ; renvoie false (et écrit quand même, en petit) s'il ne tient pas.
    private static function texte(PdfRempli $p, array $z, float $x, float $y, float $l, float $h): bool
    {
        $p->SetTextColor(0, 0, 0);
        $v = $z['valeur'];
        $taille = $z['taille'] ?: max(self::TAILLE_MIN, min(11, $h * ($z['multiligne'] ? 0.9 : 0.72)));
        if ($z['peigne'] > 0) {
            $lettres = mb_str_split($v);
            $case = $l / $z['peigne'];
            $p->SetFont(self::POLICE, '', min($taille, $case * 1.3));
            foreach (array_slice($lettres, 0, $z['peigne']) as $i => $c) { $p->SetXY($x + $i * $case, $y); $p->Cell($case, $h, $c, 0, 0, 'C', false, '', 0, true, 'T', 'M'); }
            return count($lettres) <= $z['peigne'];
        }
        $marge = min(2, $l * 0.03);
        $largeur = $l - 2 * $marge;
        for (;; $taille -= 0.5) {
            $p->SetFont(self::POLICE, '', $taille);
            $tient = $z['multiligne'] ? $p->getStringHeight($largeur, $v) <= $h + 1 : $p->GetStringWidth($v) <= $largeur;
            if ($tient || $taille - 0.5 < self::TAILLE_MIN) break;
        }
        $p->SetXY($x + $marge, $y);
        if ($z['multiligne']) $p->MultiCell($largeur, 0, $v, 0, 'L', false, 1, $x + $marge, $y);
        else $p->Cell($largeur, $h, $v, 0, 0, 'L', false, '', $tient ? 0 : 1, true, 'T', 'M');
        return $tient;
    }

    // Exemple avec un candidat inventé, pour vérifier la position des zones avant d'enregistrer un modèle.
    public static function exemple(string $fond, array $modele): string
    {
        $fiche = ['nom' => 'MUSTERMANN', 'prenom' => 'Éléonore', 'sexe' => 'Féminin', 'naissance' => '01/05/2002', 'nationalite' => 'Camerounaise', 'niveauLangue' => 'B2', 'adresse' => 'Rue 1.234, Akwa, Douala, Cameroun',
            'telephone' => '+237 6 00 00 00 00', 'email' => 'eleonore@example.org', 'motivation' => 'Exemple de motivation', 'experiences' => 'Exemple d\'expérience', 'immigration' => 'Oui', 'placeEcole' => 'Oui', 'placeClinique' => 'Oui'];
        $reponses = [];
        foreach ($modele['zones'] as $z) if ($z['source'] === 'question') $reponses["question:{$z['id']}"] = $z['type'] === 'case' ? explode(';', $z['coche'])[0] : 'Réponse';
        $perso = array_column(array_map(fn($c) => [$c['id'], 'Exemple 1234'], ModelesDocuments::champs()), 1, 0);
        foreach ($modele['zones'] as $z) if (str_starts_with($z['source'], 'perso:') && $z['format'] !== '') $perso[substr($z['source'], 6)] = '01/05/2002';
        $img = imagecreatetruecolor(300, 100);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
        imagesetthickness($img, 4);
        for ($i = 0; $i < 14; $i++) imageline($img, 10 + $i * 20, 50 + (int)(35 * sin($i * 1.7)), 30 + $i * 20, 50 + (int)(35 * sin(($i + 1) * 1.7)), imagecolorallocate($img, 20, 40, 120));
        ob_start();
        imagepng($img);
        return self::remplir($fond, Valeurs::calculer($modele, $fiche, $perso, true, $reponses)['zones'], (string)ob_get_clean())['pdf'];
    }
}
