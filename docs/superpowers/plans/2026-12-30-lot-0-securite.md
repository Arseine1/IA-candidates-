# Lot 0 (sécurité) : plan de réalisation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** aucun échange en clair avec le serveur, et aucune mise à jour installée sans signature valide.

**Architecture:** `ConnexionSure.php` porte les réglages TLS communs. `SignatureMaj.php` signe et vérifie. `distant.php` et `MiseAJour.php` les utilisent. L'API en ligne peut refuser `http://`.

**Tech Stack:** PHP >= 8.1, curl, openssl, zip, PHPUnit 10.5 (développement seulement).

**Spec:** `docs/superpowers/specs/2026-12-29-agent-ia-lots-0-1-design.md`, sections 4 et 7.

## Global Constraints
- Aucun retour automatique vers `http://`, aucune redirection suivie avec le jeton.
- Certificats vérifiés avec `app/lib/cacert.pem`.
- Signature vérifiée avant l'ouverture du zip ; version plus ancienne refusée ; dans ces cas rien n'est copié.
- Clé privée hors du projet et hors du serveur.
- Aucune donnée réelle dans les tests ; aucune nouvelle dépendance en production.
- Messages en français.

## Review Focus
- Certificat du serveur expiré ou inconnu : message clair, une seule tentative, jeton non transmis (tâche 1).
- Serveur qui redirige vers `http://` : refus (tâche 1).
- Zip publié contenant `secrets.php`, `.env`, `data/` ou `candidats/` : signature refusée (tâche 2).
- Fichier `.sig` absent (page 404 HTML) : refus clair (tâche 3).
- Zip remplacé après signature, même d'un octet : refus, application intacte (tâche 3).

---

### Task 1: Connexion HTTPS vérifiée

**Files:** Create `app/lib/ConnexionSure.php`, `phpunit.xml`, `tests/amorce.php`, `tests/ServeurHttps.php`, `tests/ConnexionSureTest.php` ; Modify `app/lib/distant.php`, `composer.json`, `.gitignore`

**Interfaces — Produces:**
- `optionsConnexionSure(string $url): array` : options curl ; lève `RuntimeException` si l'adresse n'est pas `https://`
- `erreurCertificat(int $errno): bool`
- `const MESSAGE_CERTIFICAT`, sans le mot « injoignable » (`estCoupureReseau` relancerait la phase en boucle)
- constantes redéfinissables avant chargement : `URL_PASSERELLE_DISTANTE`, `FICHIER_CERTIFICATS`

- [x] Tests : adresse http refusée ; lecture réussie avec certificat reconnu ; certificat inconnu refusé en moins de 1 s et aucune requête reçue ; redirection 302 non suivie.
- [x] Lancer `vendor/bin/phpunit` : échec attendu (fonctions absentes).
- [x] Réaliser, puis relancer : tout passe.
- [x] Commit.

### Task 2: Signature des mises à jour

**Files:** Create `app/services/SignatureMaj.php`, `cli/creer-cle-maj.php`, `cli/signer-mise-a-jour.php`, `tests/SignatureMajTest.php`

**Interfaces — Produces:**
- `creerClesMaj(string $fichierPrive, string $fichierPublic): void` : RSA 3072, refuse d'écraser une clé
- `signerMiseAJour(string $zip, string $fichierPrive): string` : écrit `<zip>.sig` (base64), renvoie son chemin
- `verifierSignatureMaj(string $zip, string $signature, string $clePublique): bool`
- `elementsInterditsMaj(string $zip): array` : chemins interdits trouvés

- [x] Tests : signature valide ; un octet modifié ; autre clé ; signature vide ou HTML ; clé non écrasée ; zip avec `app\lib\secrets.php`, `.env`, `data/x`, `candidats/x`, `cle-maj-privee.pem` refusé ; `secrets.exemple.php` accepté.
- [x] Échec attendu, réalisation, succès, commit.

### Task 3: Installation vérifiée

**Files:** Modify `app/services/MiseAJour.php` ; Test `tests/MiseAJourTest.php`

**Interfaces — Consumes:** tâches 1 et 2. **Produces:**
- `telechargerFichierMaj(string $url, string $destination): void`
- `installerMiseAJour(string $zip, string $signature, string $clePublique, string $racine): array` avec `avant`, `version`
- `mettreAJourApplication(): array` garde son contrat ; clé publique lue dans `app/lib/cle-maj.pub.pem`

- [x] Tests : zip signé installé ; falsifié, plus ancien, sans version, sans clé publique : refus et application inchangée ; même version acceptée ; `data/` et `secrets.php` locaux conservés ; `.sig` en 404 refusé.
- [x] Échec attendu, réalisation, succès, commit.

### Task 4: Refus de http par l'API, et guide

**Files:** Modify `candidate-TGS-API/index.php`, `candidate-TGS-API/config.exemple.php` ; Create `docs/deploiement-securite.md`, `tests/ApiHttpsTest.php`

**Interfaces — Produces:** `EXIGER_HTTPS` dans `config.php` ; absent ou `false` = comportement actuel.

- [x] Tests : option absente en http donne 401 comme aujourd'hui ; activée en http donne 403 ; activée derrière un proxy https donne 401.
- [x] Échec attendu, réalisation, succès.
- [x] Guide de déploiement dans l'ordre : HTTPS, clé, publication, postes, blocage http, changement du jeton et des mots de passe Gmail.
- [x] Suite complète, démarrage réel de l'application, commit.
