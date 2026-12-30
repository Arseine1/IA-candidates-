# Mettre en place la sécurité (lot 0)

À faire dans cet ordre, une seule fois. **Ne publiez pas cette version avant d'avoir réussi l'étape 1** :
elle n'appelle le serveur qu'en HTTPS et ne fonctionnerait plus.

## 1. Vérifier le HTTPS
Ouvrez <https://candidate-ai.linkzumpflegetalent.de/>. Vous devez voir `{"erreur":"Jeton refusé."}`,
sans alerte de sécurité. Sinon, activez le certificat SSL du sous-domaine chez Strato.

## 2. Vérifier le zip actuellement en ligne
Téléchargez `candidatures-ia.zip` depuis votre espace web et regardez s'il contient
`app/lib/secrets.php`, `.env`, `data/` ou `candidats/`. Si oui, retirez-le tout de suite du site : toute
personne connaissant l'adresse a pu lire le jeton. L'étape 7 devient alors urgente.

## 3. Créer la clé de signature
Sur le PC qui publie les mises à jour :

    php cli/creer-cle-maj.php "D:/cles-privees"

- `cle-maj-privee.pem` : à sauvegarder sur un support sûr, à ne jamais partager. Si elle est perdue, les
  postes devront être réinstallés à la main pour accepter une nouvelle clé.
- `app/lib/cle-maj.pub.pem` : à livrer avec l'application et à ajouter à Git.

## 4. Publier
1. Augmentez la version dans `app/version.json` (par exemple `2.4`).
2. Lancez `composer install --no-dev` pour ne pas livrer les outils de test, puis fabriquez le zip
   comme d'habitude, avec `vendor/` et `app/lib/cle-maj.pub.pem`, **sans**
   `secrets.php`, `.env`, `data/` ni `candidats/`.
3. Signez-le :

       php cli/signer-mise-a-jour.php candidatures-ia.zip "D:/cles-privees/cle-maj-privee.pem"

4. Déposez `candidatures-ia.zip` **et** `candidatures-ia.zip.sig` au même endroit sur l'espace web.

Un poste neuf a besoin de son propre `app/lib/secrets.php`, à copier à la main (modèle :
`secrets.exemple.php`).

## 5. Mettre à jour chaque poste
Bouton « Mettre à jour », sur chaque poste. Ce premier passage utilise encore l'ancien mécanisme, non
vérifié ; les suivants seront vérifiés. Contrôlez ensuite que la liste des candidats s'affiche.

## 6. Refuser les appels non chiffrés
Quand **tous** les postes sont à jour : déposez le nouveau `candidate-TGS-API/index.php` sur le serveur,
puis ajoutez dans son `config.php` :

    define('EXIGER_HTTPS', true);

Si un poste affiche une erreur, remettez `false` : il n'est pas à jour.

## 7. Changer les secrets
Ils ont pu circuler en clair.
1. Nouveau jeton : `JETON_API` dans `config.php` sur le serveur, et la même valeur pour `JETON_DISTANT`
   dans `app/lib/secrets.php` sur chaque poste. L'application est coupée entre les deux : faites-le hors
   des heures de travail et sans phase en cours.
2. Mots de passe des comptes de l'application.
3. Mots de passe d'application Gmail des candidats : supprimer l'ancien dans le compte Google, en créer
   un nouveau et le saisir dans la fiche.
