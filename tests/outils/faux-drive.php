<?php
// Google simulé : jetons, dossiers et fichiers, gardés dans un fichier JSON que les tests peuvent lire et modifier.
function fauxDrive(string $f, string $methode, string $chemin, string $tete, string $recu): ?array
{
    $e = json_decode(file_get_contents($f), true);
    $sauver = function () use (&$e, $f) { file_put_contents($f, json_encode($e)); };
    $u = parse_url($chemin);
    parse_str($u['query'] ?? '', $q);
    $json = fn($c, $s = 200) => [$s, ['Content-Type: application/json'], json_encode($c)];
    if ($u['path'] === '/token') {
        parse_str($recu, $p);
        $e['jetons'][] = $p;
        $sauver();
        if (!$e['valide']) return $json(['error' => 'invalid_grant'], 400);
        return $json(['access_token' => $e['jeton'], 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/drive.file'] + ($p['grant_type'] === 'authorization_code' ? ['refresh_token' => 'renouvellement-secret'] : []));
    }
    if (!str_starts_with($u['path'], '/drive/v3/') && !str_starts_with($u['path'], '/upload/drive/')) return null;
    if (!str_contains($tete, "Authorization: Bearer {$e['jeton']}\r\n")) return $json(['error' => ['code' => 401]], 401);
    if ($u['path'] === '/drive/v3/about') return $json(['user' => ['emailAddress' => 'agence@example.org']]);
    if ($methode === 'GET') {
        $l = array_filter($e['fichiers'], function ($x) use ($q) {
            if (preg_match("/key='(\w+)' and value='(\w+)'/", $q['q'], $m) && ($x['appProperties'][$m[1]] ?? '') !== $m[2]) return false;
            if (preg_match("/'(\w+)' in parents/", $q['q'], $m) && !in_array($m[1], $x['parents'] ?? [], true)) return false;
            return !str_contains($q['q'], "mimeType='") || ($x['mimeType'] ?? '') === 'application/vnd.google-apps.folder';
        });
        return $json(['files' => array_values($l)]);
    }
    $corps = $recu;
    $pdf = null;
    if (str_starts_with($u['path'], '/upload/')) {
        preg_match('/boundary=(\S+)/', $tete, $m);
        [, $a, $b] = explode("--{$m[1]}", $recu);
        $corps = explode("\r\n\r\n", $a, 2)[1];
        $pdf = substr(explode("\r\n\r\n", $b, 2)[1], 0, -2);
    }
    $x = json_decode($corps, true) + ['id' => 'f' . count($e['fichiers']), 'createdTime' => gmdate('c')];
    if ($pdf !== null) $x += ['md5Checksum' => md5($pdf), 'mimeType' => 'application/pdf'];
    $x['webViewLink'] = "https://drive.google.com/file/d/{$x['id']}/view";
    $e['fichiers'][] = $x;
    $perdue = !empty($e['reponsePerdue']); // Google a bien reçu le fichier, mais la réponse n'arrive pas
    if ($perdue && $pdf !== null) $e['reponsePerdue'] = false;
    $sauver();
    return $perdue && $pdf !== null ? [500, [], 'coupure'] : $json($x);
}
