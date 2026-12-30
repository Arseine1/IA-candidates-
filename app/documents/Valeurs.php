<?php
// Réunit les valeurs à écrire dans un modèle : fiche du candidat, informations ajoutées, réponses de l'utilisateur.
// Aucune valeur n'est devinée : ce qui manque ou ne peut pas être converti est signalé.
declare(strict_types=1);

require_once __DIR__ . '/Modeles.php';
require_once __DIR__ . '/Signatures.php';

final class Valeurs
{
    public const FORMATS_DATE = ['jj.mm.aaaa', 'jj/mm/aaaa', 'aaaa-mm-jj', 'jj', 'mm', 'aaaa', 'jjmmaaaa'];

    // $reponses : valeurs saisies par l'utilisateur pour ce document, par source (« info:telephone ») ou par zone (question).
    // Renvoie zones[] (zone + valeur, coche), liste[] (à montrer), manques[] et alertes[].
    public static function reunir(array $modele, array $candidat, array $reponses = []): array
    {
        $doc = $candidat;
        $doc['documents'] = ['fiche' => $candidat['documents']['fiche'] ?? null];
        $fiche = lireDossierCandidat($doc)['fiche'];
        return self::calculer($modele, $fiche, self::perso($candidat['id']), Signatures::utilisable($candidat['id']), $reponses);
    }

    public static function perso(string $candidatId): array { return lireMetaCandidats()[$candidatId]['infosPerso'] ?? []; }

    // Enregistre des informations ajoutées sur la fiche. Clé séparée de « infos », que l'écran de modification réécrit en entier.
    public static function enregistrerPerso(string $candidatId, array $valeurs): void
    {
        $connus = array_column(ModelesDocuments::champs(), 'id');
        $metas = lireJsonDistantFrais('candidats-meta.json', []);
        foreach ($valeurs as $k => $v) {
            if (!in_array($k, $connus, true) || !is_scalar($v)) continue;
            $v = mb_substr(trim((string)$v), 0, 500);
            if ($v === '') unset($metas[$candidatId]['infosPerso'][$k]); else $metas[$candidatId]['infosPerso'][$k] = $v;
        }
        ecrireMetaCandidats($metas);
    }

