<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/agent/amorce.php';

final class MoteurFictif implements MoteurIa
{
    public array $recus = [];
    public function __construct(private array $reponses) {}
    public function converser(string $modele, array $messages, array $outils, array $options, ?callable $arret = null): array
    {
        $this->recus[] = $messages;
        $r = array_shift($this->reponses) ?? throw new LogicException('Appel au modèle non prévu.');
        return ['contenu' => is_callable($r) ? $r($messages) : $r, 'appels' => []];
    }
}

final class BureauTest extends TestCase
{
    private string $d;
    protected function setUp(): void
    {
        DossiersFictifs::installer($this->d = Outils::dossierTemporaire());
        $cache = &cacheDistantParRequete();
        foreach (['visa-pieces.json', 'visa-suivi.json', 'glossaire.json', 'a-faire.json', 'courriels-envoyes.json', 'documents-remplis.json', 'modeles-documents.json'] as $k) $cache[$k] = null;
    }
    protected function tearDown(): void { IaBureau::$moteur = null; Contexte::$demande = Contexte::$auteur = ''; Outils::effacer($this->d); }
    private function cache(string $cle, $valeur): void { $c = &cacheDistantParRequete(); $c[$cle] = $valeur; }
    private function ia(string|Closure ...$r): MoteurFictif { return IaBureau::$moteur = new MoteurFictif($r); }

    // ---------- Repères ----------
    public function testMemesReperesEnFrancaisEtEnAllemand(): void
    {
        foreach ([
            ['Entretien le 24 décembre 2026 à 10h30', 'Vorstellungsgespräch am 24.12.2026 um 10:30 Uhr'], ['le 1er mars', 'am 1. März'], ['à 14 h', 'um 14 Uhr'], ['1 200,50 € par mois', '1.200,50 € im Monat'],
            ['né le 01/05/2002', 'geboren am 1. Mai 2002'], ['depuis septembre 2025', 'seit September 2025'], ['tél. +49 30 123 456 78', 'Tel. +49 30 12345678'], ['le 2026-12-24', 'am 24.12.26'], ['10h30', '10.30 Uhr'], ['né le 1er mai 2002', 'am 1.Mai 2002 geboren'], ['1 340 €', 'EUR 1340,00'],
        ] as [$fr, $de]) { $this->assertNotSame([], Reperes::extraire($fr), $fr); $this->assertSame(Reperes::extraire($fr), Reperes::extraire($de), $fr); }
        $this->assertSame([], Reperes::absents('un stage de 6 mois', 'ein Praktikum von sechs Monaten'));
        $this->assertSame(['6'], Reperes::absents('un stage de 6 mois', 'ein Praktikum von fünf Monaten'));
        $this->assertSame(['10:30'], Reperes::absents('le 24/12/2026 à 10h30', 'am 24.12.2026 um 11:30 Uhr'));
    }

