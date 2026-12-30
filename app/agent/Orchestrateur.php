<?php
// Déroule une tâche étape par étape. L'état est enregistré avant et après chaque étape : un arrêt brutal
// ne fait perdre que l'étape en cours, et une action modifiante n'est jamais relancée sans l'utilisateur.
declare(strict_types=1);

require_once __DIR__ . '/ClientOllama.php';
require_once __DIR__ . '/Memoire.php';
require_once __DIR__ . '/Journal.php';
require_once __DIR__ . '/RegistreOutils.php';
require_once __DIR__ . '/Permissions.php';

final class Orchestrateur
{
    public const TOURS_MAX = 8;
    public const CORRECTIONS_MAX = 2;
    // Le contexte fait 8192 jetons, partagés entre consignes, outils, échanges et réponse (3 caractères par jeton au pire).
    private const CARACTERES_HISTORIQUE = 5000;
    private const CARACTERES_DIALOGUE = 12000;
    private const CARACTERES_RESULTAT = 3000;

    /** @param ?Closure $occupe renvoie true tant qu'une lettre est en cours de rédaction */
    public function __construct(
        private MoteurIa $ia, private RegistreOutils $outils, private Permissions $permissions, private Memoire $memoire, private Journal $journal,
        private string $modele, private array $options, private string $consignes, private ?Closure $occupe = null,
    ) {}

    public function traiter(string $id): void
    {
        $t = $this->memoire->modifierTache($id, function (&$t) {
            if (in_array($t['etat'], ['en_attente', 'en_cours'], true)) { $t['etat'] = 'en_cours'; $t['erreur'] = null; }
        });
        if ($t['etat'] !== 'en_cours') return;
        Contexte::$demande = $t['demande'];
        Contexte::$auteur = $t['utilisateur'];
        Contexte::$arret = fn() => $this->memoire->arretDemande($id);
        try {
            while ($t !== null) {
                if ($this->memoire->arretDemande($id)) throw new ArretDemande();
                $t = $this->avancer($t);
            }
        } catch (ArretDemande) {
            $this->clore($id, 'arretee', 'Arrêté à votre demande.');
        } catch (Throwable $e) {
            $message = $e instanceof ErreurOllama || $e instanceof ErreurAgent || $e instanceof RuntimeException && get_class($e) !== 'PDOException'
                ? $e->getMessage() : "Une erreur imprévue s'est produite.";
            error_log("Assistant, tâche $id : $e");
            $this->memoire->modifierTache($id, function (&$t) use ($message) { $t['etat'] = 'echouee'; $t['info'] = ''; $t['erreur'] = $message; $t['fin'] = Memoire::maintenant(); });
            $this->memoire->effacerArret($id); // sinon « Réessayer » s'arrêterait aussitôt
        }
    }

    // Réponse de l'utilisateur à une demande d'accord. Vaut une seule fois : un second clic est refusé.
    public function decider(string $id, string $accordId, bool $oui): void
    {
        $this->memoire->modifierTache($id, function (&$t) use ($accordId, $oui) {
            if ($t['etat'] !== 'a_valider' || ($t['accord']['id'] ?? null) !== $accordId || $t['accord']['etat'] !== 'demande') {
                throw new ErreurAgent('Cette demande a déjà reçu une réponse.', 409);
            }
            $t['accord']['etat'] = $oui ? 'accorde' : 'refuse';
            $t['etat'] = 'en_attente';
        });
    }

    // L'utilisateur corrige ce qu'on lui propose : l'accord en attente est remplacé par un nouvel appel.
    public function remplacer(string $id, string $accordId, array $appel): void
    {
        $this->memoire->modifierTache($id, function (&$t) use ($accordId, $appel) {
            if ($t['etat'] !== 'a_valider' || ($t['accord']['id'] ?? null) !== $accordId || $t['accord']['etat'] !== 'demande') throw new ErreurAgent('Cette demande a déjà reçu une réponse.', 409);
            $t['accord'] = null;
            $t['blocs'] = [];
            $t['appels'][0] = $appel;
            $t['direct'] = true;
            $t['etat'] = 'en_attente';
        });
    }

