<?php
// Port de src/envoi.js : file d'envoi SMTP (PHPMailer), par candidat vers une liste de cliniques.
// Différence par rapport à Node : la file continue en tâche de fond APRÈS la réponse HTTP grâce à
// ignore_user_abort() (le process PHP garde la main après que le navigateur a reçu sa réponse) ;
// l'état est dans un fichier (data/envoi-etat.json) au lieu d'une variable en mémoire.
declare(strict_types=1);

require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/AccesCandidats.php';
require_once __DIR__ . '/Candidats.php';
require_once __DIR__ . '/Cliniques.php';
require_once __DIR__ . '/LettrePdf.php';

class ErreurEnvoi extends Exception
{
    public int $statusCode;
    public function __construct(string $message, int $status = 400) { parent::__construct($message); $this->statusCode = $status; }
}

function dossierLettresEnvoyees(): string { global $config; return $config['dossierData'] . '/lettres-envoyees'; }
function sansInterditsFichier(?string $t): string
{
    $t = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]/', ' ', (string)($t ?? ''));
    $t = trim(preg_replace('/\s+/', ' ', $t));
    return mb_substr($t, 0, 80) ?: 'sans nom';
}
// Modèle imposé : Motivation_nom du candidat_année_mois_jour_heure_minute.
function sauverCopieLettre(array $candidat, string $contenu): string
{
    $nomDossier = sansInterditsFichier($candidat['nomDossier'] ?? $candidat['nom']);
    $dossier = dossierLettresEnvoyees() . '/' . $nomDossier;
    if (!is_dir($dossier)) mkdir($dossier, 0777, true);
    $base = 'Motivation_' . sansInterditsFichier($candidat['nom']) . '_' . date('Y_m_d_H_i');
    $nom = "$base.pdf";
    $i = 2;
    while (file_exists("$dossier/$nom")) { $nom = "$base ($i).pdf"; $i++; }
    file_put_contents("$dossier/$nom", $contenu);
    // Copie tout de suite sur l'espace web (dossier "candidatures" du candidat) : immédiat à chaque
    // envoi, pas besoin d'attendre une synchro périodique. Jamais bloquant pour l'envoi lui-même.
    try { televerserFichierDistant("candidats/$nomDossier/candidatures/$nom", $contenu); } catch (Throwable $e) { /* pas bloquant */ }
    return "$nomDossier/$nom";
}

function fichierEnvois(): string { global $config; return $config['dossierData'] . '/envois.json'; }
function lireEnvois(): array { return lireJson(fichierEnvois(), []); }
function sauverEnvois(array $e): void { ecrireJson(fichierEnvois(), $e); }

function fichierEtatEnvoi(): string { global $config; return $config['dossierData'] . '/envoi-etat.json'; }
function fichierArretEnvoi(): string { global $config; return $config['dossierData'] . '/envoi-arret.flag'; }

function lireEtatEnvoi(): array
{
    return lireJson(fichierEtatEnvoi(), ['actif' => false, 'arret' => false, 'total' => 0, 'termine' => 0, 'lignes' => [], 'erreur' => null, 'debut' => null]);
}
function ecrireEtatEnvoi(array $e): void { ecrireJson(fichierEtatEnvoi(), $e); }

function estAujourdhui(string $iso): bool { return substr($iso, 0, 10) === date('Y-m-d'); }
// Limite du jour : comptée PAR CANDIDAT (chacun envoie depuis sa propre boîte Gmail). Sans candidat :
// total de tous les candidats (affichage seulement).
function envoyesAujourdhui(?string $candidatId = null): int
{
    return count(array_filter(lireEnvois(), fn($e) => $e['statut'] === 'envoye' && $e['mode'] === 'smtp' && estAujourdhui($e['date'])
        && ($candidatId === null || $e['candidat'] === $candidatId)));
}

function progressionEnvoi(): array
{
    global $config;
    $e = lireEtatEnvoi();
    unset($e['reveil']);
    $e['mode'] = 'smtp';
    $e['envoyesAujourdhui'] = envoyesAujourdhui();
    $e['limiteJour'] = $config['limiteJour'];
    return $e;
}

function arreterEnvoi(): bool
{
    $e = lireEtatEnvoi();
    if (!$e['actif']) return false;
    file_put_contents(fichierArretEnvoi(), '1');
    return true;
}

