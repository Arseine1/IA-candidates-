<?php
// Alternative au Planificateur de tâches Windows : relance tick.php toutes les minutes, indéfiniment,
// tant que cette fenêtre reste ouverte (même principe que l'ancienne version : une fenêtre à laisser allumée).
declare(strict_types=1);

echo "Candidatures IA : tâche de fond démarrée. Laissez cette fenêtre ouverte.\n";
echo "Fermez-la uniquement si vous voulez arrêter les phases, vérifications et synchronisations automatiques.\n\n";

while (true) {
    $debut = date('H:i:s');
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/tick.php'));
    echo "[$debut] passage effectué.\n";
    sleep(60);
}