    public static function calculer(array $modele, array $fiche, array $perso, bool $signature, array $reponses): array
    {
        $libelles = [];
        foreach (CHAMPS_INFOS as [$k, $l]) $libelles["info:$k"] = $l;
        foreach (ModelesDocuments::champs() as $c) $libelles["perso:{$c['id']}"] = $c['libelle'];
        $r = ['zones' => [], 'liste' => [], 'manques' => [], 'alertes' => []];
        foreach ($modele['zones'] as $z) {
            $s = $z['source'];
            $nom = $libelles[$s] ?? ['nomComplet' => 'Prénom et nom', 'date' => 'Date du jour'][$s] ?? ($z['question'] ?: ($z['nom'] ?: 'Zone'));
            $z['valeur'] = '';
            $z['coche_oui'] = false;
            if ($s === 'vide') continue;
            if ($s === 'signature') {
                if ($signature) { $z['valeur'] = 'signature'; self::noter($r, 'signature', 'Signature', 'Insérée', 'Fiche du candidat'); $r['zones'][] = $z; }
                elseif ($z['obligatoire']) $r['manques']['signature'] = ['cle' => 'signature', 'libelle' => 'Signature du candidat', 'obligatoire' => true];
                else $r['alertes'][] = 'La signature du candidat n\'est pas enregistrée : sa zone reste vide.';
                continue;
            }
            $cle = $s === 'question' ? "question:{$z['id']}" : $s;
            $saisie = is_scalar($reponses[$cle] ?? null) ? trim((string)$reponses[$cle]) : null;
            [$brut, $origine] = match (true) {
                $s === 'fixe' => [$z['texte'], 'Texte du modèle'],
                $s === 'date' => [date('d/m/Y'), 'Date du jour'],
                $saisie !== null && $saisie !== '' => [$saisie, 'Saisi pour ce document'],
                $s === 'nomComplet' => [trim(($fiche['prenom'] ?? '') . ' ' . ($fiche['nom'] ?? '')), 'Fiche du candidat'],
                str_starts_with($s, 'info:') => [trim((string)($fiche[substr($s, 5)] ?? '')), 'Fiche du candidat'],
                str_starts_with($s, 'perso:') => [trim((string)($perso[substr($s, 6)] ?? '')), 'Fiche du candidat'],
                default => ['', ''],
            };
            if ($z['type'] === 'case') {
                if ($s === 'fixe') $z['coche_oui'] = true;
                elseif ($brut === '') { if ($z['obligatoire']) $r['manques'][$cle] = ['cle' => $cle, 'libelle' => $nom, 'obligatoire' => true]; }
                else $z['coche_oui'] = in_array(sansAccents($brut), array_map(fn($x) => sansAccents(trim($x)), explode(';', $z['coche'])), true);
                if ($brut !== '' && $s !== 'fixe') self::noter($r, $cle, $nom, $brut, $origine, $brut);
                if ($z['coche_oui']) $r['zones'][] = $z;
                continue;
            }
            if ($brut === '') {
                if ($z['obligatoire']) $r['manques'][$cle] = ['cle' => $cle, 'libelle' => $nom, 'obligatoire' => true];
                else $r['alertes'][] = "« $nom » n'est pas renseigné : sa zone reste vide.";
                if (!isset($r['liste'][$cle])) self::noter($r, $cle, $nom, '', 'Non renseigné');
                continue;
            }
            $valeur = $brut;
            if ($z['format'] !== '') {
                $valeur = self::date($brut, $z['format']);
                if ($valeur === null) {
                    // Une date écrite de travers dans un formulaire officiel serait pire qu'un arrêt.
                    $r['manques'][$cle] = ['cle' => $cle, 'libelle' => "$nom (date illisible : « $brut »)", 'obligatoire' => true];
                    continue;
                }
            }
            if ($z['correspondances']) {
                $trouve = null;
                foreach ($z['correspondances'] as $de => $vers) if (sansAccents((string)$de) === sansAccents($brut)) $trouve = $vers;
                if ($trouve === null) $r['alertes'][] = "« $nom » : « $brut » n'a pas de traduction prévue dans le modèle, écrit tel quel.";
                else $valeur = $trouve;
            }
            $z['valeur'] = $valeur;
            $r['zones'][] = $z;
            if ($s !== 'fixe') self::noter($r, $cle, $nom, $z['format'] !== '' && strlen($z['format']) <= 4 ? $brut : $valeur, $origine, $brut);
        }
        $r['liste'] = array_values($r['liste']);
        $r['manques'] = array_values($r['manques']);
        $r['alertes'] = array_values(array_unique($r['alertes']));
        return $r;
    }
    private static function noter(array &$r, string $cle, string $libelle, string $valeur, string $origine, string $brut = ''): void
    {
        $r['liste'][$cle] = ['cle' => $cle, 'libelle' => $libelle, 'valeur' => $valeur, 'origine' => $origine, 'brut' => $brut]; // brut : avant traduction ou mise en forme, pour la correction
    }

    // Convertit une date écrite à la main (01/05/2002, 1.5.2002, 2002-05-01, 1er mai 2002, 1. Mai 2002). Null si elle n'est pas sûre.
    public static function date(string $texte, string $format): ?string
    {
        $mois = ['janvier' => 1, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6, 'juillet' => 7, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'decembre' => 12,
            'januar' => 1, 'februar' => 2, 'marz' => 3, 'april' => 4, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];
        $t = trim(sansAccents($texte));
        if (preg_match('#^(\d{1,2})\s*[./-]\s*(\d{1,2})\s*[./-]\s*(\d{4})$#', $t, $m)) [$j, $mo, $a] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $t, $m)) [$a, $mo, $j] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        elseif (preg_match('#^(?:le\s+)?(\d{1,2})(?:er|\.)?\s+([a-z]+)\s+(\d{4})$#', $t, $m) && isset($mois[$m[2]])) [$j, $mo, $a] = [(int)$m[1], $mois[$m[2]], (int)$m[3]];
        else return null;
        if (!checkdate($mo, $j, $a)) return null;
        return strtr($format, ['jj' => sprintf('%02d', $j), 'mm' => sprintf('%02d', $mo), 'aaaa' => (string)$a]);
    }
}
