<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// Version d'essai (tout sur l'ordinateur) et tâche de fond, dans des processus séparés comme en vrai.
final class EssaiLocalTest extends TestCase
{
    private string $d;
    private string $racine;
    protected function setUp(): void { $this->d = Outils::dossierTemporaire(); $this->racine = dirname(__DIR__); file_put_contents("{$this->d}/.env", "IA_URL=http://127.0.0.1:1/api/chat\n"); }
    protected function tearDown(): void { Outils::effacer($this->d); }

    // Adresse du serveur volontairement injoignable : le moindre appel en ligne échouerait.
    private function php(string $code): string
    {
        return Outils::php("ini_set('display_errors', '1'); define('RACINE', '{$this->d}'); define('BASE_LOCALE', '{$this->d}/data/base'); define('URL_PASSERELLE_DISTANTE', 'https://127.0.0.1:1/'); $code");
    }

    public function testLaTacheDeFondVaJusquAuBout(): void
    {
        $this->assertSame('fin', $this->php("require '{$this->racine}/cli/tick.php'; echo 'fin';"));
    }
    public function testDonneesFictivesUneSeuleFois(): void
    {
        $prepare = "require '{$this->racine}/cli/preparer-essai.php'; echo count(listerCandidats()), '-', count(lireCliniques()['cliniques']), '-', count(ModelesDocuments::lister()), '-', count(listerFichiersDistants());";
        $this->assertSame('3-3-1-11', $this->php($prepare)); // 10 documents + 1 modèle
        $this->assertSame('', $this->php($prepare), 'déjà préparé : ne recommence pas');
    }
    public function testEmailRangeEtJamaisEnvoye(): void
    {
        $r = $this->php("require '{$this->racine}/cli/preparer-essai.php'; require_once '{$this->racine}/app/services/Envoi.php';
            \$c = trouverCandidat('mbarga-alice'); \$dossier = lireDossierCandidat(\$c);
            \$m = composerMessage(\$c, ['objet' => 'Bewerbung', 'lettre' => 'Sehr geehrte Damen und Herren'], ['nom' => 'Klinik Test'], \$dossier);
            echo expedier(transportCandidat('mbarga-alice'), \$c, \$dossier, \$m, 'x@klinik.example') !== '' ? 'ok' : 'vide';");
        $this->assertSame('ok', $r);
        $mails = glob("{$this->d}/data/emails-non-envoyes/*.eml");
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('To: x@klinik.example', file_get_contents($mails[0]));
    }
    public function testCheminsDangereuxSansEffet(): void
    {
        $this->assertSame('non-abc', $this->php("require '{$this->racine}/app/lib/config.php'; televerserFichierDistant('../../../evasion.txt', 'abc'); echo is_file('{$this->d}/evasion.txt') || is_file('{$this->d}/data/evasion.txt') ? 'oui' : 'non', '-', telechargerFichierDistant('../../../evasion.txt');"));
    }
    public function testExcelSansExtensionXmlwriter(): void
    {
        // Même contenu écrit par l'extension et par le remplaçant.
        $code = str_replace(["if (!class_exists('XMLWriter', false)) {", 'class XMLWriter'], ['if (true) {', 'class RemplacantXml'], file_get_contents("{$this->racine}/app/lib/XmlWriterSecours.php"));
        file_put_contents("{$this->d}/remplacant.php", $code);
        require "{$this->d}/remplacant.php";
        $ecrire = function ($x): string {
            $x->openMemory(); $x->startDocument('1.0', 'UTF-8', 'yes'); $x->startElement('a'); $x->writeAttribute('t', "é \"&<>\n'"); $x->writeElement('b', 'x & y < z > "'); $x->writeElement('c');
            $x->startElementNs('p', 'd', 'urn:x'); $x->text('texte'); $x->endElement(); $x->writeRaw('<e/>'); $x->startElement('f'); $x->endElement(); $x->endElement(); $x->endDocument();
            return $x->outputMemory(true);
        };
        $this->assertSame($ecrire(new XMLWriter()), $ecrire(new RemplacantXml()));
    }
}
