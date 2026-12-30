<?php
// Liste fermée de ce que l'assistant peut faire. Le modèle ne peut appeler que ces outils, avec ces paramètres.
declare(strict_types=1);

// Ce qu'un outil renvoie : un texte court pour le modèle, et des blocs que l'écran affiche tels quels
// (les données d'un dossier ne sont jamais recopiées par le modèle, qui pourrait les déformer).
final class Resultat
{
    public function __construct(
        public string $texte,
        public array $blocs = [],
        public ?array $candidat = null,  // ['id' => ..., 'nom' => ...] : devient le candidat en cours
        public bool $question = false,   // l'utilisateur doit préciser : la tâche s'arrête là
        public array $donnees = [],      // pour la conclusion d'un scénario, jamais montré au modèle
        public ?array $suite = null,     // ['outil' => ..., 'args' => ...] : action à proposer aussitôt à l'utilisateur
    ) {}
}

// La demande en cours, telle que l'utilisateur l'a écrite : certains outils la lisent directement
// plutôt que d'en recevoir une copie faite par le modèle, qui pourrait la déformer.
final class Contexte
{
    public static string $demande = '';
    public static string $auteur = '';
    public static ?Closure $arret = null; // vrai si l'utilisateur a demandé l'arrêt
}

class ErreurParametres extends RuntimeException {}

final class Outil
{
    public const LECTURE = 'lecture';
    public const A_VALIDER = 'a_valider';
    public const INTERDIT = 'interdit';

    // $parametres : nom => ['type' => 'string', 'description' => ..., 'enum' => [...]?, 'obligatoire' => bool]
    // $preparer (actions modifiantes) : contrôle la demande et renvoie la phrase à faire valider, ou un Resultat si elle est impossible.
    public function __construct(
        public string $nom,
        public string $libelle,
        public string $description,
        public array $parametres,
        public string $risque,
        public Closure $executer,
        public ?Closure $preparer = null,
        public bool $interne = false,    // étape de scénario, invisible pour le modèle
        public ?Closure $annuler = null, // après un refus : fait le ménage
        public bool $conclut = false,    // son texte est la réponse finale : le modèle ne le reformule pas (il pourrait le déformer)
    ) {
        if ($risque === self::A_VALIDER && !$preparer) throw new LogicException("$nom : une action à valider doit pouvoir être décrite.");
    }
}

// Tâche connue : le code fixe les étapes, le modèle ne fait que la choisir.
final class Scenario
{
    // $etapes(args) : liste de ['outil', 'args', 'libelle'], ou un Resultat s'il faut d'abord une précision.
    // $conclure(donnees[]) : Resultat final.
    public function __construct(
        public string $nom, public string $libelle, public string $description, public array $parametres,
        public Closure $etapes, public Closure $conclure,
    ) {}
}

final class RegistreOutils
{
    /** @var array<string, Outil|Scenario> */
    private array $entrees = [];

    public function ajouter(Outil|Scenario ...$l): self
    {
        foreach ($l as $o) $this->entrees[$o->nom] = $o;
        return $this;
    }
    public function trouver(string $nom): Outil|Scenario|null { return $this->entrees[$nom] ?? null; }

    // Outils visibles (réglages et modèle), sans les étapes internes.
    public function publics(): array { return array_filter($this->entrees, fn($o) => !($o instanceof Outil && $o->interne)); }

    public function pourOllama(array $desactives = []): array
    {
        $sortie = [];
        foreach ($this->publics() as $o) {
            if (in_array($o->nom, $desactives, true) || ($o instanceof Outil && $o->risque === Outil::INTERDIT)) continue;
            $props = [];
            $obligatoires = [];
            foreach ($o->parametres as $n => $p) {
                $props[$n] = array_filter(['type' => 'string', 'description' => $p['description'], 'enum' => $p['enum'] ?? null]);
                if (!empty($p['obligatoire'])) $obligatoires[] = $n;
            }
            $sortie[] = ['type' => 'function', 'function' => ['name' => $o->nom, 'description' => $o->description,
                'parameters' => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $obligatoires]]];
        }
        return $sortie;
    }

    // Ne garde que les paramètres connus ; lève ErreurParametres si un paramètre obligatoire manque ou si une valeur est hors liste.
    public static function valider(Outil|Scenario $o, array $args): array
    {
        $propres = [];
        foreach ($o->parametres as $n => $p) {
            $v = $args[$n] ?? null;
            if (is_bool($v) || is_array($v)) throw new ErreurParametres("Le paramètre « $n » doit être un texte.");
            $v = trim((string)$v);
            if (in_array(mb_strtolower($v), ['null', 'none', 'undefined'], true)) $v = '';
            if ($v === '') {
                if (!empty($p['obligatoire'])) throw new ErreurParametres("Le paramètre « $n » est obligatoire.");
                continue;
            }
            if (mb_strlen($v) > 300) throw new ErreurParametres("Le paramètre « $n » est trop long.");
            if (isset($p['enum']) && !in_array($v, $p['enum'], true)) throw new ErreurParametres("Le paramètre « $n » doit valoir : " . implode(', ', $p['enum']) . '.');
            $propres[$n] = $v;
        }
        return $propres;
    }
}