// Document joint à CHAQUE candidature (cité dans le 3e paragraphe de la lettre). Rangé dans
// "maquettes_document" sur l'espace web : un poste qui ne l'a pas encore le télécharge au 1er envoi.
const ANNEXE_COMMUNE = 'Gewinnung und Integration internationaler Azubi-Pflegefachkraefte.pdf';
function cheminAnnexeCommune(): string
{
    global $config;
    $local = $config['dossierData'] . '/maquettes_document/' . ANNEXE_COMMUNE;
    if (!is_file($local)) {
        try {
            $contenu = telechargerFichierDistant('maquettes_document/' . ANNEXE_COMMUNE);
        } catch (Throwable $e) {
            throw new ErreurEnvoi('Pièce jointe commune « ' . ANNEXE_COMMUNE . ' » introuvable (ni sur ce poste, ni sur l\'espace web) : envoi annulé.', 409);
        }
        if (!is_dir(dirname($local))) mkdir(dirname($local), 0777, true);
        file_put_contents($local, $contenu);
    }
    return $local;
}

// Prépare le message pour une clinique : objet, texte et pièces jointes (jamais la fiche).
function composerMessage(array $candidat, array $redaction, array $clinique, array $dossier): array
{
    $nom = $clinique['nom'];
    $lettre = genererLettrePdf(['fiche' => $dossier['fiche'], 'clinique' => $nom, 'objet' => $redaction['objet'], 'lettre' => $redaction['lettre']]);
    $pieces = [['nom' => nomFichierLettre($dossier['fiche']), 'contenu' => $lettre]];
    // Ordre imposé : Anschreiben (ci-dessus), Lebenslauf, Abitur, Abitur_Übersetzung, Sprachzertifikat, Reisepass.
    foreach (['cv', 'bac', 'traduction', 'langue', 'passeport'] as $type) {
        $chemin = cheminDocument($candidat, $type);
        // Nom imposé (Abitur, Sprachzertifikat...), quel que soit le nom du fichier sur ce poste.
        if ($chemin) $pieces[] = ['nom' => NOMS_FICHIERS_DOC[$type] . strtolower('.' . pathinfo($chemin, PATHINFO_EXTENSION)), 'chemin' => $chemin];
    }
    $pieces[] = ['nom' => ANNEXE_COMMUNE, 'chemin' => cheminAnnexeCommune()];
    $corps = remplacerClinique(corpsEmailFixe($dossier['fiche'], array_column($pieces, 'nom')), $nom);
    return ['sujet' => remplacerClinique($redaction['objet'], $nom), 'texte' => $corps, 'pieces' => $pieces];
}

function expedier(\PHPMailer\PHPMailer\PHPMailer $mail, array $candidat, array $dossier, array $message, string $destinataire): string
{
    $nomCandidat = trim(($dossier['fiche']['prenom'] ?? '') . ' ' . ($dossier['fiche']['nom'] ?? '')) ?: $candidat['nom'];
    $adresse = emailEnvoi($candidat['id']);
    $mail->setFrom($adresse, $nomCandidat);
    $mail->addReplyTo($adresse, $nomCandidat);
    $mail->addAddress($destinataire);
    $mail->Subject = $message['sujet'];
    $mail->Body = $message['texte'];
    $mail->isHTML(false);
    foreach ($message['pieces'] as $p) {
        if (isset($p['contenu'])) $mail->addStringAttachment($p['contenu'], $p['nom']);
        else $mail->addAttachment($p['chemin'], $p['nom']);
    }
    if (essaiLocal()) {
        if (!$mail->preSend()) throw new Exception($mail->ErrorInfo);
        BaseLocale::deposerEmail($mail->getSentMIMEMessage(), $destinataire);
        return (string)$mail->getLastMessageID();
    }
    if (!$mail->send()) throw new Exception($mail->ErrorInfo);
    return (string)$mail->getLastMessageID();
}

