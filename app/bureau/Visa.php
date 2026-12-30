<?php
// Suivi du dossier de visa : liste commune des pièces et état de chacune pour un candidat.
declare(strict_types=1);

final class Visa
{
    private const PIECES = 'visa-pieces.json';
    private const SUIVI = 'visa-suivi.json';
    public const ETATS = ['', 'present', 'absent', 'non_concerne']; // vide : selon ce que l'application reconnaît
    public const LIBELLES = ['ok' => 'Présent', 'manquant' => 'Manquant', 'expire' => 'Périmé', 'bientot' => 'Bientôt périmé', 'date' => 'Date de fin à saisir', 'non_concerne' => 'Non concerné'];

    private static function defaut(): array
    {
        $l = [['passeport', 'Passeport', 'doc:passeport', true, 180], ['formulaire', 'Formulaire de demande de visa signé'], ['photos', 'Photos d\'identité biométriques'], ['contrat', 'Contrat de formation signé'],
            ['langue', 'Certificat de langue allemande', 'doc:langue'], ['bac', 'Diplôme (baccalauréat)', 'doc:bac'], ['traduction', 'Traduction du diplôme', 'doc:traduction'], ['reconnaissance', 'Reconnaissance du diplôme en Allemagne'],
            ['cv', 'CV', 'doc:cv'], ['motivation', 'Lettre de motivation pour le visa'], ['ressources', 'Preuve de ressources (salaire de formation ou compte bloqué)'], ['logement', 'Justificatif de logement'],
            ['assurance', 'Assurance maladie ou de voyage', '', true, 30], ['naissance', 'Acte de naissance'], ['rendez-vous', 'Confirmation du rendez-vous au consulat']];
        return array_map(fn($x) => ['id' => $x[0], 'libelle' => $x[1], 'source' => $x[2] ?? '', 'fin' => $x[3] ?? false, 'alerte' => $x[4] ?? 90], $l);
    }

    public static function pieces(): array { return lireJsonDistant(self::PIECES, null) ?? self::defaut(); }
    public static function enregistrerPieces(array $pieces): void
    {
        $l = [];
        foreach ($pieces as $p) {
            $libelle = is_string($p['libelle'] ?? null) ? mb_substr(trim($p['libelle']), 0, 120) : '';
            if ($libelle === '') continue;
            $id = is_string($p['id'] ?? null) && preg_match('/^[a-z0-9-]{1,40}$/', $p['id']) ? $p['id'] : substr(slug($libelle), 0, 30) . '-' . bin2hex(random_bytes(3));
            if (isset($l[$id])) throw new ErreurDocument("La pièce « $libelle » est en double.");
            $source = (string)($p['source'] ?? '');
            if ($source !== '' && !isset(self::sources()[$source])) $source = '';
            $l[$id] = ['id' => $id, 'libelle' => $libelle, 'source' => $source, 'fin' => !empty($p['fin']), 'alerte' => max(1, min(730, (int)($p['alerte'] ?? 90)))];
        }
        if (!$l) throw new ErreurDocument('Gardez au moins une pièce.');
        if (count($l) > 60) throw new ErreurDocument('60 pièces au plus.');
        ecrireJsonDistant(self::PIECES, array_values($l));
    }
    // Ce que l'application sait reconnaître seule.
    public static function sources(): array
    {
        $l = ['' => 'À cocher à la main'];
        foreach (array_diff(array_keys(LIBELLES_DOC), ['fiche']) as $t) $l["doc:$t"] = 'Document du dossier : ' . LIBELLES_DOC[$t];
        foreach (ModelesDocuments::lister() as $m) $l["modele:{$m['id']}"] = "Formulaire rempli : {$m['nom']}";
        return $l;
    }

    public static function suivi(string $candidatId): array { return (lireJsonDistant(self::SUIVI, []) ?? [])[$candidatId] ?? ['ouvert' => false, 'pieces' => []]; }
    public static function enregistrerSuivi(string $candidatId, bool $ouvert, array $pieces): void
    {
        $connues = array_column(self::pieces(), null, 'id');
        $propres = [];
        foreach ($pieces as $id => $x) {
            if (!isset($connues[$id]) || !is_array($x)) continue;
            $etat = in_array($x['etat'] ?? '', self::ETATS, true) ? $x['etat'] ?? '' : '';
            $fin = trim((string)($x['fin'] ?? ''));
            if ($fin !== '' && !(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fin, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) throw new ErreurDocument("« {$connues[$id]['libelle']} » : date incorrecte.");
            if ($etat !== '' || $fin !== '') $propres[$id] = ['etat' => $etat, 'fin' => $fin];
        }
        $tous = lireJsonDistantFrais(self::SUIVI, []) ?? [];
        $tous[$candidatId] = ['ouvert' => $ouvert, 'pieces' => $propres];
        ecrireJsonDistant(self::SUIVI, $tous);
    }

    // État de chaque pièce. $remplis : documents remplis du candidat (lot 2).
    public static function etat(array $c, ?array $remplis = null): array
    {
        $remplis ??= Enregistrement::lister($c['id']);
        $suivi = self::suivi($c['id']);
        $modeles = array_map(fn($d) => 'modele:' . $d['modele']['id'], $remplis);
        $aujourdhui = new DateTimeImmutable('today');
        $l = [];
        foreach (self::pieces() as $p) {
            $x = $suivi['pieces'][$p['id']] ?? ['etat' => '', 'fin' => ''];
            $reconnu = str_starts_with($p['source'], 'doc:') ? !empty($c['documents'][substr($p['source'], 4)]['present']) : ($p['source'] !== '' && in_array($p['source'], $modeles, true));
            $jours = $p['fin'] && $x['fin'] !== '' ? (int)$aujourdhui->diff(new DateTimeImmutable($x['fin']))->format('%r%a') : null;
            $code = match (true) {
                $x['etat'] === 'non_concerne' => 'non_concerne',
                $x['etat'] === 'absent' || $x['etat'] === '' && !$reconnu => 'manquant',
                !$p['fin'] => 'ok',
                $jours === null => 'date',
                $jours < 0 => 'expire',
                $jours <= $p['alerte'] => 'bientot',
                default => 'ok',
            };
            $l[] = ['id' => $p['id'], 'libelle' => $p['libelle'], 'code' => $code, 'etat' => self::LIBELLES[$code], 'choix' => $x['etat'], 'reconnu' => $reconnu, 'automatique' => $p['source'] !== '', 'avecFin' => $p['fin'], 'fin' => $x['fin'], 'jours' => $jours];
        }
        return ['ouvert' => $suivi['ouvert'], 'pieces' => $l];
    }
}
