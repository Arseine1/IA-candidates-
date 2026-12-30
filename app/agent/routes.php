<?php
// Adresses utilisées par la page « Assistant ». Elles enregistrent la demande et rendent la main aussitôt :
// le travail est fait par cli/executer-agent.php.
declare(strict_types=1);

require_once __DIR__ . '/amorce.php';

function repondreAgent(callable $fn, int $statut = 200): void
{
    try { Flight::json($fn(), $statut); }
    catch (ErreurAgent $e) { erreurApi($e->statusCode, $e->getMessage()); }
    catch (ErreurOllama $e) { erreurApi(502, $e->getMessage()); }
    catch (ErreurReglage $e) { erreurApi(400, $e->getMessage()); }
}

// Ce que l'écran a besoin de savoir d'une tâche ; le dialogue avec le modèle n'en sort pas.
function tachePublique(?array $t): ?array
{
    if (!$t) return null;
    return ['id' => $t['id'], 'etat' => $t['etat'], 'info' => $t['info'], 'erreur' => $t['erreur'], 'etapes' => $t['etapes'], 'blocs' => $t['blocs'] ?? [],
        'accord' => $t['etat'] === 'a_valider' ? ['id' => $t['accord']['id'], 'texte' => $t['accord']['texte']] : null];
}

Flight::route('GET /api/agent/conversations', function () {
    $u = verifierAcces('/agent');
    repondreAgent(fn() => ['conversations' => memoireAgent()->listerConversations($u['id'])]);
});

Flight::route('GET /api/agent/conversations/@id', function ($id) {
    $u = verifierAcces('/agent');
    repondreAgent(function () use ($id, $u) {
        $c = memoireAgent()->lireConversation($id, $u['id']);
        $taches = memoireAgent()->taches($id);
        return ['id' => $c['id'], 'titre' => $c['titre'], 'messages' => $c['messages'], 'tache' => tachePublique(end($taches) ?: null)];
    });
});

Flight::route('DELETE /api/agent/conversations/@id', function ($id) {
    $u = verifierAcces('/agent');
    repondreAgent(function () use ($id, $u) { memoireAgent()->supprimerConversation($id, $u['id']); return ['ok' => true]; });
});

Flight::route('POST /api/agent/messages', function () {
    $u = verifierAcces('/agent');
    repondreAgent(function () use ($u) {
        $corps = corpsJson();
        $texte = is_string($corps['texte'] ?? null) ? trim($corps['texte']) : '';
        if ($texte === '') throw new ErreurAgent('Écrivez votre demande.');
        // Une traduction va droit à l'outil : le texte collé n'est jamais lu comme une demande.
        $traduction = Traduction::demande($texte) !== null && !in_array('traduire', $GLOBALS['config']['agentOutilsDesactives'], true);
        $max = $traduction ? Traduction::TAILLE_MAX : 4000;
        if (mb_strlen($texte) > $max) throw new ErreurAgent("Votre demande est trop longue ($max caractères au plus).");
        // Clinique choisie d'un clic (ou phrase de même forme) : candidat et clinique sont déjà connus.
        $actifs = array_diff(['preparer_courriel'], $GLOBALS['config']['agentOutilsDesactives']);
        $courriel = $actifs && preg_match('/^Prépare un e-mail de (.{2,200}?) à (.{2,200}?) : .{15}/su', $texte, $x) ? [['nom' => 'preparer_courriel', 'arguments' => ['candidat' => $x[1], 'clinique' => $x[2]]]] : [];
        $m = memoireAgent();
        $c = !empty($corps['conversation']) ? $m->lireConversation((string)$corps['conversation'], $u['id']) : $m->creerConversation($u['id'], $texte);
        $t = $m->creerTache($c, $u, $texte, $traduction ? [['nom' => 'traduire', 'arguments' => []]] : $courriel);
        $m->ajouterMessage($c['id'], ['role' => 'user', 'texte' => $texte, 'tache' => $t['id']]);
        lancerAgent();
        return ['conversation' => $c['id'], 'tache' => $t['id']];
    }, 201);
});

