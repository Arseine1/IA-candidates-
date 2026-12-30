<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/documents/Remplisseur.php';
require_once __DIR__ . '/../app/services/ImagePdf.php';

// Modèles, valeurs, signature et remplissage, sans réseau.
final class DocumentsTest extends TestCase
{
    private string $d;
    protected function setUp(): void
    {
        DossiersFictifs::installer($this->d = Outils::dossierTemporaire());
        $cache = &cacheDistantParRequete();
        $cache['modeles-documents.json'] = ['modeles' => ['m1' => ['id' => 'm1', 'nom' => 'Visum Antrag', 'archive' => false], 'm2' => ['id' => 'm2', 'nom' => 'Visum Vollmacht', 'archive' => false], 'm3' => ['id' => 'm3', 'nom' => 'Ancien', 'archive' => true]],
            'champs' => ['passeport-1' => ['id' => 'passeport-1', 'libelle' => 'Numéro de passeport']]];
        foreach (['mbarga-alice', 'talompa-arseine'] as $id) $cache["signatures/$id.json"] = null;
    }
    protected function tearDown(): void { Outils::effacer($this->d); }

    private static function fond(string $n): string { return (string)file_get_contents(__DIR__ . "/documents/$n.pdf"); }
    private static function zone(array $z = []): array
    {
        return $z + ['page' => 1, 'x' => .2, 'y' => .2, 'l' => .4, 'h' => .03, 'nom' => 'Zone', 'type' => 'texte', 'source' => 'info:nom', 'confirme' => true, 'obligatoire' => true];
    }
    private static function modele(array ...$zones): array { return ['pages' => [['l' => 595, 'h' => 842], ['l' => 595, 'h' => 842]]] + ModelesDocuments::controler('Test', 'visa', $zones, 2); }
    private function calculer(array $modele, array $fiche = [], array $perso = [], bool $signature = true, array $reponses = []): array
    {
        return Valeurs::calculer($modele, $fiche + ['nom' => 'MÜLLER', 'prenom' => 'Éléonore', 'sexe' => 'Féminin', 'naissance' => '01/05/2002'], $perso, $signature, $reponses);
    }
    private function texte(string $pdf): string { return (new \Smalot\PdfParser\Parser())->parseContent($pdf)->getText(); }
    private function refus(callable $fn, string $attendu): void
    {
        try { $fn(); } catch (ErreurDocument $e) { $this->assertStringContainsString($attendu, $e->getMessage()); return; }
        $this->fail("Refus attendu : $attendu");
    }

    public function testPdfAcceptesEtRefuses(): void
    {
        $this->assertSame([['l' => 595.0, 'h' => 842.0], ['l' => 595.0, 'h' => 842.0]], array_map(fn($p) => array_map('round', $p), ModelesDocuments::controlerPdf(self::fond('fond-simple'))));
        $t = ModelesDocuments::controlerPdf(self::fond('fond-tourne'))[0];
        $this->assertGreaterThan($t['h'], $t['l'], 'page tournée : largeur et hauteur telles qu\'affichées');
        $this->refus(fn() => ModelesDocuments::controlerPdf(self::fond('protege')), 'ne peut pas être utilisé');
        $this->refus(fn() => ModelesDocuments::controlerPdf(self::fond('abime')), 'ne peut pas être utilisé');
        $this->refus(fn() => ModelesDocuments::controlerPdf('MZ...'), 'pas un PDF');
        $this->refus(fn() => ModelesDocuments::controlerPdf('%PDF-' . str_repeat('a', 20 << 20)), '20 Mo');
    }
    public function testZonesInvalides(): void
    {
        foreach ([[['confirme' => false], 'confirmez'], [['source' => 'info:motDePasse'], 'choisissez'], [['source' => 'perso:inconnu'], 'choisissez'], [['page' => 3], 'page inconnue'], [['x' => .9], 'dépasse'], [['l' => 0], 'dépasse'],
            [['x' => 'NAN'], 'position'], [['type' => 'script'], 'type inconnu'], [['source' => 'question'], 'question à poser'], [['type' => 'case'], 'quelle valeur'], [['source' => 'fixe'], 'texte fixe']] as [$z, $m]) $this->refus(fn() => self::modele(self::zone($z)), $m);
        $this->refus(fn() => self::modele(), 'au moins une zone');
        $this->refus(fn() => ModelesDocuments::controler('visum antrag', 'visa', [self::zone()], 1), "s'appelle déjà");
        $this->refus(fn() => ModelesDocuments::controler('A', 'visa', [self::zone()], 1), '2 à 80');
        $this->refus(fn() => ModelesDocuments::controler('Autre', 'ailleurs', [self::zone()], 1), 'où ranger');
    }
    public function testRechercheDeModeles(): void
    {
        $ids = fn($t) => array_column(ModelesDocuments::chercher($t), 'id');
        $this->assertSame(['m1'], $ids('le formulaire visum antrag'));
        $this->assertSame(['m1', 'm2'], $ids('visum'));
        $this->assertSame([], $ids('ancien'));
        $this->assertSame([], $ids('formulaire'));
    }

