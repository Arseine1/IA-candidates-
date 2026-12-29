<?php
// Port de src/ia.js : appels à l'IA locale (Ollama), suivi de progression (fichier), contrôle et mise en forme.
declare(strict_types=1);

require_once __DIR__ . '/../lib/stockage.php';
require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/LettrePdf.php';

function delaiSecondesIa(): int { global $config; return max(10, $config['iaDelaiSecondes']); }

function promptSysteme(): string
{
    $fichier = RACINE . '/prompts/systeme.txt';
    $t = @file_get_contents($fichier);
    if ($t === false) throw new Exception("Le fichier $fichier est introuvable : il contient les règles données à l'IA.");
    return trim($t);
}

function nomFournisseurIa(): string { return 'Llama (sur cet ordinateur)'; }

const HOTES_LOCAUX_IA = ['localhost', '127.0.0.1', '::1', '[::1]'];
function adresseLocaleIa(string $url): bool
{
    $hote = parse_url($url, PHP_URL_HOST);
    return $hote !== null && in_array($hote, HOTES_LOCAUX_IA, true);
}
const URL_IA_LOCALE = 'http://localhost:11434/api/chat';

// ---------- Suivi de la rédaction (fichier, lu/écrit à chaque étape — remplace l'état en mémoire de Node) ----------
function fichierProgressionIa(): string { global $config; return $config['dossierData'] . '/ia-progression.json'; }
function fichierDernierTotalIa(): string { global $config; return $config['dossierData'] . '/ia-dernier-total.json'; }

function lireProgresIa(): array
{
    global $config;
    $p = lireJson(fichierProgressionIa(), [
        'actif' => false, 'candidat' => '', 'etape' => 'repos', 'tentative' => 1, 'modele' => '',
        'debut' => 0, 'debutEtape' => 0, 'debutRedaction' => 0, 'fin' => 0, 'caracteres' => 0, 'attendu' => 3600, 'erreur' => '',
    ]);
    // Filet de sécurité : si une requête précédente a été tuée (erreur fatale, redémarrage d'Apache) sans
    // jamais appeler terminerSuivi(), "actif" resterait bloqué à true pour toujours (contrairement à Node,
    // où un redémarrage du process remettait tout à zéro). Passé le double du délai maximum, on considère
    // que la génération a échoué silencieusement et on libère le verrou.
    if ($p['actif'] && $p['debut'] && (microtime(true) * 1000 - $p['debut']) > (max(10, $config['iaDelaiSecondes']) * 1000 * 2 + 60000)) {
        $p['actif'] = false; $p['etape'] = 'erreur'; $p['fin'] = (int)(microtime(true) * 1000);
        $p['erreur'] = "La génération précédente a été interrompue de façon inattendue.";
        ecrireJson(fichierProgressionIa(), $p);
    }
    return $p;
}
function ecrireProgresIa(array $p): void { ecrireJson(fichierProgressionIa(), $p); }

// « Arrêter la rédaction » : drapeau lu pendant l'écriture de l'IA, qui coupe alors la connexion.
function fichierArretRedaction(): string { return $GLOBALS['config']['dossierData'] . '/redaction-arret.flag'; }
function arretRedactionDemande(): bool { return file_exists(fichierArretRedaction()); }
function demanderArretRedaction(): void
{
    ecrireFileRedaction([]); // les lettres en attente ne sont pas rédigées non plus
    if (progressionIA()['actif']) file_put_contents(fichierArretRedaction(), '1');
}

function demarrerSuivi(string $candidat): void
{
    @unlink(fichierArretRedaction()); // nouvelle rédaction : un ancien arrêt ne la concerne pas
    $dernierTotal = lireJson(fichierDernierTotalIa(), 0);
    $maintenant = (int)(microtime(true) * 1000);
    ecrireProgresIa([
        'actif' => true, 'candidat' => $candidat, 'etape' => 'preparation', 'tentative' => 1, 'modele' => $GLOBALS['config']['iaModele'],
        'debut' => $maintenant, 'debutEtape' => $maintenant, 'debutRedaction' => 0, 'fin' => 0, 'caracteres' => 0,
        'attendu' => $dernierTotal ?: 3600, 'erreur' => '',
    ]);
}
function terminerSuivi(string $erreur = ''): void
{
    $p = lireProgresIa();
    if (!$erreur && $p['caracteres'] > 500) ecrireJson(fichierDernierTotalIa(), $p['caracteres']);
    $p['actif'] = false;
    $p['etape'] = $erreur ? 'erreur' : 'termine';
    $p['fin'] = (int)(microtime(true) * 1000);
    $p['erreur'] = $erreur;
    ecrireProgresIa($p);
}
function progressionIA(): array
{
    $p = lireProgresIa();
    $maintenant = $p['actif'] ? (int)(microtime(true) * 1000) : ($p['fin'] ?: (int)(microtime(true) * 1000));
    $secondes = $p['debut'] ? (int)round(($maintenant - $p['debut']) / 1000) : 0;
    $pourcent = 0;
    $restant = null;
    if ($p['etape'] === 'preparation') {
        $pourcent = min(12, 2 + ((microtime(true) * 1000 - $p['debutEtape']) / 1000) * 0.08);
    } elseif ($p['etape'] === 'redaction') {
        $part = min(1, $p['caracteres'] / max(1, $p['attendu']));
        $pourcent = 12 + $part * 84;
        $duree = (microtime(true) * 1000 - $p['debutRedaction']) / 1000;
        if ($p['caracteres'] > 200 && $duree > 3) $restant = max(0, (int)round(($p['attendu'] - $p['caracteres']) / ($p['caracteres'] / $duree)));
    } elseif ($p['etape'] === 'termine') $pourcent = 100;
    elseif ($p['etape'] === 'erreur') $pourcent = 0;
    return [
        'actif' => $p['actif'], 'candidat' => $p['candidat'], 'etape' => $p['etape'], 'tentative' => $p['tentative'], 'modele' => $p['modele'],
        'pourcent' => (int)round($pourcent), 'secondes' => $secondes, 'restant' => $restant, 'erreur' => $p['erreur'],
        'ageFin' => $p['fin'] ? (int)round((microtime(true) * 1000 - $p['fin']) / 1000) : null,
    ];
}

