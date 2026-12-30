<?php
// Petit serveur HTTPS de test : php serveur-https.php <certificat+clé> <réponses.json> <journal>
declare(strict_types=1);

[, $pem, $fichierReponses, $journal] = $argv;
$reponses = json_decode(file_get_contents($fichierReponses), true);
$s = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]));
echo substr(strrchr(stream_socket_get_name($s, false), ':'), 1), "\n";
while (true) {
    $c = @stream_socket_accept($s, 3600);
    if (!$c) continue;
    if (!@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) { fclose($c); continue; }
    $tete = '';
    while (!str_contains($tete, "\r\n\r\n") && ($l = fgets($c)) !== false) $tete .= $l;
    if (preg_match('/content-length: (\d+)/i', $tete, $x) && $x[1] > 0) stream_get_contents($c, (int)$x[1]);
    file_put_contents($journal, $tete, FILE_APPEND);
    $chemin = explode(' ', $tete)[1] ?? '/';
    [$statut, $entetes, $corps] = $reponses[$chemin] ?? [404, [], '<html>Introuvable</html>'];
    if (str_starts_with($corps, 'fichier:')) $corps = file_get_contents(substr($corps, 8));
    fwrite($c, "HTTP/1.1 $statut X\r\nContent-Length: " . strlen($corps) . "\r\nConnection: close\r\n" . implode('', array_map(fn($h) => "$h\r\n", $entetes)) . "\r\n$corps");
    fclose($c);
}
