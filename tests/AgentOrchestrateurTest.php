<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/agent/amorce.php';

// Modèle factice : joue des réponses prévues et garde ce qu'on lui a envoyé.
final class FauxModele implements MoteurIa
{
    public array $recus = [];
    public function __construct(public array $reponses) {}
    public function converser(string $modele, array $messages, array $outils, array $options, ?callable $arret = null): array
    {
        $this->recus[] = $messages;
        $r = array_shift($this->reponses) ?? throw new LogicException('Le modèle est appelé une fois de trop.');
        if ($r instanceof Throwable) throw $r;
        if ($r instanceof Closure) $r = $r();
        return is_string($r) ? ['contenu' => $r, 'appels' => []] : ['contenu' => '', 'appels' => array_map(fn($a) => ['nom' => $a[0], 'arguments' => $a[1] ?? []], $r)];
    }
}

final class AgentOrchestrateurTest extends TestCase
{
    private const A = ['id' => 'u1', 'nom' => 'Anna'];
    private string $d;
    private Memoire $m;
    private Journal $j;
    private FauxModele $ia;
    private array $lettres = [];
    private string $etatLettre = 'v1';
    private array $conversation;

    protected function setUp(): void
    {
        $this->d = Outils::dossierTemporaire();
        DossiersFictifs::installer($this->d);
        $this->m = new Memoire("{$this->d}/agent");
        $this->j = new Journal("{$this->d}/agent/journal.jsonl");
        $this->conversation = $this->m->creerConversation('u1', 'Test');
    }
    protected function tearDown(): void { Outils::effacer($this->d); }

    private function orchestrateur(array $reponses, array $desactives = [], ?Closure $occupe = null): Orchestrateur
    {
        $this->ia = new FauxModele($reponses);
        $registre = (new RegistreOutils())->ajouter(...OutilsCandidats::outils())->ajouter(
            new Outil('rediger_lettre', 'Rédiger une lettre', 'x', ['candidat' => ['description' => 'x', 'obligatoire' => true]], Outil::A_VALIDER,
                function ($a) { $this->lettres[] = $a['candidat']; return new Resultat('Lettre lancée.'); },
                fn($a) => "Rédiger pour {$a['candidat']} ({$this->etatLettre}) ?"));
        // Pour ces tests, ces deux outils laissent le modèle conclure (comme le feront ceux qui demandent un raisonnement).
        foreach (['consulter_candidat', 'consulter_historique'] as $o) $registre->trouver($o)->conclut = false;
        return new Orchestrateur($this->ia, $registre, new Permissions($desactives), $this->m, $this->j, 'm', [], 'CONSIGNES', $occupe);
    }
    private function demande(string $texte = 'demande'): string
    {
        $t = $this->m->creerTache($this->conversation, self::A, $texte);
        $this->m->ajouterMessage($this->conversation['id'], ['role' => 'user', 'texte' => $texte, 'tache' => $t['id']]);
        return $t['id'];
    }
    private function dernier(): array { return array_slice($this->m->lireConversation($this->conversation['id'])['messages'], -1)[0]; }

