# Agent IA local : conception des lots 0 et 1

Statut : à valider. Aucun code n'est écrit avant l'accord.

## 1. But

Décharger la secrétaire du travail administratif répétitif, avec un agent qui tourne sur son
ordinateur (Ollama), sans aucune API d'IA commerciale. Le but final couvre les PDF signés, le
classement et les dossiers de visa ; ce document couvre seulement :

- **Lot 0** : sécuriser les échanges avec le serveur et les mises à jour.
- **Lot 1** : moteur d'agent, conversation, suivi des tâches, lecture des dossiers candidats.

La tâche prioritaire du client est le parcours « modèle PDF, données du candidat, signature,
Drive ». C'est le lot 2 (`2026-12-29-agent-ia-lot-2-documents-design.md`) ; le lot 1 en est le
socle. Ensuite : 3. traduction, contrôle des dossiers de visa, courriels et rapports ;
4. installation Windows et macOS.

### Hors de ces deux lots
PDF, dépôt de signature, Google Drive, envoi d'e-mails par l'agent, installateur.

### Ce qui serait un échec
- L'agent invente une information sur un candidat.
- Il modifie quelque chose sans accord.
- Une fonction actuelle (lettres, phases, envois, synchronisation) change de comportement.

## 2. Décisions prises

| Décision | Origine |
|---|---|
| Strato reste la référence ; Drive recevra une copie des documents finaux (lot 2) | Client |
| Ollama seul moteur IA, sur l'ordinateur | Client |
| L'agent est indépendant de l'interface | Client |
| Garder PHP, dans `app/agent/` | Proposition présentée |
| Scénarios fixes pour les tâches connues | Proposition présentée |
| Mémoire en fichiers JSON locaux, **et non SQLite** | Choix du concepteur, voir ci-dessous |
| Une seule action modifiante au lot 1 : rédiger une lettre | Choix du concepteur : éprouver la validation humaine sur une fonction existante |

**Pourquoi pas SQLite :** la mise à jour ne remplace jamais le dossier `php/` des postes. Si
l'extension SQLite n'y est pas activée, l'agent tomberait en panne après la mise à jour. Les
fichiers JSON sont déjà la méthode de l'application.

## 3. Approches étudiées

1. **Agent dans l'application PHP (retenu).** Réutilise services, comptes, tâches de fond et
   mises à jour. Limite : pas de bibliothèque d'agent toute faite ; la boucle est à écrire.
2. **Service séparé en Python ou Node.** Plus d'outils disponibles, mais un second moteur à
   installer et à mettre à jour sur chaque poste, et des règles métier à réécrire.
3. **Refonte en application Electron ou Tauri.** Vraie fenêtre de bureau, mais tout l'existant
   serait à reprendre avant le premier résultat.

## 4. Lot 0 : sécurité

### 4.1 HTTPS
- L'adresse de l'API (`app/lib/distant.php`) et celle des mises à jour
  (`app/services/MiseAJour.php`) passent en `https://`.
- Le certificat est vérifié avec `app/lib/cacert.pem`, déjà livré. Il n'y a **aucun retour
  automatique vers `http://`** : en cas d'échec, message clair et arrêt de l'appel.
- **Prérequis, côté client :** `https://candidate-ai.linkzumpflegetalent.de/` doit répondre
  `{"erreur":"Jeton refusé."}` sans alerte de certificat. Cela n'a pas pu être vérifié depuis
  l'environnement de développement.
- Une fois tous les postes à jour, l'API refuse les appels en `http://`. Ensuite, le jeton est
  changé sur le serveur et dans `app/lib/secrets.php` de chaque poste. Les mots de passe
  d'application Gmail, qui ont pu circuler en clair, sont à renouveler.

### 4.2 Mises à jour signées
- À la publication, `cli/signer-mise-a-jour.php` crée `candidatures-ia.zip.sig` avec une clé
  privée gardée hors du dépôt et hors du serveur.
