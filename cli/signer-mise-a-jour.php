<?php
// Avant chaque publication :  php cli/signer-mise-a-jour.php candidatures-ia.zip "D:/cles-privees/cle-maj-privee.pem"
// Déposez ensuite le zip ET le fichier .sig, côte à côte, sur l'espace web.
declare(strict_types=1);
require_once __DIR__ . '/../app/services/SignatureMaj.php';

if ($argc !== 3) { fwrite(STDERR, "Utilisation : php cli/signer-mise-a-jour.php <zip> <clé privée>\n"); exit(1); }
try {
    $sig = signerMiseAJour($argv[1], $argv[2]);
    $publique = (string)@file_get_contents(__DIR__ . '/../app/lib/cle-maj.pub.pem');
    if (!verifierSignatureMaj($argv[1], (string)file_get_contents($sig), $publique)) {
        unlink($sig);
        throw new RuntimeException("Cette clé privée ne correspond pas à app/lib/cle-maj.pub.pem : les postes refuseraient la mise à jour.");
    }
    echo "Signature créée : $sig\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
