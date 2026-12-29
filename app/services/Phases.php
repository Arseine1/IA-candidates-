<?php
// Port de src/phases.js : la secrétaire choisit des candidats et des cliniques. La lettre template de chaque
// candidat a déjà été validée dans sa page détail : à la création de la phase, les envois commencent
// directement, sans nouvelle validation. Une phase ne se supprime jamais.
//
// Différence par rapport à Node : le travail de fond (rédaction puis envoi, l'un après l'autre) tourne,
// comme pour Envoi.php, dans un VRAI processus PHP détaché (cli/avancer-phase.php) lancé au démarrage/à la
// reprise d'une phase, au lieu d'une boucle asynchrone à l'intérieur du process web. L'état « phase en cours »
// est donc dans un fichier (data/phase-courante.json) et non plus en mémoire.
declare(strict_types=1);

require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/Candidats.php';
require_once __DIR__ . '/Cliniques.php';
require_once __DIR__ . '/Ia.php';
require_once __DIR__ . '/Envoi.php';

class ErreurPhase extends Exception
{
    public int $statusCode;
    public function __construct(string $message, int $status = 400) { parent::__construct($message); $this->statusCode = $status; }
}

function fichierPhases(): string { global $config; return $config['dossierData'] . '/phases.json'; }
function lirePhases(): array { return lireJson(fichierPhases(), []); }
function sauverPhases(array $l): void { ecrireJson(fichierPhases(), $l); }
function fichierPhaseCourante(): string { global $config; return $config['dossierData'] . '/phase-courante.json'; }
function phaseEnCours(): ?string { $c = lireJson(fichierPhaseCourante(), null); return $c['id'] ?? null; }
function definirPhaseCourante(?string $id): void { ecrireJson(fichierPhaseCourante(), $id ? ['id' => $id] : null); }

function trouverPhase(string $id): ?array
{
    foreach (lirePhases() as $p) if ($p['id'] === $id) return $p;
    return null;
}
function modifierPhase(string $id, callable $fn): ?array
{
    $liste = lirePhases();
    $trouve = null;
    foreach ($liste as &$p) if ($p['id'] === $id) { $fn($p); $trouve = $p; break; }
    unset($p);
    sauverPhases($liste);
    return $trouve;
}
function noterPhase(string $id, string $message, string $niveau = 'info'): void
{
    modifierPhase($id, function (&$p) use ($message, $niveau) {
        $p['journal'][] = ['date' => gmdate('Y-m-d\TH:i:s.v\Z'), 'niveau' => $niveau, 'message' => $message];
        if (count($p['journal']) > 600) $p['journal'] = array_slice($p['journal'], -600);
    });
}
// Dernier signe de vie d'une phase (horodatage Unix) : la dernière ligne du journal OU le dernier
// e-mail envoyé pour cette phase. Pendant les envois d'un candidat, le journal ne bouge pas pendant
// de longues minutes (un e-mail toutes les ~40 s) : sans les envois, on croirait la phase bloquée.
function derniereActivitePhase(array $p): int
{
    $dernier = end($p['journal']);
    $t = $dernier ? (int)strtotime($dernier['date']) : 0;
    foreach (lireEnvois() as $e) {
        if (($e['phase'] ?? null) !== $p['id']) continue;
        $te = (int)strtotime($e['date'] ?? '');
        if ($te > $t) $t = $te;
    }
    return $t;
}
// Une erreur qui vient d'une coupure de connexion (base en ligne ou Internet) et non d'un vrai problème.
function estCoupureReseau(Throwable $e): bool
{
    return (bool)preg_match('/injoignable|timed? ?out|timeout was reached|could not resolve|failed to connect|connection (reset|refused)/i', $e->getMessage());
}
// La reprise automatique ne se fait que sur le poste qui faisait tourner la phase : c'est lui qui a
// les documents des candidats (CV, pièces jointes) et la bonne messagerie configurée.
function memePostePhase(array $p): bool
{
    return empty($p['poste']) || $p['poste'] === gethostname();
}

function majCandidatPhase(string $id, string $candidatId, array $patch): void
{
    modifierPhase($id, function (&$p) use ($candidatId, $patch) {
        foreach ($p['candidats'] as &$c) if ($c['id'] === $candidatId) { $c = array_merge($c, $patch); break; }
    });
}