// Lance l'envoi d'un candidat à une liste de cliniques, puis répond immédiatement : la suite continue
// en tâche de fond grâce à ignore_user_abort() (le navigateur n'attend pas la fin de tous les envois).
function lancerEnvoi(string $candidatId, array $cliniqueIds, bool $renvoyer, ?int $pauseSecondes, ?string $phaseId = null): array
{
    global $config;
    $etatCourant = lireEtatEnvoi();
    if ($etatCourant['actif']) throw new ErreurEnvoi('Un envoi est déjà en cours.', 409);
    $candidat = trouverCandidat($candidatId);
    if (!$candidat) throw new ErreurEnvoi('Candidat introuvable.', 404);
    if (in_array($candidat['situation'], ['gele', 'archive'], true)) {
        throw new ErreurEnvoi("{$candidat['nom']} est " . mb_strtolower($candidat['situationLibelle']) . " : rétablissez-le avant de l'envoyer.", 409);
    }
    $redaction = lireRedaction($candidat['id']);
    if (!$redaction || ($redaction['statut'] ?? null) !== 'validee') throw new ErreurEnvoi("Envoi refusé : la lettre de ce candidat n'est pas validée.", 409);
    if (count($candidat['manquants'])) throw new ErreurEnvoi('Documents manquants : ' . implode(', ', $candidat['manquants']) . '.', 409);
    if (!count($cliniqueIds)) throw new ErreurEnvoi('Aucune clinique sélectionnée.');

    $cliniques = lireCliniques()['cliniques'];
    $choisies = array_values(array_filter(array_map(fn($id) => array_values(array_filter($cliniques, fn($c) => $c['id'] === $id))[0] ?? null, $cliniqueIds)));
    $aEnvoyer = array_values(array_filter($choisies, fn($c) => $c['valide'] && $c['actif']));
    if (!count($aEnvoyer)) throw new ErreurEnvoi(count($choisies) ? 'Les cliniques choisies sont désactivées ou ont un e-mail invalide.' : 'Cliniques introuvables : actualisez la liste.');

    $modeActuel = 'smtp';
    $deja = array_map(fn($e) => mb_strtolower($e['email']), array_values(array_filter(lireEnvois(), fn($e) => $e['candidat'] === $candidat['id'] && $e['statut'] === 'envoye' && $e['mode'] === $modeActuel)));
    $bloquees = $renvoyer ? [] : array_values(array_filter($aEnvoyer, fn($c) => in_array(mb_strtolower($c['email']), $deja, true)));
    $file = array_values(array_filter($aEnvoyer, fn($c) => !in_array($c, $bloquees, true)));
    if (!count($file)) {
        throw new ErreurEnvoi("Envoi bloqué (doublon) : {$candidat['nom']} a déjà envoyé sa candidature à " . (count($bloquees) === 1 ? 'cette clinique' : 'ces cliniques') . '. Cochez « Renvoyer quand même » pour insister.', 409);
    }
    $restant = $config['limiteJour'] - envoyesAujourdhui($candidat['id']);
    if ($restant <= 0) throw new ErreurEnvoi("Limite de {$config['limiteJour']} e-mails par jour atteinte pour {$candidat['nom']} : reprenez demain.", 429);

    try { transportCandidat($candidat['id']); } catch (ErreurAcces $e) { throw new ErreurEnvoi($e->getMessage(), 409); }
    $pause = max(0, $pauseSecondes ?? $config['pauseSecondes']);
    $dossier = lireDossierCandidat($candidat);

    @unlink(fichierArretEnvoi());
    $lignes = array_merge(
        array_map(fn($c) => ['clinique' => $c['nom'], 'email' => $c['email'], 'statut' => 'attente', 'detail' => ''], $file),
        array_map(fn($c) => ['clinique' => $c['nom'], 'email' => $c['email'], 'statut' => 'ignore', 'detail' => 'Déjà envoyé – ignoré (doublon)'], $bloquees)
    );
    ecrireEtatEnvoi(['actif' => true, 'arret' => false, 'total' => count($file) + count($bloquees), 'termine' => count($bloquees), 'lignes' => $lignes, 'erreur' => null, 'debut' => gmdate('Y-m-d\TH:i:s.v\Z')]);

    // Sous Apache classique (mod_php, sans PHP-FPM), il n'existe pas de moyen propre de répondre au
    // navigateur puis de continuer dans le MÊME process. On lance donc un vrai second processus PHP
    // (détaché, en ligne de commande) qui fait l'envoi : la requête web, elle, répond tout de suite.
    $job = ['candidatId' => $candidat['id'], 'redaction' => $redaction, 'file' => $file, 'bloquees' => $bloquees, 'pause' => $pause, 'restant' => $restant, 'phaseId' => $phaseId];
    $fichierJob = tempnam($config['dossierData'], 'envoi-job-') . '.json';
    file_put_contents($fichierJob, json_encode($job));
    lancerProcessusDetache([cheminPhpCli(), RACINE . '/cli/envoyer-lot.php', $fichierJob]);

    return progressionEnvoi();
}

