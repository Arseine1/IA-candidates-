<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/outils/AppliComplete.php';

// Parcours complets : vraie application, vrai processus de fond, Ollama et base en ligne simulés.
final class AgentRoutesTest extends TestCase
{
    private string $d;
    private AppliComplete $a;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); $this->a = new AppliComplete($this->d); $this->a->connecter('admin', 'anna', 'paul'); }
    protected function tearDown(): void { Outils::arreterServeurs(); usleep(200000); Outils::effacer($this->d); }

    private function dire(string $texte, ?string $conversation = null, string $qui = 'anna'): array
    {
        [$s, $r] = $this->a->appel($qui, 'POST', '/agent/messages', ['texte' => $texte, 'conversation' => $conversation]);
        $this->assertSame(201, $s, json_encode($r));
        return $r;
    }

    public function testControleDUnDossier(): void
    {
        $r = $this->dire('Que manque-t-il à Talompa ?');
        $c = $this->a->attendre('anna', $r['conversation'], ['terminee', 'echouee']);
        $this->assertStringContainsString('Il manque : CV', end($c['messages'])['texte']);
        $this->assertCount(3, $c['tache']['etapes']);
        // Rien de secret n'est parti vers le modèle.
        $envoye = file_get_contents($this->a->journalOllama);
        foreach ([DossiersFictifs::MOT_DE_PASSE, JETON_DISTANT, $this->d] as $x) $this->assertStringNotContainsString($x, str_replace('\/', '/', $envoye));
        // Les autres comptes n'y ont pas accès, sauf le journal pour l'administrateur.
        foreach (['paul', 'admin'] as $qui) {
            $this->assertSame(404, $this->a->appel($qui, 'GET', "/agent/conversations/{$r['conversation']}")[0]);
            $this->assertSame(404, $this->a->appel($qui, 'POST', '/agent/messages', ['texte' => 'x', 'conversation' => $r['conversation']])[0]);
            $this->assertSame(404, $this->a->appel($qui, 'POST', "/agent/taches/{$r['tache']}/arreter")[0]);
        }
        $this->assertSame([], $this->a->appel('paul', 'GET', '/agent/journal')[1]['operations']);
        $this->assertCount(3, $this->a->appel('admin', 'GET', '/agent/journal')[1]['operations']);
        $this->assertSame(401, $this->a->appel('personne', 'GET', '/agent/conversations')[0]);
    }

    public function testAccordPourUneLettre(): void
    {
        $r = $this->dire('Rédige la lettre de Mbarga');
        $c = $this->a->attendre('anna', $r['conversation'], ['a_valider', 'echouee']);
        $accord = $c['tache']['accord'];
        $this->assertStringContainsString('MBARGA Alice', $accord['texte']);
        $this->assertFileDoesNotExist("{$this->d}/redactions.log");
        $rep = ['accord' => $accord['id'], 'decision' => 'autoriser'];
        $this->assertSame(404, $this->a->appel('paul', 'POST', "/agent/taches/{$r['tache']}/accord", $rep)[0]);
        $this->assertSame(409, $this->a->appel('anna', 'POST', "/agent/taches/{$r['tache']}/accord", ['accord' => 'faux'] + $rep)[0]);
        $this->assertSame(200, $this->a->appel('anna', 'POST', "/agent/taches/{$r['tache']}/accord", $rep)[0]);
        $this->assertSame(409, $this->a->appel('anna', 'POST', "/agent/taches/{$r['tache']}/accord", $rep)[0]);
        $c = $this->a->attendre('anna', $r['conversation'], ['terminee', 'echouee']);
        $this->assertSame('terminee', $c['tache']['etat'], (string)$c['tache']['erreur']);
        usleep(400000);
        $this->assertSame('x', file_get_contents("{$this->d}/redactions.log"));
    }

    public function testPanneArretEtReprise(): void
    {
        $r = $this->dire('panne');
        $c = $this->a->attendre('anna', $r['conversation'], ['echouee']);
        $this->assertStringContainsString('mémoire insuffisante', $c['tache']['erreur']);
        $this->assertSame(200, $this->a->appel('anna', 'POST', "/agent/taches/{$r['tache']}/reessayer")[0]);
        $this->a->attendre('anna', $r['conversation'], ['echouee']);

        $r = $this->dire('Une question lente');
        $this->assertSame(409, $this->a->appel('anna', 'POST', '/agent/messages', ['texte' => 'x', 'conversation' => $r['conversation']])[0]);
        $this->a->attendre('anna', $r['conversation'], ['en_cours']);
        usleep(500000);
        $debut = microtime(true);
        $this->assertSame(200, $this->a->appel('anna', 'POST', "/agent/taches/{$r['tache']}/arreter")[0]);
        $this->a->attendre('anna', $r['conversation'], ['arretee']);
        $this->assertLessThan(4, microtime(true) - $debut);
        $this->assertSame(200, $this->a->appel('anna', 'DELETE', "/agent/conversations/{$r['conversation']}")[0]);
    }

    public function testArreterUneDemandeDAccord(): void
    {
        $r = $this->dire('Rédige la lettre de Mbarga');
        $this->a->attendre('anna', $r['conversation'], ['a_valider']);
        $this->a->appel('anna', 'POST', "/agent/taches/{$r['tache']}/arreter");
        $this->a->attendre('anna', $r['conversation'], ['arretee']);
        $this->assertFileDoesNotExist("{$this->d}/redactions.log");
    }

    public function testReglages(): void
    {
        foreach ([['GET', '/agent/reglages'], ['PUT', '/agent/reglages'], ['POST', '/agent/modeles']] as [$m, $u]) $this->assertSame(403, $this->a->appel('anna', $m, $u, $m === 'GET' ? null : [])[0]);
        $r = $this->a->appel('admin', 'GET', '/agent/reglages')[1];
        $this->assertSame([true, false], array_column($r['modeles'], 'outils'));
        $this->assertCount(16, $r['outils']);
        $this->assertSame(400, $this->a->appel('admin', 'PUT', '/agent/reglages', ['modele' => 'sans-outils:1b'])[0]);
        $this->assertSame(400, $this->a->appel('admin', 'PUT', '/agent/reglages', ['modele' => 'absent'])[0]);
        $this->assertSame(200, $this->a->appel('admin', 'PUT', '/agent/reglages', ['modele' => 'llama3.1:8b', 'desactives' => ['rediger_lettre', 'inconnu']])[0]);
        $r = $this->a->appel('admin', 'GET', '/agent/reglages')[1];
        $this->assertSame('llama3.1:8b', $r['modele']);
        $this->assertSame(['rediger_lettre'], array_column(array_filter($r['outils'], fn($o) => !$o['actif']), 'nom'));
        // L'outil coupé est refusé même si le modèle l'appelle.
        $c = $this->a->attendre('anna', $this->dire('Rédige la lettre de Mbarga')['conversation'], ['terminee', 'a_valider', 'echouee']);
        $this->assertSame('terminee', $c['tache']['etat']);
        $this->assertFileDoesNotExist("{$this->d}/redactions.log");
        foreach (['http://pirate.example/x', '../x', 'a b', ''] as $nom) $this->assertSame(400, $this->a->appel('admin', 'POST', '/agent/modeles', ['modele' => $nom])[0], $nom);
        foreach (['llama3.1:8b' => 'ok', 'inconnu' => 'erreur'] as $nom => $attendu) {
            $this->assertSame(202, $this->a->appel('admin', 'POST', '/agent/modeles', ['modele' => $nom])[0]);
            for ($i = 0; $i < 50 && ($t = $this->a->appel('admin', 'GET', '/agent/reglages')[1]['telechargement'])['etat'] === 'en_cours'; $i++) usleep(100000);
            $this->assertSame($attendu, $t['etat']);
        }
    }

    public function testPlusieursDemandesEnMemeTempsPassentToutes(): void
    {
        $l = [];
        foreach (['anna', 'paul', 'admin'] as $qui) for ($i = 0; $i < 2; $i++) $l[] = [$qui, $this->dire('bonjour', null, $qui)['conversation']];
        foreach ($l as [$qui, $c]) $this->assertSame('terminee', $this->a->attendre($qui, $c, ['terminee', 'echouee'])['tache']['etat']);
    }
}
