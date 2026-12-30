<?php
// Port de server.js (routage). Chaque route reproduit le comportement exact de la version Node.
declare(strict_types=1);

require_once __DIR__ . '/lib/stockage.php';
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/auth.php';

function corpsJson(): array
{
    $brut = file_get_contents('php://input');
    $d = json_decode($brut ?: '{}', true);
    return is_array($d) ? $d : [];
}

function envoyerErreurAuth(ErreurAuth $e): void
{
    Flight::json(['erreur' => $e->getMessage()], $e->statusCode);
}

function utilisateurCourant(): ?array
{
    return utilisateurDepuisJeton(jetonDepuisRequete());
}

function publicUtilisateur(?array $u): ?array
{
    if (!$u) return null;
    return ['id' => $u['id'], 'nom' => $u['nom'], 'role' => $u['role'], 'roleLibelle' => ROLES[$u['role']] ?? $u['role']];
}

// ---------- Connexion et comptes ----------
Flight::route('GET /api/auth/etat', function () {
    $u = utilisateurCourant();
    Flight::json(['premierLancement' => !aDesUtilisateurs(), 'connecte' => (bool)$u, 'utilisateur' => publicUtilisateur($u)]);
});

Flight::route('POST /api/auth/premier-admin', function () {
    if (aDesUtilisateurs()) { Flight::json(['erreur' => 'Un compte administrateur existe déjà : connectez-vous.'], 403); return; }
    $corps = corpsJson();
    try {
        $u = creerUtilisateur(['nom' => $corps['nom'] ?? null, 'motDePasse' => $corps['motDePasse'] ?? null, 'role' => 'admin']);
        envoyerCookieSession(ouvrirSession($u));
        Flight::json(['utilisateur' => publicUtilisateur($u)], 201);
    } catch (ErreurAuth $e) { envoyerErreurAuth($e); }
});

Flight::route('POST /api/auth/connexion', function () {
    $corps = corpsJson();
    try {
        $u = verifier((string)($corps['nom'] ?? ''), (string)($corps['motDePasse'] ?? ''));
        envoyerCookieSession(ouvrirSession($u));
        Flight::json(['utilisateur' => publicUtilisateur($u)]);
    } catch (ErreurAuth $e) { envoyerErreurAuth($e); }
});

Flight::route('POST /api/auth/deconnexion', function () {
    $j = jetonDepuisRequete();
    if ($j) fermerSession($j);
    effacerCookieSession();
    Flight::json(['ok' => true]);
});

// ---------- Garde globale : connexion requise pour tout /api sauf /auth/* ----------
const RESERVE_ADMIN = ['/reglages', '/espace', '/tester', '/ia/modeles', '/utilisateurs', '/agent/reglages', '/agent/modeles', '/drive', '/bureau/reglages'];

function arreterAvecJson(int $code, array $donnees): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE);
    exit;
}

function verifierAcces(string $cheminApi): array
{
    if (str_starts_with($cheminApi, '/auth/')) return [];
    $u = utilisateurCourant();
    if (!$u) arreterAvecJson(401, ['erreur' => 'Connexion requise.', 'connexion' => true]);
    foreach (RESERVE_ADMIN as $p) {
        if ($u['role'] !== 'admin' && ($cheminApi === $p || str_starts_with($cheminApi, $p . '/'))) {
            arreterAvecJson(403, ['erreur' => "Cette page est réservée à l'administrateur."]);
        }
    }
    return $u;
}

Flight::route('POST /api/auth/mot-de-passe', function () {
    $u = utilisateurCourant();
    if (!$u) { Flight::json(['erreur' => 'Connexion requise.', 'connexion' => true], 401); return; }
    $corps = corpsJson();
    try {
        changerMotDePasse($u['id'], (string)($corps['ancien'] ?? ''), (string)($corps['nouveau'] ?? ''));
        Flight::json(['ok' => true]);
    } catch (ErreurAuth $e) { envoyerErreurAuth($e); }
});

