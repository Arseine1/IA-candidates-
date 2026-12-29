<?php
// Port de src/lettre-pdf.js : lettre A4 "allemande" (Times, justifiée), toujours sur une seule page
// (taille de police et marges réduites au besoin, selon la même table d'essais que Node), via TCPDF.
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';

function remplacerClinique(string $texte, string $clinique): string { return str_replace('[CLINIQUE]', $clinique, $texte); }

// Texte de l'e-mail d'accompagnement : entièrement fixe (plus rien de l'IA), pour qu'il soit toujours
// complet et identique — l'IA oubliait parfois des phrases. Nom en casse correcte, sans téléphone.
// Objet de l'e-mail et « Betreff » de la lettre : fixe, plus rien de l'IA.
function objetFixe(?array $fiche): string
{
    $metier = !empty($fiche['feminin']) ? 'Pflegefachfrau' : 'Pflegefachmann';
    return trim("Bewerbung um einen Ausbildungsplatz als $metier – " . trim(($fiche['prenom'] ?? '') . ' ' . ($fiche['nom'] ?? '')), " –");
}

// Après « Sehr geehrte Damen und Herren, » (qui se termine par une virgule), le paragraphe suivant
// commence en minuscule en allemand : « ich bin… » et non « Ich bin… ». On sépare aussi l'appel du
// premier paragraphe s'il a été collé sur la même ligne.
function normaliserAppelLettre(string $texte): string
{
    $texte = preg_replace('/^\s*(Sehr geehrte Damen und Herren,)[ \t]*\n?[ \t]*(?=\S)/u', "$1\n\n", ltrim($texte), 1);
    $mots = 'Ich|Mein|Meine|Meinen|Meinem|Meiner|Hiermit|Mit|Als|Nach|Seit|Durch|Gerne|Gern|Bereits|Zurzeit|Derzeit|Im|In|Mich|Mir|Zunächst|Zuerst|Schon|Nachdem|Da|Wie|Vor';
    return preg_replace_callback('/^(Sehr geehrte Damen und Herren,\s*\n\s*\n\s*)(' . $mots . ')\b/u',
        fn($m) => $m[1] . mb_strtolower($m[2], 'UTF-8'), $texte, 1);
}

// $piecesJointes : noms des fichiers réellement joints (la liste du texte correspond alors exactement
// aux pièces jointes) ; sans elle, liste par défaut (aperçu avant envoi).
function corpsEmailFixe(?array $fiche, ?array $piecesJointes = null): string
{
    $metier = !empty($fiche['feminin']) ? 'Pflegefachfrau' : 'Pflegefachmann';
    $nom = trim(mb_convert_case(trim(($fiche['prenom'] ?? '') . ' ' . ($fiche['nom'] ?? '')), MB_CASE_TITLE, 'UTF-8'));
    $piecesJointes ??= ['Anschreiben.pdf', 'Tabellarischer Lebenslauf.pdf', 'Abitur.pdf', 'Abitur_Uebersetzung.pdf',
        'Sprachzertifikat.pdf', 'Reisepass.pdf', 'Gewinnung und Integration internationaler Azubi-Pflegefachkraefte.pdf'];
    return "Sehr geehrte Damen und Herren,\n\n"
        . "hiermit bewerbe ich mich um einen Ausbildungsplatz als $metier in Ihrer Einrichtung [CLINIQUE].\n\n"
        . "Anbei übersende ich Ihnen die folgenden Unterlagen zu meiner Bewerbung:\n"
        . implode('', array_map(fn($p) => "          • $p\n", $piecesJointes)) . "\n\n"
        . "Über eine Einladung zu einem Vorstellungsgespräch würde ich mich sehr freuen.\n\n"
        . "Mit freundlichen Grüßen\n$nom";
}

// Découpe un paragraphe en lignes (comme le ferait l'affichage) et écrit chaque ligne justifiée
// SAUF la dernière, laissée alignée à gauche (sinon, sur une ligne courte, les quelques mots
// seraient étirés sur toute la largeur avec d'énormes espaces).
function ecrireParagrapheJustifie(TCPDF $pdf, string $texte, float $largeur): void
{
    $mots = preg_split('/\s+/', trim($texte));
    $lignes = [];
    $ligne = '';
    foreach ($mots as $mot) {
        $essai = $ligne === '' ? $mot : "$ligne $mot";
        if ($ligne !== '' && $pdf->GetStringWidth($essai) > $largeur) {
            $lignes[] = $ligne;
            $ligne = $mot;
        } else {
            $ligne = $essai;
        }
    }
    if ($ligne !== '') $lignes[] = $ligne;
    $n = count($lignes);
    foreach ($lignes as $i => $l) {
        $pdf->Cell($largeur, 0, $l, 0, 1, $i === $n - 1 ? 'L' : 'J');
    }
}

// Ville tirée de l'adresse (segment avec code postal, sinon avant-dernier segment)
function villeDe(?string $adresse): string
{
    $seg = array_values(array_filter(array_map('trim', explode(',', (string)$adresse))));
    if (!count($seg)) return '';
    $avecCode = null;
    foreach ($seg as $x) if (preg_match('/\d{4,}/', $x)) { $avecCode = $x; break; }
    $brut = $avecCode ?? (count($seg) > 1 ? $seg[count($seg) - 2] : '');
    return trim(preg_replace('/\d+/', '', $brut));
}