    // Une étape. Renvoie la tâche à jour, ou null quand il n'y a plus rien à faire maintenant.
    private function avancer(array $t): ?array
    {
        if ($t['action']) return $this->redemander($t);
        if ($t['accord']) return $this->appliquerAccord($t);
        if ($t['file']) return $this->etape($t);
        if ($t['scenario']) return $this->conclureScenario($t);
        if ($t['appels'] ?? []) return $this->appel($t);
        return $this->reflechir($t);
    }

    // ---------- Modèle ----------
    private function reflechir(array $t): ?array
    {
        if ($t['tours'] >= self::TOURS_MAX) {
            $faites = array_column(array_filter($t['etapes'], fn($e) => $e['etat'] === 'ok'), 'libelle');
            return $this->clore($t['id'], 'terminee', "Je m'arrête ici : cette demande compte trop d'étapes. Fait : " . (implode(', ', $faites) ?: 'rien') . '. Précisez ce qui manque et je continue.');
        }
        $debut = time();
        while ($this->occupe && ($this->occupe)() && time() - $debut < 1800) {
            if ($this->memoire->arretDemande($t['id'])) throw new ArretDemande();
            $this->info($t['id'], 'Une lettre est en cours de rédaction : votre demande passera juste après.');
            sleep(2);
        }
        $this->info($t['id'], $t['etapes'] ? 'Rédaction de la réponse…' : 'Lecture de votre demande…');
        $r = $this->ia->converser($this->modele, $this->messages($t), $this->outils->pourOllama($this->permissions->desactives()), $this->options, fn() => $this->memoire->arretDemande($t['id']));
        if (!$r['appels'] && $r['contenu'] !== '') return $this->clore($t['id'], 'terminee', $r['contenu']);
        if (!$r['appels']) return $t['blocs'] ?? [] ? $this->clore($t['id'], 'terminee', "Voici ce que j'ai trouvé.") : $this->corriger($t, null, 'Réponse vide : réponds à la demande ou appelle un outil.');
        return $this->memoire->modifierTache($t['id'], function (&$t) use ($r) {
            $t['tours']++;
            $t['appels'] = array_slice($r['appels'], 0, 5);
            $t['dialogue'][] = ['role' => 'assistant', 'content' => $r['contenu'],
                'tool_calls' => array_map(fn($a) => ['function' => ['name' => $a['nom'], 'arguments' => $a['arguments'] ?: new stdClass()]], $t['appels'])];
        });
    }

    private function messages(array $t): array
    {
        $c = $this->memoire->lireConversation($t['conversation']);
        $systeme = $this->consignes . "\n\nDate du jour : " . date('d/m/Y') . '.';
        if ($c['candidat']) $systeme .= " Dernier candidat consulté : {$c['candidat']['nom']} (« il », « elle », « son dossier » le désignent, sauf si un autre nom est donné).";
        // Échanges précédents, du plus récent au plus ancien, tant qu'il reste de la place.
        $historique = [];
        $place = self::CARACTERES_HISTORIQUE;
        foreach (array_reverse($c['messages']) as $m) {
            if (($m['tache'] ?? null) === $t['id']) continue;
            $texte = mb_substr($m['texte'], 0, 1500);
            if (($place -= mb_strlen($texte)) < 0) break;
            array_unshift($historique, ['role' => $m['role'], 'content' => $texte]);
        }
        $dialogue = $t['dialogue'];
        $taille = fn() => array_sum(array_map(fn($m) => mb_strlen($m['content']), $dialogue));
        foreach ($dialogue as $i => $m) {
            if ($taille() <= self::CARACTERES_DIALOGUE) break;
            if ($m['role'] === 'tool') $dialogue[$i]['content'] = '(résultat déjà affiché à l\'utilisateur)';
        }
        foreach ($dialogue as &$m) foreach ($m['tool_calls'] ?? [] as $i => $a) if (!$a['function']['arguments']) $m['tool_calls'][$i]['function']['arguments'] = new stdClass(); // [] deviendrait une liste en JSON
        unset($m);
        return [['role' => 'system', 'content' => $systeme], ...$historique, ['role' => 'user', 'content' => mb_substr($t['demande'], 0, 4000)], ...$dialogue];
    }