    // ---------- Traduction ----------
    public function testReconnaitUneDemandeDeTraduction(): void
    {
        $this->assertSame(['Bonjour : à demain.', 'allemand'], Traduction::demande('Traduis en allemand : Bonjour : à demain.'));
        $this->assertSame(["Guten Tag\nBis morgen", 'francais'], Traduction::demande("Peux-tu traduire ce texte vers le français\nGuten Tag\nBis morgen"));
        $this->assertSame('francais', Traduction::demande('Traduis : Wir haben Ihre Unterlagen erhalten und melden uns.')[1]);
        $this->assertSame('allemand', Traduction::demande('traduis : Nous avons bien reçu les documents.')[1]);
        foreach (['Traduis', 'Traduis en allemand :', 'Le dossier de Mbarga : il manque la traduction', 'Que manque-t-il ?'] as $x) $this->assertNull(Traduction::demande($x), $x);
    }
    public function testTraductionCorrigeePuisSignalee(): void
    {
        $ia = $this->ia('Ihr Stipendium beträgt 1.300 €.', 'Ihre Ausbildungsvergütung beträgt 1.200 €.');
        $r = Traduction::traduire('Votre rémunération de formation est de 1 200 €.', 'allemand');
        $this->assertSame(['texte' => 'Ihre Ausbildungsvergütung beträgt 1.200 €.', 'alertes' => []], $r);
        $this->assertStringContainsString('rémunération de formation = Ausbildungsvergütung', end($ia->recus[0])['content']);
        $this->assertStringContainsString('« 1200 » est dans le texte de départ', end($ia->recus[1])['content']);
        $this->ia('Termin am 25.12.2026', 'Termin am 25.12.2026');
        $this->assertCount(2, Traduction::traduire('Rendez-vous le 24/12/2026', 'allemand')['alertes']);
        $this->ia("Guten Tag,\nbis morgen.\n\n[Ihr Name]", "Guten Tag,\nbis morgen.");
        $this->assertSame(['texte' => "Guten Tag,\nbis morgen.", 'alertes' => []], Traduction::traduire("Bonjour,\nà demain.", 'allemand'), 'formule ajoutée puis retirée');
    }
    public function testTexteLongTraduitEnEntier(): void
    {
        $texte = implode("\n\n", array_map(fn($i) => "Paragraphe numéro $i. " . str_repeat('Une phrase assez longue. ', 20), range(1, 12)));
        $echo = fn($m) => end($m)['content'];
        $ia = $this->ia(...array_fill(0, 12, $echo));
        $r = Traduction::traduire($texte, 'allemand');
        $this->assertGreaterThan(1, count($ia->recus));
        $this->assertSame(preg_replace('/\s+/', ' ', trim($texte)), preg_replace('/\s+/', ' ', $r['texte']));
        $this->assertSame([], $r['alertes']);
        $this->expectException(ErreurDocument::class);
        Traduction::traduire(str_repeat('a', 12001), 'allemand');
    }
    public function testGlossaire(): void
    {
        $this->assertSame([['contrat de formation', 'Ausbildungsvertrag']], Glossaire::pour('Vos contrats de formation', 'allemand'));
        $this->assertSame([['Abitur', 'baccalauréat']], Glossaire::pour('Ihr Abitur', 'francais'));
        $this->expectExceptionMessage('ligne 2');
        Glossaire::enregistrer("bon = gut\npas de signe égal");
    }

    // ---------- Visa ----------
    public function testEtatDuDossierDeVisa(): void
    {
        $c = trouverCandidat('mbarga-alice');
        $codes = fn() => array_column(Visa::etat($c, [])['pieces'], 'code', 'id');
        $this->assertSame('ok', $codes()['cv']);
        $this->assertSame('manquant', $codes()['passeport']);
        foreach (['+2 years' => 'ok', '+100 days' => 'bientot', '-1 day' => 'expire', '' => 'date'] as $quand => $code) {
            $this->cache('visa-suivi.json', ['mbarga-alice' => ['ouvert' => true, 'pieces' => ['passeport' => ['etat' => 'present', 'fin' => $quand ? date('Y-m-d', strtotime($quand)) : ''], 'cv' => ['etat' => 'absent', 'fin' => '']]]]);
            $this->assertSame($code, $codes()['passeport'], $quand);
        }
        $this->assertSame('manquant', $codes()['cv'], 'le choix de l\'utilisateur l\'emporte');
        $this->cache('visa-pieces.json', [['id' => 'f', 'libelle' => 'Formulaire', 'source' => 'modele:m1', 'fin' => false, 'alerte' => 90]]);
        $this->assertSame('ok', Visa::etat($c, [['modele' => ['id' => 'm1']]])['pieces'][0]['code']);
        $this->assertSame('manquant', Visa::etat($c, [['modele' => ['id' => 'm2']]])['pieces'][0]['code']);
    }

