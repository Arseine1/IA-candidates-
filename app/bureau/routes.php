<?php
// Adresses du lot « bureau » : visa, e-mails, bilans, tâches du jour, listes modifiables.
declare(strict_types=1);

require_once __DIR__ . '/../agent/amorce.php';

Flight::route('GET /api/bureau/a-faire', function () {
    verifierAcces('/bureau');
    repondreDocuments(fn() => ['taches' => AFaire::lister()]);
});
Flight::route('POST /api/bureau/a-faire', function () {
    $u = verifierAcces('/bureau');
    repondreDocuments(function () use ($u) { $c = corpsJson(); AFaire::marquer(texteRecu($c, 'id'), !empty($c['fait']), $u['nom']); return ['taches' => AFaire::lister()]; });
});
Flight::route('GET /api/bureau/bilan/pdf', function () {
    verifierAcces('/bureau');
    $q = Flight::request()->query;
    $jour = function ($x): string { if (!is_string($x) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $x, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) erreurApi(400, 'Période incorrecte.'); return $x; };
    [$du, $au] = [$jour($q['du']), $jour($q['au'])];
    $c = is_string($q['candidat']) && $q['candidat'] !== '' ? candidatOu404($q['candidat']) : null;
    sortirPdf(fn() => Rapports::pdf(Rapports::calculer($du, $au, $c)), "Bilan $du au $au" . ($c ? " {$c['nom']}" : '') . '.pdf');
});

Flight::route('GET /api/candidats/@id/visa', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(fn() => Visa::etat($c));
});
Flight::route('PUT /api/candidats/@id/visa', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(function () use ($c) { $x = corpsJson(); Visa::enregistrerSuivi($c['id'], !empty($x['ouvert']), (array)($x['pieces'] ?? [])); return Visa::etat($c); });
});

Flight::route('GET /api/bureau/reglages', function () {
    verifierAcces('/bureau/reglages');
    repondreDocuments(fn() => ['pieces' => Visa::pieces(), 'sources' => Visa::sources(), 'glossaire' => Glossaire::enTexte()]);
});
Flight::route('PUT /api/bureau/reglages', function () {
    verifierAcces('/bureau/reglages');
    repondreDocuments(function () {
        $x = corpsJson();
        if (is_array($x['pieces'] ?? null)) Visa::enregistrerPieces(array_filter($x['pieces'], 'is_array'));
        if (is_string($x['glossaire'] ?? null)) Glossaire::enregistrer($x['glossaire']);
        return ['ok' => true];
    });
});

Flight::route('GET /api/courriels/@id', function ($id) {
    $u = verifierAcces('/bureau');
    repondreDocuments(fn() => ['courriel' => Courriels::public(Courriels::lire($id, $u['id']))]);
});
Flight::route('POST /api/courriels/@id/envoyer', function ($id) {
    $u = verifierAcces('/bureau');
    repondreDocuments(function () use ($id, $u) {
        if (in_array('preparer_courriel', $GLOBALS['config']['agentOutilsDesactives'], true)) throw new ErreurAgent("Les e-mails sont désactivés par l'administrateur.", 403);
        $debut = microtime(true);
        $b = Courriels::envoyer($id, corpsJson(), $u);
        journalAgent()->noter($u, 'envoyer_courriel', "Envoyer un e-mail à {$b['clinique']}", 'fait (autorisé)', $b['candidat']['nom'], (int)((microtime(true) - $debut) * 1000));
        return ['courriel' => Courriels::public($b)];
    });
});
Flight::route('DELETE /api/courriels/@id', function ($id) {
    $u = verifierAcces('/bureau');
    repondreDocuments(function () use ($id, $u) { Courriels::supprimer($id, $u['id']); return ['ok' => true]; });
});