function erreurReseauIa(string $messageCurl, int $errno, string $url, int $delaiSecondes): Exception
{
    if ($errno === CURLE_OPERATION_TIMEDOUT) {
        return new Exception("L'IA n'a pas répondu dans le délai de $delaiSecondes secondes (réglage « Temps d'attente maximum » dans les Réglages). Avec une IA installée sur l'ordinateur, augmentez ce délai ou choisissez un modèle plus petit.");
    }
    if ($errno === CURLE_COULDNT_CONNECT) {
        return new Exception("Connexion impossible à l'IA ($url) : le serveur ne répond pas. Vérifiez qu'Ollama est lancé sur l'ordinateur.");
    }
    return new Exception("Connexion impossible à l'IA ($url) : $messageCurl.");
}

// Ollama en flux : la réponse arrive morceau par morceau (NDJSON), comme côté Node.
function appelOllama(string $url, array $corps): string
{
    $delaiSecondes = delaiSecondesIa();
    @set_time_limit($delaiSecondes + 60); // une IA locale sur CPU peut demander plusieurs minutes
    $corps['stream'] = true;
    $texte = '';
    $tampon = '';
    $erreurOllama = null;
    $arretePendantLaGeneration = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($corps),
        CURLOPT_TIMEOUT => $delaiSecondes + 30,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_WRITEFUNCTION => function ($curlHandle, $chunk) use (&$texte, &$tampon, &$erreurOllama, &$arretePendantLaGeneration) {
            static $derniereVerifArret = 0;
            static $derniereVerifArretReseau = 0;
            // Clique sur « Arrêter la phase » pendant qu'une lettre est en cours de rédaction : sans ce
            // contrôle, la lettre en cours continuait jusqu'à sa fin (jusqu'à plusieurs minutes) avant
            // que l'arrêt ne soit visible — on vérifie le drapeau d'arrêt régulièrement et on coupe la
            // connexion à l'IA tout de suite si l'arrêt a été demandé, au lieu d'attendre la fin du flux.
            $maintenant = microtime(true);
            if ($maintenant - $derniereVerifArret > 0.5) {
                $derniereVerifArret = $maintenant;
                // function_exists : Ia.php ne dépend pas de Phases.php (c'est l'inverse), donc cette
                // fonction peut ne pas exister si l'IA est appelée en dehors d'une phase de candidature.
                if (function_exists('arretPhaseDemande') && arretPhaseDemande()) { $arretePendantLaGeneration = true; return 0; }
                if (arretRedactionDemande()) { $arretePendantLaGeneration = true; return 0; }
                // Arrêt demandé depuis un AUTRE poste que celui qui rédige : contrôle réseau, donc
                // bien plus espacé (5s) que le contrôle local ci-dessus pour ne pas ralentir la rédaction.
                if ($maintenant - $derniereVerifArretReseau > 5) {
                    $derniereVerifArretReseau = $maintenant;
                    if (function_exists('arretPhaseDemandeReseau') && arretPhaseDemandeReseau()) { $arretePendantLaGeneration = true; return 0; }
                }
            }
            static $depuisDerniereEcriture = 0;
            static $derniereEcriture = 0;
            $tampon .= $chunk;
            while (($i = strpos($tampon, "\n")) !== false) {
                $ligne = substr($tampon, 0, $i);
                $tampon = substr($tampon, $i + 1);
                $ligne = trim($ligne);
                if ($ligne === '') continue;
                $j = json_decode($ligne, true);
                if (!is_array($j)) continue;
                if (!empty($j['error'])) { $erreurOllama = "Ollama : {$j['error']}"; break; }
                $morceauTexte = $j['message']['content'] ?? '';
                $texte .= $morceauTexte;
                $depuisDerniereEcriture += mb_strlen($morceauTexte);
            }
            // On n'écrit la progression sur le disque que de temps en temps (pas à chaque mot reçu) :
            // écrire à chaque morceau ralentissait nettement la rédaction (beaucoup d'écritures disque).
            $maintenant = microtime(true);
            if ($depuisDerniereEcriture > 0 && $maintenant - $derniereEcriture > 0.5) {
                $p = lireProgresIa();
                if ($p['actif']) {
                    $p['caracteres'] += $depuisDerniereEcriture;
                    if ($p['etape'] === 'preparation') { $p['etape'] = 'redaction'; $p['debutRedaction'] = (int)($maintenant * 1000); }
                    ecrireProgresIa($p);
                }
                $depuisDerniereEcriture = 0;
                $derniereEcriture = $maintenant;
            }
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $erreurTxt = curl_error($ch);
    $statut = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($arretePendantLaGeneration) throw new Exception(arretRedactionDemande() ? 'Rédaction arrêtée à votre demande.' : 'Rédaction interrompue : arrêt de la phase demandé.');
    if ($erreurOllama) throw new Exception($erreurOllama);
    if ($ok === false || $errno) throw erreurReseauIa($erreurTxt, $errno, $url, $delaiSecondes);
    if ($statut >= 400) throw new Exception("L'IA a répondu par une erreur $statut : " . mb_substr($texte, 0, 300));
    return $texte;
}

function appelIA(string $systeme, string $utilisateur, ?string $modele = null): string
{
    global $config;
    $modele = $modele ?? $config['iaModele'];
    $url = $config['iaUrl'] ?: URL_IA_LOCALE;
    if (!adresseLocaleIa($url)) throw new Exception("L'IA doit rester sur cet ordinateur : l'adresse du service d'IA n'est pas une adresse locale.");
    if (!$modele) throw new Exception("Aucun modèle d'IA choisi : sélectionnez-en un dans les Réglages.");
    $p = lireProgresIa();
    if ($p['actif']) {
        $p['etape'] = 'preparation'; $p['debutEtape'] = (int)(microtime(true) * 1000);
        $p['debutRedaction'] = 0; $p['caracteres'] = 0; $p['modele'] = $modele;
        ecrireProgresIa($p);
    }
    return appelOllama($url, array_merge(optionsOllama($config['iaTemperature']), [
        'model' => $modele, 'format' => 'json', 'keep_alive' => '3h',
        'messages' => [['role' => 'system', 'content' => $systeme], ['role' => 'user', 'content' => $utilisateur]],
    ]));
}

// Paramètres du modèle (taille de contexte, threads…) : TOUJOURS les mêmes entre une vraie rédaction
// et un simple préchargement (« Charger le modèle »). Si ces réglages diffèrent d'un appel à l'autre,
// Ollama doit décharger puis recharger le modèle avec les nouveaux réglages avant de pouvoir répondre
// — ce qui annule tout l'intérêt de précharger à l'avance (déjà vu : aucun gain de temps constaté).
function optionsOllama(float $temperature): array
{
    return ['options' => [
        // num_thread : nombre de cœurs PHYSIQUES de ce poste (pas les cœurs logiques/hyperthreading, qui
        // n'aident pas ce genre de calcul) — détecté par poste : un chiffre fixe bridait les postes plus puissants.
        // num_predict : plafond dur sur la longueur générée. 900 tokens couvrent largement une lettre
        // de 280 mots + le corps de l'e-mail + l'objet, mais empêche un dérapage à plusieurs centaines
        // de mots en trop (déjà vu : 1297 mots au lieu de 280) si le modèle ne sait pas bien s'arrêter.
        // repeat_penalty : décourage activement la répétition de mots/phrases (vu aussi : Ollama a dû
        // interrompre lui-même une génération partie en boucle, « token repeat limit reached »).
        'temperature' => $temperature, 'num_ctx' => 8192, 'num_thread' => coeursPhysiques(),
        'num_predict' => 900, 'repeat_penalty' => 1.3,
    ]];
}

// Détecté une seule fois puis mémorisé sur le poste (data/, jamais centralisé : propre à la machine).
function coeursPhysiques(): int
{
    global $config;
    $fichier = $config['dossierData'] . '/cpu-coeurs.json';
    $n = (int)@file_get_contents($fichier);
    if ($n >= 1) return $n;
    $n = 0;
    if (stripos(PHP_OS, 'WIN') === 0) {
        $n = (int)trim((string)@shell_exec('powershell -NoProfile -Command "(Get-CimInstance Win32_Processor | Measure-Object NumberOfCores -Sum).Sum"'));
    } elseif (PHP_OS_FAMILY === 'Darwin') {
        $n = (int)trim((string)@shell_exec('sysctl -n hw.physicalcpu 2>/dev/null'));
    } else {
        $n = (int)trim((string)@shell_exec('nproc 2>/dev/null'));
    }
    $n = $n >= 1 ? min($n, 32) : 4;
    @file_put_contents($fichier, (string)$n);
    return $n;
}

function extraireJsonIa(string $texte): array
{
    $brut = preg_replace('/```(?:json)?/i', '', $texte);
    $debut = strpos($brut, '{');
    $fin = strrpos($brut, '}');
    if ($debut === false || $fin === false || $fin <= $debut) throw new Exception('pas de JSON dans la réponse');
    $j = json_decode(substr($brut, $debut, $fin - $debut + 1), true);
    if (!is_array($j)) throw new Exception('JSON non valide');
    return $j;
}

function demanderJson(string $systeme, string $utilisateur, array $champs, ?string $modele = null): array
{
    global $config;
    $modele = $modele ?? $config['iaModele'];
    $derniere = null;
    for ($essai = 1; $essai <= 2; $essai++) {
        try {
            $texte = appelIA($systeme, $utilisateur, $modele);
            $json = extraireJsonIa($texte);
            $sortie = [];
            foreach ($champs as $c) {
                $v = $json[$c] ?? null;
                if (is_array($v)) $v = implode("\n\n", $v);
                if (!is_string($v) || trim($v) === '') throw new Exception("champ « $c » absent ou vide");
                $sortie[$c] = trim($v);
            }
            return $sortie;
        } catch (Throwable $e) {
            if (arretRedactionDemande()) throw new Exception('Rédaction arrêtée à votre demande.'); // pas de second essai
            $derniere = $e;
        }
    }
    throw new Exception("L'IA n'a pas renvoyé un JSON valide après 2 essais ({$derniere->getMessage()}).");
}

function rubriquesFiche(array $fiche): string
{
    $l = [];
    // L'immigration n'est volontairement PAS donnée à l'IA : elle fait l'objet d'un paragraphe fixe,
    // ajouté ensuite (voir completerRubriques) — sinon l'IA écrivait sa propre phrase sur le visa.
    if (!empty($fiche['immigration'])) $l[] = "- Ne parle JAMAIS de visa, d'immigration, de titre de séjour ni de formalités administratives : un paragraphe dédié sera ajouté à part.";
    if (!empty($fiche['placeEcole'])) $l[] = "- Disponibilité d'une place dans une école de formation (à mentionner fidèlement, en une phrase) : {$fiche['placeEcole']}";
    if (!empty($fiche['placeClinique'])) $l[] = "- Disponibilité d'une place dans une clinique (à mentionner fidèlement, en une phrase) : {$fiche['placeClinique']}";
    if (!empty($fiche['niveauLangue'])) $l[] = "- OBLIGATOIRE, dans le MÊME paragraphe que le baccalauréat (Abitur), une phrase indiquant que le candidat possède un certificat de langue allemande (Sprachzertifikat) de niveau {$fiche['niveauLangue']} (écris exactement « {$fiche['niveauLangue']} », n'invente pas d'autre niveau).";
    if (!empty($fiche['motivation'])) $l[] = "- La motivation du candidat tient en quelques lignes : appuie-toi dessus sans la recopier mot pour mot : {$fiche['motivation']}";
    return implode("\n", $l);
}

function consignesUtilisateurIa(array $dossier): string
{
    $fiche = $dossier['fiche'];
    $textes = $dossier['textes'];
    $genre = !empty($fiche['feminin']) ? 'féminin (candidate)' : (!empty($fiche['masculin']) ? 'masculin (candidat)' : 'non précisé');
    $bloc = fn($titre, $t) => "=== $titre ===\n" . ($t ?: '(document non lisible ou absent)') . "\n";
    $metier = !empty($fiche['feminin']) ? 'Pflegefachfrau' : 'Pflegefachmann';
    $naissance = !empty($fiche['naissance']) ? " ; né(e) le {$fiche['naissance']}" : '';
    $nationalite = !empty($fiche['nationalite']) ? " ; nationalité {$fiche['nationalite']}" : '';
    $adresse = !empty($fiche['adresse']) ? " ; adresse {$fiche['adresse']}" : '';
    $suffixeFem = !empty($fiche['feminin']) ? 'e' : '';

    return implode("\n", [
        $bloc('DONNÉES PERSONNELLES ET FICHE DE MOTIVATION DU CANDIDAT', $textes['fiche'] ?? ''),
        $bloc('CV', $textes['cv'] ?? ''),
        "=== CONSIGNES ===
Tu rédiges la lettre UNIQUEMENT à partir de trois sources : (a) le CV, (b) les données personnelles du candidat, (c) sa fiche de motivation. Rien d'autre.
Données personnelles : genre $genre ; prénom {$fiche['prenom']} ; nom {$fiche['nom']}$naissance$nationalite$adresse.

LANGUE : tout est rédigé EN ALLEMAND (Deutsch).

\"lettre\" : Anschreiben (lettre de motivation) en allemand qui doit tenir sur UNE SEULE PAGE : ENTRE 240 ET 280 MOTS (jamais moins de 240), en 4 paragraphes d'environ 60 à 70 mots chacun (4 à 5 phrases par paragraphe, pas 2 ou 3) : (1) présentation à partir des données personnelles (prénom, nom, âge ou date de naissance, nationalité, ville) et de la formation indiquée dans le CV, (2) expérience en matière de soins tirée de la fiche de motivation et du CV, (3) motivation pour le métier de soignant (fiche de motivation) et souhait de suivre la formation chez [CLINIQUE], (4) souhait d'un entretien d'embauche (Vorstellungsgespräch) et remerciement. N'écris pas l'en-tête (adresse, date), ni l'objet (Betreff), ni la formule finale « Mit freundlichen Grüßen » ni la signature : uniquement « Sehr geehrte Damen und Herren, » puis les 4 paragraphes.

Exigences strictes :
- Tous les textes sont en allemand correct (orthographe et grammaire soignées, vouvoiement, ton professionnel et sincère).
- IMPORTANT sur la longueur : les lettres trop courtes sont REFUSÉES. Vise large : écris CHAQUE paragraphe en 4 ou 5 phrases complètes et détaillées (pas des phrases courtes), pour un total d'AU MOINS 240 mots (l'idéal est 250-270). N'arrête jamais un paragraphe après seulement 2 ou 3 phrases courtes. Si tu hésites, développe davantage plutôt que de raccourcir.
- Écris « Sehr geehrte Damen und Herren, » seul sur la première ligne de la lettre, puis sépare chaque paragraphe par une ligne vide (\\n\\n dans le JSON).
- Ne dis RIEN sur [CLINIQUE] à part son nom : ni réputation, ni valeurs, ni spécialités, ni qualité des soins (tu ne les connais pas). Exprime seulement le souhait d'y être formé$suffixeFem (Ausbildung).
- N'invente aucune information : utilise seulement le CV, les données personnelles et la fiche de motivation ci-dessus. Ne détaille pas le baccalauréat (il est joint à part), sauf si le CV le mentionne ; pour le certificat de langue, une seule phrase avec son niveau (voir ci-dessous), sans autre détail.
- Traduis fidèlement en allemand les rubriques ci-dessous (ne les recopie pas en français).
" . rubriquesFiche($fiche) . "
Réponds uniquement par un objet JSON {\"lettre\": \"...\"}.",
    ]);
}

function controleRedaction(?array $r): ?string
{
    $objet = trim($r['objet'] ?? '');
    $corps = trim($r['corps'] ?? '');
    $lettre = trim($r['lettre'] ?? '');
    if ($objet === '' || $corps === '' || $lettre === '') return 'un des trois textes est vide';
    $mots = count(array_values(array_filter(preg_split('/\s+/', $lettre))));
    if ($mots < 200) return "la lettre ne fait que $mots mots (il en faut au moins 240 pour une page bien remplie)";
    if ($mots > 330) return "la lettre est trop longue pour une page ($mots mots, il en faut 240 à 280)";
    $blocs = count(array_values(array_filter(preg_split('/\n\s*\n/', $lettre), fn($b) => trim($b) !== '')));
    if ($blocs < 4) return "la lettre n'a que $blocs bloc(s) : il faut « Sehr geehrte Damen und Herren, » puis 4 paragraphes séparés par une ligne vide";
    if (!preg_match('/^\s*sehr geehrte/i', $lettre)) return 'la lettre doit commencer par « Sehr geehrte Damen und Herren, »';
    if (!preg_match('/sehr geehrte/i', $corps)) return "le texte de l'e-mail doit commencer par « Sehr geehrte Damen und Herren, »";
    $texteComplet = "$objet $corps $lettre";
    if (preg_match('/\b(madame|monsieur|bonjour|je suis|candidature|veuillez|cordialement)\b/i', $texteComplet)) return 'le texte contient du français : tout doit être en allemand';
    // Les lettres é/è/ê/à/ù/î/ô/ç n'existent pas en allemand (qui utilise ä/ö/ü/ß) : leur présence
    // trahit presque toujours un passage en français glissé par erreur, même sans aucun des mots
    // ci-dessus (c'est arrivé : un paragraphe entier inventé en français, jamais détecté avant).
    // Les noms propres (mot commençant par une majuscule : Yaoundé, Sainte Désirée...) sont ignorés :
    // ils déclenchaient une fausse alerte, donc une 2e rédaction complète inutile (temps doublé).
    $sansNomsPropres = preg_replace('/(?<!\p{L})\p{Lu}[\p{L}\-]*/u', '', $texteComplet);
    if (preg_match('/[éèêàùîôç]/u', $sansNomsPropres)) return 'le texte contient des lettres propres au français (é, è, à, ù...) : du français s\'est glissé dedans, tout doit être en allemand';
    if (substr_count(mb_strtolower($lettre), 'sehr geehrte damen und herren') > 1) {
        return 'la formule « Sehr geehrte Damen und Herren » apparaît plusieurs fois : la lettre est corrompue/dupliquée, recommence proprement';
    }
    if (!str_contains($corps, '[CLINIQUE]')) return "le texte de l'e-mail ne contient pas [CLINIQUE]";
    if (!str_contains($lettre, '[CLINIQUE]')) return 'la lettre ne contient pas [CLINIQUE]';
    if (preg_match('/\[(?!CLINIQUE\])[^\]]{1,40}\]/', "$objet $corps $lettre")) return "un champ [...] n'a pas été rempli";
    if (preg_match('/\[CLINIQUE\][^.\n]{0,140}(réputation|réputée|renommée|connue pour|reconnue pour|excellence)/i', $lettre)) {
        return "affirmation inventée sur l'établissement (réputation, excellence…) : on ne connaît que son nom";
    }
    return null;
}

function normaliserRedaction(array $r, ?array $fiche): array
{
    $lettre = trim(str_replace("\r", '', (string)($r['lettre'] ?? '')));
    $nom = trim(($fiche['prenom'] ?? '') . ' ' . ($fiche['nom'] ?? ''));
    if ($nom !== '') {
        $lettre = preg_replace('/[\s,]*' . preg_quote($nom, '/') . '\s*$/i', '', $lettre);
        $lettre = trim($lettre);
    }
    // Formule de politesse + tout ce qui suit (signature, même mal écrite) : le PDF ajoute les siennes.
    $lettre = trim(preg_replace('/\s*Mit (?:freundlichen|herzlichen|besten|lieben) Gr(?:ü|ue)(?:ß|ss)en[\s\S]*$/iu', '', $lettre));
    // Sans [CLINIQUE], aucune clinique ne serait nommée : on l'insère après « Ihrer Einrichtung ».
    if (!str_contains($lettre, '[CLINIQUE]')) $lettre = preg_replace('/\b(Ihr(?:er|e|em) Einrichtung)\b/u', '$1 [CLINIQUE]', $lettre, 1);
    $accorder = function (string $t) use ($fiche) {
        return preg_replace_callback('/([A-Za-zÀ-ÿ]+)\(e\)/', fn($m) => $m[1] . (!empty($fiche['feminin']) ? 'e' : ''), $t);
    };
    $lettre = $accorder($lettre);
    $germain = function (string $t) use ($fiche) {
        $t = preg_replace_callback('/zur (Pflegefachmann|Pflegefachfrau)/', fn($m) => $m[1] === 'Pflegefachmann' ? 'zum Pflegefachmann' : 'zur Pflegefachfrau', $t);
        $t = preg_replace('/zum Pflegefachfrau/', 'zur Pflegefachfrau', $t);
        $t = preg_replace('/B[ée]n[ée]vole/', !empty($fiche['feminin']) ? 'ehrenamtliche Helferin' : 'ehrenamtlicher Helfer', $t);
        return $t;
    };
    $lettre = $germain($lettre);
    return array_merge($r, ['objet' => objetFixe($fiche), 'corps' => corpsEmailFixe($fiche), 'lettre' => $lettre]);
}

// Paragraphe fixe, toujours le même mot pour mot (jamais généré ni reformulé par l'IA), inséré quand
// le candidat dispose d'un accompagnement pour les formalités de visa/immigration.
const PARAGRAPHE_IMMIGRATION_FIXE = "Brücke e.V., ein eingetragener Verein aus Berlin/Brandenburg, unterstützt meine Bewerbung und begleitet Sie gern kostenfrei bei der Beantragung des beschleunigten Fachkräfteverfahrens nach § 81a AufenthG für mich (siehe Anhang: „Gewinnung und Integration internationaler Azubi-Pflegefachkraefte.pdf“). Das Verfahren ist auf eine Dauer von etwa 3 bis 4 Monaten ausgelegt und verursacht lediglich für Sie insgesamt einen geschätzten Zeitaufwand von maximal 2 Stunden.";

function completerRubriques(array $r, array $fiche, string $modele): array
{
    $sans = str_replace('[CLINIQUE]', '', $r['lettre']);
    $blocs = preg_split('/\n\s*\n/', $r['lettre']);

    // Paragraphe fixe (immigration) : toujours le 3e paragraphe de la lettre (juste après présentation
    // et expérience, avant la motivation), quelle que soit la longueur du reste — jamais à la fin.
    if (!empty($fiche['immigration'])) {
        // Si l'IA a quand même glissé une phrase sur le visa, on la retire : seul le paragraphe fixe en parle.
        $blocs = array_map(fn($b) => trim(implode(' ', array_filter(
            preg_split('/(?<=[.!?])\s+/u', $b),
            fn($phrase) => !preg_match('/visum|visa|aufenthalt|einwander|immigration|einreise|migration/iu', $phrase)
        ))), $blocs);
        $blocs = array_values(array_filter($blocs, fn($b) => $b !== ''));
        array_splice($blocs, min(3, count($blocs)), 0, [PARAGRAPHE_IMMIGRATION_FIXE]);
    }

    // Niveau de langue (B1/B2) : toujours dans le MÊME paragraphe que le bac (Abitur). Toute phrase de
    // l'IA sur le niveau ou le certificat de langue est retirée, puis une phrase fixe est ajoutée juste
    // à la fin du paragraphe qui parle du bac (si l'IA l'a oublié : phrase fixe sur le bac + niveau, en fin de 1er paragraphe).
    $niveau = strtoupper(trim((string)($fiche['niveauLangue'] ?? '')));
    if (in_array($niveau, ['B1', 'B2'], true)) {
        $phrase = "Zudem verfüge ich über ein Sprachzertifikat Deutsch auf dem Niveau $niveau.";
        $reLangue = '/\b[ABC][12]\b|sprachzertifikat|sprachkenntnisse|sprachniveau|deutschkenntnisse|goethe|telc|ösd/iu';
        $reBac = '/abitur|baccalaur|\bbac\b|hochschulreife|schulabschluss|reifeprüfung|reifezeugnis/iu';
        $iBac = null;
        foreach ($blocs as $i => $b) {
            if (preg_match('/^\s*sehr geehrte/i', $b)) continue;
            $phrases = array_values(array_filter(preg_split('/(?<=[.!?])\s+/u', trim($b)), fn($p) => !preg_match($reLangue, $p)));
            $blocs[$i] = $phrases;
            if ($iBac === null) foreach ($phrases as $j => $p) if (preg_match($reBac, $p)) { $iBac = [$i, $j]; break; }
        }
        if ($iBac) {
            $blocs[$iBac[0]][] = $phrase; // en fin de paragraphe, pour ne pas couper le fil du récit
        } else {
            // L'IA n'a pas parlé du bac : phrase fixe sur le bac, suivie du niveau, à la fin du 1er
            // paragraphe (présentation), pour que les deux soient toujours ensemble.
            $premier = is_string($blocs[0] ?? null) && count($blocs) > 1 ? 1 : 0;
            if (!is_array($blocs[$premier] ?? null)) $blocs[$premier] = [];
            array_push($blocs[$premier], 'Ich habe mein Abitur erfolgreich abgeschlossen.', $phrase);
        }
        $blocs = array_values(array_filter(array_map(fn($b) => is_array($b) ? implode(' ', $b) : $b, $blocs), fn($b) => trim($b) !== ''));
    }

    $manque = [];
    if (!empty($fiche['placeEcole']) && !preg_match('/schule|ausbildungsst[äa]tte|bildungseinrichtung/i', $sans)) {
        $manque[] = ['placeEcole', 'Place disponible dans une école de formation', $fiche['placeEcole']];
    }
    if (!empty($fiche['placeClinique']) && !preg_match('/(klinik|krankenhaus)[^.]{0,80}(platz|verfügbar|praxis|praktik)|(platz|verfügbar|praxis|praktik)[^.]{0,80}(klinik|krankenhaus)/i', $sans)) {
        $manque[] = ['placeClinique', 'Place disponible dans une clinique', $fiche['placeClinique']];
    }
    if (count($manque)) {
        try {
            $demande = implode("\n", array_map(fn($m) => "{$m[0]} ({$m[1]}) : {$m[2]}", $manque));
            $res = demanderJson(
                'Tu traduis en allemand correct, à la première personne, une phrase courte par information. Tu ne rajoutes aucun fait. Tu réponds uniquement en JSON : {"phrases": ["...", "..."]} (une phrase par information, dans le même ordre).',
                $demande, ['phrases'], $modele
            );
            $phrases = array_values(array_filter(array_map('trim', is_array($res['phrases']) ? $res['phrases'] : explode("\n", (string)$res['phrases']))));
            if (count($phrases)) {
                // Complément adaptatif (pas fixe comme ci-dessus) : inséré près de la fin, comme avant.
                $i = count($blocs) >= 5 ? 3 : max(1, count($blocs) - 2);
                array_splice($blocs, $i + 1, 0, [trim(implode(' ', $phrases))]);
            }
        } catch (Throwable $e) { /* on garde au moins le paragraphe fixe ci-dessus, s'il y en a un */ }
    }
    return array_merge($r, ['lettre' => normaliserAppelLettre(implode("\n\n", $blocs))]);
}

function genererRedaction(array $dossier): array
{
    global $config;
    $systeme = promptSysteme();
    $consignes = consignesUtilisateurIa($dossier);
    $champs = ['lettre']; // objet et texte de l'e-mail sont fixes (objetFixe, corpsEmailFixe) : l'IA n'écrit que la lettre
    $principal = $config['iaModele'];
    $secours = ($config['iaModeleSecours'] && $config['iaModeleSecours'] !== $principal) ? $config['iaModeleSecours'] : '';
    try {
        $r = normaliserRedaction(demanderJson($systeme, $consignes, $champs, $principal), $dossier['fiche']);
    } catch (Throwable $e) {
        if (!$secours) throw $e;
        $p = lireProgresIa(); $p['tentative'] = 2; ecrireProgresIa($p);
        $r = normaliserRedaction(demanderJson($systeme, $consignes, $champs, $secours), $dossier['fiche']);
    }
    $r = completerRubriques($r, $dossier['fiche'], $principal);
    $defaut = controleRedaction($r);
    $p = lireProgresIa();
    // Pas de réécriture complète pour une question de longueur : en pratique la 2e version n'était pas
    // plus longue et la rédaction prenait deux fois plus de temps. La lettre est proposée avec l'avertissement.
    $defautDeLongueur = $defaut && preg_match('/\d+ mots/u', $defaut);
    if ($defaut && !$defautDeLongueur && $p['tentative'] < 2) {
        $p['tentative'] = 2; ecrireProgresIa($p);
        try {
            $r2 = normaliserRedaction(demanderJson($systeme,
                "$consignes\n\nATTENTION : ta réponse précédente était refusée pour cette raison : $defaut. Recommence en corrigeant ce défaut, en respectant strictement toutes les consignes.",
                $champs, $secours ?: $principal), $dossier['fiche']);
            if (!controleRedaction($r2) || mb_strlen($r2['lettre']) > mb_strlen($r['lettre'])) $r = $r2;
        } catch (Throwable $e) { /* on garde la première version */ }
    }
    return $r;
}

function reviserParagraphe(string $texte, int $index, string $consigne): string
{
    global $config;
    $blocs = preg_split('/\n\s*\n/', $texte ?? '');
    if ($index < 0 || $index >= count($blocs)) throw new Exception('Paragraphe introuvable.');
    $demande = trim($consigne);
    if ($demande === '') throw new Exception('Écrivez la modification souhaitée.');
    $systeme = "Tu corriges UN SEUL paragraphe d'un texte de candidature (soins infirmiers) écrit en allemand, à la première personne. Tu réponds en allemand. "
        . "Tu appliques uniquement la modification demandée à ce paragraphe, en gardant le même ton, les mêmes faits et la même longueur approximative. "
        . "Tu n'inventes aucune information. Tu conserves la balise [CLINIQUE] si elle figure dans le paragraphe. "
        . 'Tu réponds uniquement en JSON : {"paragraphe": "le paragraphe corrigé"}';
    $utilisateur = "Texte complet (pour le contexte) :\n$texte\n\nParagraphe à modifier (numéro " . ($index + 1) . ") :\n{$blocs[$index]}\n\nModification demandée : $demande";
    $r = demanderJson($systeme, $utilisateur, ['paragraphe'], $config['iaModele']);
    $nouveau = trim($r['paragraphe'] ?? '');
    if ($nouveau === '') throw new Exception("L'IA n'a rien proposé : reformulez la demande.");
    $blocs[$index] = $nouveau;
    return implode("\n\n", $blocs);
}

const CATEGORIES_REPONSE = ['Entretien proposé', 'Demande de documents', 'Refus', 'Accusé de réception', 'Autre'];

function classerAvecIA(string $objet, string $texte): ?array
{
    global $config;
    try {
        $listeLibelle = implode(', ', array_map(fn($c) => "« $c »", CATEGORIES_REPONSE));
        $r = demanderJson(
            "Tu classes en français les réponses de cliniques (écrites en allemand ou en français) à une candidature en soins infirmiers. Catégories possibles : $listeLibelle. Tu réponds uniquement en JSON : {\"categorie\": \"...\", \"resume\": \"une phrase\"}",
            "Objet : $objet\n\nMessage :\n" . mb_substr($texte, 0, 3000),
            ['categorie', 'resume'],
            $config['iaModeleReponses'] ?: $config['iaModele']
        );
        foreach (CATEGORIES_REPONSE as $c) if (mb_strtolower($c) === mb_strtolower($r['categorie'])) return ['categorie' => $c, 'resume' => $r['resume']];
        return null;
    } catch (Throwable $e) { return null; }
}

function modelesOllama(): ?array
{
    global $config;
    $base = preg_replace('#/api/.*$#', '', $config['iaUrl'] ?: URL_IA_LOCALE);
    if (!adresseLocaleIa($base)) return null;
    $ch = curl_init("$base/api/tags");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
    $rep = curl_exec($ch);
    $statut = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($rep === false || $statut >= 400) return null;
    $j = json_decode($rep, true);
    $noms = array_map(fn($m) => $m['name'], $j['models'] ?? []);
    $noms = array_values(array_filter($noms, fn($n) => !preg_match('/embed/i', $n)));
    sort($noms);
    return $noms;
}

// L'IA met un peu de temps à se charger en mémoire au tout premier appel (jusqu'à plusieurs dizaines
// de secondes selon le modèle). « Charger le modèle » permet de déclencher ce chargement à l'avance
// (avant une démonstration, par exemple), sans rédiger de lettre : un appel à Ollama sans aucun
// message ne fait que charger le modèle (réponse vide, done_reason "load").
function etatModeleIa(): array
{
    global $config;
    $modeleVoulu = $config['iaModele'];
    $base = preg_replace('#/api/.*$#', '', $config['iaUrl'] ?: URL_IA_LOCALE);
    if (!$modeleVoulu || !adresseLocaleIa($base)) return ['actif' => false, 'modele' => null, 'expiration' => null];
    // 127.0.0.1 plutôt que localhost (évite un essai IPv6 inutile) et connexion limitée à 0,4 s : quand
    // Ollama est arrêté, Windows mettait ~2 s à refuser, et ce contrôle revient toutes les 3 s.
    $ch = curl_init(preg_replace('#//localhost([:/])#', '//127.0.0.1$1', $base) . '/api/ps');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT_MS => 400]);
    $rep = curl_exec($ch);
    $statut = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($rep === false || $statut >= 400) return ['actif' => false, 'modele' => null, 'expiration' => null];
    $j = json_decode($rep, true);
    foreach ($j['models'] ?? [] as $m) {
        if (($m['name'] ?? null) === $modeleVoulu || ($m['model'] ?? null) === $modeleVoulu) {
            return ['actif' => true, 'modele' => $m['name'], 'expiration' => $m['expires_at'] ?? null];
        }
    }
    return ['actif' => false, 'modele' => null, 'expiration' => null];
}

