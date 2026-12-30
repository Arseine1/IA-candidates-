<?php
// Outils « documents » de l'assistant : remplir un modèle PDF, le signer, l'enregistrer. Le modèle d'IA ne donne que
// deux noms (candidat et document) ; les valeurs, la signature et les fichiers ne passent jamais par lui.
declare(strict_types=1);

require_once __DIR__ . '/OutilsCandidats.php';
require_once __DIR__ . '/../documents/Enregistrement.php';

final class OutilsDocuments
{
    private static function modele(string $texte, string $candidat): array|Resultat
    {
        $l = ModelesDocuments::chercher($texte);
        if (count($l) === 1) return $l[0];
        $tous = ModelesDocuments::lister();
        if (!$tous) return new Resultat("Aucun modèle de document n'est enregistré. Ajoutez d'abord votre PDF dans la page « Modèles de documents ».", question: true);
        return new Resultat($l ? "Plusieurs modèles correspondent à « $texte ». Lequel ?" : "Je ne trouve pas de modèle « $texte ». Voici ceux qui existent.",
            [['type' => 'choix', 'options' => array_map(fn($m) => "Remplis « {$m['nom']} » pour $candidat", array_slice($l ?: $tous, 0, 12))]], question: true);
    }
    // Candidat et modèle, ou la question à poser.
    private static function deux(array $a, callable $fn): Resultat
    {
        $c = OutilsCandidats::un($a['candidat'], 'Remplis « ' . str_replace('%', '%%', $a['modele']) . ' » pour %s');
        if ($c instanceof Resultat) return $c;
        $m = self::modele($a['modele'], $c['nom']);
        return $m instanceof Resultat ? $m : $fn($c, $m);
    }
    private static function ref(array $c): array { return ['id' => $c['id'], 'nom' => $c['nom']]; }

    private static function preparer(array $a): Resultat
    {
        return self::deux($a, function (array $c, array $m) {
            $r = Brouillons::preparer($m, $c, [], '');
            return isset($r['manques']) ? self::demander($c, $m, $r['manques']) : self::proposer($r['brouillon']);
        });
    }
    private static function demander(array $c, array $m, array $manques): Resultat
    {
        $noms = implode(', ', array_map(fn($m) => rtrim($m['libelle'], ' ?'), $manques));
        return new Resultat("Pour remplir « {$m['nom']} » pour {$c['nom']}, il me manque : $noms.",
            [['type' => 'saisie', 'titre' => $m['nom'], 'candidat' => $c['id'], 'candidatNom' => $c['nom'], 'modele' => $m['id'], 'champs' => $manques]], self::ref($c), question: true);
    }
    // Le document est prêt : aperçu, puis demande d'accord posée par l'orchestrateur.
    private static function proposer(array $b): Resultat
    {
        return new Resultat("Le document « {$b['modele']['nom']} » de {$b['candidat']['nom']} est prêt, en attente d'accord.",
            [['type' => 'document', 'titre' => "{$b['modele']['nom']} : {$b['candidat']['nom']}", 'brouillon' => $b['id'], 'candidat' => $b['candidat']['id'], 'modele' => $b['modele']['id'], 'liste' => $b['liste'], 'alertes' => $b['alertes'], 'reponses' => $b['reponses']]],
            self::ref($b['candidat']), suite: ['outil' => 'enregistrer_document', 'args' => ['brouillon' => $b['id'], 'empreinte' => $b['empreinte']]]);
    }

    private static function decrire(array $a): string|Resultat
    {
        try {
            $b = Brouillons::lire($a['brouillon']);
            Brouillons::pdf($b); // refuse un fichier modifié depuis l'aperçu
        } catch (ErreurDocument $e) {
            try { return self::bilan(Enregistrement::trouver($a['brouillon'])); } catch (ErreurDocument) { return new Resultat($e->getMessage()); }
        }
        $ou = ModelesDocuments::CATEGORIES[$b['categorie']];
        return "Enregistrer « {$b['modele']['nom']} » dans le dossier de {$b['candidat']['nom']} (« $ou »)" . (Drive::connecte() ? ' et dans Google Drive ?' : ' ? Google Drive n\'est pas connecté : la copie n\'y sera pas faite.');
    }
    private static function bilan(array $d): Resultat
    {
        $drive = match ($d['drive']['etat']) {
            'ok' => ' et dans Google Drive.',
            'non_connecte' => '. Google Drive n\'est pas connecté : aucune copie n\'y a été faite.',
            default => ". La copie dans Google Drive n'a pas encore réussi ({$d['drive']['erreur']}) : elle sera retentée automatiquement.",
        };
        return new Resultat("« {$d['nom']} » est enregistré dans le dossier de {$d['candidatNom']}$drive",
            [['type' => 'liens', 'liens' => array_values(array_filter([['texte' => 'Ouvrir le PDF', 'adresse' => "/api/documents/remplis/{$d['id']}/pdf"], ($d['drive']['lien'] ?? '') !== '' ? ['texte' => 'Voir dans Google Drive', 'adresse' => $d['drive']['lien']] : null]))]],
            ['id' => $d['candidat'], 'nom' => $d['candidatNom']]);
    }