function lettreValideePhase(?array $r): bool { return $r && ($r['statut'] ?? null) === 'validee' && empty($r['validationAuto']); }
// La lettre template validée dans la page détail suffit : plus de nouvelle validation dans la phase.
function validePourPhase(?array $p, ?array $r): bool
{
    return lettreValideePhase($r);
}
// La phase ne rédige plus : elle utilise la lettre template, générée à l'avance dans la page détail du candidat.
function motifSansTemplate(array $c): string
{
    $r = lireRedaction($c['id']);
    if (!$r) return 'lettre template à générer dans sa page détail';
    if (!empty($r['aRegenerer'])) return 'informations modifiées : régénérez la lettre template dans sa page détail';
    return '';
}
// Pour entrer dans une phase : dossier complet (BACC, traduction du BACC, langue, CV, passeport) et lettre template validée.
function motifDossierPhase(array $c): string
{
    $manque = [];
    foreach (['bac', 'traduction', 'langue', 'cv', 'passeport'] as $t) {
        if (empty($c['documents'][$t]['present'])) $manque[] = LIBELLES_DOC[$t];
    }
    if ($manque) return 'documents incomplets (' . implode(', ', $manque) . ')';
    if ($m = motifSansTemplate($c)) return $m;
    if (!lettreValideePhase(lireRedaction($c['id']))) return 'lettre template non validée';
    return '';
}
function gelOuArchivePhase(array $c): bool { return in_array($c['situation'], ['gele', 'archive'], true); }

// Avec « renvoyer », les cliniques déjà contactées lors d'AUTRES phases sont reprises, mais jamais celles
// déjà reçues dans cette même phase (une relance ne renvoie que ce qui n'est pas parti).
function cliniquesRestantesPhase(string $candidatId, array $actives, bool $renvoyer = false, ?string $phaseId = null): array
{
    if ($renvoyer && $phaseId === null) return $actives;
    $faits = array_map(fn($e) => mb_strtolower($e['email']), array_values(array_filter(lireEnvois(), fn($e) => $e['candidat'] === $candidatId && $e['statut'] === 'envoye' && $e['mode'] === 'smtp'
        && (!$renvoyer || ($e['phase'] ?? null) === $phaseId))));
    return array_values(array_filter($actives, fn($k) => !in_array(mb_strtolower($k['email']), $faits, true)));
}
function cliniquesActivesPhase(): array { return array_values(array_filter(lireCliniques()['cliniques'], fn($k) => $k['valide'] && $k['actif'])); }
function cliniquesViseesPhase(?array $ids): array
{
    $actives = cliniquesActivesPhase();
    if (is_array($ids) && count($ids)) return array_values(array_filter($actives, fn($k) => in_array($k['id'], $ids, true)));
    return $actives;
}

function resumePhase(array $p): array
{
    require_once __DIR__ . '/Statistiques.php';
    $total = calculerStatistiques(['phase' => $p['id']])['total'];
    $prevus = array_sum(array_map(fn($c) => $c['prevus'] ?? 0, $p['candidats'] ?? []));
    return array_merge($total, ['prevus' => $prevus, 'nbCandidats' => count($p['candidats'] ?? [])]);
}

// Modèle imposé : date_heure_phase-candidature (dates séparées par des tirets, jamais des barres).
function nomParDefautPhase(): string
{
    return date('Y-m-d') . '_' . date('H') . 'h' . date('i') . '_phase-candidature';
}

// Candidats déjà contactés sur les cliniques choisies (pour avertir avant un renvoi)
function doublonsPrevus(array $ids, ?array $cliniqueIds): array
{
    $actives = cliniquesViseesPhase($cliniqueIds);
    $tous = listerCandidats();
    $envois = array_values(array_filter(lireEnvois(), fn($e) => $e['statut'] === 'envoye' && $e['mode'] === 'smtp'));
    $liste = [];
    foreach ($ids as $id) {
        $c = null;
        foreach ($tous as $x) if ($x['id'] === $id) { $c = $x; break; }
        if (!$c) continue;
        $deja = array_values(array_filter($actives, fn($k) => count(array_filter($envois, fn($e) => $e['candidat'] === $id && mb_strtolower($e['email']) === mb_strtolower($k['email'])))));
        if (count($deja)) $liste[] = ['id' => $id, 'nom' => $c['nom'], 'cliniques' => array_map(fn($k) => $k['nom'], $deja)];
    }
    return $liste;
}

function lancerProcessusPhase(string $phaseId, string $etape): void
{
    lancerProcessusDetache([cheminPhpCli(), RACINE . '/cli/avancer-phase.php', $phaseId, $etape]);
}

