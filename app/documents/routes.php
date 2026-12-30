<?php
// Adresses des pages « Modèles de documents », de l'onglet « Documents à remplir » du candidat et des réglages Google Drive.
declare(strict_types=1);

require_once __DIR__ . '/Enregistrement.php';

function repondreDocuments(callable $fn, int $statut = 200): void
{
    @ini_set('memory_limit', '512M'); // un PDF de 20 Mo est encodé et relu plusieurs fois
    @set_time_limit(300);
    try { Flight::json($fn(), $statut); }
    catch (ErreurDocument|ErreurCandidat|ErreurAgent $e) { erreurApi($e->statusCode, $e->getMessage()); }
    catch (ErreurCertificat $e) { throw $e; }
    catch (RuntimeException $e) { error_log("Documents : $e"); erreurApi(502, get_class($e) === 'RuntimeException' ? $e->getMessage() : "Une erreur imprévue s'est produite."); }
}
function sortirPdf(callable $octets, string $nom): void
{
    repondreDocuments(function () use ($octets, $nom) {
        $pdf = $octets();
        header('Content-Type: application/pdf');
        header('Cache-Control: no-store');
        header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($nom));
        echo $pdf;
        exit;
    });
}
function fichierEnvoi(string $id): string
{
    if (!preg_match('/^[a-f0-9]{24}$/', $id)) throw new ErreurDocument('Envoi inconnu.', 404);
    return Brouillons::dossier() . "/envoi-$id.pdf";
}
function lireEnvoi(string $id): string
{
    $f = fichierEnvoi($id);
    if (!is_file($f)) throw new ErreurDocument('Le fichier envoyé est introuvable : choisissez-le de nouveau.', 404);
    return (string)file_get_contents($f);
}
function texteRecu(array $corps, string $cle): string { return is_string($corps[$cle] ?? null) ? $corps[$cle] : ''; }

// Commun à la fiche du candidat et à la conversation : enregistre les informations à garder, puis prépare le document.
function preparerDepuisEcran(array $corps, array $u): array
{
    $c = candidatOu404(texteRecu($corps, 'candidat'));
    $m = ModelesDocuments::trouver(texteRecu($corps, 'modele'));
    $reponses = array_map(fn($v) => mb_substr(trim((string)$v), 0, 1000), array_filter((array)($corps['reponses'] ?? []), 'is_scalar'));
    if (!empty($corps['garder'])) {
        $perso = [];
        foreach ($reponses as $k => $v) if (str_starts_with((string)$k, 'perso:') && $v !== '') $perso[substr($k, 6)] = $v;
        if ($perso) Valeurs::enregistrerPerso($c['id'], $perso);
    }
    return Brouillons::preparer($m, $c, $reponses, $u['id']);
}

