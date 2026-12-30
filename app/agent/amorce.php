<?php
// Assemble l'assistant à partir des réglages de l'application. Seul endroit qui relie les modules entre eux.
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/OutilsCandidats.php';
require_once __DIR__ . '/OutilsDocuments.php';
require_once __DIR__ . '/OutilsBureau.php';
require_once __DIR__ . '/Orchestrateur.php';

function dossierAgent(): string { return $GLOBALS['config']['dossierData'] . '/agent'; }
function memoireAgent(): Memoire { static $m = []; return $m[dossierAgent()] ??= new Memoire(dossierAgent()); }
function journalAgent(): Journal { memoireAgent(); return new Journal(dossierAgent() . '/journal.jsonl'); }
function modeleAgent(): string { return $GLOBALS['config']['iaModeleAgent'] ?: $GLOBALS['config']['iaModele']; }
function clientOllamaAgent(): ClientOllama { return new ClientOllama(preg_replace('#/api/.*$#', '', $GLOBALS['config']['iaUrl'] ?: URL_IA_LOCALE), delaiSecondesIa()); }
function registreAgent(): RegistreOutils { return (new RegistreOutils())->ajouter(...OutilsCandidats::outils(), ...OutilsDocuments::outils(), ...OutilsBureau::outils()); }

function orchestrateurAgent(): Orchestrateur
{
    // Même taille de contexte et mêmes cœurs que les lettres (sinon Ollama recharge le modèle à chaque
    // alternance) ; seuls changent des réglages sans effet sur le chargement.
    $options = array_merge(optionsOllama(0.1)['options'], ['num_predict' => 500, 'repeat_penalty' => 1.05]);
    $consignes = @file_get_contents(RACINE . '/prompts/agent.txt');
    if ($consignes === false) throw new RuntimeException("Le fichier prompts/agent.txt est introuvable : il contient les règles de l'assistant.");
    return new Orchestrateur(clientOllamaAgent(), registreAgent(), new Permissions($GLOBALS['config']['agentOutilsDesactives']), memoireAgent(), journalAgent(),
        modeleAgent(), $options, trim($consignes), fn() => (bool)progressionIA()['actif']);
}

function lancerAgent(): void { lancerProcessusDetache([cheminPhpCli(), RACINE . '/cli/executer-agent.php']); }
// Relance le traitement s'il s'est arrêté avec des tâches en attente (appelé chaque minute par cli/tick.php).
function reprendreAgentSiBesoin(): void
{
    if (is_dir(dossierAgent()) && memoireAgent()->taches(null, ['en_attente', 'en_cours'])) lancerAgent(); // sans effet s'il tourne déjà (verrou)
}