function demarrerPhase(array $ids, string $nom, array $cliniqueIds, bool $renvoyer = false, bool $demarrer = true): array
{
    if ($demarrer && phaseEnCours()) throw new ErreurPhase('Une phase de candidature est déjà en cours : attendez la fin ou arrêtez-la.', 409);
    if ($demarrer && progressionEnvoi()['actif']) throw new ErreurPhase("Un envoi est déjà en cours : attendez qu'il soit terminé.", 409);
    if (!count($ids)) throw new ErreurPhase('Choisissez au moins un candidat.');
    if (!count($cliniqueIds)) throw new ErreurPhase('Choisissez les cliniques où les candidats doivent candidater.');
    $actives = cliniquesViseesPhase($cliniqueIds);
    if (!count($actives)) throw new ErreurPhase("Aucune des cliniques choisies n'est active : activez-les dans la page Cliniques.");

    $tous = listerCandidats();
    $retenus = [];
    $ignores = [];
    foreach ($ids as $id) {
        $c = null;
        foreach ($tous as $x) if ($x['id'] === $id) { $c = $x; break; }
        $restantes = $c ? cliniquesRestantesPhase($c['id'], $actives, $renvoyer) : [];
        if (!$c) $ignores[] = ['nom' => $id, 'raison' => 'introuvable'];
        elseif (gelOuArchivePhase($c)) $ignores[] = ['nom' => $c['nom'], 'raison' => 'candidat ' . mb_strtolower($c['situationLibelle'])];
        elseif (count($c['manquants'])) $ignores[] = ['nom' => $c['nom'], 'raison' => 'document manquant (' . implode(', ', $c['manquants']) . ')'];
        elseif ($m = motifDossierPhase($c)) $ignores[] = ['nom' => $c['nom'], 'raison' => $m];
        elseif (!$c['accesPret']) $ignores[] = ['nom' => $c['nom'], 'raison' => (!empty($c['acces']['email']) && !empty($c['acces']['motDePasse']))
            ? "mot de passe d'application au mauvais format (il faut les 16 lettres données par Google, pas le mot de passe Gmail) : à corriger dans sa fiche, onglet Messagerie"
            : "messagerie non configurée (adresse et mot de passe d'application à ajouter dans sa fiche)"];
        elseif (!count($restantes)) $ignores[] = ['nom' => $c['nom'], 'raison' => 'a déjà candidaté sur toutes ces cliniques'];
        else $retenus[] = ['c' => $c, 'prevus' => count($restantes)];
    }
    if (!count($retenus)) throw new ErreurPhase('Aucun candidat à traiter : ' . implode(', ', array_map(fn($i) => "{$i['nom']} ({$i['raison']})", $ignores)) . '.');

    $phase = [
        'id' => bin2hex(random_bytes(16)),
        'nom' => mb_substr(trim($nom), 0, 120) ?: nomParDefautPhase(),
        'mode' => 'smtp',
        'creeLe' => gmdate('Y-m-d\TH:i:s.v\Z'),
        'debut' => gmdate('Y-m-d\TH:i:s.v\Z'),
        'fin' => null,
        'statut' => $demarrer ? 'en_cours' : 'preparee',
        'gelee' => false,
        'renvoyer' => $renvoyer,
        'cliniques' => count($actives),
        'cliniqueIds' => array_map(fn($k) => $k['id'], $actives),
        'candidats' => array_map(fn($r) => ['id' => $r['c']['id'], 'nom' => $r['c']['nom'], 'etape' => 'attente', 'detail' => '', 'prevus' => $r['prevus'], 'envoyes' => 0, 'erreurs' => 0], $retenus),
        'ignores' => $ignores,
        'journal' => [],
    ];
    $liste = lirePhases();
    $liste[] = $phase;
    sauverPhases($liste);
    $n = count($retenus);
    noterPhase($phase['id'], "Phase créée : $n candidat" . ($n > 1 ? 's' : '') . ', ' . count($actives) . ' clinique' . (count($actives) > 1 ? 's' : '') . ' choisie' . (count($actives) > 1 ? 's' : '') . ($renvoyer ? ', renvoi autorisé aux cliniques déjà contactées' : '') . '.');
    foreach ($ignores as $i) noterPhase($phase['id'], "{$i['nom']} ignoré : {$i['raison']}.", 'alerte');
    if ($demarrer) {
        definirPhaseCourante($phase['id']);
        noterPhase($phase['id'], "Phase démarrée : la lettre template validée de chaque candidat est reprise avec le nom de chaque clinique, et les envois commencent.");
        lancerProcessusPhase($phase['id'], 'redaction');
    }
    return ['phase' => trouverPhase($phase['id']), 'ignores' => $ignores];
}

function phaseModifiable(string $id): array
{
    $p = trouverPhase($id);
    if (!$p) throw new ErreurPhase('Phase introuvable.', 404);
    if ($p['gelee']) throw new ErreurPhase('Cette phase est gelée : plus rien ne peut y être fait.', 409);
    return $p;
}
function pasOccupePhase(): void
{
    if (phaseEnCours()) throw new ErreurPhase('Une phase de candidature est déjà en cours.', 409);
    if (progressionEnvoi()['actif'] || progressionIA()['actif']) throw new ErreurPhase('Un envoi ou une rédaction est déjà en cours.', 409);
}

