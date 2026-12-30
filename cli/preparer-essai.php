<?php
// Version d'essai : crée une seule fois des candidats, des cliniques et un modèle de document fictifs.
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/lib/stockage.php';
require_once __DIR__ . '/../app/lib/config.php';
foreach (['AccesCandidats', 'Extraction', 'ImagePdf', 'Cliniques', 'Candidats'] as $s) require_once __DIR__ . "/../app/services/$s.php";
require_once __DIR__ . '/../app/documents/Enregistrement.php';

if (!essaiLocal()) { fwrite(STDERR, "Refusé : réservé à la version d'essai.\n"); exit(1); }
$temoin = $config['dossierData'] . '/essai.json';
$etape = is_file($temoin) ? (json_decode((string)file_get_contents($temoin), true)['etape'] ?? 1) : 0;
if ($etape >= 2) exit(0);

function pdfFictif(string $titre, array $lignes, ?callable $dessin = null): string
{
    $p = new TCPDF();
    $p->setPrintHeader(false);
    $p->setPrintFooter(false);
    $p->AddPage();
    $p->SetFont('freesans', '', 17);
    $p->Text(20, 22, $titre);
    $p->SetFont('freesans', '', 10.5);
    foreach ($lignes as $i => $l) $p->Text(20, 40 + 14 * $i, $l);
    if ($dessin) $dessin($p);
    return $p->Output('', 'S');
}

if ($etape < 1) {
$fiche = fn(array $x) => $x + ['nationalite' => 'Camerounaise', 'niveauLangue' => 'B2', 'telephone' => '+237 600 00 00 00', 'motivation' => "J'aime prendre soin des personnes âgées et je veux apprendre le métier d'infirmière en Allemagne.", 'experiences' => 'Stage de six mois dans un centre de santé : soins de base, aide aux repas et à la toilette.'];
$candidats = [
    ['MBARGA', 'Alice', $fiche(['sexe' => 'Féminin', 'naissance' => '01/05/2002', 'adresse' => 'Rue 1.234, Akwa, Douala, Cameroun', 'email' => 'alice.mbarga@example.org']), ['cv', 'bac', 'traduction', 'langue', 'passeport']],
    ['TALOMPA', 'Junior', $fiche(['sexe' => 'Masculin', 'naissance' => '14/11/2000', 'adresse' => 'Quartier Bastos, Yaoundé, Cameroun', 'email' => 'junior.talompa@example.org', 'niveauLangue' => 'B1']), ['bac', 'langue']],
    ['NGONO', 'Marie', $fiche(['sexe' => 'Féminin', 'naissance' => '23/08/2001', 'adresse' => 'Avenue Kennedy, Yaoundé, Cameroun', 'email' => 'marie.ngono@example.org']), ['cv', 'traduction', 'langue']],
];
foreach ($candidats as [$nom, $prenom, $infos, $documents]) {
    try { $c = creerCandidatService($nom, $prenom, $infos); }
    catch (ErreurCandidat $e) { if ($e->statusCode !== 409) throw $e; continue; } // reprise après une première tentative coupée
    foreach ($documents as $type) enregistrerDocumentService($c, $type, '.pdf', pdfFictif(LIBELLES_DOC[$type], ["$nom $prenom", 'Document inventé pour la version d\'essai.']));
    definirAcces($c['id'], ['email' => $infos['email'], 'motDePasse' => 'motdepasse-essai']);
}
foreach ([['Klinik Musterstadt', 'Musterstadt'], ['Seniorenzentrum Beispielhof', 'Beispielhausen'], ['Krankenhaus Probeberg', 'Probeberg']] as [$nom, $ville]) {
    try { ajouterClinique(['nom' => $nom, 'ville' => $ville, 'email' => 'bewerbung@' . slug($nom) . '.example']); } catch (ErreurClinique $e) { if ($e->statusCode !== 409) throw $e; }
}

// Pièce jointe commune et modèle de document prêt à remplir.
$annexe = $config['dossierData'] . '/maquettes_document/Gewinnung und Integration internationaler Azubi-Pflegefachkraefte.pdf';
if (!is_dir(dirname($annexe))) mkdir(dirname($annexe), 0777, true);
if (!is_file($annexe)) file_put_contents($annexe, pdfFictif('Pièce jointe commune', ['Document inventé pour la version d\'essai.']));
if (!ModelesDocuments::lister(true)) {
    $champs = [['Nachname', 'info:nom'], ['Vorname', 'info:prenom'], ['Geburtsdatum', 'info:naissance', 'jj.mm.aaaa'], ['Staatsangehörigkeit', 'info:nationalite', '', ['Camerounaise' => 'Kamerunisch']], ['Anschrift', 'info:adresse'], ['Reisepass-Nr.', 'perso:' . ModelesDocuments::ajouterChamp('Numéro de passeport')['id']], ['Datum', 'date', 'jj.mm.aaaa']];
    $fond = pdfFictif('Visum Antrag (Beispiel)', array_merge(array_column($champs, 0), ['Unterschrift']), function (TCPDF $p) use ($champs) {
        foreach ($champs as $i => $_) $p->Rect(75, 38.5 + 14 * $i, 105, 8);
        $p->Rect(75, 38.5 + 14 * count($champs), 70, 20);
    });
    $zone = fn(int $i, float $l, float $h, array $z) => $z + ['page' => 1, 'x' => 75 / 210, 'y' => (38.5 + 14 * $i) / 297, 'l' => $l / 210, 'h' => $h / 297, 'confirme' => true, 'obligatoire' => true];
    $zones = [];
    foreach ($champs as $i => $c) $zones[] = $zone($i, 105, 8, ['nom' => $c[0], 'type' => 'texte', 'source' => $c[1], 'format' => $c[2] ?? '', 'correspondances' => $c[3] ?? []]);
    $zones[] = $zone(count($champs), 70, 20, ['nom' => 'Unterschrift', 'type' => 'signature', 'source' => 'signature']);
    ModelesDocuments::creer('Visum Antrag', 'visa', $fond, $zones, ['nom' => 'essai']);
}
file_put_contents($temoin, json_encode(['prepareLe' => gmdate('c'), 'etape' => 1]));
}