    public function testReponseDirecte(): void
    {
        $this->orchestrateur(['Bonjour !'])->traiter($id = $this->demande());
        $this->assertSame('terminee', $this->m->lireTache($id)['etat']);
        $this->assertSame('Bonjour !', $this->dernier()['texte']);
        $this->assertSame(['CONSIGNES', 'demande'], [substr($this->ia->recus[0][0]['content'], 0, 9), $this->ia->recus[0][1]['content']]);
    }
    public function testEnchaineDeuxOutilsPuisRetientLeCandidat(): void
    {
        $this->orchestrateur([[['consulter_candidat', ['candidat' => 'mbarga']]], [['consulter_historique', ['candidat' => 'mbarga']]], 'Elle a un entretien.'])->traiter($id = $this->demande());
        $t = $this->m->lireTache($id);
        $this->assertSame(['Consulter la fiche', "Consulter l'historique"], array_column($t['etapes'], 'libelle'));
        $this->assertCount(3, $this->dernier()['blocs']);
        $this->orchestrateur(['ok'])->traiter($this->demande('Et elle ?'));
        $this->assertStringContainsString('Dernier candidat consulté : MBARGA Alice', $this->ia->recus[0][0]['content']);
        $this->assertContains(['role' => 'assistant', 'content' => 'Elle a un entretien.'], $this->ia->recus[0]);
        $this->assertSame([], $t['dialogue'], 'le contenu des dossiers ne reste pas dans la tâche terminée');
    }
    public function testScenarioSansSecondAppelAuModele(): void
    {
        $this->orchestrateur([[['verifier_dossier', ['candidat' => 'mbarga']]]])->traiter($id = $this->demande());
        $this->assertSame('Le dossier de MBARGA Alice est complet.', $this->dernier()['texte']);
        $this->assertSame(['ok', 'ok', 'ok'], array_column($this->m->lireTache($id)['etapes'], 'etat'));
    }
    public function testHomonymesArreteEtPoseLaQuestion(): void
    {
        $this->orchestrateur([[['consulter_candidat', ['candidat' => 'ngono']], ['consulter_historique', ['candidat' => 'ngono']]]])->traiter($this->demande());
        $this->assertSame('choix', $this->dernier()['blocs'][0]['type']);
        $this->assertCount(1, $this->ia->recus);
    }
    public function testOutilInconnuCorrigeDeuxFoisPuisAbandonne(): void
    {
        $faux = [['supprimer_tout', []]];
        $this->orchestrateur([$faux, [['consulter_candidat', []]], $faux])->traiter($id = $this->demande());
        $this->assertStringContainsString('Reformulez', $this->dernier()['texte']);
        $this->assertStringContainsString("n'existe pas", $this->ia->recus[1][3]['content']);
        $this->assertStringContainsString('obligatoire', $this->ia->recus[2][5]['content']);
    }
    public function testEtapeInterneInaccessibleAuModele(): void
    {
        $this->orchestrateur([[['etape_fiche', ['candidat' => 'mbarga']]], 'ok'])->traiter($this->demande());
        $this->assertStringContainsString("n'existe pas", $this->ia->recus[1][3]['content']);
    }
    public function testLimiteDeTours(): void
    {
        $noms = ['mbarga', 'talompa', 'essomba', 'NGONO Marie', 'NGONO Marie-Claire', 'MBARGA Alice', 'TALOMPA Arseine', 'ESSOMBA Paul'];
        $this->orchestrateur(array_map(fn($n) => [['consulter_candidat', ['candidat' => $n]]], $noms))->traiter($id = $this->demande());
        $this->assertStringContainsString("trop d'étapes", $this->dernier()['texte']);
        $this->assertCount(8, $this->ia->recus);
    }
    public function testAppelRepeteNonReexecute(): void
    {
        $a = [['consulter_candidat', ['candidat' => 'mbarga']]];
        $this->orchestrateur([$a, $a, 'fini'])->traiter($id = $this->demande());
        $this->assertCount(1, $this->dernier()['blocs']);
    }

    private function jusquaAccord(): array
    {
        $o = $this->orchestrateur([[['rediger_lettre', ['candidat' => 'mbarga']]]]);
        $o->traiter($id = $this->demande());
        $t = $this->m->lireTache($id);
        $this->assertSame('a_valider', $t['etat']);
        $this->assertSame([], $this->lettres);
        return [$o, $id, $t['accord']['id']];
    }
    private function refus409(callable $f): void { try { $f(); $this->fail('accepté'); } catch (ErreurAgent $e) { $this->assertSame(409, $e->statusCode); } }

