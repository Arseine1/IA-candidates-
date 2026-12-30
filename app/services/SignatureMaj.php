<?php
// Signature des mises à jour : le zip publié est signé avec une clé privée gardée par la personne qui
// publie ; chaque poste vérifie la signature avec la clé publique livrée dans l'application.
declare(strict_types=1);

function creerClesMaj(string $fichierPrive, string $fichierPublic): void
{
    foreach ([$fichierPrive, $fichierPublic] as $f) {
        if (file_exists($f)) throw new RuntimeException("Une clé existe déjà : $f. Elle n'a pas été remplacée.");
    }
    // Réglages minimaux fournis ici : le PHP embarqué sous Windows n'a pas toujours son openssl.cnf.
    $conf = tempnam(sys_get_temp_dir(), 'cle');
    file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n");
    try {
        $o = ['config' => $conf, 'private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $cle = openssl_pkey_new($o);
        if (!$cle || !openssl_pkey_export($cle, $prive, null, $o)) throw new RuntimeException('Création de la clé impossible : ' . openssl_error_string());
    } finally {
        @unlink($conf);
    }
    $masque = umask(0077); // clé privée lisible par son seul propriétaire
    $ok = file_put_contents($fichierPrive, $prive);
    umask($masque);
    if ($ok === false || file_put_contents($fichierPublic, openssl_pkey_get_details($cle)['key']) === false) {
        throw new RuntimeException("Impossible d'enregistrer les clés : vérifiez les dossiers indiqués.");
    }
}

// Le zip est téléchargeable par tous : mots de passe, jeton et données personnelles n'ont rien à y faire.
function elementsInterditsMaj(string $zip): array
{
    $z = new ZipArchive();
    if ($z->open($zip) !== true) throw new RuntimeException("Zip illisible : $zip");
    $trouves = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $nom = ltrim(str_replace('\\', '/', (string)$z->getNameIndex($i)), '/');
        $interdit = preg_match('#(^|/)(secrets\.php|\.env)$|^(data|candidats)/.*[^/]$|(^|/)(candidate-TGS-API|passerelle)/config\.php$#i', $nom)
            || (preg_match('/\.(pem|key)$/i', $nom) && (preg_match('/privee/i', $nom) || str_contains((string)$z->getFromIndex($i), 'PRIVATE KEY')));
        if ($interdit) $trouves[] = $nom;
    }
    $z->close();
    return $trouves;
}

function signerMiseAJour(string $zip, string $fichierPrive): string
{
    $interdits = elementsInterditsMaj($zip);
    if ($interdits) {
        throw new RuntimeException('Signature refusée, ce zip contient des éléments privés : ' . implode(', ', array_slice($interdits, 0, 10)) . '. Refaites-le sans eux.');
    }
    $cle = openssl_pkey_get_private((string)@file_get_contents($fichierPrive));
    if (!$cle) throw new RuntimeException("Clé privée illisible : $fichierPrive");
    if (!openssl_sign((string)file_get_contents($zip), $signature, $cle, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signature impossible.');
    if (file_put_contents("$zip.sig", base64_encode($signature) . "\n") === false) throw new RuntimeException("Impossible d'écrire $zip.sig");
    return "$zip.sig";
}

function verifierSignatureMaj(string $zip, string $signature, string $clePublique): bool
{
    $s = base64_decode(trim($signature), true);
    $cle = $clePublique === '' ? false : openssl_pkey_get_public($clePublique);
    $contenu = @file_get_contents($zip);
    if (!$s || !$cle || $contenu === false) return false;
    return openssl_verify($contenu, $s, $cle, OPENSSL_ALGO_SHA256) === 1;
}
