<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/services/SignatureMaj.php';
require_once __DIR__ . '/../app/services/MiseAJour.php';

final class MiseAJourTest extends TestCase
{
    private string $d;
    private string $app;
    protected function setUp(): void
    {
        $this->d = Outils::dossierTemporaire();
        $this->app = "{$this->d}/application";
        mkdir("{$this->app}/app/lib", 0777, true);
        mkdir("{$this->app}/data");
        file_put_contents("{$this->app}/app/version.json", '{"version":"2.3","date":"2026-12-17"}');
        file_put_contents("{$this->app}/app/lib/secrets.php", 'local');
        file_put_contents("{$this->app}/data/x.json", 'local');
        file_put_contents("{$this->app}/code.php", 'ancien');
        creerClesMaj("{$this->d}/prive.pem", "{$this->d}/public.pem");
    }
    protected function tearDown(): void { Outils::arreterServeurs(); Outils::effacer($this->d); }

    private function zipSigne(?string $version): string
    {
        $z = new ZipArchive();
        $z->open("{$this->d}/maj.zip", ZipArchive::CREATE);
        $z->addFromString('code.php', 'nouveau');
        if ($version !== null) $z->addFromString('app\\version.json', json_encode(['version' => $version, 'date' => '']));
        $z->close();
        signerMiseAJour("{$this->d}/maj.zip", "{$this->d}/prive.pem");
        return "{$this->d}/maj.zip";
    }
    private function installer(string $zip, ?string $cle = null): array
    {
        return installerMiseAJour($zip, file_get_contents("$zip.sig"), $cle ?? file_get_contents("{$this->d}/public.pem"), $this->app);
    }
    private function assertRefus(string $message, callable $f): void
    {
        try { $f(); $this->fail('installée'); }
        catch (RuntimeException $e) { $this->assertStringContainsString($message, $e->getMessage()); }
        $this->assertSame('ancien', file_get_contents("{$this->app}/code.php"));
    }

    public function testInstalleEtConserveLesDonneesDuPoste(): void
    {
        $r = $this->installer($this->zipSigne('2.10'));
        $this->assertSame(['2.3', '2.10'], [$r['avant']['version'], $r['version']['version']]);
        $this->assertSame('nouveau', file_get_contents("{$this->app}/code.php"));
        $this->assertSame('local', file_get_contents("{$this->app}/app/lib/secrets.php"));
        $this->assertSame('local', file_get_contents("{$this->app}/data/x.json"));
    }
    public function testMemeVersionAcceptee(): void
    {
        $this->assertSame('2.3', $this->installer($this->zipSigne('2.3'))['version']['version']);
    }
    public function testZipFalsifieRefuse(): void
    {
        $zip = $this->zipSigne('2.4');
        file_put_contents($zip, 'x', FILE_APPEND);
        $this->assertRefus('signature', fn() => $this->installer($zip));
    }
    public function testSansClePubliqueRefuse(): void
    {
        $zip = $this->zipSigne('2.4');
        $this->assertRefus('signature', fn() => $this->installer($zip, ''));
    }
    public function testVersionPlusAncienneRefusee(): void
    {
        $zip = $this->zipSigne('2.2');
        $this->assertRefus('plus ancienne', fn() => $this->installer($zip));
    }
    public function testSansVersionRefuse(): void
    {
        $zip = $this->zipSigne(null);
        $this->assertRefus('version', fn() => $this->installer($zip));
    }
    public function testTelechargement(): void
    {
        $c = Outils::certificat($this->d, 'bon');
        file_put_contents("{$this->d}/source", 'contenu');
        [$port] = Outils::serveurHttps($this->d, "$c.pem", ['/maj.zip' => [200, [], "fichier:{$this->d}/source"]]);
        $lire = fn($chemin) => Outils::php('define("FICHIER_CERTIFICATS", ' . var_export("$c.crt", true) . ');'
            . 'require ' . var_export(dirname(__DIR__) . '/app/services/MiseAJour.php', true) . ';'
            . "try { telechargerFichierMaj('https://127.0.0.1:$port$chemin', '{$this->d}/recu'); echo 'ok'; } catch (Throwable \$e) { echo \$e->getMessage(); }");
        $this->assertSame('ok', $lire('/maj.zip'));
        $this->assertSame('contenu', file_get_contents("{$this->d}/recu"));
        $this->assertStringContainsString('(404)', $lire('/maj.zip.sig'));
        $this->assertFileDoesNotExist("{$this->d}/recu");
    }
}
