<?php
// Outils de consultation des dossiers candidats. Ils passent par les services existants de l'application
// (jamais de SQL ni d'accès direct à la base) et ne renvoient que des champs choisis : ni mot de passe, ni chemin.
declare(strict_types=1);

require_once __DIR__ . '/RegistreOutils.php';
require_once __DIR__ . '/../services/Candidats.php';
require_once __DIR__ . '/../services/Ia.php';
require_once __DIR__ . '/../services/Envoi.php';
require_once __DIR__ . '/../services/Reponses.php';
require_once __DIR__ . '/../services/Phases.php';

final class OutilsCandidats
{
    private const SITUATIONS = ['actif', 'presente', 'gele', 'archive'];

    // ---------- Recherche ----------
    private static function mots(string $s): array { return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', sansAccents($s)))); }

    // Candidats dont le nom contient tous les mots demandés, dans n'importe quel ordre, sans tenir compte des accents.
    public static function chercher(string $texte, ?array $liste = null): array
    {
        $liste ??= listerCandidats();
        foreach ($liste as $c) if ($c['id'] === $texte) return [$c];
        $mots = self::mots($texte);
        if (!$mots) return [];
        $trouves = array_values(array_filter($liste, function ($c) use ($mots) {
            $nom = self::mots($c['nom']);
            foreach ($mots as $m) if (!array_filter($nom, fn($n) => str_starts_with($n, $m))) return false;
            return true;
        }));
        // Nom complet exact : il l'emporte sur les noms plus longs qui commencent pareil.
        sort($mots);
        $exacts = array_values(array_filter($trouves, function ($c) use ($mots) { $n = self::mots($c['nom']); sort($n); return $n === $mots; }));
        return count($exacts) === 1 ? $exacts : $trouves;
    }

    private static function ressemblants(string $texte, array $liste): array
    {
        $mots = array_filter(self::mots($texte), fn($m) => strlen($m) >= 4);
        return array_slice(array_values(array_filter($liste, function ($c) use ($mots) {
            foreach ($mots as $m) foreach (self::mots($c['nom']) as $n) if (levenshtein($m, substr($n, 0, 200)) <= (strlen($m) >= 7 ? 2 : 1)) return true;
            return false;
        })), 0, 6);
    }

    // Un seul candidat, ou un Resultat qui pose la question. On ne choisit jamais à la place de l'utilisateur.
    public static function un(string $texte, string $phrase = '%s'): array|Resultat
    {
        // Le modèle remplit parfois le nom par une formule quand l'utilisateur ne l'a pas donné.
        if (preg_match('/^(?:non |pas )?(?:specifie|precise|indique|inconnu|candidat|un candidat|le candidat|(?:le )?nom du candidat|\?)e?$/', sansAccents(trim($texte)))) return new Resultat('Pour quel candidat ? Écrivez son nom.', question: true);
        $liste = listerCandidats();
        $t = self::chercher($texte, $liste);
        if (count($t) === 1) return $t[0];
        $proposes = $t ?: self::ressemblants($texte, $liste);
        if (!$proposes) return new Resultat("Je ne trouve aucun candidat nommé « $texte ». Vérifiez l'orthographe, ou demandez-moi la liste des candidats.", question: true);
        return new Resultat($t ? "Plusieurs candidats correspondent à « $texte ». Lequel ?" : "Je ne trouve pas « $texte ». Pensiez-vous à l'un de ces candidats ?",
            [['type' => 'choix', 'options' => array_map(fn($c) => sprintf($phrase, $c['nom']), array_slice($proposes, 0, 12))]], question: true);
    }
    private static function ref(array $c): array { return ['id' => $c['id'], 'nom' => $c['nom']]; }
    private static function avecCandidat(callable $fn): Closure
    {
        return function (array $a) use ($fn) { $c = self::un($a['candidat']); return $c instanceof Resultat ? $c : $fn($c, $a); };
    }

    // Informations de la fiche seule (sans relire le CV et les certificats, bien plus lents).
    private static function fiche(array $c): array
    {
        $c['documents'] = ['fiche' => $c['documents']['fiche'] ?? null];
        $f = lireDossierCandidat($c)['fiche'];
        $sortie = [];
        foreach (CHAMPS_INFOS as [$k, $libelle]) $sortie[$k] = ['libelle' => $libelle, 'valeur' => trim((string)($f[$k] ?? ''))];
        return $sortie;
    }
    private static function jour(?string $iso): string { $t = strtotime((string)$iso); return $t ? date('d/m/Y', $t) : ''; }

    // ---------- Contrôle d'un dossier ----------
    private static function constatDocuments(array $c): array
    {
        $l = [];
        foreach (TYPES_DOC as $t) $l[] = ['libelle' => LIBELLES_DOC[$t], 'ok' => !empty($c['documents'][$t]['present'])];
        return $l;
    }
    private static function constatFiche(array $c): array
    {
        $f = self::fiche($c);
        $l = [];
        foreach (CHAMPS_FICHE_CREATION as [$k, $libelle, $facultatif]) if (!$facultatif) $l[] = ['libelle' => $libelle, 'ok' => $f[$k]['valeur'] !== ''];
        return $l;
    }
    private static function constatEnvoi(array $c): array
    {
        return [
            ['libelle' => 'Messagerie du candidat configurée', 'ok' => (bool)$c['accesPret']],
            ['libelle' => 'Lettre de motivation validée', 'ok' => $c['statut'] === 'validee' && !$c['aRegenerer']],
        ];
    }
    private static function manques(array $constats): array { return array_values(array_map(fn($x) => $x['libelle'], array_filter($constats, fn($x) => !$x['ok']))); }

    // ---------- Définitions ----------
    public static function outils(): array
    {
        $candidat = ['candidat' => ['description' => 'Nom et/ou prénom du candidat', 'obligatoire' => true]];
        $id = ['candidat' => ['description' => 'Identifiant', 'obligatoire' => true]];
        return [
            new Outil('rechercher_candidat', 'Rechercher des candidats', "Cherche des candidats par nom, ou donne la liste des candidats (sans nom). Peut filtrer par situation.",
                ['nom' => ['description' => 'Nom ou prénom cherché. Laisser vide pour tous les candidats'],
                 'situation' => ['description' => 'actif, presente (a contacté toutes les cliniques), gele ou archive. Laisser vide pour toutes', 'enum' => self::SITUATIONS]],
                Outil::LECTURE, self::rechercher(...), conclut: true),
            new Outil('consulter_candidat', 'Consulter la fiche', "Affiche la fiche d'un candidat : naissance, nationalité, langue, adresse, téléphone, e-mail, motivation, expérience.",
                $candidat + ['information' => ['description' => "Seulement si une information précise est demandée ; laisser vide pour toute la fiche", 'enum' => array_column(CHAMPS_INFOS, 0)]],
                Outil::LECTURE, self::avecCandidat(self::consulter(...)), conclut: true),
            new Outil('lister_documents', 'Lister les documents', "Liste les documents déposés par un candidat (CV, bac, traduction, certificat de langue, passeport).",
                $candidat, Outil::LECTURE, self::avecCandidat(self::documents(...)), conclut: true),
            new Outil('consulter_historique', "Consulter l'historique", "Affiche les candidatures envoyées par un candidat aux cliniques, les réponses reçues et ses phases.",
                $candidat, Outil::LECTURE, self::avecCandidat(self::historique(...)), conclut: true),
            new Outil('rediger_lettre', 'Rédiger une lettre', "Fait rédiger une nouvelle lettre de motivation pour un candidat. Seulement si l'utilisateur demande clairement d'écrire ou de refaire la lettre.",
                $candidat, Outil::A_VALIDER, self::avecCandidat(self::rediger(...)), self::avecCandidat(self::preparerLettre(...))),

            new Outil('etape_documents', 'Vérifier les documents', '', $id, Outil::LECTURE, self::avecCandidat(fn($c) => new Resultat('', candidat: self::ref($c), donnees: ['groupe' => 'Documents', 'constats' => self::constatDocuments($c)])), interne: true),
            new Outil('etape_fiche', 'Vérifier la fiche', '', $id, Outil::LECTURE, self::avecCandidat(fn($c) => new Resultat('', candidat: self::ref($c), donnees: ['groupe' => 'Informations', 'constats' => self::constatFiche($c)])), interne: true),
            new Outil('etape_envoi', "Vérifier la lettre et la messagerie", '', $id, Outil::LECTURE, self::avecCandidat(fn($c) => new Resultat('', candidat: self::ref($c), donnees: ['groupe' => 'Candidature', 'constats' => self::constatEnvoi($c), 'nom' => $c['nom']])), interne: true),
            new Outil('etape_resume', 'Vérifier un dossier', '', $id, Outil::LECTURE, self::avecCandidat(fn($c) => new Resultat('', donnees: ['nom' => $c['nom'],
                'documents' => self::manques(self::constatDocuments($c)), 'fiche' => self::manques(self::constatFiche($c)), 'envoi' => self::manques(self::constatEnvoi($c))])), interne: true),

            new Scenario('verifier_dossier', "Contrôler un dossier", "Vérifie si le dossier d'UN candidat est complet et dit ce qui manque : documents, informations, lettre, messagerie.",
                $candidat, self::avecCandidat(fn($c) => array_map(fn($e) => ['outil' => $e[0], 'args' => ['candidat' => $c['id']], 'libelle' => $e[1]],
                    [['etape_documents', 'Vérifier les documents'], ['etape_fiche', 'Vérifier la fiche'], ['etape_envoi', 'Vérifier la lettre et la messagerie']])), self::conclureDossier(...)),
            new Scenario('controler_tous_les_dossiers', 'Contrôler tous les dossiers', "Contrôle les dossiers de TOUS les candidats en cours et dit lesquels sont incomplets et ce qui leur manque.",
                [], fn() => array_map(fn($c) => ['outil' => 'etape_resume', 'args' => ['candidat' => $c['id']], 'libelle' => $c['nom']],
                    array_values(array_filter(listerCandidats(), fn($c) => !in_array($c['situation'], ['gele', 'archive'], true)))), self::conclureTous(...)),
        ];
    }

    private static function rechercher(array $a): Resultat
    {
        $liste = listerCandidats();
        if (isset($a['nom'])) {
            $trouves = self::chercher($a['nom'], $liste);
            if (!$trouves) return self::un($a['nom']);
            $liste = $trouves;
        }
        if (isset($a['situation'])) $liste = array_values(array_filter($liste, fn($c) => $c['situation'] === $a['situation']));
        if (!$liste) return new Resultat('Aucun candidat ne correspond.');
        $n = count($liste);
        $noms = $n > 10 ? '' : ' : ' . implode(', ', array_map(fn($c) => "{$c['nom']} (" . mb_strtolower($c['situationLibelle']) . ')', $liste));
        return new Resultat("$n candidat" . ($n > 1 ? 's' : '') . "$noms.",
            [['type' => 'tableau', 'titre' => "$n candidat" . ($n > 1 ? 's' : ''), 'colonnes' => ['Candidat', 'Situation', 'Dossier', 'Candidatures', 'Réponses'],
                'lignes' => array_map(fn($c) => [$c['nom'], $c['situationLibelle'], $c['etat'], (string)$c['candidatures'], (string)$c['reponses']], $liste), 'source' => 'Liste des candidats']],
            $n === 1 ? self::ref($liste[0]) : null);
    }

    private static function consulter(array $c, array $a): Resultat
    {
        $f = self::fiche($c);
        $x = $f[$a['information'] ?? ''] ?? null;
        $texte = !$x ? "Voici la fiche de {$c['nom']}." : "{$x['libelle']} de {$c['nom']} : " . ($x['valeur'] !== '' ? $x['valeur'] : 'non renseigné dans sa fiche') . '.';
        $f = array_filter($f, fn($x) => $x['valeur'] !== '');
        return new Resultat($texte, [['type' => 'fiche', 'titre' => $c['nom'], 'champs' => array_merge([['Situation', $c['situationLibelle'] . ($c['motifStatut'] !== '' ? " ({$c['motifStatut']})" : '')]],
            array_values(array_map(fn($x) => [$x['libelle'], $x['valeur']], $f))), 'source' => 'Fiche du candidat']], self::ref($c));
    }

    private static function documents(array $c): Resultat
    {
        $lignes = [];
        $texte = [];
        foreach ($c['documents'] as $type => $d) {
            $obligatoire = in_array($type, TYPES_DOC, true);
            $etat = $d['present'] ? 'Présent' : ($obligatoire ? 'Manquant' : 'Non déposé (facultatif)');
            $lignes[] = [LIBELLES_DOC[$type], $etat, (string)($d['fichier'] ?? '')];
            $texte[$etat][] = LIBELLES_DOC[$type];
        }
        return new Resultat("Documents de {$c['nom']}. " . implode('. ', array_map(fn($e, $l) => "$e : " . implode(', ', $l), array_keys($texte), $texte)) . '.', [['type' => 'tableau', 'titre' => "Documents de {$c['nom']}", 'colonnes' => ['Document', 'État', 'Fichier'], 'lignes' => $lignes, 'source' => 'Dossier du candidat']], self::ref($c));
    }

    private static function historique(array $c): Resultat
    {
        $envois = array_values(array_filter(lireEnvois(), fn($e) => ($e['candidat'] ?? '') === $c['id']));
        usort($envois, fn($a, $b) => strcmp($b['date'], $a['date']));
        $parEnvoi = [];
        foreach (lireReponses() as $r) $parEnvoi[$r['envoiId'] ?? ''][] = $r;
        $lignes = [];
        $reponses = [];
        foreach ($envois as $e) {
            $r = $parEnvoi[$e['id']] ?? [];
            foreach ($r as $x) $reponses[] = "{$e['clinique']} : « {$x['categorie']} », reçue le " . self::jour($x['date']);
            $lignes[] = [self::jour($e['date']), (string)($e['clinique'] ?? ''), $e['statut'] === 'envoye' ? 'Envoyée' : 'Erreur', implode(', ', array_map(fn($x) => $x['categorie'], $r)) ?: '–'];
        }
        $phases = [];
        foreach (lirePhases() as $p) foreach ($p['candidats'] ?? [] as $x) if ($x['id'] === $c['id']) $phases[] = $p['nom'];
        $reussis = count(array_filter($envois, fn($e) => $e['statut'] === 'envoye'));
        $n = count($reponses);
        $texte = "Historique de {$c['nom']} : $reussis candidature(s) envoyée(s)" . ($envois ? ', la dernière le ' . self::jour($envois[0]['date']) : '') . ", $n réponse(s)"
            . ($n ? ' (' . implode(' ; ', array_slice($reponses, 0, 10)) . ')' : '') . '. Situation : ' . $c['situationLibelle'] . '. Phases : ' . (count($phases) ?: 'aucune') . '.';
        $blocs = [['type' => 'fiche', 'titre' => "Historique de {$c['nom']}", 'champs' => [['Situation', $c['situationLibelle'] . ($c['dateStatut'] ? ' depuis le ' . self::jour($c['dateStatut']) : '')],
            ['Candidatures envoyées', (string)$reussis], ['Réponses reçues', (string)$n], ['Phases', implode(', ', $phases) ?: 'Aucune']], 'source' => 'Envois, réponses et phases']];
        if ($lignes) $blocs[] = ['type' => 'tableau', 'titre' => 'Candidatures', 'colonnes' => ['Date', 'Clinique', 'Envoi', 'Réponse'], 'lignes' => $lignes, 'source' => 'Envois et réponses'];
        return new Resultat($texte, $blocs, self::ref($c));
    }

    // ---------- Rédaction d'une lettre (seule action modifiante) ----------
    private static function preparerLettre(array $c): string|Resultat
    {
        if (count($c['manquants'])) return new Resultat("Lettre impossible pour {$c['nom']} : document manquant (" . implode(', ', $c['manquants']) . ').', candidat: self::ref($c), question: true);
        if (in_array($c['situation'], ['gele', 'archive'], true)) return new Resultat("{$c['nom']} est " . mb_strtolower($c['situationLibelle']) . " : réactivez d'abord ce candidat.", candidat: self::ref($c), question: true);
        if (in_array($c['id'], lireFileRedaction(), true)) return new Resultat("La lettre de {$c['nom']} est déjà en attente de rédaction.", candidat: self::ref($c), question: true);
        return "Rédiger une nouvelle lettre de motivation pour {$c['nom']} ?" . ($c['statut'] === null ? '' : ($c['statut'] === 'validee' ? ' La lettre actuelle, déjà validée, sera remplacée et devra être validée de nouveau.' : ' La lettre actuelle sera remplacée.'));
    }
    private static function rediger(array $c): Resultat
    {
        ajouterFileRedaction($c['id']);
        return new Resultat("La lettre de {$c['nom']} est en cours de rédaction. Vous pourrez la relire et la valider dans sa fiche.", candidat: self::ref($c));
    }

    // ---------- Conclusions des scénarios ----------
    private static function conclureDossier(array $donnees): Resultat
    {
        $nom = '';
        $manques = [];
        $lignes = [];
        foreach ($donnees as $d) {
            $nom = $d['nom'] ?? $nom;
            foreach ($d['constats'] as $x) $lignes[] = [$d['groupe'], $x['libelle'], $x['ok'] ? 'OK' : 'Manquant'];
            $manques = array_merge($manques, self::manques($d['constats']));
        }
        $texte = $manques ? "Le dossier de $nom est incomplet. Il manque : " . implode(', ', $manques) . '.' : "Le dossier de $nom est complet.";
        return new Resultat($texte, [['type' => 'tableau', 'titre' => "Contrôle du dossier de $nom", 'colonnes' => ['Partie', 'Élément', 'État'], 'lignes' => $lignes, 'source' => 'Dossier, fiche et messagerie']]);
    }
    private static function conclureTous(array $donnees): Resultat
    {
        if (!$donnees) return new Resultat('Aucun candidat en cours à contrôler.');
        $lignes = array_map(fn($d) => [$d['nom'], implode(', ', $d['documents']) ?: '–', implode(', ', $d['fiche']) ?: '–', implode(', ', $d['envoi']) ?: '–'], $donnees);
        $incomplets = count(array_filter($donnees, fn($d) => $d['documents'] || $d['fiche'] || $d['envoi']));
        $n = count($donnees);
        $texte = $incomplets ? "$incomplets dossier(s) incomplet(s) sur $n." : ($n > 1 ? "Les $n dossiers sont complets." : 'Le dossier est complet.');
        return new Resultat($texte, [['type' => 'tableau', 'titre' => 'Contrôle des dossiers en cours', 'colonnes' => ['Candidat', 'Documents manquants', 'Informations manquantes', 'Candidature'], 'lignes' => $lignes, 'source' => 'Dossiers, fiches et messageries']]);
    }
}
