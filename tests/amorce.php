<?php
// Amorce des tests : rien ici ne touche aux vraies données ni au vrai serveur.
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/outils/Outils.php';
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');

// Dossiers fictifs et base en ligne inexistante : un test qui oublierait de préparer ses données échoue tout de suite.
$racineTests = Outils::dossierTemporaire();
mkdir("$racineTests/data");
mkdir("$racineTests/prompts");
copy(__DIR__ . '/../prompts/agent.txt', "$racineTests/prompts/agent.txt");
file_put_contents("$racineTests/data/reglages-partages-cache.json", json_encode(['lu' => time() + 100000, 'valeurs' => new stdClass()]));
define('RACINE', $racineTests);
define('URL_PASSERELLE_DISTANTE', 'https://127.0.0.1:1/');
define('JETON_DISTANT', 'jeton-secret-de-test');
register_shutdown_function(fn() => Outils::effacer($racineTests));
global $config; // l'amorce est chargée depuis une fonction de PHPUnit
require_once __DIR__ . '/../app/lib/config.php';
require_once __DIR__ . '/outils/DossiersFictifs.php';
