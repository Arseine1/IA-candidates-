<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// L'application réelle, démarrée avec une copie du code et un faux serveur en ligne.
final class ApplicationTest extends TestCase
{
    private string $d;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); }
    protected function tearDown(): void { Outils::arreterServeurs(); Outils::effacer($this->d); }

    private function demarrer(string $certificatServeur, string $autorites): string
    {
        [$port] = Outils::serveurHttps($this->d, "$certificatServeur.pem", [
            '/stockage/lire' => [200, [], '{"ok":true,"existe":false}'],
            '/stockage/lire-plusieurs' => [200, [], '{"ok":true,"valeurs":{}}'],
        ]);
        $racine = dirname(__DIR__);
        mkdir("{$this->d}/data");
        file_put_contents("{$this->d}/routeur.php", '<?php '
            . "define('URL_PASSERELLE_DISTANTE', 'https://127.0.0.1:$port/'); define('JETON_DISTANT', 'test');"
            . "define('FICHIER_CERTIFICATS', '$autorites.crt'); define('RACINE', '{$this->d}');"
            . "return require '$racine/public/router.php';");
        return 'http://127.0.0.1:' . Outils::serveurPhp("$racine/public", "{$this->d}/routeur.php");
    }
    private function lire(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $r = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $r];
    }

    public function testDemarreAvecUnServeurSur(): void
    {
        $c = Outils::certificat($this->d, 'bon');
        $url = $this->demarrer($c, $c);
        [$statut, $corps] = $this->lire("$url/api/auth/etat");
        $this->assertSame(200, $statut, $corps);
        $this->assertTrue(json_decode($corps, true)['premierLancement']);
        $this->assertSame(200, $this->lire("$url/index.html")[0]);
        $this->assertSame(401, $this->lire("$url/api/candidats")[0]);
    }

    public function testCertificatRefuseAfficheUnMessageClair(): void
    {
        $url = $this->demarrer(Outils::certificat($this->d, 'inconnu'), Outils::certificat($this->d, 'autre'));
        [$statut, $corps] = $this->lire("$url/api/auth/etat");
        $this->assertSame(503, $statut);
        $this->assertStringContainsString('Connexion sécurisée refusée', json_decode($corps, true)['erreur'] ?? '');
    }
}
