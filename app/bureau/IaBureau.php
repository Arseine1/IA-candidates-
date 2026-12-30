<?php
// Demande un texte au modèle local (traduction, corps d'e-mail). Mêmes réglages de chargement que l'assistant,
// pour qu'Ollama ne recharge pas le modèle à chaque alternance.
declare(strict_types=1);

final class IaBureau
{
    public static ?MoteurIa $moteur = null; // remplacé dans les tests

    public static function demander(array $messages, int $jetons = 1800): string
    {
        $options = array_merge(optionsOllama(0.1)['options'], ['num_predict' => $jetons]);
        $r = (self::$moteur ?? clientOllamaAgent())->converser(modeleAgent(), $messages, [], $options, Contexte::$arret);
        if ($r['contenu'] === '') throw new ErreurOllama("L'IA n'a rien répondu. Réessayez.");
        return $r['contenu'];
    }
}