function reprendrePhase(string $id): array
{
    pasOccupePhase();
    $p = phaseModifiable($id);
    if (!in_array($p['statut'], ['preparee', 'arretee', 'interrompue', 'incomplete', 'terminee_erreurs'], true)) throw new ErreurPhase("Cette phase n'a rien à démarrer ou à relancer.");
    $actives = cliniquesViseesPhase($p['cliniqueIds']);
    if (!count($actives)) throw new ErreurPhase('Aucune clinique active : ajoutez des cliniques dans la page Cliniques.');
    $aReprendre = fn($c) => !in_array($c['etape'], ['termine', 'ignore'], true) || ($c['etape'] === 'termine' && ($c['erreurs'] ?? 0) > 0);
    $restants = array_values(array_filter($p['candidats'], $aReprendre));
    $aRediger = array_values(array_filter($restants, fn($c) => !validePourPhase($p, lireRedaction($c['id']))));
    $debutee = $p['statut'] === 'preparee';
    $etape = ($debutee || count($aRediger) || !count($restants)) ? 'redaction' : 'envoi';
    modifierPhase($id, function (&$ph) use ($actives, $debutee, $aReprendre) {
        $ph['statut'] = 'en_cours';
        $ph['fin'] = null;
        if ($debutee) $ph['debut'] = gmdate('Y-m-d\TH:i:s.v\Z');
        $ph['cliniques'] = count($actives);
        foreach ($ph['candidats'] as &$c) {
            if ($aReprendre($c)) {
                $c['etape'] = 'attente'; $c['detail'] = '';
                $c['prevus'] = count(cliniquesRestantesPhase($c['id'], $actives, $ph['renvoyer'], $ph['id']));
            }
        }
    });
    definirPhaseCourante($id);
    noterPhase($id, $debutee ? 'Phase démarrée.' : "Phase relancée : elle reprend là où elle s'était arrêtée.");
    lancerProcessusPhase($id, $etape);
    return trouverPhase($id);
}

function envoyerPhase(string $id): array
{
    pasOccupePhase();
    $p = phaseModifiable($id);
    if ($p['statut'] !== 'validation') throw new ErreurPhase('Les lettres de cette phase ne sont pas en attente de validation.');
    $pretes = array_values(array_filter($p['candidats'], fn($c) => !in_array($c['etape'], ['termine', 'ignore'], true) && validePourPhase($p, lireRedaction($c['id']))));
    if (!count($pretes)) throw new ErreurPhase("Aucune lettre validée : validez d'abord au moins une lettre.");
    modifierPhase($id, function (&$ph) { $ph['statut'] = 'en_cours'; $ph['fin'] = null; });
    definirPhaseCourante($id);
    $n = count($pretes);
    noterPhase($id, "Envoi lancé pour $n candidat" . ($n > 1 ? 's' : '') . ' (lettres validées).');
    lancerProcessusPhase($id, 'envoi');
    return trouverPhase($id);
}

function phaseEnAttentePour(string $candidatId): ?array
{
    $candidates = array_values(array_filter(lirePhases(), fn($x) => !$x['gelee'] && in_array($x['statut'], ['validation', 'en_cours'], true)
        && count(array_filter($x['candidats'], fn($c) => $c['id'] === $candidatId && in_array($c['etape'], ['a_valider', 'valide'], true)))));
    if (!count($candidates)) return null;
    usort($candidates, fn($a, $b) => strcmp((string)$b['debut'], (string)$a['debut']));
    $p = $candidates[0];
    return ['id' => $p['id'], 'nom' => $p['nom'], 'cliniques' => $p['cliniques']];
}

// Appelée quand une personne valide une lettre : la validation ne déclenche AUCUN envoi. On marque
// seulement la lettre « validée » dans les phases qui l'attendent ; l'envoi se lance ensuite depuis la
// phase, avec le bouton « Envoyer les lettres validées ».
function marquerLettreValideePhases(string $candidatId): ?array
{
    $attente = phaseEnAttentePour($candidatId);
    if (!$attente) return null;
    foreach (lirePhases() as $ph) {
        if ($ph['gelee'] || !in_array($ph['statut'], ['validation', 'en_cours'], true)) continue;
        foreach ($ph['candidats'] as $c) {
            if ($c['id'] === $candidatId && $c['etape'] === 'a_valider') {
                majCandidatPhase($ph['id'], $candidatId, ['etape' => 'valide', 'detail' => 'Lettre validée : prête à envoyer']);
            }
        }
    }
    return ['phase' => $attente['nom']];
}

