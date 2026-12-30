<?php
// Amorce des tests : rien ici ne touche aux vraies données ni au vrai serveur.
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/outils/Outils.php';
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');