// Étape 2 : candidatures, réponses de cliniques et dossier de visa fictifs, pour essayer les e-mails, les bilans et la liste « À faire ».
require_once __DIR__ . '/../app/agent/amorce.php';
if (!lireEnvois() && trouverCandidat('mbarga-alice')) {
    $envois = $reponses = [];
    $jour = fn(int $n) => gmdate('Y-m-d\\TH:i:s.v\\Z', time() - $n * 86400);
    foreach (lireCliniques()['cliniques'] as $i => $k) $envois[] = ['id' => "essai-envoi-$i", 'candidat' => 'mbarga-alice', 'candidatNom' => 'MBARGA Alice', 'clinique' => $k['nom'], 'email' => $k['email'], 'date' => $jour(12), 'messageId' => "<essai-$i@example.org>", 'mode' => 'smtp', 'statut' => 'envoye', 'erreur' => null, 'phase' => null];
    $rdv = date('d.m.Y', time() + 14 * 86400);
    $textes = [['Entretien proposé', 'Einladung zum Vorstellungsgespräch', 'La clinique propose un entretien en ligne.', "Sehr geehrte Frau Mbarga,\n\nvielen Dank für Ihre Bewerbung. Wir laden Sie am $rdv um 10:00 Uhr deutscher Zeit zu einem Online-Vorstellungsgespräch ein. Bitte bestätigen Sie uns den Termin bis Ende der Woche.\n\nMit freundlichen Grüßen\nPersonalabteilung"],
        ['Demande de documents', 'Ihre Bewerbung: fehlende Unterlagen', 'La clinique demande le certificat de langue et le passeport.', "Guten Tag Frau Mbarga,\n\nfür die weitere Bearbeitung Ihrer Bewerbung benötigen wir noch Ihr Sprachzertifikat und eine Kopie Ihres Reisepasses. Bitte senden Sie uns die Unterlagen per E-Mail.\n\nMit freundlichen Grüßen\nPflegedirektion"]];
    foreach ($textes as $i => [$categorie, $objet, $resume, $texte]) if (isset($envois[$i])) $reponses[] = ['id' => "essai-reponse-$i", 'envoiId' => "essai-envoi-$i", 'date' => $jour(2 + $i), 'expediteur' => $envois[$i]['email'], 'objet' => $objet, 'extrait' => mb_substr($texte, 0, 300), 'texte' => $texte, 'categorie' => $categorie, 'resume' => $resume, 'saisieManuelle' => false, 'messageId' => "<essai-reponse-$i@example.org>"];
    sauverEnvois($envois);
    sauverReponses($reponses);
    Visa::enregistrerSuivi('mbarga-alice', true, ['passeport' => ['etat' => '', 'fin' => date('Y-m-d', time() + 100 * 86400)], 'contrat' => ['etat' => 'present'], 'photos' => ['etat' => 'present']]);
}
file_put_contents($temoin, json_encode(['prepareLe' => gmdate('c'), 'etape' => 2]));