- Le poste vérifie la signature avec la clé publique livrée dans l'application **avant**
  d'ouvrir le zip. Signature absente ou fausse, ou version plus ancienne : rien n'est copié.
- Utilise l'extension `openssl`, déjà indispensable à l'envoi des e-mails.
- La première version signée arrive encore par l'ancien mécanisme. La protection vaut donc à
  partir de la mise à jour suivante.

## 5. Lot 1 : l'agent

### 5.1 Ce que voit la secrétaire

Une nouvelle page « Assistant », accessible à tous les comptes.

```
+----------------+-----------------------------------+----------------------+
| Conversations  | Vous : Que manque-t-il au dossier | Tâche en cours       |
| + Nouvelle     |        de TALOMPA ?               |  ok  Trouver candidat|
| > TALOMPA      |                                   |  ..  Vérifier dossier|
|   Dossiers B1  | Assistant : Il manque le CV.      |  [######----] 1/2    |
|                | Source : dossier du candidat      |  [Arrêter]           |
|                |                                   |----------------------|
|                | +-------------------------------+ | Historique           |
|                | | Rédiger une nouvelle lettre   | | 10:42 Dossier lu     |
|                | | pour TALOMPA ? L'actuelle     | | 10:40 Candidat trouvé|
|                | | sera remplacée.               | |                      |
|                | | [Autoriser]  [Refuser]        | |                      |
|                | +-------------------------------+ |                      |
|                | [ Écrire une demande...        ]  |                      |
+----------------+-----------------------------------+----------------------+
```

Dans Réglages (administrateur) : modèle de l'agent, téléchargement d'un modèle avec
progression, et liste des outils à activer ou désactiver.

### 5.2 Modules

| Module (`app/agent/`) | Responsabilité |
|---|---|
| `ClientOllama` | État, modèles, téléchargement, conversation avec outils |
| `Orchestrateur` | Déroule une tâche, étape par étape |
| `Scenarios` | Suites d'étapes fixes |
| `RegistreOutils` | Nom, description, paramètres, niveau de risque, fonction |
| `Permissions` | Décide : autorisé, à valider ou refusé |
| `Memoire` | Conversations et tâches |
| `Journal` | Une ligne par opération |

Aucun module ne dépend des routes ni du HTML. Les routes `/api/agent/*` et
`cli/executer-agent.php` ne font que les appeler.

### 5.3 Déroulement d'une demande
1. La route enregistre le message et une tâche, lance un processus détaché (même méthode que
   la file des lettres) et répond aussitôt. L'interface relit l'état régulièrement.
2. Le modèle choisit un scénario, un outil, ou répond directement.
3. Le code vérifie que l'outil existe et est activé, que les paramètres sont valides, et les
   droits du compte. Puis il exécute l'outil ou demande l'accord.
4. Le résultat est enregistré, puis rendu au modèle, jusqu'à la réponse finale.

Règles :
- 8 étapes au plus par tâche ; 2 corrections au plus si le modèle propose un appel invalide.
- Une seule tâche à la fois par poste ; les suivantes attendent. Une lettre en cours passe avant.
- Toute information sur un candidat vient d'un outil. Les listes et champs sont affichés par le
  code à partir du résultat de l'outil, et non recopiés par le modèle. La source est indiquée.
- Plusieurs candidats correspondent : l'agent demande lequel, sans deviner.
- L'agent garde la même taille de contexte et le même nombre de cœurs que les lettres. Sinon,
  Ollama rechargerait le modèle à chaque alternance. Les anciens messages sont retirés quand
  la place manque ; le candidat en cours est conservé.

### 5.4 Outils du lot 1

| Outil | Risque | Service existant |
|---|---|---|
| `rechercher_candidat` | lecture | `listerCandidats` |
| `consulter_candidat` | lecture | `lireDossierCandidat` (fiche) |
| `lister_documents` | lecture | `listerCandidats` |
| `verifier_dossier` : documents et champs manquants | lecture | `listerCandidats`, `CHAMPS_FICHE_CREATION` |
| `consulter_historique` : envois, réponses, statut, phases | lecture | `lireEnvois`, `lireReponses`, `lirePhases` |
| `rediger_lettre` | **à valider** | `ajouterFileRedaction` |