    // ---------- Bilans ----------
    public function testPeriodes(): void
    {
        $j = new DateTimeImmutable('2027-01-06'); // mercredi
        foreach (['Fais le bilan de décembre' => ['2026-12-01', '2026-12-31'], 'bilan de janvier' => ['2027-01-01', '2027-01-31'], 'rapport de février 2026' => ['2026-02-01', '2026-02-28'], 'cette semaine' => ['2027-01-04', '2027-01-10'],
            'la semaine dernière' => ['2026-12-28', '2027-01-03'], 'le mois dernier' => ['2026-12-01', '2026-12-31'], 'ce mois-ci' => ['2027-01-01', '2027-01-31'], 'en 2026' => ['2026-01-01', '2026-12-31'], "l'année dernière" => ['2026-01-01', '2026-12-31'],
            'du 15/12 au 3/1' => ['2026-12-15', '2027-01-03'], 'du 1er mars 2026 au 15 avril 2026' => ['2026-03-01', '2026-04-15'], 'les 7 derniers jours' => ['2026-12-31', '2027-01-06'], "aujourd'hui" => ['2027-01-06', '2027-01-06'], 'du 31/02 au 5/03' => null, 'un bilan' => null] as $t => $p) {
            $this->assertSame($p, Rapports::periode($t, $j), $t);
        }
    }
    public function testBilanEtPdf(): void
    {
        $b = Rapports::calculer('2026-12-01', '2026-12-31');
        $this->assertSame([1, 1, 1], [$b['total']['envoyes'], $b['total']['reponses'], $b['total']['entretiens']]);
        $this->assertSame(0, Rapports::calculer('2026-11-01', '2026-11-30')['total']['envoyes']);
        $this->assertSame(0, Rapports::calculer('2026-12-01', '2026-12-31', trouverCandidat('ngono-marie'))['recues']);
        $this->assertStringStartsWith('%PDF', Rapports::pdf($b));
    }

    // ---------- À faire ----------
    public function testTachesDuJour(): void
    {
        $this->cache('reponses.json', [['id' => 'r1', 'envoiId' => 'e1', 'date' => gmdate('c', time() - 86400), 'categorie' => 'Entretien proposé'], ['id' => 'r2', 'envoiId' => 'e1', 'date' => gmdate('c'), 'categorie' => 'Refus']]);
        $l = AFaire::lister();
        $this->assertSame(['reponse:r1'], array_values(array_filter(array_column($l, 'id'), fn($x) => str_starts_with($x, 'reponse'))));
        $this->assertNotContains('essomba-paul', array_column($l, 'candidat'), 'candidat gelé');
        $this->assertContains('talompa-arseine', array_column($l, 'candidat'));
        $this->assertSame([], array_filter($l, fn($x) => $x['genre'] === 'Dossier de visa'), 'aucun dossier de visa ouvert');
        $this->cache('a-faire.json', ['reponse:r1' => ['date' => gmdate('c'), 'par' => 'x']]);
        $this->assertNotContains('reponse:r1', array_column(AFaire::lister(), 'id'));
        $this->cache('a-faire.json', null);
        $this->cache('courriels-envoyes.json', [['envoiId' => 'e1', 'candidat' => 'mbarga-alice', 'date' => gmdate('c')]]);
        $this->assertNotContains('reponse:r1', array_column(AFaire::lister(), 'id'), 'déjà répondu');
    }