    private function corriger(array $t, ?string $outil, string $probleme): ?array
    {
        if ($t['corrections'] >= self::CORRECTIONS_MAX) return $this->clore($t['id'], 'terminee', "Je n'ai pas réussi à traiter cette demande. Reformulez-la, par exemple : « Que manque-t-il au dossier de DUPONT Marie ? »");
        return $this->memoire->modifierTache($t['id'], function (&$t) use ($outil, $probleme) {
            $t['corrections']++;
            if ($outil !== null) array_shift($t['appels']);
            $t['dialogue'][] = $outil === null ? ['role' => 'user', 'content' => $probleme] : ['role' => 'tool', 'tool_name' => $outil, 'content' => "Erreur : $probleme"];
        });
    }

    // ---------- Outils ----------
    private function appel(array $t): ?array
    {
        ['nom' => $nom, 'arguments' => $args] = $t['appels'][0];
        $o = $this->outils->trouver($nom);
        if (!$o || $o instanceof Outil && $o->interne && empty($t['direct'])) return $this->corriger($t, $nom, "l'outil « $nom » n'existe pas. Si aucun outil ne convient, réponds par une phrase.");
        try { $args = RegistreOutils::valider($o, $args); } catch (ErreurParametres $e) { return $this->corriger($t, $nom, $e->getMessage()); }
        $decision = $this->permissions->decision($o);
        if ($decision === Outil::INTERDIT) return $this->corriger($t, $nom, "l'outil « $nom » est désactivé par l'administrateur.");
        $signature = json_encode([$nom, $args]);
        if (in_array($signature, $t['faits'] ?? [], true)) return $this->corriger($t, $nom, 'déjà fait, le résultat est plus haut. Réponds maintenant.');
        if ($o instanceof Scenario) {
            $this->info($t['id'], $o->libelle . '…');
            $etapes = ($o->etapes)($args);
            if ($etapes instanceof Resultat) return $this->recevoir($t, $o, $etapes, 0, $signature);
            return $this->memoire->modifierTache($t['id'], function (&$t) use ($o, $etapes, $signature) {
                $t['scenario'] = $o->nom;
                $t['donnees'] = [];
                $t['file'] = $etapes;
                $t['faits'][] = $signature;
                foreach ($etapes as $e) $t['etapes'][] = ['libelle' => $e['libelle'], 'etat' => 'attente'];
            });
        }
        if ($decision === Outil::A_VALIDER) return $this->demanderAccord($t, $o, $args);
        $this->info($t['id'], $o->libelle . '…');
        $debut = microtime(true);
        return $this->recevoir($t, $o, ($o->executer)($args), (int)((microtime(true) - $debut) * 1000), $signature);
    }

    private function recevoir(array $t, Outil|Scenario $o, Resultat $r, int $ms, string $signature): ?array
    {
        $this->journal->noter($this->auteur($t), $o->nom, $o->libelle, $r->question ? 'précision demandée' : 'ok', $r->candidat['nom'] ?? null, $ms);
        $t = $this->memoire->modifierTache($t['id'], function (&$t) use ($o, $r, $signature) {
            if (!$r->suite) array_shift($t['appels']); // sinon retiré avec la suite, une fois la réponse connue
            $t['faits'][] = $signature;
            $t['etapes'][] = ['libelle' => $o->libelle, 'etat' => 'ok'];
            $t['blocs'] = array_merge($t['blocs'] ?? [], $r->blocs);
            if ($r->candidat) $t['candidat'] = $r->candidat;
            $t['dialogue'][] = ['role' => 'tool', 'tool_name' => $o->nom, 'content' => mb_substr($r->texte, 0, self::CARACTERES_RESULTAT)];
        });
        if ($r->question) return $this->clore($t['id'], 'terminee', $r->texte);
        if ($r->suite) return $this->demanderAccord($t, $this->outils->trouver($r->suite['outil']), $r->suite['args']);
        // Tous les outils de ce tour écrivent eux-mêmes leur conclusion : inutile de la faire reformuler.
        $textes = [];
        foreach (array_reverse($t['dialogue']) as $m) {
            if ($m['role'] !== 'tool') break;
            $outil = $this->outils->trouver($m['tool_name']);
            if (!$outil instanceof Outil || !$outil->conclut || str_starts_with($m['content'], 'Erreur : ')) return $t;
            array_unshift($textes, $m['content']);
        }
        return $t['appels'] ? $t : $this->clore($t['id'], 'terminee', implode("\n", $textes));
    }