// Ville affichée devant la date : seulement « Jaunde » ou « Duala » (orthographe allemande).
// Jaunde si l'adresse mentionne Yaoundé/Jaunde, sinon Duala (y compris sans adresse).
function villeLettre(?string $adresse): string
{
    return preg_match('/yaound|jaunde/i', sansAccents((string)$adresse)) ? 'Jaunde' : 'Duala';
}

function dateEnFrancais(): string
{
    $mois = [1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni', 7 => 'Juli', 8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'];
    $t = time();
    return 'den ' . (int)date('j', $t) . '. ' . $mois[(int)date('n', $t)] . ' ' . date('Y', $t);
}

function nettoyerNomFichier(?string $s): string
{
    $s = sansAccents($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}
// Nom de la pièce jointe envoyée à la clinique (archive locale : voir sauverCopieLettre(), nommage différent et sans lien avec celui-ci).
function nomFichierLettre(array $fiche): string
{
    return 'Anschreiben.pdf';
}

// Retourne les octets du PDF (une seule page garantie, par réduction progressive police/marges).
function genererLettrePdf(array $donnees): string
{
    // [taille (pt), interligne additionnel (pt), espace paragraphe (pt), marge (pt)]
    $essais = [[12, 0, 12, 71], [11.5, 0, 10, 66], [11, 0, 9, 60], [10.5, 1, 8, 56], [10, 1, 6, 50], [9.5, 1, 5, 46], [9, 1, 4, 44]];
    $dernier = null;
    foreach ($essais as [$taille, $interligne, $espace, $marge]) {
        $dernier = rendreLettrePdf($donnees, $taille, $interligne, $espace, $marge);
        if ($dernier['pages'] === 1) break;
    }
    return $dernier['octets'];
}

function rendreLettrePdf(array $donnees, float $taille, float $interligne, float $espace, float $marge): array
{
    $fiche = $donnees['fiche'];
    $clinique = $donnees['clinique'];
    $objet = $donnees['objet'];
    $lettre = $donnees['lettre'];

    $pdf = new TCPDF('P', 'pt', 'A4', true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins($marge, $marge, $marge);
    $pdf->SetAutoPageBreak(true, $marge);
    $pdf->setFontSubsetting(false);
    $pdf->SetFont('times', '', $taille);
    $pdf->SetCellHeightRatio(1.15 + $interligne / max(1, $taille));
    $pdf->AddPage();
    $largeur = $pdf->getPageWidth() - 2 * $marge;

    // Coordonnées du candidat, en haut à gauche
    $pdf->MultiCell($largeur, 0, "{$fiche['prenom']} {$fiche['nom']}", 0, 'L', false, 1);
    // Pas de numéro de téléphone dans l'en-tête (retiré à la demande de l'agence).
    foreach ([$fiche['adresse'] ?? '', $fiche['email'] ?? ''] as $l) {
        if ($l) $pdf->MultiCell($largeur, 0, (string)$l, 0, 'L', false, 1);
    }

    // Date, à droite
    $pdf->Ln($taille * 0.6);
    $dateLigne = villeLettre($fiche['adresse'] ?? '') . ', ' . dateEnFrancais();
    $pdf->MultiCell($largeur, 0, $dateLigne, 0, 'R', false, 1);

    // Destinataire, puis objet (espace plus net après la date qu'après les coordonnées du candidat)
    $pdf->Ln($taille * 4);
    $pdf->MultiCell($largeur, 0, $clinique, 0, 'L', false, 1);
    $pdf->Ln($taille * 1.2);
    $pdf->MultiCell($largeur, 0, 'Betreff: ' . remplacerClinique($objet, $clinique), 0, 'L', false, 1);
    $pdf->Ln($taille * 0.9);

    // Corps : texte justifié, paragraphes espacés. On justifie nous-mêmes ligne par ligne (sauf la
    // dernière de chaque paragraphe) : TCPDF, contrairement à pdfkit (utilisé avant), étire aussi la
    // toute dernière ligne d'un MultiCell « J », ce qui donnait des espaces énormes entre les mots.
    $texte = trim(remplacerClinique($lettre, $clinique));
    if (!preg_match('/^sehr geehrte/i', $texte)) $texte = "Sehr geehrte Damen und Herren,\n\n$texte";
    $texte = trim(preg_replace('/\s*Mit freundlichen Gr(?:ü|ue)(?:ß|ss)en,?\s*$/i', '', $texte));
    $texte = normaliserAppelLettre($texte);
    foreach (preg_split('/\n+/', $texte) as $i => $p) {
        if (trim($p) === '') continue;
        ecrireParagrapheJustifie($pdf, trim($p), $largeur);
        // « Sehr geehrte Damen und Herren, » forme le 1er paragraphe, suivi d'une vraie ligne vide
        // (demandé par l'agence) ; espace habituel entre les paragraphes suivants.
        $pdf->Ln($i === 0 ? $taille * 1.2 : $espace * 0.6);
    }

    // Formule de politesse, puis une ligne vide (espace demandé par l'agence), puis le nom.
    $pdf->Ln($taille * 1.2);
    $pdf->MultiCell($largeur, 0, 'Mit freundlichen Grüßen', 0, 'L', false, 1);
    $pdf->Ln($taille * 1.2);
    $pdf->MultiCell($largeur, 0, "{$fiche['prenom']} {$fiche['nom']}", 0, 'L', false, 1);

    $pages = $pdf->getNumPages();
    $octets = $pdf->Output('', 'S');
    return ['octets' => $octets, 'pages' => $pages];
}
