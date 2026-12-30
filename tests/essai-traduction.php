<?php
// Essai de la traduction avec un vrai modèle, à lancer à la main : php tests/essai-traduction.php llama3.1:8b
declare(strict_types=1);
require __DIR__ . '/amorce.php';
require_once __DIR__ . '/../app/agent/amorce.php';

$textes = [
    ['allemand', "Bonjour,\nVotre contrat de formation commence le 1er septembre 2027 à 8 h. La rémunération de formation est de 1 340 € par mois."],
    ['francais', "Sehr geehrte Frau Mbarga,\nvielen Dank für Ihre Bewerbung. Bitte senden Sie uns Ihr Sprachzertifikat und Ihr Führungszeugnis bis zum 15. Januar 2027.\nMit freundlichen Grüßen"],
    ['allemand', "Je certifie que Mme Alice Mbarga, née le 1er mai 2002 à Douala, a effectué un stage de 6 mois dans notre centre de santé, du 03/01/2024 au 30/06/2024. Elle s'est montrée sérieuse et attentive aux patients."],
    ['francais', "Leider können wir Ihnen für das Ausbildungsjahr 2027 keinen Ausbildungsplatz anbieten. Alle 12 Plätze sind bereits vergeben. Gerne können Sie sich für 2028 erneut bewerben."],
];
DossiersFictifs::installer($d = Outils::dossierTemporaire());
$cache = &cacheDistantParRequete();
$cache['glossaire.json'] = null;
$GLOBALS['config']['iaModele'] = $argv[1] ?? 'llama3.1:8b';
$GLOBALS['config']['iaUrl'] = 'http://127.0.0.1:11434/api/chat';
foreach ($textes as $i => [$vers, $t]) {
    $debut = microtime(true);
    $r = Traduction::traduire($t, $vers);
    printf("--- %d (%s, %.0f s)\n%s\n=>\n%s\nAlertes : %s\n", $i + 1, $vers, microtime(true) - $debut, $t, $r['texte'], implode(' | ', $r['alertes']) ?: 'aucune');
}
Outils::effacer($d);