function chargerModeleIa(): array
{
    global $config;
    $modele = $config['iaModele'];
    if (!$modele) throw new Exception("Aucun modèle d'IA choisi : sélectionnez-en un dans les Réglages.");
    $url = $config['iaUrl'] ?: URL_IA_LOCALE;
    if (!adresseLocaleIa($url)) throw new Exception("L'IA doit rester sur cet ordinateur : l'adresse du service d'IA n'est pas une adresse locale.");
    $debut = microtime(true);
    appelOllama($url, array_merge(optionsOllama($config['iaTemperature']), [
        'model' => $modele, 'messages' => [], 'keep_alive' => '3h',
    ]));
    return array_merge(etatModeleIa(), ['duree' => (int)round((microtime(true) - $debut) * 1000)]);
}

function testerIA(): array
{
    global $config;
    $debut = microtime(true);
    $texte = appelIA('Tu réponds uniquement en JSON : {"message": "..."}', 'Dis bonjour en français, en une phrase courte.');
    $reponse = $texte;
    try { $reponse = extraireJsonIa($texte)['message'] ?? $texte; } catch (Throwable $e) { /* texte brut */ }
    return ['ok' => true, 'fournisseur' => nomFournisseurIa(), 'modele' => $config['iaModele'], 'reponse' => trim((string)$reponse), 'duree' => (int)round((microtime(true) - $debut) * 1000)];
}