Flight::route('GET /api/utilisateurs', function () {
    verifierAcces('/utilisateurs');
    Flight::json(['utilisateurs' => listerUtilisateurs(), 'roles' => ROLES]);
});
Flight::route('POST /api/utilisateurs', function () {
    verifierAcces('/utilisateurs');
    try { Flight::json(['utilisateur' => creerUtilisateur(corpsJson())], 201); } catch (ErreurAuth $e) { envoyerErreurAuth($e); }
});
Flight::route('PUT /api/utilisateurs/@id', function ($id) {
    $u = verifierAcces('/utilisateurs');
    try { Flight::json(['utilisateur' => modifierUtilisateur($id, corpsJson(), $u['id'])]); } catch (ErreurAuth $e) { envoyerErreurAuth($e); }
});

// ---------- Candidats ----------
require_once __DIR__ . '/services/Candidats.php';
require_once __DIR__ . '/services/Ia.php';
require_once __DIR__ . '/services/LettrePdf.php';

function erreurApi(int $status, string $message): never
{
    arreterAvecJson($status, ['erreur' => $message]);
}

function candidatOu404(string $id): array
{
    $c = trouverCandidat($id);
    if (!$c) erreurApi(404, 'Candidat introuvable.');
    return $c;
}

Flight::route('GET /api/candidats', function () {
    global $config;
    verifierAcces('/candidats');
    Flight::json(['dossier' => $config['dossierCandidats'], 'candidats' => listerCandidats(), 'fileRedaction' => lireFileRedaction()]);
});

// « Générer la lettre » depuis la page « Gérer les candidats » : mise en file, rédaction en arrière-plan.
Flight::route('POST /api/candidats/@id/rediger-fond', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    if (count($c['manquants'])) erreurApi(409, 'Génération impossible : document manquant (' . implode(', ', $c['manquants']) . ').');
    if (in_array($c['situation'], ['gele', 'archive'], true)) erreurApi(409, "Ce candidat est gelé ou archivé : dégelez-le ou restaurez-le d'abord.");
    Flight::json(['file' => ajouterFileRedaction($c['id'])]);
});
Flight::route('POST /api/ia/arreter', function () {
    verifierAcces('/candidats');
    demanderArretRedaction();
    Flight::json(['ok' => true]);
});
Flight::route('DELETE /api/candidats/@id/rediger-fond', function ($id) {
    verifierAcces('/candidats');
    Flight::json(['file' => retirerFileRedaction($id)]);
});

Flight::route('POST /api/candidats', function () {
    global $config;
    verifierAcces('/candidats');
    if (!is_dir($config['dossierCandidats'])) mkdir($config['dossierCandidats'], 0777, true);
    $corps = corpsJson();
    $acces = $corps['acces'] ?? [];
    if (trim((string)($acces['email'] ?? '')) === '') erreurApi(400, "Indiquez l'adresse e-mail d'envoi du candidat (son adresse Gmail).");
    if (trim((string)($acces['motDePasse'] ?? '')) === '') erreurApi(400, "Indiquez le mot de passe d'application du candidat : ses candidatures partent de sa propre messagerie.");
    try {
        $cree = creerCandidatService($corps['nom'] ?? '', $corps['prenom'] ?? '', $corps['fiche'] ?? []);
    } catch (ErreurCandidat $e) { erreurApi($e->statusCode, $e->getMessage()); }
    try {
        definirAcces($cree['id'], $acces);
    } catch (ErreurAcces $e) {
        try { supprimerCandidatService($cree['id']); } catch (Throwable $ignored) {}
        erreurApi($e->statusCode, $e->getMessage());
    }
    Flight::json(['candidat' => trouverCandidat($cree['id'])], 201);
});