// Arrêt immédiat et définitif, que le processus de fond soit encore actif ou déjà mort (planté sans
// prévenir) : on force tout de suite le statut "arrêtée" plutôt que d'attendre qu'un processus,
// peut-être inexistant, remarque le signal — fini les phases bloquées « en cours » pour toujours.
function arreterPhase(): bool
{
    $id = phaseEnCours();
    if (!$id) return false;
    file_put_contents(dossierDataGlobal() . '/phase-arret.flag', '1');
    // Signal centralisé en plus du fichier local ci-dessus : si la phase est exécutée par un AUTRE
    // poste que celui où l'on clique sur « Arrêter », c'est ce fichier centralisé qui sera vu par le
    // processus de fond réellement en train de rédiger (voir arretPhaseDemandeReseau() dans Ia.php).
    ecrireJson(dossierDataGlobal() . '/phase-arret.json', ['demande' => true]);
    arreterEnvoi();
    modifierPhase($id, function (&$p) {
        if (in_array($p['statut'], ['en_cours', 'preparee'], true)) {
            $p['statut'] = 'arretee';
            $p['fin'] = gmdate('Y-m-d\TH:i:s.v\Z');
            foreach ($p['candidats'] as &$c) {
                if (in_array($c['etape'], ['redaction', 'envoi', 'attente'], true)) {
                    $c['etape'] = 'arrete';
                    $c['detail'] = 'Arrêté.';
                }
            }
        }
    });
    definirPhaseCourante(null);
    $prog = lireProgresIa();
    if ($prog['actif']) { $prog['actif'] = false; $prog['etape'] = 'repos'; $prog['fin'] = (int)(microtime(true) * 1000); ecrireProgresIa($prog); }
    // Le fichier "phase-arret.flag" n'est PAS effacé ici : s'il reste un processus de fond encore
    // réellement actif, il doit continuer à le voir pour s'arrêter proprement lui aussi (il est
    // nettoyé automatiquement au démarrage de la prochaine phase, ou par le processus lui-même).
    noterPhase($id, 'Phase arrêtée.', 'alerte');
    return true;
}
function dossierDataGlobal(): string { global $config; return $config['dossierData']; }
function arretPhaseDemande(): bool { return file_exists(dossierDataGlobal() . '/phase-arret.flag'); }
// Comme arretPhaseDemande(), mais pour un arrêt demandé depuis un AUTRE poste que celui qui rédige :
// lecture volontairement "fraîche" (sans cache) de la base en ligne, appelée bien moins souvent que
// la version locale ci-dessus (coût réseau), car l'arrêt sur le même poste reste instantané grâce au
// fichier local — celui-ci ne fait qu'assurer qu'un arrêt lancé d'ailleurs finit par être vu.
function arretPhaseDemandeReseau(): bool
{
    return (bool)(lireJsonDistantFrais('phase-arret.json', ['demande' => false])['demande'] ?? false);
}
function effacerArretPhase(): void
{
    @unlink(dossierDataGlobal() . '/phase-arret.flag');
    ecrireJson(dossierDataGlobal() . '/phase-arret.json', ['demande' => false]);
}

function gelerPhase(string $id): array
{
    if (phaseEnCours() === $id) throw new ErreurPhase("Arrêtez d'abord la phase avant de la geler.", 409);
    $p = trouverPhase($id);
    if (!$p) throw new ErreurPhase('Phase introuvable.', 404);
    if ($p['gelee']) return $p;
    modifierPhase($id, function (&$ph) { $ph['gelee'] = true; $ph['dateGel'] = gmdate('Y-m-d\TH:i:s.v\Z'); });
    noterPhase($id, 'Phase gelée : plus aucune action est possible.', 'alerte');
    return trouverPhase($id);
}

// À l'ouverture de l'application (ou à la première requête) : une phase restée « en cours » a été coupée.
function marquerPhasesInterrompues(): void
{
    $liste = lirePhases();
    $idCourante = phaseEnCours();
    $change = false;
    foreach ($liste as &$p) {
        if ($p['statut'] !== 'en_cours') continue;
        // Ne pas couper une phase qui travaille activement : si elle a donné signe de vie récemment
        // (dernière entrée du journal de moins de 3 minutes), elle est juste en train de tourner
        // normalement — pas interrompue par une fermeture du logiciel. On ne se fie plus seulement à
        // phase-courante.json : il peut déjà avoir été effacé par le processus de fond au moment pile
        // où celui-ci termine, avant même que le nouveau statut ait fini d'être enregistré.
        $silenceDepuis = time() - derniereActivitePhase($p);
        if ($p['id'] === $idCourante || $silenceDepuis < 180) continue;
        $p['statut'] = 'interrompue';
        $p['fin'] = gmdate('Y-m-d\TH:i:s.v\Z');
        $p['journal'][] = ['date' => $p['fin'], 'niveau' => 'alerte', 'message' => "La phase a été interrompue : le logiciel a été fermé pendant son travail. Vous pouvez la reprendre."];
        foreach ($p['candidats'] as &$c) if (in_array($c['etape'], ['redaction', 'envoi'], true)) { $c['etape'] = 'attente'; $c['detail'] = 'Interrompu'; }
        unset($c);
        $change = true;
    }
    unset($p);
    if ($change) sauverPhases($liste);
    if (!phaseEnCours()) effacerArretPhase();
    // La barre de progression IA (bannière du haut) est un fichier séparé : sans ça, elle reste
    // affichée indéfiniment (« en cours » qui ne finit jamais) même après que la phase elle-même a
    // été correctement marquée interrompue ci-dessus.
    if ($change) {
        $prog = lireProgresIa();
        if ($prog['actif']) { $prog['actif'] = false; $prog['etape'] = 'repos'; $prog['fin'] = (int)(microtime(true) * 1000); ecrireProgresIa($prog); }
    }
}

