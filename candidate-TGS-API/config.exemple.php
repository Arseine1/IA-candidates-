<?php
// Réglages de l'API CRUD (Flight). MODÈLE : copiez ce fichier en « config.php » et remplissez les valeurs. config.php ne doit pas être partagé, ne jamais le mettre dans un dossier public téléchargeable.
// Mêmes accès à la base que passerelle/config.php (même base de données).
define('DB_HOTE', 'A_REMPLIR');
define('DB_PORT', 3306);
define('DB_NOM', 'A_REMPLIR');
define('DB_UTILISATEUR', 'A_REMPLIR');
define('DB_MOT_DE_PASSE', 'A_REMPLIR');

// Jeton secret propre à cette API (différent de celui de passerelle/) : à mettre dans l'en-tête X-Jeton de chaque appel.
define('JETON_API', 'A_REMPLIR');

// Refuse les appels en http:// (non chiffrés). À passer à true seulement quand TOUS les postes utilisent
// la version 2.4 ou plus récente : les versions précédentes appellent encore en http://.
define('EXIGER_HTTPS', false);