Flight::route('POST /api/agent/taches/@id/accord', function ($id) {
    $u = verifierAcces('/agent');
    repondreAgent(function () use ($id, $u) {
        $corps = corpsJson();
        memoireAgent()->lireTache($id, $u['id']); // seul l'auteur de la demande peut répondre
        if (!in_array($corps['decision'] ?? null, ['autoriser', 'refuser'], true)) throw new ErreurAgent('Réponse inconnue.');
        orchestrateurAgent()->decider($id, (string)($corps['accord'] ?? ''), $corps['decision'] === 'autoriser');
        lancerAgent();
        return ['ok' => true];
    });
});

// Informations saisies dans la conversation pour remplir un document. Elles vont droit au service des documents :
// ni le modèle d'IA ni la conversation ne les reçoivent.
Flight::route('POST /api/agent/documents', function () {
    $u = verifierAcces('/agent');
    repondreDocuments(function () use ($u) {
        $corps = corpsJson();
        $m = memoireAgent();
        $c = $m->lireConversation((string)($corps['conversation'] ?? ''), $u['id']);
        if (in_array('preparer_document', $GLOBALS['config']['agentOutilsDesactives'], true)) throw new ErreurAgent("Cet outil est désactivé par l'administrateur.", 403);
        $tache = !empty($corps['tache']) ? $m->lireTache((string)$corps['tache'], $u['id']) : null;
        $r = preparerDepuisEcran($corps, $u);
        if (isset($r['manques'])) return $r;
        $appel = ['nom' => 'continuer_document', 'arguments' => ['brouillon' => $r['brouillon']['id']]];
        if ($tache) {
            $ancien = $tache['accord']['args']['brouillon'] ?? '';
            orchestrateurAgent()->remplacer($tache['id'], (string)($corps['accord'] ?? ''), $appel);
            if ($ancien !== '') Brouillons::supprimer($ancien);
        } else {
            $texte = "J'ai complété les informations pour « {$r['brouillon']['modele']['nom']} ».";
            $t = $m->creerTache($c, $u, $texte, [$appel]);
            $m->ajouterMessage($c['id'], ['role' => 'user', 'texte' => $texte, 'tache' => $t['id']]);
        }
        lancerAgent();
        return ['ok' => true];
    }, 201);
});

Flight::route('POST /api/agent/taches/@id/arreter', function ($id) {
    $u = verifierAcces('/agent');
    repondreAgent(function () use ($id, $u) {
        memoireAgent()->lireTache($id, $u['id']);
        memoireAgent()->modifierTache($id, function (&$t) {
            if (!in_array($t['etat'], Memoire::ACTIVES, true)) throw new ErreurAgent('Cette tâche est déjà terminée.', 409);
            memoireAgent()->demanderArret($t['id']);
            if ($t['etat'] === 'a_valider') { $t['etat'] = 'en_attente'; $t['accord'] = null; }
            $t['info'] = 'Arrêt en cours…';
        });
        lancerAgent();
        return ['ok' => true];
    });
});

Flight::route('POST /api/agent/taches/@id/reessayer', function ($id) {
    $u = verifierAcces('/agent');
    repondreAgent(function () use ($id, $u) {
        $t = memoireAgent()->lireTache($id, $u['id']);
        $taches = memoireAgent()->taches($t['conversation']);
        if (end($taches)['id'] !== $id) throw new ErreurAgent('Une autre demande a été faite depuis.', 409);
        memoireAgent()->modifierTache($id, function (&$t) {
            if ($t['etat'] !== 'echouee') throw new ErreurAgent('Cette tâche ne peut pas être relancée.', 409);
            $t['etat'] = 'en_attente'; $t['erreur'] = null; $t['fin'] = null; $t['corrections'] = 0;
        });
        lancerAgent();
        return ['ok' => true];
    });
});

