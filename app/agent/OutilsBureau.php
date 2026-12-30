<?php
// Outils « bureau » de l'assistant : visa, e-mails aux cliniques, traduction, bilans, tâches du jour.
// Aucun n'envoie ni ne modifie : l'envoi d'un e-mail se fait par un bouton, après relecture.
declare(strict_types=1);

require_once __DIR__ . '/OutilsCandidats.php';
require_once __DIR__ . '/../documents/Enregistrement.php';
require_once __DIR__ . '/../services/Statistiques.php';
require_once __DIR__ . '/../bureau/Visa.php';
require_once __DIR__ . '/../bureau/Courriels.php';
require_once __DIR__ . '/../bureau/Rapports.php';
require_once __DIR__ . '/../bureau/AFaire.php';

final class OutilsBureau
{
    private static function ref(array $c): array { return ['id' => $c['id'], 'nom' => $c['nom']]; }

    // Demandes dont le sens est certain : elles vont droit à l'outil, sans passer par le modèle.
    public static function appelsDirects(string $texte): array
    {
        $coupes = $GLOBALS['config']['agentOutilsDesactives'];
        // Une traduction : le texte collé n'est jamais lu comme une demande.
        if (Traduction::demande($texte) !== null && !in_array('traduire', $coupes, true)) return [['nom' => 'traduire', 'arguments' => []]];
        if (preg_match("/^(?:que|qu'est[- ]ce que) (?:sais[- ]tu|peux[- ]tu|tu (?:sais|peux)) faire ?\\??$/", sansAccents($texte))) return [['nom' => 'expliquer_aide', 'arguments' => []]];
        // Clinique choisie d'un clic (ou phrase de même forme) : candidat et clinique sont déjà connus.
        if (preg_match('/^Prépare un e-mail de (.{2,200}?) à (.{2,200}?) : .{15}/su', $texte, $x) && !in_array('preparer_courriel', $coupes, true)) return [['nom' => 'preparer_courriel', 'arguments' => ['candidat' => $x[1], 'clinique' => $x[2]]]];
        return [];
    }

    private static function aide(): Resultat
    {
        return new Resultat("Je peux chercher un candidat, montrer sa fiche, ses documents et son historique, contrôler les dossiers et le visa, faire rédiger une lettre de motivation, remplir et signer un formulaire PDF, préparer un e-mail à une clinique, traduire entre le français et l'allemand, faire un bilan et vous dire ce qui est à faire. Rien n'est envoyé ni enregistré sans votre accord.");
    }

    private static function visa(array $a): Resultat
    {
        $c = OutilsCandidats::un($a['candidat'], 'Où en est le dossier de visa de %s ?');
        if ($c instanceof Resultat) return $c;
        $v = Visa::etat($c);
        $par = [];
        foreach ($v['pieces'] as $p) $par[$p['code']][] = $p['libelle'] . ($p['fin'] !== '' && $p['code'] !== 'ok' ? ' (' . date('d/m/Y', strtotime($p['fin'])) . ')' : '');
        $phrases = [];
        foreach (['manquant' => 'Il manque', 'expire' => 'Périmé', 'bientot' => 'Bientôt périmé', 'date' => 'Date de fin à saisir'] as $k => $debut) if (!empty($par[$k])) $phrases[] = "$debut : " . implode(', ', $par[$k]) . '.';
        return new Resultat("Dossier de visa de {$c['nom']}. " . ($phrases ? implode(' ', $phrases) : 'Toutes les pièces de la liste sont là.') . " Pour cocher une pièce, ouvrez l'onglet « Visa » du candidat.",
            [['type' => 'tableau', 'titre' => "Dossier de visa de {$c['nom']}", 'source' => 'Onglet « Visa » du candidat', 'colonnes' => ['Pièce', 'État', 'Fin de validité'],
                'lignes' => array_map(fn($p) => [$p['libelle'], $p['etat'], $p['fin'] !== '' ? date('d/m/Y', strtotime($p['fin'])) : ''], $v['pieces'])]], self::ref($c));
    }

    private static function traduire(): Resultat
    {
        $x = Traduction::demande(Contexte::$demande);
        if (!$x) return new Resultat('Collez le texte à traduire après deux-points, par exemple : « Traduis en allemand : … ». Je traduis entre le français et l\'allemand.', question: true);
        $r = Traduction::traduire($x[0], $x[1]);
        return new Resultat('Voici la traduction en ' . ($x[1] === 'allemand' ? 'allemand' : 'français') . '. Relisez-la avant de l\'utiliser : ce n\'est pas une traduction assermentée.', [['type' => 'traduction', 'texte' => $r['texte'], 'alertes' => $r['alertes']]]);
    }

