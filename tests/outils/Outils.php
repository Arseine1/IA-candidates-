<?php
declare(strict_types=1);

// Dossier temporaire effacé à la fin du test, petits serveurs locaux et exécution de PHP à part.
final class Outils
{
    private static array $processus = [];

    public static function dossierTemporaire(): string
    {
        $d = sys_get_temp_dir() . '/ia-tests-' . bin2hex(random_bytes(6));
        mkdir($d, 0700, true);
        return $d;
    }

    public static function effacer(string $chemin): void
    {
        if (is_dir($chemin)) {
            foreach (array_diff(scandir($chemin), ['.', '..']) as $f) self::effacer("$chemin/$f");
            rmdir($chemin);
        } elseif (file_exists($chemin)) unlink($chemin);
    }

    // Certificat auto-signé pour 127.0.0.1 ; le même fichier sert de liste d'autorités reconnues.
    public static function certificat(string $dossier, string $nom): string
    {
        $conf = "$dossier/$nom.cnf";
        file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\n");
        $o = ['config' => $conf, 'x509_extensions' => 'v3', 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $cle = openssl_pkey_new($o);
        $x = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $cle, $o), null, $cle, 1, $o, random_int(1, 1 << 30));
        openssl_x509_export($x, $cert);
        openssl_pkey_export($cle, $prive, null, $o);
        file_put_contents("$dossier/$nom.crt", $cert);
        file_put_contents("$dossier/$nom.pem", $cert . $prive);
        return "$dossier/$nom";
    }

    // $reponses : chemin => [statut, en-têtes, corps]. Renvoie [port, fichier des requêtes reçues].
    public static function serveurHttps(string $dossier, string $pem, array $reponses): array
    {
        $id = bin2hex(random_bytes(4));
        file_put_contents("$dossier/$id.json", json_encode($reponses));
        $journal = "$dossier/$id.log";
        touch($journal);
        $p = proc_open([PHP_BINARY, __DIR__ . '/serveur-https.php', $pem, "$dossier/$id.json", $journal], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $tubes);
        self::$processus[] = $p;
        return [(int)trim((string)fgets($tubes[1])), $journal];
    }

    public static function serveurPhp(string $racine, string $script): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        self::$processus[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $racine, $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $t);
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $port);
            if ($c) { fclose($c); return $port; }
            usleep(50000);
        }
        throw new RuntimeException('Serveur PHP de test non démarré.');
    }

    public static function arreterServeurs(): void
    {
        foreach (self::$processus as $p) { proc_terminate($p); proc_close($p); }
        self::$processus = [];
    }

    // Exécute du code PHP dans un processus à part (constantes propres à chaque test).
    public static function php(string $code): string
    {
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $t);
        $sortie = stream_get_contents($t[1]) . stream_get_contents($t[2]);
        proc_close($p);
        return $sortie;
    }
}