// ---------- Rédaction d'une lettre (bouton du détail ET file d'attente en arrière-plan) ----------
// Rédige la lettre d'un candidat et l'enregistre (statut « générée », à relire et valider). Une phase
// de candidature réutilise ensuite cette lettre au lieu de la réécrire : la phase va bien plus vite.
function redigerEtEnregistrerLettre(array $candidat): array
{
    demarrerSuivi($candidat['nom']);
    try {
        $dossier = lireDossierCandidat($candidat);
        $r = genererRedaction($dossier);
        // Arrêt demandé : certaines étapes de l'IA continuent sans elle, on n'enregistre donc rien.
        if (arretRedactionDemande()) throw new Exception('Rédaction arrêtée à votre demande.');
        $redaction = array_merge($r, [
            'date' => gmdate('Y-m-d\TH:i:s.v\Z'), 'fournisseur' => 'ollama', 'modele' => $GLOBALS['config']['iaModele'],
            'statut' => 'generee', 'avertissements' => $dossier['avertissements'], 'documents' => $dossier['documents'],
        ]);
        ecrireRedaction($candidat['id'], $redaction);
        terminerSuivi();
        return ['redaction' => $redaction, 'fiche' => $dossier['fiche']];
    } catch (Throwable $e) {
        terminerSuivi($e->getMessage());
        @unlink(fichierArretRedaction());
        throw $e;
    }
}

// File d'attente des lettres à rédiger (propre à ce poste) : bouton « Générer la lettre » de la page
// « Gérer les candidats ». Un seul processus de fond (cli/rediger-file.php) les rédige une par une.
function fichierFileRedaction(): string { global $config; return $config['dossierData'] . '/file-redaction.json'; }
function lireFileRedaction(): array { $f = lireJson(fichierFileRedaction(), []); return is_array($f) ? array_values($f) : []; }
function ecrireFileRedaction(array $ids): void { ecrireJson(fichierFileRedaction(), array_values(array_unique($ids))); }

function ajouterFileRedaction(string $id): array
{
    $file = lireFileRedaction();
    if (!in_array($id, $file, true)) { $file[] = $id; ecrireFileRedaction($file); }
    // Sans effet si le processus de fond tourne déjà (il est protégé par un verrou).
    lancerProcessusDetache([cheminPhpCli(), RACINE . '/cli/rediger-file.php']);
    return lireFileRedaction();
}

function retirerFileRedaction(string $id): array
{
    ecrireFileRedaction(array_filter(lireFileRedaction(), fn($x) => $x !== $id));
    return lireFileRedaction();
}
