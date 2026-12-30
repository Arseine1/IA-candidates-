<?php
declare(strict_types=1);

// Les avertissements PHP mineurs ne doivent jamais polluer les réponses JSON envoyées au navigateur ;
// ils restent dans le journal d'erreurs d'Apache/PHP pour qui voudrait les consulter.
ini_set('display_errors', '0');

require __DIR__ . '/../vendor/autoload.php';

// Protection : l'application ne répond qu'à localhost (comme la version Node).
$HOTES_OK = '/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/';
if (!preg_match($HOTES_OK, $_SERVER['HTTP_HOST'] ?? '')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['erreur' => 'Accès refusé : adresse non autorisée.']);
    exit;
}
$origine = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($origine && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    $o = preg_replace('#^https?://#', '', $origine);
    if (!preg_match($HOTES_OK, $o)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['erreur' => 'Accès refusé : origine non autorisée.']);
        exit;
    }
}

// Certificat du serveur en ligne refusé : l'écran affiche la raison. Les autres erreurs imprévues gardent
// le comportement habituel (réponse 500 vide, détail dans le journal).
set_exception_handler(function (Throwable $e) {
    error_log('Uncaught ' . $e);
    http_response_code(500);
    if (!$e instanceof ErreurCertificat) return;
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['erreur' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
});

require __DIR__ . '/../app/routes.php';

// Filet de sécurité : SEULEMENT pour le serveur de développement intégré de PHP (php -S), qui
// calcule mal SCRIPT_NAME quand le dernier segment de l'URL contient un point (ex. apercu.pdf) —
// il croit alors que la route demandée est le « script », comme si l'application était dans un
// sous-dossier portant ce nom. Sous Apache (déploiement réel), ce problème ne se produit pas et
// ce correctif ne s'applique pas : la détection normale du sous-dossier (ex. /prospect-ia-php/public)
// continue de fonctionner.
if (PHP_SAPI === 'cli-server') {
    Flight::request()->url = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
}

// Par défaut, Flight transforme même un simple avertissement PHP (ex. "clé de tableau absente") en erreur
// fatale (page 500) — beaucoup trop strict pour du code porté depuis JavaScript, où ce genre d'accès est
// sans conséquence. On désactive cette conversion ; seules les vraies exceptions restent gérées par Flight.
Flight::set('flight.handle_errors', false);
Flight::set('flight.log_errors', true);
Flight::start();