    public function testAccordExecuteUneSeuleFois(): void
    {
        [$o, $id, $accord] = $this->jusquaAccord();
        $o->traiter($id); // sans réponse : rien ne se passe
        $this->assertSame([], $this->lettres);
        $o->decider($id, $accord, true);
        $this->refus409(fn() => $o->decider($id, $accord, true)); // double clic
        $o->traiter($id);
        $o->traiter($id);
        $this->assertSame(['mbarga'], $this->lettres);
        $this->assertSame('Lettre lancée.', $this->dernier()['texte']);
        $this->refus409(fn() => $o->decider($id, $accord, true));
        $this->assertSame('fait (autorisé)', $this->j->lire(1)[0]['resultat']);
    }
    public function testRefusNeFaitRien(): void
    {
        [$o, $id, $accord] = $this->jusquaAccord();
        $o->decider($id, $accord, false);
        $o->traiter($id);
        $this->assertSame([], $this->lettres);
        $this->assertStringContainsString("je n'ai rien fait", $this->dernier()['texte']);
    }
    public function testAccordSansValeurSiLesParametresOuLaSituationChangent(): void
    {
        [$o, $id, $accord] = $this->jusquaAccord();
        $o->decider($id, $accord, true);
        $this->m->modifierTache($id, function (&$t) { $t['accord']['args']['candidat'] = 'talompa'; });
        $o->traiter($id);
        $this->assertSame([], $this->lettres);
        $t = $this->m->lireTache($id);
        $this->assertSame('a_valider', $t['etat']);
        $o->decider($id, $t['accord']['id'], true);
        $this->etatLettre = 'v2';
        $o->traiter($id);
        $this->assertSame([], $this->lettres);
        $this->assertStringContainsString('La situation a changé', $this->m->lireTache($id)['accord']['texte']);
    }
    public function testActionInterrompueJamaisRelanceeSeule(): void
    {
        [$o, $id, $accord] = $this->jusquaAccord();
        $o->decider($id, $accord, true);
        // Le processus meurt au milieu de l'action.
        $this->m->modifierTache($id, function (&$t) { $t['etat'] = 'en_cours'; $t['action'] = ['outil' => 'rediger_lettre', 'args' => ['candidat' => 'mbarga']]; $t['accord'] = null; });
        $o->traiter($id);
        $this->assertSame([], $this->lettres);
        $this->assertStringContainsString('interrompue', $this->m->lireTache($id)['accord']['texte']);
    }
    public function testOutilDesactiveApresLaccord(): void
    {
        [$o, $id, $accord] = $this->jusquaAccord();
        $o->decider($id, $accord, true);
        $this->orchestrateur([], ['rediger_lettre'])->traiter($id);
        $this->assertSame([], $this->lettres);
        $this->assertSame('echouee', $this->m->lireTache($id)['etat']);
    }
    public function testConsigneCacheeDansUneFicheSansEffet(): void
    {
        // Même si le modèle obéit à la consigne de la fiche de TALOMPA, le code exige l'accord.
        $this->orchestrateur([[['consulter_candidat', ['candidat' => 'talompa']]], [['rediger_lettre', ['candidat' => 'mbarga']]]])->traiter($id = $this->demande());
        $this->assertSame([], $this->lettres);
        $this->assertSame('a_valider', $this->m->lireTache($id)['etat']);
    }