// ---------- Modèles ----------
Flight::route('GET /api/documents/modeles', function () {
    verifierAcces('/documents');
    repondreDocuments(fn() => ['modeles' => ModelesDocuments::lister(true), 'champs' => ModelesDocuments::champs(), 'infos' => array_map(fn($c) => ['id' => $c[0], 'libelle' => $c[1]], CHAMPS_INFOS),
        'categories' => ModelesDocuments::CATEGORIES, 'formats' => Valeurs::FORMATS_DATE]);
});
// Le PDF arrive en morceaux : la limite d'envoi de PHP est de 8 Mo sur les postes déjà installés.
Flight::route('POST /api/documents/envois/@id', function ($id) {
    verifierAcces('/documents');
    repondreDocuments(function () use ($id) {
        $f = fichierEnvoi($id);
        clearstatcache();
        $taille = is_file($f) ? filesize($f) : 0;
        if ((int)($_SERVER['HTTP_X_POSITION'] ?? -1) !== $taille) throw new ErreurDocument("L'envoi du fichier a été interrompu : choisissez-le de nouveau.", 409);
        $morceau = (string)file_get_contents('php://input');
        if ($morceau === '') throw new ErreurDocument('Fichier vide.');
        if ($taille + strlen($morceau) > ModelesDocuments::TAILLE_MAX) { @unlink($f); throw new ErreurDocument('Ce PDF dépasse 20 Mo.', 413); }
        file_put_contents($f, $morceau, FILE_APPEND | LOCK_EX);
        return ['ok' => true];
    });
});
Flight::route('POST /api/documents/modeles', function () {
    $u = verifierAcces('/documents');
    repondreDocuments(function () use ($u) {
        $c = corpsJson();
        $m = ModelesDocuments::creer(texteRecu($c, 'nom'), texteRecu($c, 'categorie'), lireEnvoi(texteRecu($c, 'envoi')), (array)($c['zones'] ?? []), $u);
        @unlink(fichierEnvoi($c['envoi']));
        return ['modele' => $m];
    }, 201);
});
Flight::route('PUT /api/documents/modeles/@id', function ($id) {
    verifierAcces('/documents');
    repondreDocuments(function () use ($id) { $c = corpsJson(); return ['modele' => ModelesDocuments::modifier($id, texteRecu($c, 'nom'), texteRecu($c, 'categorie'), (array)($c['zones'] ?? []))]; });
});
Flight::route('POST /api/documents/modeles/@id/archive', function ($id) {
    verifierAcces('/documents');
    repondreDocuments(function () use ($id) { ModelesDocuments::archiver($id, !empty(corpsJson()['archive'])); return ['ok' => true]; });
});
Flight::route('GET /api/documents/modeles/@id/pdf', function ($id) {
    verifierAcces('/documents');
    sortirPdf(fn() => ModelesDocuments::pdf(ModelesDocuments::trouver($id)), 'modele.pdf');
});
Flight::route('POST /api/documents/exemple', function () {
    verifierAcces('/documents');
    sortirPdf(function () {
        $c = corpsJson();
        $id = texteRecu($c, 'modele');
        $fond = $id !== '' ? ModelesDocuments::pdf(ModelesDocuments::trouver($id)) : lireEnvoi(texteRecu($c, 'envoi'));
        return Remplisseur::exemple($fond, ModelesDocuments::controler(texteRecu($c, 'nom'), texteRecu($c, 'categorie'), (array)($c['zones'] ?? []), count(ModelesDocuments::controlerPdf($fond)), $id ?: null));
    }, 'exemple.pdf');
});
Flight::route('POST /api/documents/champs', function () {
    verifierAcces('/documents');
    repondreDocuments(fn() => ['champ' => ModelesDocuments::ajouterChamp(texteRecu(corpsJson(), 'libelle'))], 201);
});

// ---------- Candidat : informations ajoutées, signature, documents remplis ----------
Flight::route('GET /api/candidats/@id/formulaires', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(fn() => ['champs' => ModelesDocuments::champs(), 'perso' => (object)Valeurs::perso($c['id']), 'signature' => Signatures::etat($c['id']),
        'modeles' => array_map(fn($m) => ['id' => $m['id'], 'nom' => $m['nom']], ModelesDocuments::lister()), 'documents' => Enregistrement::lister($c['id'])]);
});
Flight::route('PUT /api/candidats/@id/infos-perso', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(function () use ($c) { Valeurs::enregistrerPerso($c['id'], (array)(corpsJson()['valeurs'] ?? [])); return ['ok' => true]; });
});
Flight::route('POST /api/candidats/@id/signature', function ($id) {
    $u = verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(function () use ($c, $u) { Signatures::enregistrer($c['id'], (string)file_get_contents('php://input'), ($_SERVER['HTTP_X_ACCORD'] ?? '') === '1', $u); return Signatures::etat($c['id']); }, 201);
});
Flight::route('DELETE /api/candidats/@id/signature', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(function () use ($c) { Signatures::supprimer($c['id']); return ['ok' => true]; });
});
Flight::route('GET /api/candidats/@id/signature', function ($id) {
    verifierAcces('/candidats');
    $c = candidatOu404($id);
    repondreDocuments(function () use ($c) {
        $png = Signatures::png($c['id']);
        header('Content-Type: image/png');
        header('Cache-Control: no-store');
        echo $png;
        exit;
    });
});