    // ---------- Scénarios ----------
    private function etape(array $t): array
    {
        $e = $t['file'][0];
        $rang = count($t['etapes']) - count($t['file']);
        $o = $this->outils->trouver($e['outil']);
        // Un scénario ne contourne pas les permissions : seules des lectures y sont admises.
        if (!$o instanceof Outil || $this->permissions->decision($o) !== Outil::LECTURE) throw new LogicException("Étape non autorisée : {$e['outil']}");
        $this->memoire->modifierTache($t['id'], function (&$t) use ($rang, $e) { $t['etapes'][$rang]['etat'] = 'en_cours'; $t['info'] = "{$e['libelle']}…"; });
        $debut = microtime(true);
        $r = ($o->executer)($e['args']);
        $this->journal->noter($this->auteur($t), $o->nom, $o->libelle, 'ok', $r->candidat['nom'] ?? $r->donnees['nom'] ?? null, (int)((microtime(true) - $debut) * 1000));
        return $this->memoire->modifierTache($t['id'], function (&$t) use ($r, $rang) {
            array_shift($t['file']);
            $t['etapes'][$rang]['etat'] = 'ok';
            if ($r->donnees) $t['donnees'][] = $r->donnees;
            if ($r->candidat) $t['candidat'] = $r->candidat;
        });
    }

    private function conclureScenario(array $t): ?array
    {
        $r = ($this->outils->trouver($t['scenario'])->conclure)($t['donnees'] ?? []);
        $nom = $t['scenario'];
        $t = $this->memoire->modifierTache($t['id'], function (&$t) use ($r, $nom) {
            array_shift($t['appels']);
            $t['scenario'] = null;
            $t['donnees'] = [];
            $t['blocs'] = array_merge($t['blocs'] ?? [], $r->blocs);
            $t['dialogue'][] = ['role' => 'tool', 'tool_name' => $nom, 'content' => mb_substr($r->texte, 0, self::CARACTERES_RESULTAT)];
        });
        // Le compte rendu est écrit par le code. Le modèle ne reprend la main que s'il avait demandé autre chose.
        return $t['appels'] ? $t : $this->clore($t['id'], 'terminee', $r->texte);
    }

    // ---------- Actions à valider ----------
    private function demanderAccord(array $t, Outil $o, array $args, string $avant = ''): ?array
    {
        $description = ($o->preparer)($args);
        if ($description instanceof Resultat) {
            $this->memoire->modifierTache($t['id'], function (&$t) use ($description) {
                $t['action'] = null;
                $t['blocs'] = array_merge($t['blocs'] ?? [], $description->blocs);
                if ($description->candidat) $t['candidat'] = $description->candidat;
            });
            return $this->clore($t['id'], 'terminee', $description->texte);
        }
        $this->memoire->modifierTache($t['id'], function (&$t) use ($o, $args, $description, $avant) {
            $t['etat'] = 'a_valider';
            $t['info'] = '';
            $t['action'] = null;
            $t['accord'] = ['id' => bin2hex(random_bytes(12)), 'etat' => 'demande', 'outil' => $o->nom, 'args' => $args, 'libelle' => $o->libelle,
                'description' => $description, 'texte' => $avant . $description, 'empreinte' => Permissions::empreinte($o->nom, $args, $description)];
        });
        return null;
    }