// Lance un script PHP en processus détaché (ne bloque pas, continue même après la fin de la requête web).
function lancerProcessusDetache(array $commande): void
{
    if (stripos(PHP_OS, 'WIN') === 0) {
        $args = implode(' ', array_map(fn($a) => '"' . str_replace('"', '""', $a) . '"', $commande));
        pclose(popen("start /B \"\" $args", 'r'));
    } else {
        $args = implode(' ', array_map('escapeshellarg', $commande));
        exec("$args > /dev/null 2>&1 &");
    }
}

// Exécute réellement la file d'envoi (appelé depuis cli/envoyer-lot.php, en processus séparé).
function executerFileEnvoi(array $job): void
{
    global $config;
    $candidat = trouverCandidat($job['candidatId']);
    $redaction = $job['redaction'];
    $file = $job['file'];
    $pause = $job['pause'];
    $restant = $job['restant'];
    $phaseId = $job['phaseId'];
    $dossier = lireDossierCandidat($candidat);

    $envoyesDansCetteFile = 0;
    try {
        for ($i = 0; $i < count($file); $i++) {
            $clinique = $file[$i];
            $etat = lireEtatEnvoi();
            if (file_exists(fichierArretEnvoi())) { $etat['lignes'][$i]['statut'] = 'arrete'; $etat['lignes'][$i]['detail'] = 'Arrêté'; ecrireEtatEnvoi($etat); continue; }
            if ($envoyesDansCetteFile >= $restant) {
                $etat['lignes'][$i]['statut'] = 'arrete';
                $etat['lignes'][$i]['detail'] = "Limite de {$config['limiteJour']} e-mails par jour atteinte pour ce candidat";
                $etat['erreur'] = "Limite de {$config['limiteJour']} e-mails par jour atteinte pour ce candidat : les cliniques restantes seront contactées demain.";
                ecrireEtatEnvoi($etat);
                continue;
            }
            $etat['lignes'][$i]['statut'] = 'en_cours';
            ecrireEtatEnvoi($etat);
            $enregistrement = [
                'id' => bin2hex(random_bytes(16)), 'candidat' => $candidat['id'], 'candidatNom' => $candidat['nom'], 'clinique' => $clinique['nom'],
                'email' => $clinique['email'], 'date' => gmdate('Y-m-d\TH:i:s.v\Z'), 'messageId' => null, 'mode' => 'smtp',
                'statut' => 'erreur', 'erreur' => null, 'phase' => $phaseId,
            ];
            try {
                $message = composerMessage($candidat, $redaction, $clinique, $dossier);
                $mail = transportCandidat($candidat['id']);
                $messageId = expedier($mail, $candidat, $dossier, $message, $clinique['email']);
                $enregistrement['messageId'] = $messageId ?: null;
                $enregistrement['statut'] = 'envoye';
                try { $enregistrement['fichierLettre'] = sauverCopieLettre($candidat, $message['pieces'][0]['contenu']); } catch (Throwable $e) { $enregistrement['erreurCopie'] = $e->getMessage(); }
                $etat = lireEtatEnvoi();
                $etat['lignes'][$i]['statut'] = 'envoye';
                $etat['lignes'][$i]['detail'] = 'Envoyé';
                $envoyesDansCetteFile++;
            } catch (Throwable $e) {
                $enregistrement['erreur'] = $e->getMessage();
                $etat = lireEtatEnvoi();
                $etat['lignes'][$i]['statut'] = 'erreur';
                $etat['lignes'][$i]['detail'] = $e->getMessage();
            }
            $tous = lireEnvois();
            $tous[] = $enregistrement;
            sauverEnvois($tous);
            $etat['termine'] = ($etat['termine'] ?? 0) + 1;
            ecrireEtatEnvoi($etat);
            if ($i < count($file) - 1 && !file_exists(fichierArretEnvoi()) && $pause > 0) sleep((int)$pause);
        }
    } catch (Throwable $e) {
        $etat = lireEtatEnvoi(); $etat['erreur'] = $e->getMessage(); ecrireEtatEnvoi($etat);
    } finally {
        $etat = lireEtatEnvoi(); $etat['actif'] = false; $etat['arret'] = false; ecrireEtatEnvoi($etat);
        @unlink(fichierArretEnvoi());
    }
}
