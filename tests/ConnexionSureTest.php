<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ConnexionSureTest extends TestCase
{
    private string $d;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); }
    protected function tearDown(): void { Outils::arreterServeurs(); Outils::effacer($this->d); }

    private function lireDistant(string $url, string $autorites): string
    {
        return Outils::php('define("URL_PASSERELLE_DISTANTE", ' . var_export($url, true) . ');'
            . 'define("FICHIER_CERTIFICATS", ' . var_export($autorites, true) . ');'
            . 'define("JETON_DISTANT", "jeton-de-test");'
            . 'require ' . var_export(dirname(__DIR__) . '/app/lib/distant.php', true) . ';'
            . 'try { echo json_encode(lireJsonDistant("x.json", null)); } catch (Throwable $e) { echo "ERREUR ", $e->getMessage(); }');
    }

    public function testLitAvecUnCertificatReconnu(): void
    {
        $c = Outils::certificat($this->d, 'bon');
        [$port, $journal] = Outils::serveurHttps($this->d, "$c.pem", ['/stockage/lire' => [200, [], '{"ok":true,"existe":true,"valeur":"[1,2]"}']]);
        $this->assertSame('[1,2]', $this->lireDistant("https://127.0.0.1:$port/", "$c.crt"));
        $this->assertStringContainsString('X-Jeton: jeton-de-test', file_get_contents($journal));
    }

    public function testCertificatInconnuRefuseSansTransmettreLeJetonNiReessayer(): void
    {
        $serveur = Outils::certificat($this->d, 'inconnu');
        $autre = Outils::certificat($this->d, 'autre');
        [$port, $journal] = Outils::serveurHttps($this->d, "$serveur.pem", ['/stockage/lire' => [200, [], '{"ok":true}']]);
        $debut = microtime(true);
        $r = $this->lireDistant("https://127.0.0.1:$port/", "$autre.crt");
        $this->assertStringContainsString('ERREUR Connexion sécurisée refusée', $r);
        $this->assertStringNotContainsString('injoignable', $r, 'une phase serait relancée en boucle');
        $this->assertLessThan(1.9, microtime(true) - $debut);
        $this->assertSame('', file_get_contents($journal));
    }

    public function testAdresseHttpRefusee(): void
    {
        $this->assertStringContainsString('ERREUR Adresse non sécurisée', $this->lireDistant('http://127.0.0.1:9/', '/x'));
    }

    public function testRedirectionNonSuivie(): void
    {
        $c = Outils::certificat($this->d, 'bon');
        [$cible, $journalCible] = Outils::serveurHttps($this->d, "$c.pem", []);
        [$port] = Outils::serveurHttps($this->d, "$c.pem", ['/stockage/lire' => [302, ["Location: https://127.0.0.1:$cible/"], '']]);
        $this->assertStringContainsString('réponse invalide (302)', $this->lireDistant("https://127.0.0.1:$port/", "$c.crt"));
        $this->assertSame('', file_get_contents($journalCible));
    }

    public function testLesAdressesLivreesSontEnHttps(): void
    {
        $r = Outils::php('require ' . var_export(dirname(__DIR__) . '/app/services/MiseAJour.php', true) . ';'
            . 'require ' . var_export(dirname(__DIR__) . '/app/lib/distant.php', true) . ';'
            . 'echo URL_PASSERELLE_DISTANTE, " ", URL_ZIP_MISE_A_JOUR, " ", is_file(FICHIER_CERTIFICATS) ? "ok" : "absent";');
        $this->assertStringNotContainsString('http://', $r);
        $this->assertStringEndsWith('ok', $r);
    }
}