Flight::route('PUT /api/candidats/@id/acces', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    try { Flight::json(['acces' => definirAcces($c['id'], corpsJson())]); } catch (ErreurAcces $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

Flight::route('POST /api/candidats/@id/documents/@type', function ($id, $type) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    $contenu = file_get_contents('php://input') ?: '';
    $extension = $_SERVER['HTTP_X_EXTENSION'] ?? '';
    try {
        $fichier = enregistrerDocumentService($c, $type, $extension, $contenu);
        Flight::json(['fichier' => $fichier, 'candidat' => trouverCandidat($c['id'])]);
    } catch (ErreurCandidat $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

Flight::route('GET /api/candidats/@id', function ($id) {
    verifierAcces('/candidats');
    $candidat = candidatOu404($id);
    $redaction = lireRedaction($candidat['id']);
    $lecture = ['documents' => $redaction['documents'] ?? [], 'avertissements' => $redaction['avertissements'] ?? []];
    $fiche = null;
    if (!count($candidat['manquants']) || $candidat['documents']['fiche']['present']) {
        $d = lireDossierCandidat($candidat);
        $fiche = $d['fiche'];
        $lecture = ['documents' => $d['documents'], 'avertissements' => $d['avertissements']];
    }
    $piecesJointes = [];
    foreach (['cv', 'bac', 'traduction', 'langue', 'passeport'] as $t) {
        if (!empty($candidat['documents'][$t]['fichier'])) $piecesJointes[] = $candidat['documents'][$t]['fichier'];
    }
    Flight::json(array_merge(['candidat' => $candidat, 'redaction' => $redaction, 'fiche' => $fiche, 'piecesJointes' => $piecesJointes, 'controle' => $redaction ? controleRedaction($redaction) : null], $lecture));
});

Flight::route('POST /api/candidats/@id/generer', function ($id) {
    verifierAcces('/candidats');
    $candidat = candidatOu404($id);
    if (count($candidat['manquants'])) erreurApi(409, 'Génération impossible : document manquant (' . implode(', ', $candidat['manquants']) . ').');
    if (progressionIA()['actif']) erreurApi(409, "Une lettre est déjà en cours de rédaction : patientez qu'elle soit terminée.");
    try {
        Flight::json(redigerEtEnregistrerLettre($candidat));
    } catch (Throwable $e) {
        erreurApi(502, $e->getMessage());
    }
});

Flight::route('PUT /api/candidats/@id/redaction', function ($id) {
    verifierAcces('/candidats');
    $candidat = candidatOu404($id);
    $corps = corpsJson();
    $objet = $corps['objet'] ?? null; $texteCorps = $corps['corps'] ?? null; $lettre = $corps['lettre'] ?? null;
    if (!is_string($objet) || !is_string($texteCorps) || !is_string($lettre)) erreurApi(400, 'Les champs objet, corps et lettre sont obligatoires.');
    $ancienne = lireRedaction($candidat['id']) ?? ['fournisseur' => 'manuel', 'avertissements' => [], 'documents' => []];
    $modifie = ($ancienne['objet'] ?? null) !== $objet || ($ancienne['corps'] ?? null) !== $texteCorps || ($ancienne['lettre'] ?? null) !== $lettre;
    $redaction = array_merge($ancienne, [
        'objet' => $objet, 'corps' => $texteCorps, 'lettre' => $lettre, 'date' => gmdate('Y-m-d\TH:i:s.v\Z'),
        'statut' => ($modifie || empty($ancienne['statut'])) ? 'generee' : $ancienne['statut'],
    ]);
    unset($redaction['aRegenerer']);
    ecrireRedaction($candidat['id'], $redaction);
    Flight::json(['redaction' => $redaction, 'validationAnnulee' => $modifie && ($ancienne['statut'] ?? null) === 'validee']);
});

Flight::route('POST /api/candidats/@id/redaction/paragraphe', function ($id) {
    verifierAcces('/candidats');
    $candidat = candidatOu404($id);
    $corps = corpsJson();
    $champ = $corps['champ'] ?? '';
    if (!in_array($champ, ['lettre', 'corps'], true)) erreurApi(400, "Choisissez la lettre ou le texte de l'e-mail.");
    $r = lireRedaction($candidat['id']);
    if (!$r) erreurApi(409, "Générez d'abord la lettre.");
    if (progressionIA()['actif']) erreurApi(409, "L'IA est occupée : patientez quelques instants.");
    demarrerSuivi($candidat['nom']);
    try {
        $r[$champ] = reviserParagraphe($r[$champ] ?? '', (int)($corps['index'] ?? -1), (string)($corps['consigne'] ?? ''));
        terminerSuivi();
    } catch (Throwable $e) { terminerSuivi($e->getMessage()); erreurApi(502, $e->getMessage()); }
    $r['statut'] = 'generee';
    $r['date'] = gmdate('Y-m-d\TH:i:s.v\Z');
    unset($r['dateValidation'], $r['validationAuto'], $r['aRegenerer']);
    ecrireRedaction($candidat['id'], $r);
    Flight::json(['redaction' => $r]);
});

Flight::route('POST /api/candidats/@id/valider', function ($id) {
    $u = verifierAcces('/candidats');
    $candidat = candidatOu404($id);
    $r = lireRedaction($candidat['id']);
    if (!$r) erreurApi(409, "Rien à valider : générez d'abord la lettre.");
    if (trim($r['objet'] ?? '') === '' || trim($r['corps'] ?? '') === '' || trim($r['lettre'] ?? '') === '') {
        erreurApi(409, "L'objet, le texte de l'e-mail et la lettre doivent être remplis.");
    }
    $r['statut'] = 'validee';
    $r['dateValidation'] = gmdate('Y-m-d\TH:i:s.v\Z');
    unset($r['validationAuto']);
    $r['validePar'] = $u['nom'] ?? null;
    ecrireRedaction($candidat['id'], $r);
    // Valider ne fait que valider : aucun envoi. L'envoi se lance depuis la phase (« Envoyer les lettres validées »).
    Flight::json(['redaction' => $r, 'phase' => marquerLettreValideePhases($candidat['id'])]);
});

Flight::route('GET /api/candidats/@id/phase-en-attente', function ($id) {
    verifierAcces('/candidats');
    Flight::json(['phase' => phaseEnAttentePour(candidatOu404($id)['id'])]);
});

Flight::route('GET /api/candidats/@id/apercu.pdf', function ($id) {
    verifierAcces('/candidats');
    $candidat = candidatOu404($id);
    $r = lireRedaction($candidat['id']);
    if (!$r) erreurApi(409, "Générez d'abord la lettre.");
    $dossier = lireDossierCandidat($candidat);
    $clinique = trim((string)(Flight::request()->query['clinique'] ?? '')) ?: 'Clinique Exemple';
    $pdf = genererLettrePdf(['fiche' => $dossier['fiche'], 'clinique' => $clinique, 'objet' => $r['objet'], 'lettre' => $r['lettre']]);
    $telecharger = !empty(Flight::request()->query['telecharger']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . ($telecharger ? 'attachment' : 'inline') . '; filename="' . nomFichierLettre($dossier['fiche']) . '"');
    echo $pdf;
    exit;
});

Flight::route('GET /api/ia/modeles', function () {
    verifierAcces('/ia/modeles');
    Flight::json(['modeles' => modelesOllama()]);
});
Flight::route('GET /api/ia/progression', function () {
    verifierAcces('/candidats');
    Flight::json(progressionIA());
});
Flight::route('GET /api/ia/etat', function () {
    verifierAcces('/ia/etat');
    Flight::json(etatModeleIa());
});
Flight::route('POST /api/ia/charger', function () {
    verifierAcces('/ia/charger');
    try { Flight::json(chargerModeleIa()); } catch (Throwable $e) { erreurApi(502, $e->getMessage()); }
});
Flight::route('POST /api/tester/ia', function () {
    verifierAcces('/tester');
    try { Flight::json(testerIA()); } catch (Throwable $e) { erreurApi(502, $e->getMessage()); }
});

Flight::route('PUT /api/candidats/@id/infos', function ($id) {
    verifierAcces('/candidats');
    try { Flight::json(modifierCandidatService($id, corpsJson())); } catch (ErreurCandidat $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

Flight::route('POST /api/candidats/@id/statut', function ($id) {
    verifierAcces('/candidats');
    try { Flight::json(['candidat' => changerStatutCandidat($id, (string)(corpsJson()['statut'] ?? ''), (string)(corpsJson()['motif'] ?? ''))]); } catch (ErreurCandidat $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

Flight::route('DELETE /api/candidats/@id', function ($id) {
    verifierAcces('/candidats');
    candidatOu404($id);
    try { Flight::json(supprimerCandidatService($id)); } catch (ErreurCandidat $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

Flight::route('POST /api/candidats/@id/acces/verifier', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    try { Flight::json(verifierAccesCandidat($c['id'])); } catch (ErreurAcces $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

// ---------- Cliniques et envois ----------
require_once __DIR__ . '/services/Cliniques.php';
require_once __DIR__ . '/services/Envoi.php';

Flight::route('GET /api/cliniques', function () {
    global $config;
    verifierAcces('/cliniques');
    try { $lecture = lireCliniques(); } catch (Throwable $e) { erreurApi(422, $e->getMessage()); }
    $candidat = (string)(Flight::request()->query['candidat'] ?? '');
    $tousEnvois = array_values(array_filter(lireEnvois(), fn($e) => $e['statut'] === 'envoye'));
    $modeActuel = 'smtp';
    $envois = array_values(array_filter($tousEnvois, fn($e) => $e['mode'] === $modeActuel && (!$candidat || $e['candidat'] === $candidat)));
    $cliniques = array_map(function ($c) use ($envois, $tousEnvois) {
        $dates = array_map(fn($e) => $e['date'], array_values(array_filter($envois, fn($e) => mb_strtolower($e['email']) === mb_strtolower($c['email']))));
        sort($dates);
        $c['dernierEnvoi'] = end($dates) ?: null;
        $c['nbEnvois'] = count(array_filter($tousEnvois, fn($e) => mb_strtolower($e['email']) === mb_strtolower($c['email'])));
        return $c;
    }, $lecture['cliniques']);
    Flight::json(array_merge($lecture, ['cliniques' => $cliniques, 'mode' => 'smtp', 'pauseSecondes' => $config['pauseSecondes'], 'limiteJour' => $config['limiteJour']]));
});

Flight::route('POST /api/cliniques', function () {
    verifierAcces('/cliniques');
    try { Flight::json(['clinique' => ajouterClinique(corpsJson())], 201); } catch (ErreurClinique $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('PUT /api/cliniques/@id', function ($id) {
    verifierAcces('/cliniques');
    try { Flight::json(['clinique' => modifierClinique($id, corpsJson())]); } catch (ErreurClinique $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('DELETE /api/cliniques/@id', function ($id) {
    verifierAcces('/cliniques');
    try { Flight::json(['supprimee' => supprimerClinique($id)]); } catch (ErreurClinique $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('GET /api/cliniques/modele', function () {
    verifierAcces('/cliniques');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="modele-cliniques.xlsx"');
    echo genererModeleCliniques();
    exit;
});
Flight::route('POST /api/cliniques/import', function () {
    verifierAcces('/cliniques');
    $octets = file_get_contents('php://input') ?: '';
    if ($octets === '') erreurApi(400, 'Fichier vide.');
    try { Flight::json(importerExcelCliniques($octets)); } catch (ErreurClinique $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

Flight::route('POST /api/envois', function () {
    verifierAcces('/candidats');
    $corps = corpsJson();
    try {
        Flight::json(lancerEnvoi((string)($corps['candidat'] ?? ''), $corps['cliniques'] ?? [], !empty($corps['renvoyer']), isset($corps['pause']) ? (int)$corps['pause'] : null), 202);
    } catch (ErreurEnvoi $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('GET /api/envois/progression', function () {
    verifierAcces('/candidats');
    Flight::json(progressionEnvoi());
});
Flight::route('POST /api/envois/arreter', function () {
    verifierAcces('/candidats');
    Flight::json(['ok' => arreterEnvoi()]);
});
Flight::route('GET /api/envois', function () {
    verifierAcces('/candidats');
    Flight::json(['envois' => lireEnvois()]);
});

// ---------- Phases ----------
require_once __DIR__ . '/services/Phases.php';

function phaseEnrichie(array $p): array
{
    return array_merge($p, resumePhase($p), ['candidatsDetail' => $p['candidats'], 'enCours' => phaseEnCours() === $p['id']]);
}
Flight::route('GET /api/phases', function () {
    verifierAcces('/candidats');
    marquerPhasesInterrompues();
    Flight::json(['phases' => array_map('phaseEnrichie', lirePhases())]);
});
Flight::route('GET /api/phases/@id', function ($id) {
    verifierAcces('/candidats');
    $p = trouverPhase($id);
    if (!$p) erreurApi(404, 'Phase introuvable.');
    Flight::json(phaseEnrichie($p));
});
Flight::route('POST /api/phases', function () {
    verifierAcces('/candidats');
    $corps = corpsJson();
    try {
        Flight::json(demarrerPhase($corps['candidats'] ?? [], (string)($corps['nom'] ?? ''), $corps['cliniques'] ?? [], !empty($corps['renvoyer']), !isset($corps['demarrer']) || !empty($corps['demarrer'])), 201);
    } catch (ErreurPhase $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('POST /api/phases/arreter', function () {
    verifierAcces('/candidats');
    Flight::json(['ok' => arreterPhase()]);
});
Flight::route('POST /api/phases/doublons', function () {
    verifierAcces('/candidats');
    $corps = corpsJson();
    Flight::json(['doublons' => doublonsPrevus($corps['candidats'] ?? [], $corps['cliniques'] ?? null)]);
});
Flight::route('POST /api/phases/@id/demarrer', function ($id) {
    verifierAcces('/candidats');
    try { Flight::json(['phase' => reprendrePhase($id)]); } catch (ErreurPhase $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('POST /api/phases/@id/envoyer', function ($id) {
    verifierAcces('/candidats');
    try { Flight::json(['phase' => envoyerPhase($id)]); } catch (ErreurPhase $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('POST /api/phases/@id/geler', function ($id) {
    verifierAcces('/candidats');
    try { Flight::json(['phase' => gelerPhase($id)]); } catch (ErreurPhase $e) { erreurApi($e->statusCode, $e->getMessage()); }
});
Flight::route('POST /api/phases/@id/reprendre', function ($id) {
    verifierAcces('/candidats');
    try { Flight::json(['phase' => reprendrePhase($id)]); } catch (ErreurPhase $e) { erreurApi($e->statusCode, $e->getMessage()); }
});

// ---------- Réponses et statistiques ----------
require_once __DIR__ . '/services/Reponses.php';
require_once __DIR__ . '/services/Statistiques.php';
require_once __DIR__ . '/services/Notifications.php';

Flight::route('GET /api/notifications', function () {
    verifierAcces('/candidats');
    Flight::json(['notifications' => listerNotifications()]);
});

Flight::route('GET /api/reponses', function () {
    verifierAcces('/candidats');
    $envois = lireEnvois();
    Flight::json([
        'etat' => lireEtatReponses(), 'mode' => 'smtp', 'categories' => CATEGORIES_REPONSE,
        'envois' => array_values(array_map(fn($e) => ['id' => $e['id'], 'candidat' => $e['candidatNom'] ?: $e['candidat'], 'clinique' => $e['clinique'], 'date' => $e['date'], 'phase' => $e['phase'] ?? null],
            array_values(array_filter($envois, fn($e) => $e['statut'] === 'envoye')))),
        'reponses' => array_map(function ($r) { unset($r['texte']); return $r; }, lireReponses()), // le message entier ne sert qu'à l'assistant
    ]);
});
Flight::route('POST /api/reponses/verifier', function () {
    verifierAcces('/candidats');
    try { Flight::json(array_merge(verifierBoite(), ['etat' => lireEtatReponses()])); } catch (Throwable $e) { erreurApi(502, $e->getMessage()); }
});
Flight::route('POST /api/reponses/manuelle', function () {
    verifierAcces('/candidats');
    $corps = corpsJson();
    try { Flight::json(['reponse' => enregistrerManuelle((string)($corps['envoiId'] ?? ''), (string)($corps['categorie'] ?? ''), (string)($corps['resume'] ?? ''), $corps['date'] ?? null)]); }
    catch (Throwable $e) { erreurApi(400, $e->getMessage()); }
});

Flight::route('GET /api/statistiques', function () {
    verifierAcces('/candidats');
    $q = Flight::request()->query;
    Flight::json(array_merge(calculerStatistiques(['candidat' => $q['candidat'] ?? null, 'du' => $q['du'] ?? null, 'au' => $q['au'] ?? null, 'phase' => $q['phase'] ?? null]), ['etat' => lireEtatReponses()]));
});
Flight::route('GET /api/export', function () {
    verifierAcces('/candidats');
    $phase = Flight::request()->query['phase'] ?? null;
    $fichier = exporterExcelStatistiques($phase ? (string)$phase : null);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . basename($fichier) . '"');
    readfile($fichier);
    exit;
});

// ---------- Espace documents (remplace Google Drive) ----------
require_once __DIR__ . '/services/Espace.php';

Flight::route('GET /api/espace', function () {
    verifierAcces('/espace');
    Flight::json(etatEspace());
});
Flight::route('POST /api/espace/synchroniser', function () {
    verifierAcces('/espace');
    try { lancerSynchronisationEspace(); Flight::json(etatEspace(), 202); } catch (Throwable $e) { erreurApi(409, $e->getMessage()); }
});

// ---------- Arrêt (bouton « Quitter ») ----------
Flight::route('POST /api/arreter', function () {
    verifierAcces('/candidats');
    $corps = corpsJson();
    $occupe = [];
    if (phaseEnCours()) $occupe[] = 'une phase de candidature est en cours';
    if (progressionIA()['actif']) $occupe[] = 'une lettre est en cours de rédaction';
    if (progressionEnvoi()['actif']) $occupe[] = "des e-mails sont en cours d'envoi";
    if (count($occupe) && empty($corps['forcer'])) {
        erreurApi(409, "Pour l'instant, " . implode(' et ', $occupe) . '.');
    }
    // Pas de processus serveur permanent à arrêter ici (contrairement à Node) : on lance juste une
    // dernière synchronisation de l'espace documents si elle est active, puis on répond.
    try { if (!empty($GLOBALS['config']['espaceAuto'])) lancerSynchronisationEspace(); } catch (Throwable $e) {}
    // Mac : le lanceur a laissé son adresse, il arrête le serveur juste après cette réponse.
    $lanceur = (string)getenv('CANDIDATURES_LANCEUR');
    if ($lanceur !== '' && is_file($lanceur)) lancerProcessusDetache(['/bin/bash', $lanceur, 'arreter']);
    Flight::json(['ok' => true]);
});

// ---------- Assistant ----------
require_once __DIR__ . '/documents/routes.php';
require_once __DIR__ . '/agent/routes.php';
require_once __DIR__ . '/bureau/routes.php';

// ---------- Mise à jour de l'application (bouton accessible à tous les comptes, pas réservé à l'admin) ----------
require_once __DIR__ . '/services/MiseAJour.php';
Flight::route('GET /api/version', function () {
    Flight::json(versionApplication() + ['essai' => essaiLocal()]);
});
Flight::route('POST /api/mise-a-jour', function () {
    verifierAcces('/mise-a-jour');
    try {
        $r = mettreAJourApplication();
        Flight::json(['ok' => true, 'version' => $r['version']]);
    } catch (Throwable $e) {
        erreurApi(500, $e->getMessage());
    }
});

Flight::route('GET /api/reglages', function () {
    verifierAcces('/reglages');
    Flight::json(reglagesPublics());
});
Flight::route('PUT /api/reglages', function () {
    verifierAcces('/reglages');
    try { Flight::json(enregistrerReglages(corpsJson())); } catch (ErreurReglage $e) { Flight::json(['erreur' => $e->getMessage()], 400); }
});

// 404 JSON pour toute route /api inconnue
Flight::map('notFound', function () {
    if (str_starts_with(Flight::request()->url, '/api')) {
        Flight::json(['erreur' => 'Route inconnue.'], 404);
    } else {
        Flight::redirect('/index.html');
    }
});
