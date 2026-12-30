<?php
// Télécharge un modèle d'IA avec Ollama (lancé en processus détaché depuis Réglages > Assistant).
declare(strict_types=1);
require_once __DIR__ . '/../app/agent/amorce.php';

set_time_limit(0);
memoireAgent();
$modele = (string)($argv[1] ?? '');
$noter = fn(array $d) => file_put_contents(dossierAgent() . '/telechargement.json', json_encode(['modele' => $modele, 'maj' => time()] + $d, JSON_UNESCAPED_UNICODE), LOCK_EX);
$dernier = 0.0;
try {
    clientOllamaAgent()->telecharger($modele, function (int $fait, int $total) use ($noter, &$dernier) {
        if (microtime(true) - $dernier < 1) return;
        $dernier = microtime(true);
        $noter(['etat' => 'en_cours', 'fait' => $fait, 'total' => $total]);
    });
    $noter(['etat' => 'ok']);
} catch (Throwable $e) {
    $noter(['etat' => 'erreur', 'message' => $e instanceof ErreurOllama ? $e->getMessage() : 'Le téléchargement a échoué.']);
}