    public function testValeursEtOrigines(): void
    {
        $m = self::modele(self::zone(['source' => 'nomComplet']), self::zone(['source' => 'info:sexe', 'correspondances' => ['féminin' => 'weiblich', 'masculin' => 'männlich']]), self::zone(['source' => 'info:naissance', 'format' => 'jj.mm.aaaa']),
            self::zone(['type' => 'case', 'source' => 'info:sexe', 'coche' => 'Féminin; F']), self::zone(['type' => 'case', 'source' => 'info:sexe', 'coche' => 'Masculin']), self::zone(['source' => 'perso:passeport-1']), self::zone(['source' => 'date', 'format' => 'aaaa-mm-jj']));
        $r = $this->calculer($m, [], ['passeport-1' => 'AB123']);
        $this->assertSame([], $r['manques']);
        $this->assertSame(['Éléonore MÜLLER', 'weiblich', '01.05.2002', '', 'AB123', date('Y-m-d')], array_column($r['zones'], 'valeur'));
        $this->assertCount(6, $r['zones'], 'la case « Masculin » reste vide');
    }
    public function testManquesEtSaisie(): void
    {
        $m = self::modele(self::zone(['source' => 'info:telephone']), self::zone(['source' => 'question', 'question' => 'Date de départ ?', 'format' => 'jj.mm.aaaa']), self::zone(['type' => 'signature']), self::zone(['source' => 'info:email', 'obligatoire' => false]));
        $r = $this->calculer($m, [], [], false);
        $this->assertSame(['info:telephone', 'question:z1', 'signature'], array_column($r['manques'], 'cle'));
        $r = $this->calculer($m, [], [], true, ['info:telephone' => '+237', 'question:z1' => '1. März 2027']);
        $this->assertSame([], $r['manques']);
        $this->assertSame(['+237', '01.03.2027', 'signature'], array_column($r['zones'], 'valeur'));
        $this->assertStringContainsString('E-mail', $r['alertes'][0]);
        $this->assertSame('Saisi pour ce document', $r['liste'][0]['origine']);
    }
    public function testDates(): void
    {
        foreach (['01/05/2002', '1.5.2002', '2002-05-01', '1er mai 2002', '1. Mai 2002', 'le 1 mai 2002'] as $t) $this->assertSame('01.05.2002', Valeurs::date($t, 'jj.mm.aaaa'), $t);
        $this->assertSame('01052002', Valeurs::date('1/5/2002', 'jjmmaaaa'));
        foreach (['31/02/2002', '05/2002', '1/5/02', 'mai', '13/13/2002'] as $t) $this->assertNull(Valeurs::date($t, 'jj.mm.aaaa'), $t);
        $r = $this->calculer(self::modele(self::zone(['source' => 'info:naissance', 'format' => 'jj.mm.aaaa', 'obligatoire' => false])), ['naissance' => 'vers 2002']);
        $this->assertStringContainsString('illisible', $r['manques'][0]['libelle']);
    }
    public function testDepuisLaFicheReelle(): void
    {
        $r = Valeurs::reunir(self::modele(self::zone(['source' => 'nomComplet']), self::zone(['source' => 'info:nationalite'])), trouverCandidat('mbarga-alice'));
        $this->assertSame(['Alice MBARGA', 'Camerounaise'], array_column($r['zones'], 'valeur'));
    }