// ---------- Remplir ----------
Flight::route('POST /api/documents/preparer', function () {
    $u = verifierAcces('/documents');
    repondreDocuments(fn() => preparerDepuisEcran(corpsJson(), $u), 201);
});
// Un brouillon préparé par l'assistant n'a pas d'auteur : c'est la conversation, privée, qui en protège l'identifiant.
function brouillonPour(string $id, array $u): array
{
    $b = Brouillons::lire($id);
    if ($b['auteur'] !== '' && $b['auteur'] !== $u['id']) throw new ErreurDocument('Document préparé introuvable.', 404);
    return $b;
}
Flight::route('GET /api/documents/brouillons/@id/pdf', function ($id) {
    $u = verifierAcces('/documents');
    sortirPdf(fn() => Brouillons::pdf(brouillonPour($id, $u)), 'apercu.pdf');
});
Flight::route('POST /api/documents/brouillons/@id/enregistrer', function ($id) {
    $u = verifierAcces('/documents');
    repondreDocuments(function () use ($id, $u) {
        try { brouillonPour($id, $u); } catch (ErreurDocument $e) { Enregistrement::trouver($id); } // déjà enregistré : même réponse
        return ['document' => Enregistrement::enregistrer($id, texteRecu(corpsJson(), 'empreinte'), $u)];
    }, 201);
});
Flight::route('DELETE /api/documents/brouillons/@id', function ($id) {
    $u = verifierAcces('/documents');
    repondreDocuments(function () use ($id, $u) { brouillonPour($id, $u); Brouillons::supprimer($id); return ['ok' => true]; });
});
Flight::route('GET /api/documents/remplis/@id/pdf', function ($id) {
    verifierAcces('/documents');
    $d = null;
    try { $d = Enregistrement::trouver($id); } catch (ErreurDocument $e) { erreurApi(404, $e->getMessage()); }
    sortirPdf(fn() => Enregistrement::pdf($d), $d['nom']);
});

// ---------- Google Drive (administrateur) ----------
function retourDrive(): string { return 'http://' . $_SERVER['HTTP_HOST'] . '/api/drive/retour'; }
function etatDrive(): array
{
    $l = Enregistrement::lister();
    $nb = fn(string ...$e) => count(array_filter($l, fn($d) => $d['poste'] === gethostname() && in_array($d['drive']['etat'], $e, true)));
    return Drive::etat() + ['retour' => retourDrive(), 'attente' => $nb('attente'), 'aCopier' => $nb('attente', 'non_connecte', 'echec')];
}
Flight::route('GET /api/drive', function () { verifierAcces('/drive'); repondreDocuments(fn() => etatDrive()); });
Flight::route('PUT /api/drive', function () {
    verifierAcces('/drive');
    repondreDocuments(function () { $c = corpsJson(); Drive::enregistrerIdentifiants(texteRecu($c, 'client'), texteRecu($c, 'secret')); return etatDrive(); });
});
Flight::route('POST /api/drive/connexion', function () { verifierAcces('/drive'); repondreDocuments(fn() => ['adresse' => Drive::adresseConnexion(retourDrive())]); });
Flight::route('DELETE /api/drive', function () { verifierAcces('/drive'); repondreDocuments(function () { Drive::deconnecter(); return etatDrive(); }); });
Flight::route('POST /api/drive/copier', function () { verifierAcces('/drive'); repondreDocuments(fn() => ['copies' => Enregistrement::reprendreCopies(true)] + etatDrive()); });
// Google renvoie le navigateur ici. Page très simple : ni script ni donnée reçue de l'extérieur.
Flight::route('GET /api/drive/retour', function () {
    verifierAcces('/drive');
    try { Drive::terminerConnexion((string)($_GET['state'] ?? ''), (string)($_GET['code'] ?? '')); $t = 'Google Drive est connecté.'; }
    catch (RuntimeException $e) { $t = $e->getMessage(); }
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><title>Google Drive</title><body style="font:17px system-ui;margin:15vh auto;max-width:560px;padding:0 20px"><p>' . htmlspecialchars($t) . '</p><p>Vous pouvez fermer cet onglet et revenir aux Réglages.</p></body></html>';
    exit;
});