    private static function modeles(): Resultat
    {
        $l = ModelesDocuments::lister();
        if (!$l) return new Resultat("Aucun modèle de document n'est enregistré. Ajoutez un PDF dans la page « Modèles de documents ».");
        return new Resultat(count($l) . ' modèle(s) de document : ' . implode(', ', array_column(array_slice($l, 0, 20), 'nom')) . '.',
            [['type' => 'tableau', 'titre' => 'Modèles de documents', 'source' => 'Modèles de documents', 'colonnes' => ['Nom', 'Rangé dans', 'Pages', 'Zones'],
                'lignes' => array_map(fn($m) => [$m['nom'], ModelesDocuments::CATEGORIES[$m['categorie']], (string)count($m['pages']), (string)count($m['zones'])], $l)]]);
    }
    private static function verifier(array $a): Resultat
    {
        return self::deux($a, function (array $c, array $m) {
            $v = Valeurs::reunir($m, $c);
            $lignes = [...array_map(fn($x) => [$x['libelle'], 'Manquant', ''], $v['manques']), ...array_map(fn($x) => [$x['libelle'], $x['valeur'] ?: 'Non renseigné', $x['origine']], array_filter($v['liste'], fn($x) => !in_array($x['cle'], array_column($v['manques'], 'cle'), true)))];
            return new Resultat($v['manques'] ? "Pour « {$m['nom']} », il manque à {$c['nom']} : " . implode(', ', array_column($v['manques'], 'libelle')) . '.' : "Tout est là pour remplir « {$m['nom']} » pour {$c['nom']}.",
                [['type' => 'tableau', 'titre' => "{$m['nom']} : {$c['nom']}", 'source' => 'Fiche du candidat', 'colonnes' => ['Information', 'Valeur', 'Origine'], 'lignes' => $lignes]], self::ref($c));
        });
    }
    private static function drive(array $a): Resultat
    {
        $c = OutilsCandidats::un($a['candidat'], 'Documents de %s dans Google Drive');
        if ($c instanceof Resultat) return $c;
        if (!Drive::connecte()) return new Resultat("Google Drive n'est pas connecté : l'administrateur peut le faire dans les Réglages.", candidat: self::ref($c));
        $l = Drive::lister($c['id'], $c['nom']);
        if (!$l) return new Resultat("Aucun document de {$c['nom']} dans Google Drive.", candidat: self::ref($c));
        return new Resultat(count($l) . " document(s) de {$c['nom']} dans Google Drive.", [['type' => 'liens', 'liens' => array_map(fn($f) => ['texte' => "{$f['nom']} ({$f['categorie']})", 'adresse' => $f['lien']], $l)]], self::ref($c));
    }

    /** @return Outil[] */
    public static function outils(): array
    {
        $deux = ['candidat' => ['description' => 'Nom du candidat', 'obligatoire' => true], 'modele' => ['description' => 'Nom du document ou formulaire à remplir', 'obligatoire' => true]];
        $id = ['brouillon' => ['description' => '', 'obligatoire' => true]];
        return [
            new Outil('lister_modeles', 'Lister les modèles de documents', 'Liste les formulaires et modèles PDF qu\'on peut remplir.', [], Outil::LECTURE, fn() => self::modeles(), conclut: true),
            new Outil('verifier_donnees_modele', 'Vérifier les données d\'un document', 'Dit quelles informations manquent à un candidat pour un formulaire, sans le remplir.', $deux, Outil::LECTURE, self::verifier(...), conclut: true),
            new Outil('preparer_document', 'Remplir et signer un document', 'Remplit, signe et enregistre un formulaire ou modèle PDF pour un candidat. À utiliser pour « remplis », « prépare », « complète » ou « signe » un document.', $deux, Outil::LECTURE, self::preparer(...), conclut: true),
            new Outil('rechercher_documents_drive', 'Consulter Google Drive', 'Liste les documents d\'un candidat enregistrés dans Google Drive.', ['candidat' => $deux['candidat']], Outil::LECTURE, self::drive(...), conclut: true),
            new Outil('continuer_document', 'Remplir et signer un document', '', $id, Outil::LECTURE, fn($a) => self::proposer(Brouillons::lire($a['brouillon'])), interne: true, conclut: true),
            new Outil('enregistrer_document', 'Enregistrer le document', '', $id + ['empreinte' => ['description' => '', 'obligatoire' => true]], Outil::A_VALIDER,
                fn($a) => self::bilan(Enregistrement::enregistrer($a['brouillon'], $a['empreinte'], ['nom' => 'Assistant'])), self::decrire(...), interne: true, conclut: true, annuler: fn($a) => Brouillons::supprimer($a['brouillon'])),
        ];
    }
}
