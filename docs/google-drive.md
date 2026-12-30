# Connecter Google Drive

Les documents remplis restent rangés dans l'application. Google Drive en reçoit une **copie**, dans le dossier
« Candidatures IA », avec un sous-dossier par candidat. Sans Google Drive, tout le reste fonctionne.

## 1. Préparer l'accès (une seule fois pour l'agence)

Avec le compte Google de l'agence, sur https://console.cloud.google.com :

1. Créez un projet, par exemple « Candidatures IA ».
2. Dans « API et services », activez **Google Drive API**.
3. Dans « Google Auth Platform », donnez un nom à l'application et choisissez le public **Externe**.
4. Dans « Audience », cliquez sur **Publier l'application**. Si elle reste en mode « Test », la connexion
   expire tous les 7 jours.
5. Dans « Clients », créez un client de type **Application de bureau**. Notez l'identifiant et le code secret.

## 2. Connecter chaque ordinateur

1. Ouvrez l'application **sur l'ordinateur où elle est installée** (adresse en `localhost`), avec un compte administrateur.
2. Dans Réglages > Google Drive, collez l'identifiant et le code secret, puis « Connecter Google Drive ».
3. Choisissez le compte de l'agence et acceptez l'accès demandé. Google peut afficher « Application non
   validée » : c'est votre propre application, cliquez sur « Paramètres avancés » puis continuez.

L'accès est enregistré dans `data/drive.json`, sur cet ordinateur seulement. Ne copiez pas ce fichier et ne
l'envoyez à personne. Il n'est jamais transmis à l'IA.

## Bon à savoir

- L'application ne voit que les fichiers et dossiers qu'elle a créés, pas le reste de votre Drive. Elle ne
  retrouve donc pas un dossier de candidat créé à la main : elle crée le sien.
- Vous pouvez renommer ou déplacer les dossiers qu'elle a créés : elle les reconnaît quand même.
- Sans internet, le document est quand même enregistré dans l'application. La copie est retentée ensuite, si
  la tâche de fond tourne (voir LISEZMOI.txt, partie 2).
- Pour couper l'accès : Réglages > Google Drive > Déconnecter. Les fichiers déjà copiés restent dans Drive.
