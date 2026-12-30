<?php
// Port de src/reponses.js : lecture IMAP de la boîte de chaque candidat, rapprochement avec les envois,
// classement (IA ou mots-clés). Utilise l'extension native PHP imap (c-client), activée dans php.ini.
declare(strict_types=1);

require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/AccesCandidats.php';
require_once __DIR__ . '/Envoi.php';
require_once __DIR__ . '/Ia.php';

function fichierReponses(): string { global $config; return $config['dossierData'] . '/reponses.json'; }
function fichierEtatReponses(): string { global $config; return $config['dossierData'] . '/etat.json'; }
function lireReponses(): array { return lireJson(fichierReponses(), []); }
function sauverReponses(array $r): void { ecrireJson(fichierReponses(), $r); }
function lireEtatReponses(): array
{
    $defaut = ['derniereVerification' => null, 'derniereErreur' => null];
    try { return lireJson(fichierEtatReponses(), $defaut); } catch (Throwable $e) { return $defaut; }
}
function sauverEtatReponses(array $patch): void { ecrireJson(fichierEtatReponses(), array_merge(lireEtatReponses(), $patch)); }

const DOMAINES_GRATUITS = ['gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.fr', 'hotmail.com', 'hotmail.fr', 'outlook.com', 'outlook.fr',
    'live.com', 'live.fr', 'gmx.de', 'gmx.com', 'web.de', 'free.fr', 'orange.fr', 'wanadoo.fr', 'laposte.net', 'sfr.fr', 'icloud.com', 'msn.com'];

function classerMotsCles(string $objet, string $texte): array
{
    $t = sansAccents("$objet\n$texte");
    $refus = (bool)preg_match('/(malheureusement|regret|leider|absage|ne pouvons pas donner suite|ne sommes pas en mesure|candidature n\'a pas ete retenue|nicht berucksichtigen)/', $t);
    $entretien = (bool)preg_match('/(entretien|rendez-vous|rendez vous|vorstellungsgespr)/', $t);
    $docs = (bool)preg_match('/(document|pieces|unterlagen)/', $t);
    $accuse = (bool)preg_match('/(bien recu|eingangsbestatigung|accuse de reception|nous accusons reception|wir haben ihre bewerbung erhalten)/', $t);
    $demande = (bool)preg_match('/(envoyer|transmettre|veuillez|manquant|pouvez-vous|bitte|nachreichen|merci de|complementaire)/', $t);
    $categorie = 'Autre';
    if ($refus) $categorie = 'Refus';
    elseif ($entretien) $categorie = 'Entretien proposé';
    elseif ($accuse && (!$docs || !$demande)) $categorie = 'Accusé de réception';
    elseif ($docs) $categorie = 'Demande de documents';
    elseif ($accuse) $categorie = 'Accusé de réception';
    $morceaux = preg_split('/(?<=[.!?])\s/', trim(preg_replace('/\s+/', ' ', $texte)));
    $premiere = $morceaux[0] ?: $objet;
    return ['categorie' => $categorie, 'resume' => mb_substr($premiere, 0, 160)];
}

function classerReponse(string $objet, string $texte): array
{
    return classerAvecIA($objet, $texte) ?? classerMotsCles($objet, $texte);
}

function adresseDeReponse(string $s): string
{
    return preg_match('/[^\s<>"\',;]+@[^\s<>"\',;]+/', $s, $m) ? mb_strtolower($m[0]) : '';
}
function domaineReponse(string $e): string { return explode('@', $e)[1] ?? ''; }

function marquerAdresseInvalide(string $envoiId): void
{
    $envois = lireEnvois();
    foreach ($envois as &$e) {
        if ($e['id'] === $envoiId && empty($e['adresseInvalide'])) { $e['adresseInvalide'] = true; break; }
    }
    unset($e);
    sauverEnvois($envois);
}

