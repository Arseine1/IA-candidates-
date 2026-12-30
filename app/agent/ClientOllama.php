<?php
// Dialogue avec Ollama (sur cet ordinateur uniquement) : conversation avec outils, état, téléchargement.
declare(strict_types=1);

// Ollama arrêté, modèle absent, réponse illisible... Le message est destiné à l'utilisateur.
class ErreurOllama extends RuntimeException {}
class ArretDemande extends RuntimeException {}

// Ce dont l'orchestrateur a besoin : un autre moteur local pourrait remplacer Ollama sans le modifier.
interface MoteurIa
{
    public function converser(string $modele, array $messages, array $outils, array $options, ?callable $arret = null): array;
}

final class ClientOllama implements MoteurIa
{
    public function __construct(private string $base, private int $delaiSecondes = 900)
    {
        $hote = parse_url($base, PHP_URL_HOST);
        if (!in_array($hote, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new ErreurOllama("L'IA doit rester sur cet ordinateur : son adresse n'est pas une adresse locale.");
        }
        // 127.0.0.1 plutôt que localhost : évite un essai IPv6 lent sous Windows quand Ollama est arrêté.
        $this->base = rtrim(preg_replace('#//localhost(?=[:/]|$)#', '//127.0.0.1', $base), '/');
    }

    // Renvoie ['contenu' => texte, 'appels' => [['nom' => ..., 'arguments' => [...]], ...]].
    // $arret est appelé régulièrement : s'il renvoie true, la génération est coupée tout de suite.
    public function converser(string $modele, array $messages, array $outils, array $options, ?callable $arret = null): array
    {
        $contenu = '';
        $appels = [];
        $corps = ['model' => $modele, 'messages' => $messages, 'stream' => true, 'keep_alive' => '3h', 'options' => $options];
        if ($outils) $corps['tools'] = $outils;
        $this->flux('/api/chat', $corps, function (array $j) use (&$contenu, &$appels) {
            $contenu .= $j['message']['content'] ?? '';
            foreach ($j['message']['tool_calls'] ?? [] as $a) {
                $args = $a['function']['arguments'] ?? [];
                if (is_string($args)) $args = json_decode($args, true);
                $appels[] = ['nom' => (string)($a['function']['name'] ?? ''), 'arguments' => is_array($args) ? $args : []];
            }
        }, $arret, $this->delaiSecondes);
        if (!$appels) {
            // Les petits modèles écrivent parfois l'appel dans leur texte au lieu d'utiliser le canal prévu.
            $debut = strpos($contenu, '{');
            $j = $debut === false ? null : json_decode(substr($contenu, $debut, strrpos($contenu, '}') - $debut + 1), true);
            // Un nom d'outil inventé est transmis aussi : l'orchestrateur le refuse et le modèle se corrige.
            $noms = array_map(fn($o) => $o['function']['name'], $outils);
            if (is_array($j) && is_string($j['name'] ?? null) && (in_array($j['name'], $noms, true) || isset($j['parameters']) || isset($j['arguments']))) {
                $args = $j['parameters'] ?? $j['arguments'] ?? [];
                $appels[] = ['nom' => $j['name'], 'arguments' => is_array($args) ? $args : []];
                $contenu = '';
            }
        }
        return ['contenu' => trim($contenu), 'appels' => $appels];
    }

    // Liste des capacités du modèle (« tools »...), ou null s'il n'est pas installé.
    public function capacites(string $modele): ?array
    {
        [$statut, $j] = $this->appel('/api/show', ['model' => $modele]);
        if ($statut === 404) return null;
        if ($statut !== 200) throw new ErreurOllama("Ollama a répondu par une erreur $statut.");
        return array_values($j['capabilities'] ?? []);
    }

    public function telecharger(string $modele, callable $progres): void
    {
        $fini = false;
        $this->flux('/api/pull', ['model' => $modele, 'stream' => true], function (array $j) use ($progres, &$fini) {
            if (($j['status'] ?? '') === 'success') $fini = true;
            $progres((int)($j['completed'] ?? 0), (int)($j['total'] ?? 0));
        }, null, 0);
        if (!$fini) throw new ErreurOllama('Téléchargement interrompu : relancez-le, il reprendra où il en était.');
    }

    private function appel(string $chemin, array $corps): array
    {
        $ch = curl_init($this->base . $chemin);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($corps), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROXY => '']);
        $r = curl_exec($ch);
        if ($r === false) throw $this->erreurReseau(curl_errno($ch));
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string)$r, true) ?: []];
    }

    private function flux(string $chemin, array $corps, callable $recevoir, ?callable $arret, int $delai): void
    {
        $tampon = '';
        $erreur = null;
        $arrete = false;
        $dernier = 0.0;
        $traiter = function (string $ligne) use (&$erreur, $recevoir) {
            $j = json_decode(trim($ligne), true);
            if (!is_array($j)) return;
            if (!empty($j['error'])) $erreur = (string)$j['error']; else $recevoir($j);
        };
        $ch = curl_init($this->base . $chemin);
        curl_setopt_array($ch, [
            CURLOPT_POSTFIELDS => json_encode($corps, JSON_INVALID_UTF8_SUBSTITUTE), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => $delai, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => function ($ch, $morceau) use (&$tampon, $traiter) {
                $tampon .= $morceau;
                while (($i = strpos($tampon, "\n")) !== false) {
                    $traiter(substr($tampon, 0, $i));
                    $tampon = substr($tampon, $i + 1);
                }
                return strlen($morceau);
            },
            // Appelée aussi pendant que le modèle réfléchit sans rien écrire : l'arrêt reste immédiat.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => function () use ($arret, &$arrete, &$dernier) {
                if (!$arret || microtime(true) - $dernier < 0.5) return 0;
                $dernier = microtime(true);
                return ($arrete = (bool)$arret()) ? 1 : 0;
            },
        ]);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $statut = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($arrete) throw new ArretDemande('Arrêté à votre demande.');
        if ($tampon !== '') $traiter($tampon);
        if ($statut === 404 && $chemin === '/api/chat') throw new ErreurOllama("Le modèle « {$corps['model']} » n'est pas installé sur cet ordinateur. L'administrateur peut le télécharger dans Réglages > Assistant.");
        if ($erreur !== null) throw new ErreurOllama("Ollama a signalé une erreur : $erreur");
        if ($errno) throw $this->erreurReseau($errno);
        if ($statut >= 400) throw new ErreurOllama("Ollama a répondu par une erreur $statut.");
    }

    private function erreurReseau(int $errno): ErreurOllama
    {
        return new ErreurOllama($errno === CURLE_OPERATION_TIMEDOUT
            ? "L'IA n'a pas répondu à temps. Réessayez, ou choisissez un modèle plus léger dans les Réglages."
            : "L'IA ne répond pas : vérifiez qu'Ollama est ouvert sur cet ordinateur (relancez Demarrer.bat), puis cliquez sur Réessayer.");
    }
}