Les outils de documents, de signature et de Drive arrivent au lot 2.

Deux scénarios fixes : **contrôle d'un dossier** et **contrôle de tous les candidats actifs**.

### 5.5 Permissions et secrets
- Trois niveaux : lecture (automatique), à valider, interdit. Le niveau est fixé dans le code ;
  le modèle ne peut pas le changer.
- L'accord vaut pour **une** action, avec ses paramètres exacts, affichés en clair. Il est donné
  par le compte qui a créé la tâche. Un paramètre modifié exige un nouvel accord.
- Chaque outil renvoie une liste fermée de champs. Mots de passe, jetons, clés et chemins de
  fichiers n'y figurent jamais.
- Le texte des documents et des e-mails est traité comme une donnée. Une consigne cachée dans un
  CV ne peut pas déclencher d'action, car l'accord humain est imposé par le code.
- Chaque compte voit ses conversations et ses tâches ; l'administrateur voit aussi le journal
  des opérations de tous.

### 5.6 Mémoire, reprise et journal
- Fichiers locaux dans `data/agent/`, un par conversation et un par tâche, écrits sous verrou.
  Ils contiennent des données personnelles : ils ne sont ni envoyés en ligne ni versés dans Git.
  Supprimer une conversation supprime son contenu.
- Le journal note date, compte, outil, candidat, résultat et durée, sans le contenu des dossiers.
- États d'une tâche : en attente, en cours, à valider, terminée, échouée, arrêtée.
- L'état est enregistré avant et après chaque étape. Si le processus s'arrête, `cli/tick.php`
  relance la tâche. Une lecture est refaite ; une action modifiante interrompue n'est **jamais**
  relancée seule : l'agent demande quoi faire.

### 5.7 Erreurs

| Situation | Réaction |
|---|---|
| Ollama arrêté | Message avec la marche à suivre ; la demande est conservée |
| Modèle absent | Proposition de le télécharger (administrateur) |
| Modèle sans gestion des outils | Refusé au choix dans les réglages |
| Base en ligne injoignable | Tâche échouée, bouton « Réessayer » |
| Limite d'étapes atteinte | Compte rendu de ce qui est fait et de ce qui reste |

### 5.8 Modèle
Par défaut, celui des lettres (`llama3.1:8b`), qui gère les outils et est déjà installé. Un réglage
`iaModeleAgent` permet d'en choisir un autre. Deux modèles différents demandent plus de mémoire
ou des rechargements : l'interface l'indique.

## 6. Modifications de l'existant
Limitées à : adresses et vérification dans `distant.php` et `MiseAJour.php`, un réglage dans
`config.php`, l'inclusion des routes de l'agent, un appel dans `tick.php`, et la nouvelle page dans
`index.html`, `app.js` et `style.css`. Le code des lettres (`Ia.php`) n'est pas modifié.

## 7. Tests
- PHPUnit, en dépendance de développement seulement ; le projet n'a aucun test aujourd'hui.
- Faux serveurs Ollama et API en ligne, avec des candidats fictifs : aucune donnée réelle.
- Cas obligatoires : outil inconnu, paramètres faux, refus, accord réutilisé, arrêt en pleine
  tâche, reprise, homonymes, absence de secret dans tout message envoyé au modèle, zip falsifié.
- Essai avec un vrai modèle sur 20 demandes en français. Objectif : 18 bons choix d'outil sur 20,
  et aucune action modifiante sans accord. Si l'objectif n'est pas atteint, d'autres modèles sont
  comparés avant de poursuivre.
- Parcours complet dans le navigateur. L'essai sur un vrai poste Windows reste à faire par le
  client, faute de poste Windows dans l'environnement de développement.

## 8. Laissé au réalisateur
Découpage des fichiers, noms internes, rythme de rafraîchissement, format exact des fichiers JSON,
et détails visuels dans le style actuel de l'application.
