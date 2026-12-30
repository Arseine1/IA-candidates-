<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/agent/OutilsCandidats.php';
require_once __DIR__ . '/../app/agent/Permissions.php';

final class AgentOutilsTest extends TestCase
{
    private string $d;
    private RegistreOutils $r;
    protected function setUp(): void
    {
        $this->d = Outils::dossierTemporaire();
        DossiersFictifs::installer($this->d);
        $this->r = (new RegistreOutils())->ajouter(...OutilsCandidats::outils());
    }
    protected function tearDown(): void { Outils::effacer($this->d); }

    private function executer(string $outil, array $args): Resultat { $o = $this->r->trouver($outil); return ($o->executer)(RegistreOutils::valider($o, $args)); }
    private function scenario(string $nom, array $args): Resultat
    {
        $s = $this->r->trouver($nom);
        $e = ($s->etapes)($args);
        return $e instanceof Resultat ? $e : ($s->conclure)(array_map(fn($x) => $this->executer($x['outil'], $x['args'])->donnees, $e));
    }

    public function testRechercheSansAccentNiOrdre(): void
    {
        $this->assertSame(['id' => 'talompa-arseine', 'nom' => 'TALOMPA Arseine'], $this->executer('rechercher_candidat', ['nom' => 'arseine talompa'])->candidat);
        $this->assertCount(5, $this->executer('rechercher_candidat', [])->blocs[0]['lignes']);
        $this->assertSame([['ESSOMBA Paul', 'Gelé', 'Lettre à générer', '0', '0']], $this->executer('rechercher_candidat', ['situation' => 'gele'])->blocs[0]['lignes']);
    }
    public function testPlusieursCandidatsPossiblesPoseLaQuestion(): void
    {
        $r = $this->executer('consulter_candidat', ['candidat' => 'ngono']);
        $this->assertTrue($r->question);
        $this->assertSame(['NGONO Marie', 'NGONO Marie-Claire'], $r->blocs[0]['options']);
        // Le nom complet exact l'emporte.
        $this->assertSame('ngono-marie', $this->executer('consulter_candidat', ['candidat' => 'NGONO Marie'])->candidat['id']);
    }
    public function testNomMalOrthographieProposeSansChoisir(): void
    {
        $r = $this->executer('consulter_candidat', ['candidat' => 'Talonpa']);
        $this->assertTrue($r->question);
        $this->assertSame(['TALOMPA Arseine'], $r->blocs[0]['options']);
        $this->assertStringContainsString('aucun candidat', $this->executer('consulter_candidat', ['candidat' => 'Zzzzz'])->texte);
    }
    public function testFicheEtHistorique(): void
    {
        $f = $this->executer('consulter_candidat', ['candidat' => 'mbarga'])->blocs[0]['champs'];
        $this->assertContains(['Date de naissance', '01/05/2002'], $f);
        $tel = $this->executer('consulter_candidat', ['candidat' => 'mbarga', 'information' => 'telephone']);
        $this->assertStringContainsString('de MBARGA Alice : +237 600.', $tel->texte);
        $this->assertStringContainsString('non renseigné', $this->executer('consulter_candidat', ['candidat' => 'talompa', 'information' => 'telephone'])->texte);
        $h = $this->executer('consulter_historique', ['candidat' => 'mbarga']);
        $this->assertStringContainsString('1 candidature(s) envoyée(s)', $h->texte);
        $this->assertSame(['10/12/2026', 'Klinik Berlin', 'Envoyée', 'Entretien proposé'], $h->blocs[1]['lignes'][0]);
    }
    public function testControleDUnDossier(): void
    {
        $this->assertSame('Le dossier de MBARGA Alice est complet.', $this->scenario('verifier_dossier', ['candidat' => 'mbarga'])->texte);
        $t = $this->scenario('verifier_dossier', ['candidat' => 'talompa'])->texte;
        foreach (['CV', 'Date de naissance', 'Lettre de motivation validée', 'Messagerie'] as $m) $this->assertStringContainsString($m, $t);
        $this->assertStringNotContainsString('Nationalité', $t);
    }
    public function testControleDeTousIgnoreLesGeles(): void
    {
        $r = $this->scenario('controler_tous_les_dossiers', []);
        $this->assertSame('3 dossier(s) incomplet(s) sur 4.', $r->texte);
        $this->assertNotContains('ESSOMBA Paul', array_column($r->blocs[0]['lignes'], 0));
    }
    public function testLettreImpossibleOuDecrite(): void
    {
        $p = $this->r->trouver('rediger_lettre')->preparer;
        $this->assertStringContainsString('CV', $p(['candidat' => 'talompa'])->texte);
        $this->assertStringContainsString('réactivez', $p(['candidat' => 'essomba'])->texte);
        $this->assertStringContainsString('déjà validée, sera remplacée', $p(['candidat' => 'mbarga']));
    }
    public function testAucunSecretDansLesResultats(): void
    {
        foreach (array_keys($this->r->publics()) as $nom) {
            if ($nom === 'rediger_lettre') continue;
            $r = $this->r->trouver($nom) instanceof Scenario ? $this->scenario($nom, ['candidat' => 'mbarga']) : $this->executer($nom, $nom === 'rechercher_candidat' ? [] : ['candidat' => 'mbarga']);
            $tout = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach ([DossiersFictifs::MOT_DE_PASSE, JETON_DISTANT, $this->d, 'alice@gmail.com'] as $secret) $this->assertStringNotContainsString($secret, $tout, $nom);
        }
    }
    public function testParametres(): void
    {
        $o = $this->r->trouver('rechercher_candidat');
        $this->assertSame(['nom' => 'x'], RegistreOutils::valider($o, ['nom' => ' x ', 'situation' => 'null', 'autre' => 1]));
        foreach ([[$o, ['situation' => 'perdu']], [$o, ['nom' => ['x']]], [$this->r->trouver('consulter_candidat'), []]] as [$outil, $a]) {
            try { RegistreOutils::valider($outil, $a); $this->fail('accepté'); } catch (ErreurParametres) { $this->addToAssertionCount(1); }
        }
    }
    public function testOutilsProposesAuModele(): void
    {
        $noms = array_map(fn($o) => $o['function']['name'], $this->r->pourOllama(['rediger_lettre']));
        $this->assertNotContains('rediger_lettre', $noms);
        $this->assertSame([], preg_grep('/^etape_/', $noms));
        $this->assertSame(Outil::INTERDIT, (new Permissions(['rediger_lettre']))->decision($this->r->trouver('rediger_lettre')));
        $this->assertSame(Outil::A_VALIDER, (new Permissions())->decision($this->r->trouver('rediger_lettre')));
    }
}