// ---------- Exécution (appelée uniquement depuis cli/avancer-phase.php, en processus détaché) ----------

// Prépare un candidat : lettre écrite si besoin, contrôlée, puis mise en attente de validation (ou prête à partir
// si déjà validée pour cette phase). Retourne le candidat (tableau) si prêt à être traité plus loin, sinon null.
function preparerCandidatPhase(string $id, array $entree): ?array
{
    $c = null;
    foreach (listerCandidats() as $x) if ($x['id'] === $entree['id']) { $c = $x; break; }
    if (!$c) { majCandidatPhase($id, $entree['id'], ['etape' => 'ignore', 'detail' => 'Candidat supprimé']); return null; }
    if (gelOuArchivePhase($c)) {
        majCandidatPhase($id, $c['id'], ['etape' => 'ignore', 'detail' => 'Candidat ' . mb_strtolower($c['situationLibelle'])]);
        noterPhase($id, "{$c['nom']} ignoré : candidat " . mb_strtolower($c['situationLibelle']) . '.', 'alerte');
        return null;
    }
    if (count($c['manquants'])) {
        majCandidatPhase($id, $c['id'], ['etape' => 'ignore', 'detail' => 'Document manquant : ' . implode(', ', $c['manquants'])]);
        noterPhase($id, "{$c['nom']} ignoré : document manquant (" . implode(', ', $c['manquants']) . ').', 'alerte');
        return null;
    }

    // Plus de rédaction pendant la phase : on reprend la lettre template du candidat.
    if ($m = motifSansTemplate($c)) {
        majCandidatPhase($id, $c['id'], ['etape' => 'ignore', 'detail' => ucfirst($m)]);
        noterPhase($id, "{$c['nom']} ignoré : $m.", 'alerte');
        return null;
    }
    $r = lireRedaction($c['id']);
    noterPhase($id, "Lettre template de {$c['nom']} reprise : le nom de chaque clinique y sera inséré à l'envoi.");

    if (lettreValideePhase($r)) {
        majCandidatPhase($id, $c['id'], ['etape' => 'valide', 'detail' => 'Lettre template validée : envoi en cours']);
    } else {
        $defaut = controleRedaction($r);
        majCandidatPhase($id, $c['id'], ['etape' => 'a_valider', 'detail' => $defaut ? "À corriger avant validation : $defaut" : 'Lettre à relire et à valider']);
        if ($defaut) noterPhase($id, "{$c['nom']} : le contrôle automatique signale un défaut ($defaut). À corriger avant validation.", 'alerte');
    }
    return $c;
}