Flight::route('GET /api/agent/journal', function () {
    $u = verifierAcces('/agent');
    repondreAgent(fn() => ['tous' => $u['role'] === 'admin', 'operations' => journalAgent()->lire(100, $u['role'] === 'admin' ? null : $u['id'])]);
});

// ---------- Réglages (administrateur) ----------
function fichierTelechargementAgent(): string { memoireAgent(); return dossierAgent() . '/telechargement.json'; }
function etatTelechargementAgent(): ?array
{
    $d = json_decode((string)@file_get_contents(fichierTelechargementAgent()), true);
    if (!is_array($d)) return null;
    if ($d['etat'] === 'en_cours' && time() - $d['maj'] > 120) { $d['etat'] = 'erreur'; $d['message'] = 'Téléchargement interrompu : relancez-le, il reprendra où il en était.'; }
    return $d;
}

Flight::route('GET /api/agent/reglages', function () {
    verifierAcces('/agent/reglages');
    repondreAgent(function () {
        global $config;
        $noms = modelesOllama();
        $modeles = array_map(fn($n) => ['nom' => $n, 'outils' => in_array('tools', clientOllamaAgent()->capacites($n) ?? [], true)], $noms ?? []);
        $outils = array_values(array_map(fn($o) => ['nom' => $o->nom, 'libelle' => $o->libelle, 'validation' => $o instanceof Outil && $o->risque === Outil::A_VALIDER,
            'actif' => !in_array($o->nom, $config['agentOutilsDesactives'], true)], registreAgent()->publics()));
        return ['ollama' => $noms !== null, 'modele' => $config['iaModeleAgent'], 'modeleLettres' => $config['iaModele'], 'modeles' => $modeles, 'outils' => $outils, 'telechargement' => etatTelechargementAgent()];
    });
});

Flight::route('PUT /api/agent/reglages', function () {
    verifierAcces('/agent/reglages');
    repondreAgent(function () {
        $corps = corpsJson();
        $modele = trim((string)($corps['modele'] ?? ''));
        if ($modele !== '') {
            $capacites = clientOllamaAgent()->capacites($modele);
            if ($capacites === null) throw new ErreurAgent("Le modèle « $modele » n'est pas installé sur cet ordinateur.");
            if (!in_array('tools', $capacites, true)) throw new ErreurAgent("Le modèle « $modele » ne sait pas utiliser les outils de l'assistant : choisissez-en un autre.");
        }
        $connus = array_keys(registreAgent()->publics());
        enregistrerReglages(['iaModeleAgent' => $modele, 'agentOutilsDesactives' => array_values(array_intersect($connus, (array)($corps['desactives'] ?? [])))]);
        return ['ok' => true];
    });
});

Flight::route('POST /api/agent/modeles', function () {
    verifierAcces('/agent/modeles');
    repondreAgent(function () {
        $modele = trim((string)(corpsJson()['modele'] ?? ''));
        if (!preg_match('#^[a-z0-9][a-z0-9._-]{0,60}(/[a-z0-9._-]{1,60})?(:[A-Za-z0-9._-]{1,60})?$#', $modele)) throw new ErreurAgent('Nom de modèle invalide. Exemple : llama3.1:8b');
        if ((etatTelechargementAgent()['etat'] ?? '') === 'en_cours') throw new ErreurAgent('Un téléchargement est déjà en cours.', 409);
        if (modelesOllama() === null) throw new ErreurOllama("Ollama ne répond pas : vérifiez qu'il est ouvert sur cet ordinateur.");
        file_put_contents(fichierTelechargementAgent(), json_encode(['modele' => $modele, 'etat' => 'en_cours', 'fait' => 0, 'total' => 0, 'maj' => time()]));
        lancerProcessusDetache([cheminPhpCli(), RACINE . '/cli/telecharger-modele.php', $modele]);
        return ['ok' => true];
    }, 202);
});