    public function testRemplissageDesPagesTourneesEtRognees(): void
    {
        foreach (['simple', 'tourne', 'rogne'] as $n) {
            $m = self::modele(self::zone(['source' => 'nomComplet']), self::zone(['page' => 2, 'source' => 'fixe', 'texte' => 'Größe œ Łukasz']), self::zone(['type' => 'case', 'source' => 'fixe', 'y' => .5]));
            $r = Remplisseur::remplir(self::fond("fond-$n"), $this->calculer($m)['zones'], null);
            $this->assertSame([], $r['problemes']);
            $this->assertSame(2, $r['pages']);
            $t = $this->texte($r['pdf']);
            foreach (['Éléonore MÜLLER', 'Größe œ Łukasz'] as $x) $this->assertStringContainsString($x, $t, $n);
            $this->assertStringNotContainsString('tcpdf', strtolower($t));
            $this->assertSame(array_map(fn($p) => array_map('round', $p), ModelesDocuments::controlerPdf(self::fond("fond-$n"))), array_map(fn($p) => array_map('round', $p), ModelesDocuments::controlerPdf($r['pdf'])));
        }
    }
    public function testTexteTropLongSignale(): void
    {
        $long = str_repeat('Une très longue adresse ', 12);
        $r = Remplisseur::remplir(self::fond('fond-simple'), $this->calculer(self::modele(self::zone(['source' => 'fixe', 'texte' => $long])))['zones'], null);
        $this->assertStringContainsString('ne tient pas', $r['problemes'][0]);
        $r = Remplisseur::remplir(self::fond('fond-simple'), $this->calculer(self::modele(self::zone(['source' => 'fixe', 'texte' => $long, 'multiligne' => true, 'h' => .2, 'l' => .6])))['zones'], null);
        $this->assertSame([], $r['problemes']);
        $r = Remplisseur::remplir(self::fond('fond-simple'), $this->calculer(self::modele(self::zone(['source' => 'fixe', 'texte' => '12345', 'peigne' => 4])))['zones'], null);
        $this->assertCount(1, $r['problemes']);
    }

    private static function image(int $l = 300, int $h = 100): string
    {
        $i = imagecreatetruecolor($l, $h);
        imagefill($i, 0, 0, imagecolorallocate($i, 255, 255, 255));
        ob_start();
        imagepng($i);
        return (string)ob_get_clean();
    }
    public function testSignatureRefusee(): void
    {
        $u = ['nom' => 'anna'];
        $this->refus(fn() => Signatures::enregistrer('mbarga-alice', self::image(), false, $u), "l'accord du candidat");
        $this->refus(fn() => Signatures::enregistrer('mbarga-alice', '<svg/>', true, $u), 'JPG ou PNG');
        $this->refus(fn() => Signatures::enregistrer('mbarga-alice', "\x89PNG\r\n\x1a\nxx", true, $u), 'JPG ou PNG');
        $cache = &cacheDistantParRequete();
        $cache['signatures/mbarga-alice.json'] = ['image' => 'x']; // image sans accord : inutilisable
        $this->assertFalse(Signatures::utilisable('mbarga-alice'));
        $cache['signatures/mbarga-alice.json']['accord'] = ['date' => '2026-12-30', 'par' => 'anna'];
        $this->assertTrue(Signatures::utilisable('mbarga-alice'));
    }
    public function testExemple(): void
    {
        $pdf = Remplisseur::exemple(self::fond('fond-simple'), self::modele(self::zone(), self::zone(['type' => 'signature', 'y' => .6, 'h' => .1]), self::zone(['source' => 'question', 'question' => 'Ville ?', 'y' => .4])));
        $this->assertStringContainsString('MUSTERMANN', $this->texte($pdf));
    }
}