    private static function courriel(array $a): Resultat
    {
        // La demande est reprise mot pour mot : le modèle ne choisit que le candidat et la clinique.
        $demande = trim(preg_replace('/^Prépare un e-mail de .{1,200}? à .{1,200}? : /u', '', Contexte::$demande));
        $court = mb_substr($demande, 0, 1500);
        $c = OutilsCandidats::un($a['candidat'], 'Prépare un e-mail de %s à une clinique : ' . str_replace('%', '%%', $court));
        if ($c instanceof Resultat) return $c;
        $l = Courriels::echanges($c);
        if (!self::pourUneClinique($demande, $c, $l) && !isset($a['clinique'])) return new Resultat("Je n'écris qu'aux cliniques déjà contactées, pas au candidat ni au consulat. Précisez la clinique, ou écrivez vous-même à {$c['nom']}.", candidat: self::ref($c), question: true);
        if (in_array($c['situation'], ['gele', 'archive'], true)) return new Resultat("{$c['nom']} est " . mb_strtolower($c['situationLibelle']) . ' : réactivez d\'abord ce candidat.', candidat: self::ref($c), question: true);
        if (!$l) return new Resultat("{$c['nom']} n'a encore envoyé aucune candidature : je ne peux écrire qu'à une clinique déjà contactée.", candidat: self::ref($c), question: true);
        $mots = array_filter(preg_split('/[^\p{L}\p{N}]+/u', sansAccents($a['clinique'] ?? '')), fn($m) => mb_strlen($m) > 2 && !in_array($m, ['clinique', 'une', 'les', 'des', 'hopital', 'der', 'die', 'das'], true));
        $trouves = $mots ? array_values(array_filter($l, fn($x) => !array_filter($mots, fn($m) => !str_contains(sansAccents($x['envoi']['clinique'] . ' ' . $x['envoi']['email']), $m)))) : [];
        if (!$mots) $trouves = array_values(array_filter($l, fn($x) => (bool)$x['reponse'])) ?: $l;
        foreach ($l as $x) if (sansAccents($x['envoi']['clinique']) === sansAccents($a['clinique'] ?? '')) $trouves = [$x]; // nom exact (choix d'un clic)
        if (count($trouves) !== 1) {
            $proposes = array_slice($trouves ?: $l, 0, 12);
            return new Resultat($trouves || !$mots ? "À quelle clinique écrire pour {$c['nom']} ?" : "Je ne trouve pas « {$a['clinique']} » parmi les cliniques contactées par {$c['nom']}. Laquelle ?",
                [['type' => 'choix', 'options' => array_map(fn($x) => "Prépare un e-mail de {$c['nom']} à {$x['envoi']['clinique']} : $court", $proposes), 'libelles' => array_map(fn($x) => $x['envoi']['clinique'], $proposes)]], self::ref($c), true);
        }
        if (mb_strlen($demande) < 15 || preg_match('/:\s*$/u', $demande)) return new Resultat('Que doit dire cet e-mail ? Par exemple : « confirme l\'entretien et remercie la clinique ».', candidat: self::ref($c), question: true);
        $b = Courriels::preparer($c, $trouves[0], $demande, Contexte::$auteur);
        return new Resultat("L'e-mail de {$c['nom']} à {$b['clinique']} est prêt. Relisez-le : il ne part que si vous cliquez sur « Envoyer ».", [['type' => 'courriel', 'id' => $b['id']]], self::ref($c));
    }

    // « Écris à Mbarga pour lui demander son passeport » s'adresse au candidat : rien ne doit partir vers une clinique.
    private static function pourUneClinique(string $demande, array $c, array $echanges): bool
    {
        $t = sansAccents($demande);
        if (preg_match('/cliniqu|klinik|hopita|krankenhaus|etablissement|maison de retraite|employeur/', $t)) return true;
        foreach ($echanges as $x) foreach (preg_split('/[^\p{L}\p{N}]+/u', sansAccents($x['envoi']['clinique'])) as $m) if (mb_strlen($m) > 3 && str_contains($t, $m)) return true;
        if (preg_match('/consulat|ambassade/', $t)) return false;
        $noms = implode('|', array_map(fn($m) => preg_quote($m, '/'), array_filter(preg_split('/[^\p{L}]+/u', sansAccents($c['nom'])))));
        return !preg_match("/(?:\\ba|\\bau candidat|\\ba la candidate)\\s+(?:$noms)\\b/u", $t);
    }

