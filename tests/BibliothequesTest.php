<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// Garde-fou lors des mises à jour de PHPMailer, PdfParser et TCPDF.
final class BibliothequesTest extends TestCase
{
    private string $d;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); }
    protected function tearDown(): void { Outils::effacer($this->d); }

    private function appli(string $code): string
    {
        mkdir("{$this->d}/data");
        file_put_contents("{$this->d}/data/reglages-partages-cache.json", json_encode(['lu' => time() + 1000, 'valeurs' => new stdClass()]));
        $r = dirname(__DIR__);
        return Outils::php("ini_set('error_reporting', '8191'); define('RACINE', '{$this->d}'); require '$r/vendor/autoload.php';"
            . "require_once '$r/app/services/Candidats.php'; require_once '$r/app/services/LettrePdf.php'; require_once '$r/app/services/AccesCandidats.php'; $code");
    }

    public function testUneLettrePdfEstRelueAvecSesAccents(): void
    {
        $r = $this->appli("file_put_contents('{$this->d}/l.pdf', genererLettrePdf(['fiche' => analyserFiche(\"Nom : EXEMPLE\\nPrénom : Zoé\"), 'clinique' => 'Klinik Süd', 'objet' => 'Bewerbung', 'lettre' => 'Ich möchte Pflegefachfrau werden.']));"
            . "echo extraireTexte('{$this->d}/l.pdf')['texte'];");
        $this->assertStringContainsString('möchte Pflegefachfrau werden.', preg_replace('/\s+/', ' ', $r));
        $this->assertStringNotContainsString('Warning', $r);
    }

    public function testUnCourrielEstComposeAvecSaPieceJointe(): void
    {
        $r = $this->appli("precharger([]); \$c = &cacheDistantParRequete(); \$c['acces-candidats.json'] = ['x' => ['email' => 'anna@gmail.com', 'motDePasse' => 'abcdefghijklmnop']];"
            . "\$m = transportCandidat('x'); \$m->setFrom('anna@gmail.com', 'Zoé'); \$m->addAddress('klinik@example.org'); \$m->Subject = 'Bewerbung für Pflege'; \$m->Body = 'Grüße';"
            . "\$m->addStringAttachment('%PDF-', 'Übersetzung.pdf'); \$m->preSend(); echo \$m->getSentMIMEMessage();");
        $this->assertStringContainsString('To: klinik@example.org', $r);
        $this->assertStringContainsString('@gmail.com>', $r);
        $this->assertStringNotContainsString('X-Mailer', $r);
        $this->assertStringContainsString(base64_encode('%PDF-'), $r);
        $this->assertStringNotContainsString('abcdefghijklmnop', $r);
    }
}