// Envoie un candidat prêt à toutes les cliniques actives qui ne l'ont pas encore reçu.
function envoyerCandidatPhase(string $id, array $c): string
{
    $ph = trouverPhase($id);
    $actives = cliniquesViseesPhase($ph['cliniqueIds'] ?? null);
    $restantes = cliniquesRestantesPhase($c['id'], $actives, $ph['renvoyer'] ?? false, $id);
    if (!count($restantes)) { majCandidatPhase($id, $c['id'], ['etape' => 'termine', 'detail' => 'Déjà candidaté partout']); return 'rien'; }
    majCandidatPhase($id, $c['id'], ['etape' => 'envoi', 'detail' => '0 sur ' . count($restantes) . ' envoyé', 'prevus' => count($restantes)]);
    $n = count($restantes);
    noterPhase($id, "Envoi de la candidature de {$c['nom']} à $n clinique" . ($n > 1 ? 's' : '') . '…');

    $departPassage = time() - 1;
    try {
        executerFileEnvoi([
            'candidatId' => $c['id'], 'redaction' => lireRedaction($c['id']), 'file' => $restantes, 'bloquees' => [],
            'pause' => $GLOBALS['config']['pauseSecondes'], 'restant' => $GLOBALS['config']['limiteJour'] - envoyesAujourdhui($c['id']), 'phaseId' => $id,
        ]);
    } catch (Throwable $e) {
        if (estCoupureReseau($e)) throw $e;
        majCandidatPhase($id, $c['id'], ['etape' => 'erreur', 'detail' => $e->getMessage()]);
        noterPhase($id, "Envoi impossible pour {$c['nom']} : {$e->getMessage()}", 'erreur');
        return 'erreur';
    }

    $envois = array_values(array_filter(lireEnvois(), fn($e) => $e['candidat'] === $c['id'] && ($e['phase'] ?? null) === $id
        && strtotime($e['date'] ?? '1970-01-01') >= $departPassage));
    $envoyes = count(array_filter($envois, fn($e) => $e['statut'] === 'envoye'));
    $erreurs = count(array_filter($envois, fn($e) => $e['statut'] === 'erreur'));
    foreach ($envois as $e) {
        if ($e['statut'] === 'envoye') noterPhase($id, "{$c['nom']} : candidature envoyée à {$e['clinique']}.");
        elseif ($e['statut'] === 'erreur') noterPhase($id, "{$c['nom']} : échec de l'envoi à {$e['clinique']} ({$e['erreur']}).", 'erreur');
    }
    majCandidatPhase($id, $c['id'], ['envoyes' => $envoyes, 'erreurs' => $erreurs, 'detail' => "$envoyes sur $n envoyé" . ($envoyes > 1 ? 's' : '') . ($erreurs ? ", $erreurs en erreur" : '')]);
    // Limite du jour de CE candidat atteinte alors qu'il reste des cliniques : il reprendra demain
    // (les autres candidats de la phase continuent, chacun a sa propre limite).
    $limite = !arretPhaseDemande() && ($envoyes + $erreurs) < $n && envoyesAujourdhui($c['id']) >= $GLOBALS['config']['limiteJour'];
    if ($limite) { majCandidatPhase($id, $c['id'], ['etape' => 'limite', 'detail' => "$envoyes sur $n envoyés : limite du jour atteinte"]); return 'limite'; }
    if (!$envoyes && $erreurs && !arretPhaseDemande()) {
        $raison = '';
        foreach ($envois as $e) if ($e['statut'] === 'erreur' && !empty($e['erreur'])) { $raison = $e['erreur']; break; }
        if (stripos($raison, 'authenticate') !== false) $raison = "la messagerie a refusé la connexion : vérifiez l'adresse et le mot de passe d'application dans sa fiche";
        majCandidatPhase($id, $c['id'], ['etape' => 'erreur', 'detail' => "Aucun envoi parti, $erreurs en erreur" . ($raison ? " : $raison" : '')]);
        noterPhase($id, "{$c['nom']} : aucune candidature n'est partie ($erreurs en erreur)" . ($raison ? " : $raison" : '') . '.', 'erreur');
        return 'erreur';
    }
    majCandidatPhase($id, $c['id'], ['etape' => (arretPhaseDemande() && $envoyes < $n) ? 'attente' : 'termine', 'detail' => "$envoyes envoyé" . ($envoyes > 1 ? 's' : '') . ($erreurs ? ", $erreurs en erreur" : '')]);
    return 'ok';
}

