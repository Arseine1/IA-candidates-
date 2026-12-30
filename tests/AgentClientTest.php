<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/agent/ClientOllama.php';

final class AgentClientTest extends TestCase
{
    private const OUTILS = [['type' => 'function', 'function' => ['name' => 'chercher']]];
    private string $d;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); }
    protected function tearDown(): void { Outils::arreterServeurs(); Outils::effacer($this->d); }

    private function client(string $php): ClientOllama
    {
        file_put_contents("{$this->d}/s.php", "<?php $php");
        return new ClientOllama('http://localhost:' . Outils::serveurPhp($this->d, "{$this->d}/s.php"));
    }
    private function converser(string $php, ?callable $arret = null): array { return $this->client($php)->converser('m', [['role' => 'user', 'content' => 'x']], self::OUTILS, [], $arret); }
    private function erreur(string $php, string $attendu): void
    {
        try { $this->converser($php); $this->fail('accepté'); } catch (ErreurOllama $e) { $this->assertStringContainsString($attendu, $e->getMessage()); }
    }

    public function testReponseEnMorceaux(): void
    {
        $r = $this->converser('foreach (["Bon", "jour é"] as $m) { echo json_encode(["message" => ["content" => $m]]), "\n"; flush(); }');
        $this->assertSame(['contenu' => 'Bonjour é', 'appels' => []], $r);
    }
    public function testAppelDOutil(): void
    {
        $attendu = [['nom' => 'chercher', 'arguments' => ['nom' => 'X']]];
        $this->assertSame($attendu, $this->converser('echo json_encode(["message" => ["content" => "", "tool_calls" => [["function" => ["name" => "chercher", "arguments" => ["nom" => "X"]]]]]]);')['appels']);
        // Certains modèles écrivent l'appel dans leur texte.
        $this->assertSame($attendu, $this->converser('echo json_encode(["message" => ["content" => "```json\n{\"name\":\"chercher\",\"parameters\":{\"nom\":\"X\"}}\n```"]]);')['appels']);
        $this->assertSame([], $this->converser('echo json_encode(["message" => ["content" => "{\"name\":\"autre\"}"]]);')['appels']);
        $this->assertSame($attendu, $this->converser('echo json_encode(["message" => ["content" => "Je vérifie. {\"name\": \"chercher\", \"parameters\": {\"nom\": \"X\"}}"]]);')['appels']);
    }
    public function testOutilInventeNonAfficheTelQuel(): void
    {
        $r = $this->converser('echo json_encode(["message" => ["content" => "{\"name\": \"inventer\", \"parameters\": {}}"]]);');
        $this->assertSame(['contenu' => '', 'appels' => [['nom' => 'inventer', 'arguments' => []]]], $r);
    }
    public function testErreursLisibles(): void
    {
        $this->erreur('http_response_code(404); echo json_encode(["error" => "not found"]);', "n'est pas installé");
        $this->erreur('echo json_encode(["error" => "mémoire"]);', 'mémoire');
        try { (new ClientOllama('http://127.0.0.1:1'))->converser('m', [], [], []); $this->fail('accepté'); } catch (ErreurOllama $e) { $this->assertStringContainsString('Ollama est ouvert', $e->getMessage()); }
        $this->expectException(ErreurOllama::class);
        new ClientOllama('https://api.exemple.com');
    }
    public function testArretPendantLaGeneration(): void
    {
        $debut = microtime(true);
        try { $this->converser('sleep(6);', fn() => microtime(true) - $debut > 0.5); $this->fail('non arrêté'); } catch (ArretDemande) {}
        $this->assertLessThan(4, microtime(true) - $debut);
    }
}
