# Lot 2 (documents PDF, signature, Drive) : plan de réalisation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** « Remplis le formulaire X pour TALOMPA » produit un PDF rempli et signé, montré puis enregistré après accord.

**Architecture:** services dans `app/documents/`, indépendants de l'agent. `app/agent/OutilsDocuments.php` les expose à l'agent. Le navigateur prépare le modèle (pdf-lib, pdf.js), PHP remplit (FPDI + TCPDF).

**Spec:** `docs/superpowers/specs/2026-12-29-agent-ia-lot-2-documents-design.md`

## Global Constraints
- Rien n'est enregistré sans accord ; le fichier enregistré est exactement celui affiché (SHA-256).
- Valeurs, signature et réponses ne passent jamais par le modèle d'IA.
- Un document existant n'est jamais écrasé ; une reprise ne crée pas de doublon.
- Jetons Google dans `data/` sur le poste seulement ; droit `drive.file`.
- 20 Mo par PDF au plus, envoyés par morceaux de 4 Mo (limite PHP des postes déjà installés).
- L'API en ligne n'est pas modifiée.

## Résultat de l'essai préalable (tâche 0, fait)
- [x] pdf-lib → FPDI 2.6 + TCPDF 6.11 : champs, cases, listes, pages tournées, page rognée, accents : corrects. PDF protégé et abîmé : refusés.
- [x] TCPDF 7 : incompatible (façade sans les polices, FPDI n'est pas prévu pour elle). On garde 6.11.4. Son alerte de sécurité concerne le chargement de ressources distantes : l'application n'en charge jamais.
- [x] XFA : à détecter avant `getForm()`, qui l'efface sans prévenir.

## Choix du réalisateur
- Fiches de modèles : clé en ligne `modeles-documents.json` ; signature : clé `signatures/<candidat>.json` (image et accord écrits ensemble, et un poste pas encore mis à jour n'est pas gêné).
- Positions en fraction de la page affichée, origine en haut à gauche.
- Le remplissage se lance aussi sans l'IA, depuis la fiche du candidat.
- Seules les informations ajoutées sont mémorisées depuis la saisie ; la fiche d'origine se modifie dans son écran.

## Review Focus
- Fichier brouillon remplacé entre l'aperçu et l'accord : refus (tâche 3).
- Coupure entre Strato et Drive puis reprise : un seul fichier (tâches 2 et 3).
- Texte trop long ou date illisible : signalé, jamais coupé en silence (tâche 1).
- Candidat supprimé puis recréé : l'ancienne signature ne ressert pas (tâche 1).
- Deux modèles au nom proche : question, jamais de choix deviné (tâche 3).

### Task 1: Modèles, valeurs, signature, remplissage
**Files:** `app/documents/{Modeles,Valeurs,Signatures,Remplisseur}.php`, `tests/DocumentsTest.php` ; Modify `app/lib/distant.php`, `app/services/Candidats.php`
- [x] Tests, réalisation, commit.
### Task 2: Brouillons, enregistrement, Drive
**Files:** `app/documents/{Brouillons,Enregistrement,Drive}.php`, `tests/{Enregistrement,Drive}Test.php` ; Modify `app/services/Espace.php`, `cli/tick.php`
- [x] Tests, réalisation, commit.
### Task 3: Outils de l'agent
**Files:** `app/agent/OutilsDocuments.php`, `tests/AgentDocumentsTest.php` ; Modify `app/agent/{RegistreOutils,Orchestrateur,amorce,routes}.php`
- [x] Tests, réalisation, commit.
### Task 4: Routes et écrans
**Files:** `app/documents/routes.php`, `public/{modeles.js,modeles.css}`, `public/lib/` ; Modify `public/{index.html,app.js,assistant.js}`
- [x] Parcours complet dans le navigateur, bureau et mobile, sur des PDF variés.
### Task 5: Essai avec le vrai modèle, guide Google Drive, notice
- [x] `docs/google-drive.md`, `LISEZMOI.txt`, essai consigné.
