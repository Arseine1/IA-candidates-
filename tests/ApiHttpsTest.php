<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ApiHttpsTest extends TestCase
{
    private string $d;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); }
    protected function tearDown(): void { Outils::arreterServeurs(); Outils::effacer($this->d); }

    // L'API avec un jeton de test et sans base : les appels s'arrêtent avant de s'y connecter.
    private function statut(string $reglage, array $entetes = []): int
    {
        copy(dirname(__DIR__) . '/candidate-TGS-API/index.php', "{$this->d}/index.php");
        file_put_contents("{$this->d}/autoload.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';');
        file_put_contents("{$this->d}/config.php", "<?php define('JETON_API', 'bon'); $reglage");
        $port = Outils::serveurPhp($this->d, "{$this->d}/index.php");
        $ch = curl_init("http://127.0.0.1:$port/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $entetes]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }

    public function testSansReglageRienNeChange(): void
    {
        $this->assertSame(401, $this->statut(''));
        $this->assertSame(200, $this->statut('', ['X-Jeton: bon']));
    }
    public function testHttpRefuseMemeAvecLeBonJeton(): void
    {
        $this->assertSame(403, $this->statut("define('EXIGER_HTTPS', true);", ['X-Jeton: bon']));
    }
    public function testHttpsDerriereUnProxyAccepte(): void
    {
        $this->assertSame(200, $this->statut("define('EXIGER_HTTPS', true);", ['X-Jeton: bon', 'X-Forwarded-Proto: https']));
    }
}
