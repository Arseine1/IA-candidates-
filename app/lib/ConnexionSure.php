<?php
// Réglages communs à tous les échanges avec le serveur en ligne : HTTPS obligatoire, certificat
// vérifié, aucune redirection suivie (l'en-tête du jeton partirait sinon vers une autre adresse).
declare(strict_types=1);

if (!defined('FICHIER_CERTIFICATS')) define('FICHIER_CERTIFICATS', __DIR__ . '/cacert.pem');

// Ce texte ne doit pas contenir « injoignable » : estCoupureReseau() y verrait une simple coupure
// Internet et relancerait les phases, alors qu'un certificat refusé demande une intervention.
const MESSAGE_CERTIFICAT = "Connexion sécurisée refusée : le certificat du serveur n'est pas valide. Aucune donnée n'a été envoyée. Vérifiez la date et l'heure de l'ordinateur, puis prévenez l'administrateur.";

class ErreurCertificat extends RuntimeException {}

function optionsConnexionSure(string $url): array
{
    if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException('Adresse non sécurisée refusée : le serveur doit être appelé en https.');
    }
    return [
        CURLOPT_URL => $url,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO => FICHIER_CERTIFICATS,
    ];
}

// Certificat inconnu, expiré ou au mauvais nom (51, 60), ou liste de certificats illisible (77) :
// réessayer ne changera rien.
function erreurCertificat(int $errno): bool
{
    return in_array($errno, [51, 60, 77], true);
}
