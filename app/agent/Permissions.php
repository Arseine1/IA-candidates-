<?php
// Décide si une action demandée par le modèle est exécutée, soumise à l'utilisateur ou refusée.
declare(strict_types=1);

final class Permissions
{
    /** @param string[] $desactives outils coupés par l'administrateur */
    public function __construct(private array $desactives = []) {}

    public function decision(Outil|Scenario $o): string
    {
        if (in_array($o->nom, $this->desactives, true)) return Outil::INTERDIT;
        return $o instanceof Scenario ? Outil::LECTURE : $o->risque; // les étapes d'un scénario sont vérifiées une à une
    }
    public function desactives(): array { return $this->desactives; }

    // Empreinte de l'action exacte montrée à l'utilisateur : un seul paramètre changé et l'accord ne vaut plus.
    public static function empreinte(string $outil, array $args, string $description): string
    {
        ksort($args);
        return hash('sha256', json_encode([$outil, $args, $description], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