    private function appliquerAccord(array $t): ?array
    {
        $a = $t['accord'];
        $o = $this->outils->trouver($a['outil']);
        if ($a['etat'] === 'refuse') {
            if ($o instanceof Outil && $o->annuler) ($o->annuler)($a['args']);
            $this->journal->noter($this->auteur($t), $a['outil'], $a['libelle'], 'refusé');
            $this->memoire->modifierTache($t['id'], function (&$t) use ($a) { $t['accord'] = null; $t['appels'] = []; $t['etapes'][] = ['libelle' => $a['libelle'], 'etat' => 'refuse']; });
            return $this->clore($t['id'], 'terminee', "D'accord, je n'ai rien fait.");
        }
        if ($a['etat'] !== 'accorde' || !$o instanceof Outil || $this->permissions->decision($o) !== Outil::A_VALIDER) {
            throw new ErreurAgent("Cette action n'est plus autorisée : rien n'a été fait.");
        }
        // La situation a pu changer depuis la question (lettre validée entre-temps, dossier gelé...) : dans ce cas on redemande.
        $actuelle = ($o->preparer)($a['args']);
        if ($actuelle instanceof Resultat || !hash_equals($a['empreinte'], Permissions::empreinte($o->nom, $a['args'], $actuelle))) {
            $t = $this->memoire->modifierTache($t['id'], function (&$t) { $t['accord'] = null; });
            return $this->demanderAccord($t, $o, $a['args'], "La situation a changé. ");
        }
        $this->memoire->modifierTache($t['id'], function (&$t) use ($a) { $t['accord'] = null; $t['action'] = ['outil' => $a['outil'], 'args' => $a['args']]; $t['info'] = "{$a['libelle']}…"; });
        $debut = microtime(true);
        $r = ($o->executer)($a['args']);
        $this->journal->noter($this->auteur($t), $o->nom, $o->libelle, 'fait (autorisé)', $r->candidat['nom'] ?? null, (int)((microtime(true) - $debut) * 1000));
        $t = $this->memoire->modifierTache($t['id'], function (&$t) use ($o, $r) {
            $t['action'] = null;
            array_shift($t['appels']);
            $t['etapes'][] = ['libelle' => $o->libelle, 'etat' => 'ok'];
            $t['blocs'] = array_merge($t['blocs'] ?? [], $r->blocs);
            if ($r->candidat) $t['candidat'] = $r->candidat;
            $t['dialogue'][] = ['role' => 'tool', 'tool_name' => $o->nom, 'content' => $r->texte];
        });
        return $t['appels'] ? $t : $this->clore($t['id'], 'terminee', $r->texte);
    }

    // Le processus s'est arrêté pendant une action modifiante : on ignore si elle a abouti, donc on demande.
    private function redemander(array $t): ?array
    {
        $o = $this->outils->trouver($t['action']['outil']);
        if (!$o instanceof Outil) throw new ErreurAgent("L'action a été interrompue et n'est plus disponible.");
        return $this->demanderAccord($t, $o, $t['action']['args'], "Cette action a été interrompue : vérifiez d'abord si elle a abouti. ");
    }

    // ---------- Fin ----------
    private function clore(string $id, string $etat, string $texte): null
    {
        $t = $this->memoire->lireTache($id);
        $this->memoire->ajouterMessage($t['conversation'], ['role' => 'assistant', 'texte' => $texte, 'blocs' => $t['blocs'] ?? [], 'tache' => $id], $t['candidat'] ?? null);
        $this->memoire->modifierTache($id, function (&$t) use ($etat) {
            $t['etat'] = $etat;
            $t['info'] = '';
            $t['fin'] = Memoire::maintenant();
            $t['accord'] = $t['action'] = null;
            $t['appels'] = $t['file'] = $t['dialogue'] = $t['blocs'] = $t['donnees'] = [];
            foreach ($t['etapes'] as &$e) if (in_array($e['etat'], ['attente', 'en_cours'], true)) $e['etat'] = 'arrete';
        });
        $this->memoire->effacerArret($id); // demandé trop tard ou pris en compte : il ne doit pas toucher la suite
        return null;
    }
    private function info(string $id, string $texte): void { $this->memoire->modifierTache($id, function (&$t) use ($texte) { $t['info'] = $texte; }); }
    private function auteur(array $t): array { return ['id' => $t['utilisateur'], 'nom' => $t['utilisateurNom']]; }
}
