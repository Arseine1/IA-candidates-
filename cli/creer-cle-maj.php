<?php
// À lancer UNE SEULE FOIS, par la personne qui publie les mises à jour :
//   php cli/creer-cle-maj.php "D:/cles-privees"
// La clé privée va dans ce dossier (hors du projet) ; la clé publique est ajoutée à l'application.
declare(strict_types=1);
require_once __DIR__ . '/../app/services/SignatureMaj.php';

$projet = str_replace('\\', '/', (string)realpath(__DIR__ . '/..'));
$dossier = realpath($argv[1] ?? '') ?: '';
if (($argv[1] ?? '') === '' || !is_dir($dossier)) { fwrite(STDERR, "Indiquez un dossier existant, en dehors du projet.\n"); exit(1); }
if (stripos(str_replace('\\', '/', $dossier) . '/', $projet . '/') === 0) { fwrite(STDERR, "La clé privée doit être rangée en dehors du projet.\n"); exit(1); }
try {
    creerClesMaj("$dossier/cle-maj-privee.pem", "$projet/app/lib/cle-maj.pub.pem");
    echo "Clé privée : $dossier/cle-maj-privee.pem (à sauvegarder, à ne jamais partager)\nClé publique : app/lib/cle-maj.pub.pem (à livrer avec l'application)\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
