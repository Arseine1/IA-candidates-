<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/outils/AppliComplete.php';

// Parcours complet par les vraies adresses, avec un Strato, un Google et un Ollama simulés.
final class EnregistrementTest extends TestCase
{
    private static string $d;
    private static AppliComplete $a;
    private static string $modele;

    public static function setUpBeforeClass(): void
    {
        self::$a = new AppliComplete(self::$d = Outils::dossierTemporaire());
        self::$a->connecter('admin', 'anna', 'paul');
        $z = fn($p) => $p + ['page' => 1, 'x' => .3, 'y' => .2, 'l' => .4, 'h' => .03, 'nom' => 'Z', 'type' => 'texte', 'confirme' => true, 'obligatoire' => true];
        $envoi = self::$a->envoyerPdf('anna', file_get_contents(__DIR__ . '/documents/fond-simple.pdf'));
        [$s, $r] = self::$a->appel('anna', 'POST', '/documents/modeles', ['nom' => 'Visum Antrag', 'categorie' => 'visa', 'envoi' => $envoi,
            'zones' => [$z(['source' => 'nomComplet']), $z(['source' => 'question', 'question' => 'Ville du consulat ?', 'y' => .4]), $z(['type' => 'signature', 'y' => .6, 'h' => .1])]]);
        self::assertSame(201, $s, json_encode($r));
        self::$modele = $r['modele']['id'];
    }
    public static function tearDownAfterClass(): void { Outils::arreterServeurs(); Outils::effacer(self::$d); }
    protected function setUp(): void { self::$a->panne(); }

    private static function image(): string
    {
        $i = imagecreatetruecolor(300, 100);
        imagefill($i, 0, 0, imagecolorallocate($i, 0, 0, 90));
        ob_start();
        imagejpeg($i);
        return (string)ob_get_clean();
    }
    private function brouillon(string $qui = 'anna', string $candidat = 'mbarga-alice'): array
    {
        [$s, $r] = self::$a->appel($qui, 'POST', '/documents/preparer', ['candidat' => $candidat, 'modele' => self::$modele, 'reponses' => ['question:z1' => 'Yaoundé-secret']]);
        $this->assertSame(201, $s, json_encode($r));
        $this->assertArrayHasKey('brouillon', $r, json_encode($r));
        return $r['brouillon'];
    }
    private function enregistrer(array $b, string $qui = 'anna'): array { return self::$a->appel($qui, 'POST', "/documents/brouillons/{$b['id']}/enregistrer", ['empreinte' => $b['empreinte']]); }
    private function fichiersDrive(): array { return array_values(array_filter(self::$a->drive()['fichiers'], fn($f) => isset($f['md5Checksum']))); }

