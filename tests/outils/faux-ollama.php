<?php
// Ollama simulé (php -S) : choisit un outil d'après des mots de la demande, puis conclut.
$chemin = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$d = json_decode(file_get_contents('php://input'), true);
$dire = fn(array $j) => print(json_encode($j, JSON_UNESCAPED_UNICODE) . "\n");
if ($chemin === '/api/tags') return $dire(['models' => [['name' => 'llama3.1:8b'], ['name' => 'sans-outils:1b']]]);
if ($chemin === '/api/show') {
    if (!in_array($d['model'], ['llama3.1:8b', 'sans-outils:1b'], true)) { http_response_code(404); return $dire(['error' => 'absent']); }
    return $dire(['capabilities' => $d['model'] === 'llama3.1:8b' ? ['completion', 'tools'] : ['completion']]);
}
if ($chemin === '/api/pull') {
    if ($d['model'] === 'inconnu') return $dire(['error' => 'pull model manifest: file does not exist']);
    return $dire(['status' => 'success', 'completed' => 10, 'total' => 10]);
}
file_put_contents(getenv('JOURNAL_OLLAMA'), json_encode($d, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
$dernier = end($d['messages']);
if ($dernier['role'] === 'tool') return $dire(['message' => ['content' => 'Voici le résultat.'], 'done' => true]);
$systeme = $d['messages'][0]['content'];
if (str_contains($systeme, 'Tu es traducteur')) return $dire(['message' => ['content' => $dernier['content']], 'done' => true]); // renvoie le texte tel quel
if (str_contains($systeme, 'Tu écris en allemand')) return $dire(['message' => ['content' => "Sehr geehrte Damen und Herren,\n\nvielen Dank für Ihre Nachricht."], 'done' => true]);
$t = mb_strtolower($dernier['content']);
if (str_contains($t, 'lent')) sleep(8);
if (str_contains($t, 'panne')) { http_response_code(500); return $dire(['error' => 'mémoire insuffisante']); }
$nom = preg_match('/(mbarga|talompa|ngono marie-claire|ngono marie|ngono|essomba)/', $t, $m) ? $m[1] : '';
if (preg_match('/remplis « (.+?) »/u', $t, $m)) return $dire(['message' => ['content' => '', 'tool_calls' => [['function' => ['name' => 'preparer_document', 'arguments' => ['candidat' => $nom, 'modele' => $m[1]]]]]], 'done' => true]);
$outil = match (true) {
    str_contains($t, 'bilan') => 'faire_bilan', str_contains($t, 'dois-je faire') => 'lister_taches', str_contains($t, 'visa') => 'verifier_visa', str_contains($t, 'e-mail') => 'preparer_courriel',
    str_contains($t, 'drive') => 'rechercher_documents_drive',
    str_contains($t, 'lettre') => 'rediger_lettre', str_contains($t, 'manque') => 'verifier_dossier', str_contains($t, 'incomplets') => 'controler_tous_les_dossiers',
    str_contains($t, 'historique') => 'consulter_historique', str_contains($t, 'liste') => 'rechercher_candidat', $nom !== '' => 'consulter_candidat', default => null,
};
$dire(['message' => $outil ? ['content' => '', 'tool_calls' => [['function' => ['name' => $outil, 'arguments' => $nom === '' ? new stdClass() : ['candidat' => $nom]]]]] : ['content' => 'Bonjour ! Que puis-je faire ?'], 'done' => true]);