// Exécute une phase du début à la fin (ou jusqu'à l'arrêt), de façon séquentielle — appelé depuis le
// processus détaché. Une seule passe : prépare chaque candidat restant, puis envoie ceux validés.
function executerPhase(string $id, string $etapeDepart): void
{
    try {
        // On retient quel poste fait tourner la phase (pour une éventuelle reprise automatique).
        modifierPhase($id, function (&$ph) { $ph['poste'] = gethostname(); });
        $traites = [];
        if ($etapeDepart === 'redaction') {
            $p = trouverPhase($id);
            foreach ($p['candidats'] as $entree) {
                if (in_array($entree['etape'], ['termine', 'ignore'], true)) continue;
                if (arretPhaseDemande()) break;
                try { preparerCandidatPhase($id, $entree); }
                catch (Throwable $e) { if (estCoupureReseau($e)) throw $e; noterPhase($id, "Erreur inattendue : {$e->getMessage()}", 'erreur'); majCandidatPhase($id, $entree['id'], ['etape' => 'erreur', 'detail' => $e->getMessage()]); }
            }
        }
        // Envoie tous les candidats dont la lettre est validée pour cette phase.
        do {
            $p = trouverPhase($id);
            $entree = null;
            foreach ($p['candidats'] as $cand) {
                if (in_array($cand['id'], $traites, true)) continue;
                if (in_array($cand['etape'], ['termine', 'ignore', 'erreur', 'limite'], true)) continue;
                if (!validePourPhase($p, lireRedaction($cand['id']))) continue;
                $entree = $cand; break;
            }
            if (!$entree || arretPhaseDemande()) break;
            $traites[] = $entree['id'];
            $c = null;
            foreach (listerCandidats() as $x) if ($x['id'] === $entree['id']) { $c = $x; break; }
            if (!$c) { majCandidatPhase($id, $entree['id'], ['etape' => 'ignore', 'detail' => 'Candidat supprimé']); continue; }
            envoyerCandidatPhase($id, $c); // limite atteinte : seul ce candidat s'arrête pour aujourd'hui
        } while (true);

        // Lettres non validées : elles restent en attente de validation.
        $p = trouverPhase($id);
        foreach ($p['candidats'] as $entree) {
            if (in_array($entree['etape'], ['valide', 'a_valider', 'attente'], true) && !in_array($entree['id'], $traites, true) && $entree['etape'] !== 'a_valider') {
                majCandidatPhase($id, $entree['id'], ['etape' => 'a_valider', 'detail' => 'Lettre à relire et à valider']);
            }
        }

        $arret = arretPhaseDemande();
        modifierPhase($id, function (&$ph) use ($arret) {
            $ph['repriseAuto'] = 0; // la phase est allée au bout : le compteur de reprises repart de zéro
            $ph['fin'] = gmdate('Y-m-d\TH:i:s.v\Z');
            $etapes = array_map(fn($c) => $c['etape'], $ph['candidats']);
            $attendValidation = count(array_intersect($etapes, ['a_valider', 'valide'])) > 0;
            $toutesErreurs = array_sum(array_map(fn($c) => $c['erreurs'] ?? 0, $ph['candidats'])) === 0;
            if ($arret) $ph['statut'] = 'arretee';
            elseif (in_array('limite', $etapes, true)) $ph['statut'] = 'incomplete';
            elseif ($attendValidation) $ph['statut'] = 'validation';
            elseif (count(array_diff($etapes, ['termine', 'ignore'])) === 0 && $toutesErreurs) $ph['statut'] = 'terminee';
            else $ph['statut'] = 'terminee_erreurs';
            if ($ph['statut'] === 'validation') $ph['fin'] = null;
        });
        $p = trouverPhase($id);
        $r = resumePhase($p);
        $n = count($p['candidats']);
        if ($p['statut'] === 'validation') noterPhase($id, 'Lettres prêtes : relisez-les et validez-les, puis cliquez sur « Envoyer les lettres validées ».');
        elseif ($p['statut'] === 'terminee') noterPhase($id, "Travail terminé : {$r['envoyes']} candidature" . ($r['envoyes'] > 1 ? 's' : '') . " envoyée" . ($r['envoyes'] > 1 ? 's' : '') . " pour $n candidat" . ($n > 1 ? 's' : '') . '.');
        elseif ($p['statut'] === 'terminee_erreurs') {
            $nbErr = count(array_filter(lireEnvois(), fn($e) => ($e['phase'] ?? null) === $id && $e['statut'] === 'erreur'));
            noterPhase($id, "Travail terminé avec des points à vérifier : {$r['envoyes']} envoyée" . ($r['envoyes'] > 1 ? 's' : '') . ($nbErr ? ", $nbErr en erreur" : '') . '. Corrigez la cause indiquée pour chaque candidat, puis cliquez sur « Relancer » : seuls les envois en erreur repartiront.', 'alerte');
        }
        elseif ($p['statut'] === 'incomplete') noterPhase($id, "Phase incomplète : {$r['envoyes']} envoyée" . ($r['envoyes'] > 1 ? 's' : '') . ". La limite d'e-mails du jour est atteinte : reprenez la phase demain.", 'alerte');
        else noterPhase($id, 'Phase arrêtée.', 'alerte');
    } catch (Throwable $e) {
        try {
            if (estCoupureReseau($e)) {
                // Simple coupure de connexion : la phase n'est pas en échec. Elle passe « interrompue » et
                // la tâche de fond de ce poste la relancera dès que la connexion sera revenue (sans renvoyer
                // les e-mails déjà partis).
                noterPhase($id, "Connexion perdue ({$e->getMessage()}). La phase reprendra automatiquement dès que la connexion sera revenue (fenêtre « tâche de fond » ouverte), ou cliquez sur « Reprendre ».", 'alerte');
                modifierPhase($id, function (&$p) {
                    $p['statut'] = 'interrompue';
                    $p['fin'] = gmdate('Y-m-d\TH:i:s.v\Z');
                    $p['repriseAuto'] = ($p['repriseAuto'] ?? 0) + 1;
                    foreach ($p['candidats'] as &$c) if (in_array($c['etape'], ['redaction', 'envoi'], true)) { $c['etape'] = 'attente'; $c['detail'] = 'Interrompu (connexion)'; }
                    unset($c);
                });
            } else {
                noterPhase($id, "La phase s'est arrêtée sur une erreur : {$e->getMessage()}", 'erreur');
                modifierPhase($id, function (&$p) { $p['statut'] = 'terminee_erreurs'; $p['fin'] = gmdate('Y-m-d\TH:i:s.v\Z'); });
            }
        } catch (Throwable $e2) {
            // La base en ligne est toujours injoignable : la phase reste « en cours » et sera relancée
            // par la tâche de fond (détection d'une phase bloquée), une fois la connexion revenue.
            return;
        }
    } finally {
        definirPhaseCourante(null);
        effacerArretPhase();
        // Pas d'enchaînement automatique vers une autre phase : chaque envoi se lance depuis sa phase.
    }
}
