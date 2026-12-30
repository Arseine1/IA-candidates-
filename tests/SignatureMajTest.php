<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/services/SignatureMaj.php';

final class SignatureMajTest extends TestCase
{
    private string $d;
    protected function setUp(): void
    {
        $this->d = Outils::dossierTemporaire();
        creerClesMaj("{$this->d}/prive.pem", "{$this->d}/public.pem");
    }
    protected function tearDown(): void { Outils::effacer($this->d); }

    private function zip(array $fichiers): string
    {
        $z = new ZipArchive();
        $z->open("{$this->d}/maj.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($fichiers as $n => $c) $z->addFromString($n, $c);
        $z->close();
        return "{$this->d}/maj.zip";
    }
    private function publique(): string { return file_get_contents("{$this->d}/public.pem"); }

    public function testSignatureValideAcceptee(): void
    {
        $zip = $this->zip(['app/version.json' => '{}', 'app/lib/secrets.exemple.php' => 'modèle']);
        $sig = signerMiseAJour($zip, "{$this->d}/prive.pem");
        $this->assertSame("$zip.sig", $sig);
        $this->assertTrue(verifierSignatureMaj($zip, file_get_contents($sig), $this->publique()));
    }

    public function testZipModifieOuAutreCleRefuse(): void
    {
        $zip = $this->zip(['app/version.json' => '{}']);
        $s = file_get_contents(signerMiseAJour($zip, "{$this->d}/prive.pem"));
        creerClesMaj("{$this->d}/prive2.pem", "{$this->d}/public2.pem");
        $this->assertFalse(verifierSignatureMaj($zip, $s, file_get_contents("{$this->d}/public2.pem")));
        file_put_contents($zip, 'x', FILE_APPEND);
        $this->assertFalse(verifierSignatureMaj($zip, $s, $this->publique()));
    }

    public function testSignatureIllisibleRefusee(): void
    {
        $zip = $this->zip(['app/version.json' => '{}']);
        foreach (['', '<html>404</html>', 'YWJj'] as $s) $this->assertFalse(verifierSignatureMaj($zip, $s, $this->publique()));
    }

    public function testCleExistanteJamaisEcrasee(): void
    {
        $avant = file_get_contents("{$this->d}/prive.pem");
        try { creerClesMaj("{$this->d}/prive.pem", "{$this->d}/autre.pem"); $this->fail('écrasée'); }
        catch (RuntimeException $e) { $this->assertStringContainsString('existe déjà', $e->getMessage()); }
        $this->assertSame($avant, file_get_contents("{$this->d}/prive.pem"));
    }

    public static function interdits(): array
    {
        return array_map(fn($n) => [$n], ['app\\lib\\secrets.php', 'app/lib/secrets.php', '.env', 'data/envois.json', 'candidats/X/cv.pdf',
            'candidate-TGS-API/config.php', 'passerelle/config.php', 'cle-maj-privee.pem']);
    }

    #[DataProvider('interdits')]
    public function testRefuseDeSignerDesSecrets(string $nom): void
    {
        $zip = $this->zip(['app/version.json' => '{}', $nom => 'secret']);
        try { signerMiseAJour($zip, "{$this->d}/prive.pem"); $this->fail('signé'); }
        catch (RuntimeException $e) { $this->assertStringContainsString(str_replace('\\', '/', $nom), $e->getMessage()); }
        $this->assertFileDoesNotExist("$zip.sig");
    }
}