    // ---------- E-mails : brouillon ----------
    private function outil(string $demande, array $args): Resultat
    {
        Contexte::$demande = $demande;
        Contexte::$auteur = 'u1';
        return (registreAgent()->trouver('preparer_courriel')->executer)($args);
    }
    public function testBrouillonDeReponse(): void
    {
        $this->cache('reponses.json', [['id' => 'r1', 'envoiId' => 'e1', 'date' => '2026-12-15T10:00:00Z', 'categorie' => 'Entretien proposé', 'resume' => 'x', 'extrait' => 'x', 'objet' => 'AW: Ihre Bewerbung', 'expediteur' => 'personal@klinik.de', 'saisieManuelle' => false,
            'messageId' => '<r1@klinik.de>', 'texte' => 'Wir laden Sie am 05.01.2027 um 10:00 Uhr ein.']]);
        $ia = $this->ia("Betreff: Zusage\n\nSehr geehrte Damen und Herren,\n\nich bestätige den Termin am 05.01.2027 um 11:00 Uhr.\n\nMit freundlichen Grüßen\n[Name]", "Mesdames, Messieurs,\n\nje confirme le rendez-vous du 05/01/2027 à 11:00.\n\nCordialement\nMBARGA Alice");
        $r = $this->outil("Confirme l'entretien de Mbarga", ['candidat' => 'Mbarga']);
        $b = Courriels::lire($r->blocs[0]['id'], 'u1');
        $this->assertSame(['personal@klinik.de', 'Re: Ihre Bewerbung', 'Klinik Berlin'], [$b['destinataire'], $b['objet'], $b['clinique']]);
        $this->assertStringNotContainsString('Betreff', $b['texte']);
        $this->assertStringNotContainsString('[Name]', $b['texte']);
        $this->assertStringEndsWith("Mit freundlichen Grüßen\nAlice MBARGA", $b['texte']);
        $this->assertSame(["« 11:00 » n'apparaît ni dans votre demande, ni dans le message de la clinique : vérifiez."], $b['alertes']);
        $this->assertStringContainsString('Wir laden Sie', $ia->recus[0][1]['content']);
        $this->assertStringNotContainsString(DossiersFictifs::MOT_DE_PASSE, json_encode($ia->recus));
        $this->expectException(ErreurDocument::class); // le brouillon d'un autre utilisateur
        Courriels::lire($b['id'], 'u2');
    }
    public function testQuestionsAvantLeBrouillon(): void
    {
        $this->ia();
        $this->assertStringContainsString("n'a encore envoyé aucune", $this->outil('Relance la clinique pour Talompa', ['candidat' => 'Talompa'])->texte);
        $r = $this->outil('Écris à la clinique de Hambourg pour Mbarga', ['candidat' => 'Mbarga', 'clinique' => 'Hambourg']);
        $this->assertTrue($r->question);
        $this->assertSame('Prépare un e-mail de MBARGA Alice à Klinik Berlin : Écris à la clinique de Hambourg pour Mbarga', $r->blocs[0]['options'][0]);
        foreach (['Écris un e-mail à Mbarga pour lui demander son passeport', 'Écris au consulat pour Mbarga'] as $x) $this->assertStringContainsString("Je n'écris qu'aux cliniques", $this->outil($x, ['candidat' => 'Mbarga'])->texte, $x);
        $this->assertSame('Pour quel candidat ? Écrivez son nom.', $this->outil('Écris à la clinique de Berlin', ['candidat' => 'Non spécifié'])->texte);
        $this->assertStringContainsString('gelé', mb_strtolower($this->outil('Relance la clinique', ['candidat' => 'Essomba'])->texte));
        $this->cache('envois.json', array_map(fn($i) => ['id' => "e$i", 'candidat' => 'mbarga-alice', 'clinique' => "Klinik $i", 'email' => "x@k$i.de", 'date' => "2026-12-1{$i}T10:00:00Z", 'statut' => 'envoye', 'mode' => 'smtp'], [1, 2]));
        $this->cache('reponses.json', []);
        $this->assertCount(2, $this->outil('Relance la clinique de Mbarga', ['candidat' => 'Mbarga'])->blocs[0]['options']);
        $this->assertStringContainsString('Que doit dire', $this->outil('Prépare un e-mail de MBARGA Alice à Klinik 2 : ', ['candidat' => 'Mbarga', 'clinique' => 'Klinik 2'])->texte);
    }
}