    public function testA_SansSignatureRienNEstPrepare(): void
    {
        [, $r] = self::$a->appel('anna', 'POST', '/documents/preparer', ['candidat' => 'mbarga-alice', 'modele' => self::$modele]);
        $this->assertSame(['question:z1', 'signature'], array_column($r['manques'], 'cle'));
        [$s] = self::$a->octets('anna', 'POST', '/candidats/mbarga-alice/signature', self::image());
        $this->assertSame(400, $s, 'accord non coché');
        [$s, $r] = self::$a->octets('anna', 'POST', '/candidats/mbarga-alice/signature', self::image(), ['X-Accord: 1']);
        $this->assertSame(201, $s);
        $this->assertSame('anna', json_decode($r, true)['accord']['par']);
    }
    public function testB_EnregistreExactementLeFichierMontre(): void
    {
        $b = $this->brouillon();
        [, $apercu] = self::$a->octets('anna', 'GET', "/documents/brouillons/{$b['id']}/pdf");
        $this->assertSame($b['empreinte'], hash('sha256', $apercu));
        $this->assertSame(404, self::$a->appel('paul', 'GET', "/documents/brouillons/{$b['id']}/pdf")[0], 'brouillon d\'un autre compte');
        $this->assertSame(409, self::$a->appel('anna', 'POST', "/documents/brouillons/{$b['id']}/enregistrer", ['empreinte' => str_repeat('0', 64)])[0]);
        [$s, $r] = $this->enregistrer($b);
        $this->assertSame(201, $s, json_encode($r));
        $this->assertSame('candidats/MBARGA Alice/demande de visa/Visum Antrag ' . date('Y-m-d') . '.pdf', $r['document']['chemin']);
        $this->assertSame('non_connecte', $r['document']['drive']['etat']);
        $this->assertSame($apercu, self::$a->octets('anna', 'GET', "/documents/remplis/{$b['id']}/pdf")[1]);
        $this->assertSame($apercu, file_get_contents(self::$d . '/data/documents_visa/MBARGA Alice/Visum Antrag ' . date('Y-m-d') . '.pdf'));
        // Second clic : même document, rien de plus.
        $this->assertSame($r['document']['chemin'], $this->enregistrer($b)[1]['document']['chemin']);
        $this->assertCount(1, self::$a->appel('anna', 'GET', '/candidats/mbarga-alice/formulaires')[1]['documents']);
        // Un deuxième document le même jour n'écrase pas le premier.
        $this->assertStringEndsWith(' (2).pdf', $this->enregistrer($this->brouillon())[1]['document']['chemin']);
    }
    public function testC_FichierModifieApresLApercu(): void
    {
        $b = $this->brouillon();
        file_put_contents(self::$d . "/data/brouillons/{$b['id']}.pdf", ' ', FILE_APPEND);
        [$s, $r] = $this->enregistrer($b);
        $this->assertSame(409, $s);
        $this->assertStringContainsString("modifié depuis l'aperçu", $r['erreur']);
    }
    public function testD_CoupureDeStratoPuisReprise(): void
    {
        $avant = count(self::$a->appel('anna', 'GET', '/candidats/mbarga-alice/formulaires')[1]['documents']);
        $b = $this->brouillon();
        self::$a->panne('/fichiers/televerser');
        $this->assertSame(502, $this->enregistrer($b)[0]);
        self::$a->panne();
        [$s, $r] = $this->enregistrer($b);
        $this->assertSame(201, $s);
        $this->assertStringEndsWith(' (3).pdf', $r['document']['chemin']);
        $this->assertCount($avant + 1, self::$a->appel('anna', 'GET', '/candidats/mbarga-alice/formulaires')[1]['documents']);
    }
    public function testE_ConnexionGoogle(): void
    {
        $this->assertSame(403, self::$a->appel('anna', 'GET', '/drive')[0]);
        $this->assertSame(400, self::$a->appel('admin', 'PUT', '/drive', ['client' => 'x', 'secret' => 'y'])[0]);
        $this->assertSame(200, self::$a->appel('admin', 'PUT', '/drive', ['client' => '123-abc.apps.googleusercontent.com', 'secret' => 'GOCSPX-secret-google'])[0]);
        [, $r] = self::$a->appel('admin', 'POST', '/drive/connexion');
        parse_str(parse_url($r['adresse'], PHP_URL_QUERY), $q);
        $this->assertSame('https://www.googleapis.com/auth/drive.file', $q['scope']);
        $this->assertStringNotContainsString('secret-google', $r['adresse']);
        [, $page] = self::$a->octets('admin', 'GET', '/drive/retour?state=faux&code=x');
        $this->assertStringContainsString('expiré', $page);
        parse_str(parse_url(self::$a->appel('admin', 'POST', '/drive/connexion')[1]['adresse'], PHP_URL_QUERY), $q);
        [, $page] = self::$a->octets('admin', 'GET', "/drive/retour?state={$q['state']}&code=4/abc");
        $this->assertStringContainsString('est connecté', $page);
        $envoye = self::$a->drive()['jetons'][0];
        $this->assertSame($q['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $envoye['code_verifier'], true)), '+/', '-_'), '='));
        [, $etat] = self::$a->appel('admin', 'GET', '/drive');
        $this->assertTrue($etat['connecte']);
        $this->assertSame('agence@example.org', $etat['compte']);
        foreach (['secret-google', 'renouvellement-secret', 'acces-1'] as $s) $this->assertStringNotContainsString($s, json_encode($etat));
        // Les documents faits avant la connexion peuvent être copiés.
        $this->assertSame(3, self::$a->appel('admin', 'POST', '/drive/copier')[1]['copies']);
        $this->assertCount(3, $this->fichiersDrive());
    }
    public function testF_CopieDansLeDossierDuCandidat(): void
    {
        [, $r] = $this->enregistrer($this->brouillon());
        $this->assertSame('ok', $r['document']['drive']['etat']);
        $l = self::$a->drive()['fichiers'];
        $par = array_column($l, null, 'id');
        $f = $par[$r['document']['drive']['id']];
        $categorie = $par[$f['parents'][0]];
        $candidat = $par[$categorie['parents'][0]];
        $this->assertSame(['demande de visa', 'MBARGA Alice', 'Candidatures IA'], [$categorie['name'], $candidat['name'], $par[$candidat['parents'][0]]['name']]);
        $this->assertCount(3, array_filter($l, fn($x) => !isset($x['md5Checksum'])), 'dossiers créés une seule fois');
    }
    public function testG_ReponseDeDrivePerdue(): void
    {
        $avant = count($this->fichiersDrive());
        self::$a->drive(['reponsePerdue' => true]);
        [$s, $r] = $this->enregistrer($this->brouillon());
        $this->assertSame([201, 'attente'], [$s, $r['document']['drive']['etat']], 'le document reste enregistré');
        self::$a->php('Enregistrement::reprendreCopies();'); // trop tôt : pas d'insistance
        $this->assertSame('attente', $this->etatDrive($r['document']['id']));
        $this->assertSame(1, self::$a->appel('admin', 'POST', '/drive/copier')[1]['copies']);
        $this->assertCount($avant + 1, $this->fichiersDrive(), 'aucun doublon');
    }
    private function etatDrive(string $id): string { return array_column(self::$a->appel('anna', 'GET', '/candidats/mbarga-alice/formulaires')[1]['documents'], null, 'id')[$id]['drive']['etat']; }

    public function testH_JetonExpire(): void
    {
        self::$a->drive(['jeton' => 'acces-2']); // l'ancien jeton ne vaut plus rien : renouvelé tout seul
        $this->assertSame('ok', $this->enregistrer($this->brouillon())[1]['document']['drive']['etat']);
        self::$a->drive(['jeton' => 'acces-3', 'valide' => false]); // accès retiré par l'utilisateur
        [$s, $r] = $this->enregistrer($this->brouillon());
        $this->assertSame([201, 'attente'], [$s, $r['document']['drive']['etat']]);
        $this->assertStringContainsString('reconnecter', self::$a->appel('admin', 'GET', '/drive')[1]['erreur']);
        self::$a->drive(['valide' => true]);
        $this->assertSame(1, self::$a->appel('admin', 'POST', '/drive/copier')[1]['copies']);
    }
    public function testI_BrouillonsPurges(): void
    {
        $b = $this->brouillon();
        $f = self::$d . "/data/brouillons/{$b['id']}.pdf";
        self::$a->php('Brouillons::purger();');
        $this->assertFileExists($f);
        touch($f, time() - 8 * 86400);
        self::$a->php('Brouillons::purger();');
        $this->assertFileDoesNotExist($f);
        $this->assertSame(200, self::$a->appel('anna', 'DELETE', "/documents/brouillons/{$b['id']}")[0]);
    }
    public function testJ_InformationsAjoutees(): void
    {
        [$s, $r] = self::$a->appel('anna', 'POST', '/documents/champs', ['libelle' => 'Lieu de naissance']);
        $this->assertSame(201, $s);
        $this->assertSame(409, self::$a->appel('anna', 'POST', '/documents/champs', ['libelle' => 'lieu de NAISSANCE'])[0]);
        self::$a->appel('anna', 'PUT', '/candidats/mbarga-alice/infos-perso', ['valeurs' => [$r['champ']['id'] => 'Douala', 'inconnu' => 'x']]);
        // L'écran « Modifier » réécrit la fiche en entier : l'information ajoutée doit survivre.
        self::$a->appel('anna', 'PUT', '/candidats/mbarga-alice', ['nom' => 'MBARGA', 'prenom' => 'Alice', 'nationalite' => 'Camerounaise']);
        $this->assertSame([$r['champ']['id'] => 'Douala'], self::$a->appel('anna', 'GET', '/candidats/mbarga-alice/formulaires')[1]['perso']);
    }

    // ---------- Assistant ----------
    private function demander(string $texte): array
    {
        $c = self::$a->appel('anna', 'POST', '/agent/messages', ['texte' => $texte])[1]['conversation'];
        return [$c, self::$a->attendre('anna', $c, ['a_valider', 'terminee', 'echouee'])];
    }
    public function testK_AssistantDemandePuisRemplitPuisEnregistre(): void
    {
        [$c, $e] = $this->demander('Remplis « Visum Antrag » pour MBARGA');
        $bloc = end($e['messages'])['blocs'][0];
        $this->assertSame(['saisie', ['question:z1']], [$bloc['type'], array_column($bloc['champs'], 'cle')]);
        $envoi = ['conversation' => $c, 'candidat' => $bloc['candidat'], 'modele' => $bloc['modele']];
        $this->assertArrayHasKey('manques', self::$a->appel('anna', 'POST', '/agent/documents', $envoi)[1]);
        $this->assertSame(404, self::$a->appel('paul', 'POST', '/agent/documents', $envoi + ['reponses' => ['question:z1' => 'x']])[0]);
        self::$a->appel('anna', 'POST', '/agent/documents', $envoi + ['reponses' => ['question:z1' => 'Yaoundé-secret']]);
        $t = self::$a->attendre('anna', $c, ['a_valider'])['tache'];
        $this->assertStringContainsString('Google Drive ?', $t['accord']['texte']);
        $premier = $t['blocs'][0]['brouillon'];
        // Corriger : l'accord demandé est remplacé, l'ancien brouillon effacé.
        [$s] = self::$a->appel('anna', 'POST', '/agent/documents', $envoi + ['tache' => $t['id'], 'accord' => $t['accord']['id'], 'reponses' => ['question:z1' => 'Douala-secret']]);
        $this->assertSame(201, $s);
        for ($i = 0; $i < 50; $i++) { $t = self::$a->attendre('anna', $c, ['a_valider'])['tache']; if ($t['blocs'][0]['brouillon'] !== $premier) break; usleep(100000); }
        $this->assertFileDoesNotExist(self::$d . "/data/brouillons/$premier.pdf");
        $this->assertCount(1, $t['blocs']);
        $avant = count($this->fichiersDrive());
        self::$a->appel('anna', 'POST', "/agent/taches/{$t['id']}/accord", ['accord' => $t['accord']['id'], 'decision' => 'autoriser']);
        $e = self::$a->attendre('anna', $c, ['terminee', 'echouee']);
        $fin = end($e['messages']);
        $this->assertStringContainsString('est enregistré dans le dossier de MBARGA Alice et dans Google Drive.', $fin['texte'], json_encode($e['tache']));
        $this->assertCount($avant + 1, $this->fichiersDrive());
        $this->assertCount(2, end($fin['blocs'])['liens']);
        // Ni les réponses, ni la signature, ni les jetons n'ont atteint le modèle.
        $journal = file_get_contents(self::$a->journalOllama);
        foreach (['secret', 'Camerounaise', 'acces-', 'iVBOR'] as $x) $this->assertStringNotContainsString($x, $journal);
    }
    public function testL_RefusEtAmbiguite(): void
    {
        self::$a->octets('anna', 'POST', '/candidats/ngono-marie/signature', self::image(), ['X-Accord: 1']);
        [, $e] = $this->demander('Remplis « Visum » pour ngono');
        $this->assertSame(['Remplis « visum » pour NGONO Marie', 'Remplis « visum » pour NGONO Marie-Claire'], end($e['messages'])['blocs'][0]['options']);
        [, $e] = $this->demander('Remplis « Passeport » pour MBARGA');
        $this->assertSame(['Remplis « Visum Antrag » pour MBARGA Alice'], end($e['messages'])['blocs'][0]['options']);
        [$c, $e] = $this->demander('Remplis « Visum » pour ngono marie');
        $b = end($e['messages'])['blocs'][0];
        self::$a->appel('anna', 'POST', '/agent/documents', ['conversation' => $c, 'candidat' => 'ngono-marie', 'modele' => $b['modele'], 'reponses' => ['question:z1' => 'x']]);
        $t = self::$a->attendre('anna', $c, ['a_valider'])['tache'];
        self::$a->appel('anna', 'POST', "/agent/taches/{$t['id']}/accord", ['accord' => $t['accord']['id'], 'decision' => 'refuser']);
        $e = self::$a->attendre('anna', $c, ['terminee']);
        $this->assertSame("D'accord, je n'ai rien fait.", end($e['messages'])['texte']);
        $this->assertFileDoesNotExist(self::$d . "/data/brouillons/{$t['blocs'][0]['brouillon']}.pdf");
        $this->assertSame([], self::$a->appel('anna', 'GET', '/candidats/ngono-marie/formulaires')[1]['documents']);
    }
    public function testM_FichierModifiePendantLAccord(): void
    {
        [$c, $e] = $this->demander('Remplis « Visum Antrag » pour MBARGA');
        $b = end($e['messages'])['blocs'][0];
        self::$a->appel('anna', 'POST', '/agent/documents', ['conversation' => $c, 'candidat' => $b['candidat'], 'modele' => $b['modele'], 'reponses' => ['question:z1' => 'x']]);
        $t = self::$a->attendre('anna', $c, ['a_valider'])['tache'];
        file_put_contents(self::$d . "/data/brouillons/{$t['blocs'][0]['brouillon']}.pdf", ' ', FILE_APPEND);
        self::$a->appel('anna', 'POST', "/agent/taches/{$t['id']}/accord", ['accord' => $t['accord']['id'], 'decision' => 'autoriser']);
        $e = self::$a->attendre('anna', $c, ['terminee', 'echouee']);
        $this->assertStringContainsString("modifié depuis l'aperçu", end($e['messages'])['texte']);
    }
    public function testN_ModeleArchiveEtSynchronisation(): void
    {
        self::$a->appel('anna', 'POST', '/documents/modeles/' . self::$modele . '/archive', ['archive' => true]);
        $this->assertSame(409, self::$a->appel('anna', 'POST', '/documents/preparer', ['candidat' => 'mbarga-alice', 'modele' => self::$modele])[0]);
        self::$a->appel('anna', 'POST', '/documents/modeles/' . self::$modele . '/archive', ['archive' => false]);
        // La synchronisation accepte les nouveaux dossiers dans les deux sens.
        $sortie = self::$a->php("require_once '" . dirname(__DIR__) . "/app/services/Espace.php'; rename(\$GLOBALS['config']['dossierData'] . '/documents_visa', \$GLOBALS['config']['dossierData'] . '/ancien'); echo json_encode(synchroniserEspace());");
        $this->assertStringContainsString('"erreurs":0', $sortie, $sortie);
        $this->assertFileExists(self::$d . '/data/documents_visa/MBARGA Alice/Visum Antrag ' . date('Y-m-d') . '.pdf');
    }
    public function testO_SuppressionDuCandidatEffaceSaSignature(): void
    {
        self::$a->appel('anna', 'DELETE', '/candidats/mbarga-alice');
        $this->assertStringContainsString('false', self::$a->php("var_export(Signatures::utilisable('mbarga-alice'));"));
    }
}