// Cœur du suivi : décide si un message est une réponse, le classe et l'enregistre.
function traiterMessage(array $m): array
{
    $expediteur = adresseDeReponse($m['from'] ?? '');
    $reponses = lireReponses();
    if (!empty($m['messageId']) && count(array_filter($reponses, fn($r) => ($r['messageId'] ?? null) === $m['messageId']))) return ['statut' => 'deja'];
    $envois = array_values(array_filter(lireEnvois(), fn($e) => $e['statut'] === 'envoye'));
    $ids = array_values(array_filter(array_merge([$m['inReplyTo'] ?? null], $m['references'] ?? [])));
    $parLien = fn($e) => !empty($e['messageId']) && count(array_filter($ids, fn($i) => str_contains($i, $e['messageId']) || str_contains($e['messageId'], $i)));
    $recents = function (array $liste) { usort($liste, fn($a, $b) => strcmp($b['date'], $a['date'])); return $liste[0] ?? null; };

    if (preg_match('/^(mailer-daemon|postmaster)@/', $expediteur)) {
        $corps = sansAccents($m['texte'] ?? '');
        $envoi = null;
        foreach ($envois as $e) if ($parLien($e)) { $envoi = $e; break; }
        if (!$envoi) $envoi = $recents(array_values(array_filter($envois, fn($e) => str_contains($corps, sansAccents($e['email'])))));
        if (!$envoi) return ['statut' => 'ignore'];
        marquerAdresseInvalide($envoi['id']);
        return ['statut' => 'adresse_invalide', 'envoiId' => $envoi['id'], 'clinique' => $envoi['clinique']];
    }

    $envoi = null;
    foreach ($envois as $e) if ($parLien($e)) { $envoi = $e; break; }
    if (!$envoi && $expediteur && !in_array(domaineReponse($expediteur), DOMAINES_GRATUITS, true)) {
        $envoi = $recents(array_values(array_filter($envois, fn($e) => domaineReponse(mb_strtolower($e['email'])) === domaineReponse($expediteur))));
    }
    if (!$envoi) return ['statut' => 'ignore'];

    $c = classerReponse($m['subject'] ?? '', $m['texte'] ?? '');
    $reponse = [
        'id' => bin2hex(random_bytes(16)), 'envoiId' => $envoi['id'],
        'date' => $m['date'] ?? gmdate('Y-m-d\TH:i:s.v\Z'),
        'expediteur' => $expediteur, 'objet' => $m['subject'] ?: '(sans objet)',
        'extrait' => mb_substr(trim(preg_replace('/\s+/', ' ', (string)($m['texte'] ?? ''))), 0, 300),
        'texte' => mb_substr(trim((string)($m['texte'] ?? '')), 0, 8000), // en entier : l'assistant s'en sert pour préparer une réponse
        'categorie' => $c['categorie'], 'resume' => $c['resume'], 'saisieManuelle' => false, 'messageId' => $m['messageId'] ?? null,
    ];
    $reponses[] = $reponse;
    sauverReponses($reponses);
    return ['statut' => 'enregistre', 'reponse' => $reponse];
}

const CATEGORIES_MANUELLE = CATEGORIES_REPONSE; // alias (voir Ia.php)
function enregistrerManuelle(string $envoiId, string $categorie, string $resume, ?string $date): array
{
    $envoi = null;
    foreach (lireEnvois() as $e) if ($e['id'] === $envoiId) { $envoi = $e; break; }
    if (!$envoi) throw new Exception('Envoi introuvable.');
    if (!in_array($categorie, CATEGORIES_REPONSE, true)) throw new Exception('Catégorie inconnue. Choix : ' . implode(', ', CATEGORIES_REPONSE) . '.');
    $reponses = lireReponses();
    $reponse = [
        'id' => bin2hex(random_bytes(16)), 'envoiId' => $envoiId,
        'date' => $date ? date('Y-m-d\TH:i:s.v\Z', strtotime($date)) : gmdate('Y-m-d\TH:i:s.v\Z'),
        'expediteur' => 'saisie manuelle', 'objet' => 'Réponse saisie à la main',
        'extrait' => mb_substr($resume, 0, 300), 'categorie' => $categorie, 'resume' => trim($resume) ?: $categorie,
        'saisieManuelle' => true, 'messageId' => null,
    ];
    $reponses[] = $reponse;
    sauverReponses($reponses);
    return $reponse;
}

// ---------- Lecture de la boîte de réception (IMAP, via l'extension native imap) ----------
function messageErreurImap(string $erreur): string
{
    global $config;
    if (preg_match('/AUTHENTICATIONFAILED|Invalid credentials|authentication/i', $erreur)) {
        return "Connexion à la boîte de réception refusée : vérifiez l'adresse et le mot de passe d'application du candidat (et que l'accès « IMAP » est activé dans Gmail).";
    }
    return "Impossible de lire la boîte de réception ({$config['imapHote']}) : $erreur";
}

