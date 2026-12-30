<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/agent/amorce.php';

final class AgentMemoireTest extends TestCase
{
    private string $d;
    private Memoire $m;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); $this->m = new Memoire($this->d); }
    protected function tearDown(): void { Outils::effacer($this->d); }
    private function erreur(int $code, callable $f): void { try { $f(); $this->fail('accepté'); } catch (ErreurAgent $e) { $this->assertSame($code, $e->statusCode); } }

    public function testChaqueCompteNeVoitQueSesConversations(): void
    {
        $c = $this->m->creerConversation('a', "  Une\n demande ");
        $t = $this->m->creerTache($c, ['id' => 'a', 'nom' => 'A'], 'x');
        $this->assertSame('Une demande', $this->m->listerConversations('a')[0]['titre']);
        $this->assertSame([], $this->m->listerConversations('b'));
        $this->erreur(404, fn() => $this->m->lireConversation($c['id'], 'b'));
        $this->erreur(404, fn() => $this->m->lireTache($t['id'], 'b'));
        $this->erreur(404, fn() => $this->m->supprimerConversation($c['id'], 'b'));
        $this->erreur(404, fn() => $this->m->lireConversation('../../secrets'));
    }
    public function testUneSeuleDemandeALaFoisEtSuppression(): void
    {
        $c = $this->m->creerConversation('a', 'x');
        $t = $this->m->creerTache($c, ['id' => 'a', 'nom' => 'A'], 'x');
        $this->erreur(409, fn() => $this->m->creerTache($c, ['id' => 'a', 'nom' => 'A'], 'y'));
        $this->m->modifierTache($t['id'], function (&$t) { $t['etat'] = 'en_cours'; });
        $this->erreur(409, fn() => $this->m->supprimerConversation($c['id'], 'a'));
        $this->m->modifierTache($t['id'], function (&$t) { $t['etat'] = 'terminee'; });
        $this->m->supprimerConversation($c['id'], 'a');
        $this->assertSame([], $this->m->taches());
    }
    public function testEcrituresSimultanees(): void
    {
        $c = $this->m->creerConversation('a', 'x');
        $p = [];
        $code = 'require ' . var_export(dirname(__DIR__) . '/app/agent/Memoire.php', true) . ";\$m = new Memoire('{$this->d}'); for (\$i = 0; \$i < 25; \$i++) \$m->ajouterMessage('{$c['id']}', ['role' => 'user', 'texte' => 'x']);";
        for ($i = 0; $i < 4; $i++) $p[] = proc_open([PHP_BINARY, '-r', $code], [], $x);
        foreach ($p as $x) $this->assertSame(0, proc_close($x));
        $this->assertCount(100, $this->m->lireConversation($c['id'])['messages']);
    }
    public function testJournal(): void
    {
        $j = new Journal("{$this->d}/j.jsonl");
        $j->noter(['id' => 'a', 'nom' => 'A'], 'o1', 'L1', 'ok');
        $j->noter(['id' => 'b', 'nom' => 'B'], 'o2', 'L2', 'ok', 'X');
        $this->assertSame(['o2', 'o1'], array_column($j->lire(), 'outil'));
        $this->assertSame(['o1'], array_column($j->lire(10, 'a'), 'outil'));
    }
}
