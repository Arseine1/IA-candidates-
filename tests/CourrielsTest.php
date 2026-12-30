<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// Envoi réel d'un brouillon (sans serveur de messagerie : le message complet est rangé dans un dossier).
final class CourrielsTest extends TestCase
{
    private static string $d;
    public static function setUpBeforeClass(): void
    {
        self::$d = Outils::dossierTemporaire();
        file_put_contents(self::$d . '/.env', "IA_URL=http://127.0.0.1:1/api/chat\n");
        self::php("require '" . dirname(__DIR__) . "/cli/preparer-essai.php';");
    }
    public static function tearDownAfterClass(): void { Outils::effacer(self::$d); }

    private static function php(string $code): string
    {
        $d = self::$d;
        return Outils::php("ini_set('display_errors', '1'); define('RACINE', '$d'); define('BASE_LOCALE', '$d/data/base'); define('URL_PASSERELLE_DISTANTE', 'https://127.0.0.1:1/'); $code");
    }
    // Crée un brouillon puis tente l'envoi avec ces corrections ; renvoie « ok » ou le message d'erreur.
    private static function essayer(string $id, string $corps, string $avant = ''): string
    {
        return self::php("require '" . dirname(__DIR__) . "/app/agent/amorce.php'; \$u = ['id' => 'u1', 'nom' => 'anna'];
            \$b = ['id' => '$id', 'auteur' => 'u1', 'date' => gmdate('c'), 'etat' => 'brouillon', 'candidat' => ['id' => 'mbarga-alice', 'nom' => 'MBARGA Alice'], 'clinique' => 'Klinik', 'envoiId' => 'e1', 'destinataire' => 'chef@klinik.example', 'objet' => 'Re: Bewerbung', 'texte' => 'x', 'francais' => 'x', 'alertes' => [], 'recu' => null, 'fils' => ['<a@gmail.com>', '<r@klinik.example>']];
            if (!is_file(Courriels::dossier() . '/courriel-$id.json')) file_put_contents(Courriels::dossier() . '/courriel-$id.json', json_encode(\$b));
            $avant
            try { Courriels::envoyer('$id', $corps, \$u); echo 'ok'; } catch (ErreurDocument \$e) { echo \$e->getMessage(); }");
    }
    private static function messages(): array { return glob(self::$d . '/data/emails-non-envoyes/*.eml'); }

    public function testEnvoiUneSeuleFois(): void
    {
        $id = str_repeat('a', 24);
        $corps = "['objet' => \"Bewerbung\\r\\nBcc: pirate@example.org\", 'texte' => 'Guten Tag, anbei mein Lebenslauf.', 'pieces' => ['doc:cv'], 'destinataire' => 'chef@klinik.example']";
        $avant = count(self::messages());
        $this->assertSame('ok', self::essayer($id, $corps));
        $this->assertSame('Cet e-mail est déjà parti.', self::essayer($id, $corps));
        $this->assertCount($avant + 1, self::messages());
        $m = file_get_contents(max(self::messages()));
        $this->assertStringContainsString('To: chef@klinik.example', $m);
        $this->assertStringContainsString('In-Reply-To: <r@klinik.example>', $m);
        $this->assertStringContainsString('References: <a@gmail.com> <r@klinik.example>', $m);
        $this->assertStringContainsString('Lebenslauf.pdf', $m);
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $m);
        $this->assertSame('1 chef@klinik.example anna', self::php("require '" . dirname(__DIR__) . "/app/agent/amorce.php'; \$l = Courriels::envoyes('mbarga-alice'); echo count(\$l), ' ', \$l[0]['email'], ' ', \$l[0]['par'];"));
    }
    public function testRefus(): void
    {
        $avant = count(self::messages());
        foreach (["['objet' => 'x', 'texte' => 'Ich komme am [À COMPLÉTER : date].']" => 'À COMPLÉTER', "['objet' => '', 'texte' => 'x']" => 'obligatoires', "['objet' => 'x', 'texte' => 'x', 'pieces' => ['doc:../../secret']]" => 'plus disponible',
            "['objet' => 'x', 'texte' => 'x', 'destinataire' => 'autre@example.org']" => 'destinataire'] as $corps => $attendu) $this->assertStringContainsString($attendu, self::essayer(str_repeat('b', 24), $corps), $corps);
        $this->assertStringContainsString('interrompu', self::essayer(str_repeat('c', 24), "['objet' => 'x', 'texte' => 'x']", "file_put_contents(Courriels::dossier() . '/courriel-" . str_repeat('c', 24) . ".json', json_encode(['etat' => 'envoi'] + \$b));"));
        $this->assertCount($avant, self::messages());
    }
}