function lireUneBoiteImap(array $acces, array $envoisCandidat, array &$bilan): void
{
    global $config;
    $secure = $config['imapPort'] === 993 ? '/ssl' : '';
    $boite = "{{$config['imapHote']}:{$config['imapPort']}/imap$secure/novalidate-cert}INBOX";
    $flux = @imap_open($boite, $acces['email'], $acces['motDePasse'], 0, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
    if (!$flux) throw new Exception(imap_last_error() ?: 'connexion impossible');
    try {
        $depuis = min(array_map(fn($e) => strtotime($e['date']), $envoisCandidat)) - 86400;
        $critere = 'SINCE "' . date('d-M-Y', $depuis) . '"';
        $uids = imap_search($flux, $critere, SE_UID) ?: [];
        $connus = array_filter(array_map(fn($r) => $r['messageId'] ?? null, lireReponses()));
        sort($uids);
        $uids = array_slice($uids, -500);
        foreach ($uids as $uid) {
            $entete = @imap_fetchheader($flux, $uid, FT_UID);
            if ($entete === false) continue;
            if (preg_match('/^Message-ID:\s*(.+)$/mi', $entete, $m) && in_array(trim($m[1]), $connus, true)) continue;
            $corps = @imap_fetchbody($flux, $uid, '', FT_UID) ?: '';
            $structure = @imap_fetchstructure($flux, $uid, FT_UID);
            $texte = extraireTexteMime($flux, $uid, $structure);
            $info = @imap_headerinfo($flux, imap_msgno($flux, $uid));
            $de = $info && isset($info->from[0]) ? mb_strtolower(($info->from[0]->mailbox ?? '') . '@' . ($info->from[0]->host ?? '')) : '';
            $bilan['lus']++;
            if ($de === mb_strtolower($acces['email'])) continue;
            $sujet = $info->subject ?? '';
            if ($sujet && preg_match('/=\?/', $sujet)) $sujet = @iconv_mime_decode($sujet, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $sujet;
            $sujet = versUtf8((string)$sujet);
            $r = traiterMessage([
                'messageId' => $info->message_id ?? null, 'from' => $de, 'subject' => $sujet, 'texte' => $texte,
                'date' => isset($info->date) ? date('Y-m-d\TH:i:s.v\Z', strtotime($info->date)) : null,
                'inReplyTo' => $info->in_reply_to ?? null, 'references' => isset($info->references) ? preg_split('/\s+/', trim($info->references)) : [],
            ]);
            if ($r['statut'] === 'enregistre') $bilan['nouvelles']++;
            if ($r['statut'] === 'adresse_invalide') $bilan['adressesInvalides']++;
        }
    } finally {
        @imap_close($flux);
    }
}

function extraireTexteMime($flux, int $uid, $structure): string
{
    if (!$structure) return '';
    if (empty($structure->parts)) {
        $corps = @imap_fetchbody($flux, $uid, '1', FT_UID) ?: @imap_fetchbody($flux, $uid, '', FT_UID) ?: '';
        return decoderCorpsMime($corps, $structure);
    }
    foreach ($structure->parts as $i => $partie) {
        if (($partie->subtype ?? '') === 'PLAIN') {
            $corps = @imap_fetchbody($flux, $uid, (string)($i + 1), FT_UID) ?: '';
            return decoderCorpsMime($corps, $partie);
        }
    }
    foreach ($structure->parts as $i => $partie) {
        if (($partie->subtype ?? '') === 'HTML') {
            $corps = @imap_fetchbody($flux, $uid, (string)($i + 1), FT_UID) ?: '';
            return trim(preg_replace('/<[^>]+>/', ' ', decoderCorpsMime($corps, $partie)));
        }
    }
    return '';
}
function decoderCorpsMime(string $corps, $partie): string
{
    if (($partie->encoding ?? 0) === 3) $corps = base64_decode($corps);
    elseif (($partie->encoding ?? 0) === 4) $corps = quoted_printable_decode($corps);
    // Le jeu de caractères déclaré par le mail (souvent ISO-8859-1 chez les cliniques allemandes).
    $charset = '';
    foreach (array_merge($partie->parameters ?? [], $partie->dparameters ?? []) as $p) {
        if (strtolower($p->attribute ?? '') === 'charset') { $charset = (string)$p->value; break; }
    }
    return versUtf8((string)$corps, $charset);
}

function verifierBoite(): array
{
    global $config;
    if (essaiLocal()) return ['lus' => 0, 'nouvelles' => 0, 'adressesInvalides' => 0, 'message' => "Version d'essai : les boîtes mail ne sont pas lues. Vous pouvez saisir une réponse à la main."];
    if (!function_exists('imap_open')) throw new Exception("La lecture des boîtes mail n'est pas disponible sur cet ordinateur (extension « imap » absente).");
    $envoyes = array_values(array_filter(lireEnvois(), fn($e) => $e['statut'] === 'envoye' && $e['mode'] === 'smtp'));
    $parCandidat = [];
    foreach ($envoyes as $e) $parCandidat[$e['candidat']][] = $e;
    $boites = [];
    foreach ($parCandidat as $id => $liste) {
        $acces = lireAcces($id);
        if (!empty($acces['email']) && !empty($acces['motDePasse'])) $boites[] = ['id' => $id, 'nom' => $liste[0]['candidatNom'], 'acces' => $acces, 'envois' => $liste];
    }
    if (!count($boites)) {
        sauverEtatReponses(['derniereVerification' => gmdate('Y-m-d\TH:i:s.v\Z'), 'derniereErreur' => null]);
        return ['lus' => 0, 'nouvelles' => 0, 'adressesInvalides' => 0, 'message' => 'Aucune candidature envoyée à suivre.'];
    }
    $bilan = ['lus' => 0, 'nouvelles' => 0, 'adressesInvalides' => 0];
    $erreurs = [];
    foreach ($boites as $b) {
        try { lireUneBoiteImap($b['acces'], $b['envois'], $bilan); } catch (Throwable $e) { $erreurs[] = "{$b['nom']} : " . messageErreurImap($e->getMessage()); }
    }
    sauverEtatReponses(['derniereVerification' => gmdate('Y-m-d\TH:i:s.v\Z'), 'derniereErreur' => count($erreurs) ? implode(' | ', $erreurs) : null]);
    if (count($erreurs) === count($boites)) throw new Exception(implode(' | ', $erreurs));
    if (count($erreurs)) $bilan['message'] = 'Boîtes lues : ' . (count($boites) - count($erreurs)) . ' sur ' . count($boites) . '. Problème : ' . implode(' | ', $erreurs);
    return $bilan;
}