    private static function bilan(array $a): Resultat
    {
        $c = null;
        if (isset($a['candidat'])) {
            $c = OutilsCandidats::un($a['candidat'], 'Fais le bilan de %s');
            if ($c instanceof Resultat) return $c;
        }
        $p = Rapports::periode(Contexte::$demande) ?? Rapports::periode($a['periode'] ?? '') ?? Rapports::periode('ce mois');
        $b = Rapports::calculer($p[0], $p[1], $c);
        $t = $b['total'];
        $blocs = [['type' => 'fiche', 'titre' => $b['titre'], 'champs' => array_map(fn($x) => [$x[0], (string)$x[1]], $b['chiffres']), 'source' => 'Envois, réponses et documents']];
        if ($b['candidats'] && !$c) $blocs[] = ['type' => 'tableau', 'titre' => 'Par candidat', 'colonnes' => ['Candidat', 'Envoyées', 'Avec réponse', 'Entretiens', 'Dernière réponse'], 'lignes' => $b['candidats'], 'source' => 'Envois et réponses'];
        $blocs[] = ['type' => 'liens', 'liens' => [['texte' => 'Ouvrir le bilan en PDF', 'adresse' => '/api/bureau/bilan/pdf?' . http_build_query(['du' => $p[0], 'au' => $p[1]] + ($c ? ['candidat' => $c['id']] : []))]]];
        return new Resultat("{$b['titre']} : {$t['envoyes']} candidature(s) envoyée(s), {$t['reponses']} avec réponse, {$t['entretiens']} entretien(s) proposé(s).", $blocs, $c ? self::ref($c) : null);
    }

    private static function aFaire(): Resultat
    {
        $l = AFaire::lister();
        if (!$l) return new Resultat('Rien ne vous attend : aucune réponse à traiter, aucun document manquant.');
        $n = array_count_values(array_column($l, 'genre'));
        return new Resultat('À faire : ' . implode(', ', array_map(fn($g, $x) => mb_strtolower($g) . " ($x)", array_keys($n), $n)) . '.',
            [['type' => 'tableau', 'titre' => 'À faire', 'source' => 'Réponses, dossiers et visas', 'colonnes' => ['Sujet', 'Candidat', 'Détail'], 'lignes' => array_map(fn($x) => [$x['genre'], $x['nom'], $x['texte']], $l)]]);
    }

    /** @return Outil[] */
    public static function outils(): array
    {
        $candidat = ['description' => 'Nom du candidat', 'obligatoire' => true];
        return [
            new Outil('verifier_visa', 'Vérifier le dossier de visa', "Dit où en est le dossier de VISA d'un candidat : pièces présentes, manquantes ou bientôt périmées. Seulement si le mot visa est dans la demande.", ['candidat' => $candidat], Outil::LECTURE, self::visa(...), conclut: true),
            new Outil('preparer_courriel', 'Préparer un e-mail', "Prépare l'e-mail d'un candidat à une clinique : répondre, relancer, confirmer un entretien, remercier. À utiliser pour « e-mail », « mail », « écris à la clinique », « réponds à la clinique », « relance ».",
                ['candidat' => $candidat, 'clinique' => ['description' => 'Nom de la clinique, seulement s\'il est donné']], Outil::LECTURE, self::courriel(...), conclut: true),
            new Outil('traduire', 'Traduire un texte', 'Traduit un texte entre le français et l\'allemand.', [], Outil::LECTURE, fn() => self::traduire(), conclut: true),
            new Outil('faire_bilan', 'Faire un bilan', 'Fait le bilan, le rapport ou les statistiques de l\'activité sur une période : candidatures envoyées, réponses, entretiens.',
                ['periode' => ['description' => 'Période demandée, recopiée telle quelle : décembre, cette semaine, 2026…'], 'candidat' => ['description' => 'Seulement si le bilan concerne un seul candidat']], Outil::LECTURE, self::bilan(...), conclut: true),
            new Outil('expliquer_aide', 'Expliquer ce que je sais faire', '', [], Outil::LECTURE, fn() => self::aide(), interne: true, conclut: true),
            new Outil('lister_taches', 'Lister ce qui est à faire', "Dit ce que l'utilisateur doit faire aujourd'hui : réponses à traiter, documents manquants, pièces périmées.", [], Outil::LECTURE, fn() => self::aFaire(), conclut: true),
        ];
    }
}