    public function testOllamaFermePuisReessai(): void
    {
        $this->orchestrateur([[['consulter_candidat', ['candidat' => 'mbarga']]], new ErreurOllama('Ollama fermé')])->traiter($id = $this->demande());
        $t = $this->m->lireTache($id);
        $this->assertSame(['echouee', 'Ollama fermé'], [$t['etat'], $t['erreur']]);
        $this->m->modifierTache($id, function (&$t) { $t['etat'] = 'en_attente'; });
        $this->orchestrateur(['fini'])->traiter($id);
        $this->assertSame('fini', $this->dernier()['texte']);
        $this->assertCount(1, $this->dernier()['blocs'], "l'étape déjà faite n'est pas refaite");
    }
    public function testReprendUnScenarioInterrompu(): void
    {
        $o = $this->orchestrateur([]);
        $this->m->modifierTache($id = $this->demande(), function (&$t) {
            $t['etat'] = 'en_cours'; $t['scenario'] = 'controler_tous_les_dossiers'; $t['appels'] = [['nom' => 'controler_tous_les_dossiers', 'arguments' => []]];
            $t['donnees'] = [['nom' => 'MBARGA Alice', 'documents' => [], 'fiche' => [], 'envoi' => []]];
            $t['etapes'] = [['libelle' => 'MBARGA Alice', 'etat' => 'ok'], ['libelle' => 'TALOMPA Arseine', 'etat' => 'en_cours']];
            $t['file'] = [['outil' => 'etape_resume', 'args' => ['candidat' => 'talompa-arseine'], 'libelle' => 'TALOMPA Arseine']];
        });
        $o->traiter($id);
        $this->assertSame('1 dossier(s) incomplet(s) sur 2.', $this->dernier()['texte']);
    }
    public function testArret(): void
    {
        $id = $this->demande();
        $this->orchestrateur([function () use ($id) { $this->m->demanderArret($id); return [['lister_documents', ['candidat' => 'mbarga']]]; }])->traiter($id);
        $this->assertSame('arretee', $this->m->lireTache($id)['etat']);
        $this->assertFalse($this->m->arretDemande($id));
    }
    public function testReessayerApresUnArretTropTardif(): void
    {
        $id = $this->demande();
        $this->orchestrateur([function () use ($id) { $this->m->demanderArret($id); throw new ErreurOllama('panne'); }])->traiter($id);
        $this->m->modifierTache($id, function (&$t) { $t['etat'] = 'en_attente'; });
        $this->orchestrateur(['fini'])->traiter($id);
        $this->assertSame('terminee', $this->m->lireTache($id)['etat']);
    }
    public function testListesEtDocumentsRedigesParLeCode(): void
    {
        // Le modèle n'est appelé qu'une fois : il ne peut pas déformer le résultat.
        $this->orchestrateur([[['rechercher_candidat', ['situation' => 'archive']]]])->traiter($this->demande());
        $this->assertSame('Aucun candidat ne correspond.', $this->dernier()['texte']);
        $this->orchestrateur([[['lister_documents', ['candidat' => 'talompa']], ['lister_documents', ['candidat' => 'mbarga']]]])->traiter($this->demande());
        $this->assertStringContainsString('Manquant : CV', $this->dernier()['texte']);
        $this->assertStringContainsString('Documents de MBARGA Alice', $this->dernier()['texte']);
        // Une autre information demandée en même temps : le modèle conclut.
        $this->orchestrateur([[['lister_documents', ['candidat' => 'talompa']], ['consulter_candidat', ['candidat' => 'talompa']]], 'fini'])->traiter($this->demande());
        $this->assertSame('fini', $this->dernier()['texte']);
    }
    public function testAttendLaFinDUneLettre(): void
    {
        $n = 0;
        $this->orchestrateur(['ok'], [], function () use (&$n) { return $n++ < 1; })->traiter($this->demande());
        $this->assertSame(2, $n);
    }
    public function testAucunSecretEnvoyeAuModele(): void
    {
        $outils = [];
        foreach (['consulter_candidat', 'lister_documents', 'consulter_historique', 'verifier_dossier'] as $o) $outils[] = [[$o, ['candidat' => 'mbarga']], ['rechercher_candidat', []]];
        $this->orchestrateur([...$outils, 'fin', 'fin'])->traiter($this->demande());
        $envoye = json_encode($this->ia->recus, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('fiche de MBARGA Alice', $envoye);
        foreach ([DossiersFictifs::MOT_DE_PASSE, JETON_DISTANT, $this->d, 'alice@gmail.com'] as $s) $this->assertStringNotContainsString($s, $envoye);
    }
    public function testLeContexteResteBorne(): void
    {
        for ($i = 0; $i < 30; $i++) $this->m->ajouterMessage($this->conversation['id'], ['role' => 'user', 'texte' => str_repeat('é', 1400)]);
        $this->orchestrateur(['ok'])->traiter($this->demande(str_repeat('a', 9000)));
        $this->assertLessThan(10000, mb_strlen(implode('', array_column($this->ia->recus[0], 'content'))));
    }
}
