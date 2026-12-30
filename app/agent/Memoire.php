<?php
// Conversations et tâches de l'assistant, en fichiers locaux (jamais envoyés en ligne). Toutes les
// lectures et écritures passent par un même verrou : la page et le processus de fond y touchent en même temps.
declare(strict_types=1);

class ErreurAgent extends RuntimeException
{
    public function __construct(string $message, public int $statusCode = 400) { parent::__construct($message); }
}

final class Memoire
{
    public const ACTIVES = ['en_attente', 'en_cours', 'a_valider'];

    public function __construct(private string $dossier)
    {
        foreach (['conversations', 'taches', 'arrets'] as $d) {
            if (!is_dir("$dossier/$d") && !@mkdir("$dossier/$d", 0777, true) && !is_dir("$dossier/$d")) throw new RuntimeException("Dossier de l'assistant inaccessible : $dossier");
        }
    }

    public function dossier(): string { return $this->dossier; }
    public static function maintenant(): string { return gmdate('Y-m-d\TH:i:s\Z'); }

    // ---------- Conversations ----------
    public function creerConversation(string $utilisateur, string $titre): array
    {
        $c = ['id' => bin2hex(random_bytes(12)), 'utilisateur' => $utilisateur, 'titre' => mb_substr(trim(preg_replace('/\s+/', ' ', $titre)), 0, 70),
            'creee' => self::maintenant(), 'maj' => self::maintenant(), 'candidat' => null, 'messages' => []];
        $this->verrouille(fn() => $this->ecrire('conversations', $c));
        return $c;
    }
    // Une conversation d'un autre compte est « introuvable », comme si elle n'existait pas.
    public function lireConversation(string $id, ?string $utilisateur = null): array
    {
        $c = $this->verrouille(fn() => $this->lire('conversations', $id));
        if (!$c || ($utilisateur !== null && $c['utilisateur'] !== $utilisateur)) throw new ErreurAgent('Conversation introuvable.', 404);
        return $c;
    }
    public function listerConversations(string $utilisateur): array
    {
        $l = array_values(array_filter($this->tout('conversations'), fn($c) => $c['utilisateur'] === $utilisateur));
        usort($l, fn($a, $b) => strcmp($b['maj'], $a['maj']));
        return array_map(fn($c) => ['id' => $c['id'], 'titre' => $c['titre'], 'maj' => $c['maj']], $l);
    }
    public function ajouterMessage(string $id, array $message, ?array $candidat = null): void
    {
        $this->verrouille(function () use ($id, $message, $candidat) {
            $c = $this->lire('conversations', $id);
            if (!$c) return;
            $c['messages'][] = $message + ['date' => self::maintenant()];
            $c['maj'] = self::maintenant();
            if ($candidat) $c['candidat'] = $candidat;
            $this->ecrire('conversations', $c);
        });
    }
    public function supprimerConversation(string $id, string $utilisateur): void
    {
        $this->lireConversation($id, $utilisateur);
        $this->verrouille(function () use ($id) {
            $taches = array_filter($this->tout('taches', false), fn($t) => $t['conversation'] === $id);
            foreach ($taches as $t) if ($t['etat'] === 'en_cours') throw new ErreurAgent('Une tâche est en cours dans cette conversation : arrêtez-la d\'abord.', 409);
            foreach ($taches as $t) @unlink($this->chemin('taches', $t['id']));
            if (!@unlink($this->chemin('conversations', $id))) throw new ErreurAgent('Suppression impossible pour le moment : réessayez.', 500);
        });
    }

    // ---------- Tâches ----------
    public function creerTache(array $conversation, array $utilisateur, string $demande, array $appels = []): array
    {
        $t = ['id' => bin2hex(random_bytes(12)), 'ordre' => microtime(true), 'conversation' => $conversation['id'], 'utilisateur' => $utilisateur['id'], 'utilisateurNom' => $utilisateur['nom'],
            'etat' => 'en_attente', 'demande' => $demande, 'creee' => self::maintenant(), 'fin' => null, 'info' => '', 'dialogue' => [], 'file' => [],
            'appels' => $appels, 'direct' => (bool)$appels, // appels préparés par l'écran, sans passer par le modèle
            'scenario' => null, 'etapes' => [], 'accord' => null, 'action' => null, 'tours' => 0, 'corrections' => 0, 'erreur' => null];
        $this->verrouille(function () use ($t, $conversation) {
            foreach ($this->tout('taches', false) as $x) {
                if ($x['conversation'] === $conversation['id'] && in_array($x['etat'], self::ACTIVES, true)) throw new ErreurAgent('Une demande est déjà en cours dans cette conversation.', 409);
            }
            $this->ecrire('taches', $t);
        });
        return $t;
    }
    public function lireTache(string $id, ?string $utilisateur = null): array
    {
        $t = $this->verrouille(fn() => $this->lire('taches', $id));
        if (!$t || ($utilisateur !== null && $t['utilisateur'] !== $utilisateur)) throw new ErreurAgent('Tâche introuvable.', 404);
        return $t;
    }
    // $fn reçoit la tâche par référence, relue sous verrou : aucune modification concurrente n'est perdue.
    public function modifierTache(string $id, callable $fn): array
    {
        return $this->verrouille(function () use ($id, $fn) {
            $t = $this->lire('taches', $id);
            if (!$t) throw new ErreurAgent('Tâche introuvable.', 404);
            $fn($t);
            $this->ecrire('taches', $t);
            return $t;
        });
    }
    public function taches(?string $conversation = null, ?array $etats = null): array
    {
        $l = array_values(array_filter($this->tout('taches'), fn($t) => ($conversation === null || $t['conversation'] === $conversation) && ($etats === null || in_array($t['etat'], $etats, true))));
        usort($l, fn($a, $b) => $a['ordre'] <=> $b['ordre']);
        return $l;
    }

    public function demanderArret(string $id): void { file_put_contents($this->chemin('arrets', $id), ''); }
    public function arretDemande(string $id): bool { clearstatcache(true, $this->chemin('arrets', $id)); return is_file($this->chemin('arrets', $id)); }
    public function effacerArret(string $id): void { @unlink($this->chemin('arrets', $id)); }

    // ---------- Fichiers ----------
    private function chemin(string $genre, string $id): string
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) throw new ErreurAgent('Identifiant invalide.', 404);
        return "{$this->dossier}/$genre/$id.json";
    }
    private function lire(string $genre, string $id): ?array
    {
        $f = $this->chemin($genre, $id);
        return is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    }
    private function tout(string $genre, bool $verrou = true): array
    {
        $fn = fn() => array_values(array_filter(array_map(fn($f) => str_ends_with($f, '.json') ? json_decode((string)file_get_contents("{$this->dossier}/$genre/$f"), true) : null, scandir("{$this->dossier}/$genre"))));
        return $verrou ? $this->verrouille($fn) : $fn();
    }
    private function ecrire(string $genre, array $d): void
    {
        $f = $this->chemin($genre, $d['id']);
        $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (file_put_contents("$f.tmp", $json) === false || !rename("$f.tmp", $f)) throw new RuntimeException("Écriture impossible dans le dossier de l'assistant.");
    }
    private function verrouille(callable $fn): mixed
    {
        $v = fopen("{$this->dossier}/verrou", 'c');
        if (!$v || !flock($v, LOCK_EX)) throw new RuntimeException("Dossier de l'assistant inaccessible.");
        try { return $fn(); } finally { flock($v, LOCK_UN); fclose($v); }
    }
}
