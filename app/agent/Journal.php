<?php
// Journal des opérations de l'assistant : qui, quel outil, quel candidat, quel résultat. Jamais le contenu des dossiers.
declare(strict_types=1);

final class Journal
{
    private const TAILLE_MAX = 2_000_000;

    public function __construct(private string $fichier) {}

    public function noter(array $utilisateur, string $outil, string $libelle, string $resultat, ?string $candidat = null, int $dureeMs = 0): void
    {
        if (is_file($this->fichier) && filesize($this->fichier) > self::TAILLE_MAX) @rename($this->fichier, $this->fichier . '.ancien');
        $l = ['date' => gmdate('Y-m-d\TH:i:s\Z'), 'utilisateur' => $utilisateur['id'], 'nom' => $utilisateur['nom'], 'outil' => $outil,
            'libelle' => $libelle, 'candidat' => $candidat, 'resultat' => $resultat, 'dureeMs' => $dureeMs];
        file_put_contents($this->fichier, json_encode($l, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
    }

    // Les plus récentes d'abord. $utilisateur null : tous les comptes (administrateur).
    public function lire(int $max = 100, ?string $utilisateur = null): array
    {
        $sortie = [];
        foreach ([$this->fichier, $this->fichier . '.ancien'] as $f) {
            if (!is_file($f)) continue;
            foreach (array_reverse(file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) as $l) {
                $j = json_decode($l, true);
                if (!is_array($j) || ($utilisateur !== null && $j['utilisateur'] !== $utilisateur)) continue;
                $sortie[] = $j;
                if (count($sortie) >= $max) return $sortie;
            }
        }
        return $sortie;
    }
}
