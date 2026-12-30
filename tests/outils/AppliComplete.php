<?php
declare(strict_types=1);

// L'application réelle avec des candidats fictifs, une base en ligne simulée et un Ollama simulé (ou réel).
final class AppliComplete
{
    public string $url;
    public string $journalOllama;

    public function __construct(public string $d, ?string $ollama = null)
    {
        DossiersFictifs::installer($d);
        $this->journalOllama = "$d/ollama.log";
        touch($this->journalOllama);
        putenv("JOURNAL_OLLAMA={$this->journalOllama}");
        $ollama ??= 'http://127.0.0.1:' . Outils::serveurPhp(__DIR__, __DIR__ . '/faux-ollama.php');
        $compte = fn($id, $nom, $role) => ['id' => $id, 'nom' => $nom, 'role' => $role, 'actif' => true, 'creeLe' => '2026-01-01T00:00:00Z', 'hash' => password_hash('motdepasse', PASSWORD_BCRYPT, ['cost' => 4])];
        $stockage = array_map(fn($v) => json_encode($v), array_filter(cacheDistantParRequete(), fn($v) => $v !== null))
            + ['utilisateurs.json' => json_encode([$compte('u1', 'admin', 'admin'), $compte('u2', 'anna', 'travailleur'), $compte('u3', 'paul', 'travailleur')])];
        $c = Outils::certificat($d, 'c');
        [$port] = Outils::serveurHttps($d, "$c.pem", ['__stockage' => $stockage]);
        $racine = dirname(__DIR__, 2);
        file_put_contents("$d/.env", "IA_URL=$ollama/api/chat\n");
        mkdir("$d/prompts");
        copy("$racine/prompts/agent.txt", "$d/prompts/agent.txt");
        $const = "<?php define('URL_PASSERELLE_DISTANTE', 'https://127.0.0.1:$port/'); define('JETON_DISTANT', '" . JETON_DISTANT . "'); define('FICHIER_CERTIFICATS', '$c.crt'); define('RACINE', '$d');";
        file_put_contents("$d/routeur.php", "$const return require '$racine/public/router.php';");
        mkdir("$d/cli");
        foreach (['executer-agent', 'telecharger-modele'] as $s) file_put_contents("$d/cli/$s.php", "$const require '$racine/cli/$s.php';");
        file_put_contents("$d/cli/rediger-file.php", "<?php file_put_contents('$d/redactions.log', 'x', FILE_APPEND);");
        $this->url = 'http://127.0.0.1:' . Outils::serveurPhp("$racine/public", "$d/routeur.php");
    }

    // Renvoie [statut, réponse décodée].
    public function appel(string $qui, string $methode, string $chemin, ?array $corps = null): array
    {
        $ch = curl_init("{$this->url}/api$chemin");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_COOKIEFILE => "{$this->d}/$qui.cookies", CURLOPT_COOKIEJAR => "{$this->d}/$qui.cookies",
            CURLOPT_HTTPHEADER => ['Content-Type: application/json']] + ($corps === null ? [] : [CURLOPT_POSTFIELDS => json_encode($corps)]));
        $r = (string)curl_exec($ch);
        $s = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch); // écrit les cookies
        unset($ch);
        return [$s, json_decode($r, true) ?? ['brut' => $r]];
    }
    public function connecter(string ...$noms): void { foreach ($noms as $n) $this->appel($n, 'POST', '/auth/connexion', ['nom' => $n, 'motDePasse' => 'motdepasse']); }

    public function attendre(string $qui, string $conversation, array $etats): array
    {
        for ($i = 0; $i < 150; $i++) {
            $c = $this->appel($qui, 'GET', "/agent/conversations/$conversation")[1];
            if (in_array($c['tache']['etat'] ?? '', $etats, true)) return $c;
            usleep(100000);
        }
        throw new RuntimeException('Tâche bloquée : ' . json_encode($c, JSON_UNESCAPED_UNICODE));
    }
}
