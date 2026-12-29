# Agent IA local : conception du lot 2 (documents PDF)

Statut : à valider. Dépend des lots 0 et 1.

## 1. But

La secrétaire écrit « Remplis le formulaire X pour TALOMPA ». L'agent :

1. récupère le PDF parmi les modèles enregistrés dans l'application ;
2. remplit ses champs avec les informations du candidat venant de la base ;
3. insère la signature du candidat à l'endroit prévu ;
4. enregistre le PDF final dans le dossier du candidat, avec une copie dans Drive.

**Les modèles sont ajoutés par l'utilisateur.** Aucun formulaire n'est connu d'avance : rien dans
le code ne doit dépendre d'un document précis.

Hors du lot : signature électronique qualifiée, reconnaissance de texte dans les scans, traduction
de textes longs, envoi du document par e-mail.

## 2. Décisions prises

| Décision | Origine |
|---|---|
| Les quatre étapes ci-dessus | Client |
| Modèles ajoutés par l'utilisateur | Client |
| Strato est la référence, Drive reçoit une copie | Client |
| Préparation unique du modèle, puis remplissage automatique | Proposition présentée |
| Validation humaine sur aperçu avant tout enregistrement | Proposition présentée |
| Tout compte peut ajouter un modèle ; l'administrateur seul connecte Drive | Choix du concepteur |
| Accès Drive limité aux fichiers créés par l'application | Choix du concepteur (voir 7) |

## 3. Approches étudiées

- **A. Préparer une fois, remplir ensuite en PHP (retenu).** Dans le navigateur, le modèle est
  analysé et converti en un fond simple avec la position des champs. Ensuite, PHP écrit les valeurs
  à ces positions, en tâche de fond. Un seul mécanisme pour les PDF avec ou sans champs.
- **B. Tout remplir dans le navigateur.** Moins de code, mais la page doit rester ouverte : l'agent
  ne serait plus indépendant de l'interface.
- **C. Outil PDF installé sur chaque poste.** Bon sur les champs interactifs, inutile sur les PDF
  sans champs, et une installation de plus à maintenir par système.

Dépendances de A : `pdf-lib` et `pdf.js`, livrés avec l'application, et `setasign/fpdi` avec TCPDF,
déjà présent. **Cette chaîne n'a pas encore été essayée.** Le premier travail du lot est un essai
sur des PDF variés ; si elle échoue, l'approche est revue avec le client.

## 4. Ajouter un modèle

Nouvelle page « Modèles de documents » :

```
+--------------------------------------+-----------------------------------+
|  [aperçu de la page 1 / 3]           | Champ : « Geburtsdatum »          |
|                                      | Contenu : [Date de naissance   v] |
|   Name     [ Nom              ]      | Format  : [31.12.2000          v] |
|   Geb.     [ Date de naissance]  <-- | [x] Obligatoire                   |
|   Pass-Nr. [ ? à associer     ]      |                                   |
|                                      | 11 champs associés, 1 à associer  |
|   Unterschrift [ SIGNATURE    ]      | [Tester]  [Enregistrer]           |
+--------------------------------------+-----------------------------------+
```

1. L'utilisateur dépose un PDF et lui donne un nom, par exemple « Demande de visa ».
2. Les champs interactifs sont détectés et placés. Sans champs, l'utilisateur dessine les zones.
3. Des associations sont proposées à partir du nom des champs. **L'utilisateur les confirme** ;
   une proposition n'est jamais utilisée sans cela.
4. Chaque zone reçoit une information du candidat, un texte fixe, la date du jour, une case à
   cocher, la signature, une question posée à chaque utilisation, ou « laisser vide ».
5. « Tester » produit un exemple avec un candidat fictif.

**Information absente de l'application** (numéro de passeport, lieu de naissance...) : l'utilisateur
la crée depuis cette page. Elle apparaît ensuite sur la fiche des candidats et sert à tous les
modèles.

**Valeurs à convertir :** le modèle garde des correspondances, par exemple « Féminin » vers
« weiblich ». Une valeur sans correspondance est signalée à l'aperçu.

| PDF déposé | Réaction |
|---|---|
| Avec champs interactifs | Accepté |
| Sans champs, ou scanné | Accepté, zones à dessiner |
| Protégé par mot de passe ou contre la modification | Refusé : fournir une version non protégée |
| Formulaire dynamique Adobe (XFA) | Refusé, avec le conseil de l'imprimer en PDF simple |
| Fichier abîmé, ou de plus de 20 Mo | Refusé |

Modifier un modèle crée une version. Un modèle retiré est archivé et non effacé, car la
synchronisation actuelle rétablirait un fichier supprimé.

## 5. La signature

- Dépôt d'une photo ou d'un scan (JPG, PNG) sur la fiche, avec recadrage et suppression du fond.
- Une case atteste que le candidat a donné son accord ; la date et le compte sont enregistrés. Sans
  elle, la signature n'est pas utilisable.
- Elle n'est jamais transmise au modèle d'IA, ni proposée au téléchargement par l'agent.
- C'est une image, pas une signature électronique qualifiée : il revient au client de vérifier que
  le destinataire l'accepte.

## 6. Remplir un document

C'est un scénario fixe. Le modèle d'IA sert à comprendre quel document et quel candidat ; les
valeurs passent directement de la base au PDF, sans être réécrites par lui.

1. Trouver le candidat et le modèle ; s'il y a un doute, demander.
2. Réunir les valeurs. S'il manque une information obligatoire ou la signature, l'agent s'arrête et
   les demande. Les valeurs saisies peuvent être enregistrées sur la fiche.
3. Générer un brouillon local et le contrôler : champs obligatoires remplis, texte qui tient dans
   sa zone, signature présente, nombre de pages correct.
4. Afficher l'aperçu et la liste des valeurs avec leur origine. Boutons : Autoriser, Corriger,
   Refuser.
5. Après accord, enregistrer **exactement le fichier affiché** (empreinte vérifiée) :
   - sur Strato : `candidats/<candidat>/demande de visa/` ou `candidatures/`, selon la catégorie
     du modèle ;
   - puis dans Drive.
6. Vérifier les deux copies et afficher le compte rendu avec les liens.

Un document existant n'est jamais écrasé : le nom contient le modèle, la date et un numéro si
besoin. Si Drive est injoignable, le document reste sur Strato et la copie est réessayée par la
tâche de fond ; l'accord déjà donné reste valable pour ce fichier précis.

### Outils ajoutés

| Outil | Risque |
|---|---|
| `lister_modeles`, `verifier_donnees_modele` | lecture |
| `preparer_document` (brouillon local) | lecture |
| `enregistrer_document` (Strato et Drive) | **à valider** |
| `rechercher_documents_drive` | lecture |

## 7. Google Drive

- Connexion OAuth 2.0 par l'administrateur dans les Réglages, une fois par poste, avec le même
  compte Google. Jetons gardés sur le poste, jamais en ligne, dans Git ou dans les prompts.
- Arborescence : `Candidatures IA / <candidat> / <catégorie>`. Dossiers créés au besoin et
  retrouvés par leur identifiant, pour éviter les doublons.
- **Droit minimal :** l'application ne voit que ce qu'elle a créé dans Drive. Elle ne peut ni lire ni
  abîmer le reste, mais ne retrouve pas les dossiers candidats créés à la main. Les utiliser
  demanderait un accès complet au Drive et des démarches auprès de Google.
- **Prérequis, côté client :** créer un projet Google Cloud et un identifiant OAuth. Un guide pas à
  pas sera fourni.

## 8. Données

| Donnée | Emplacement |
|---|---|
| Modèle et réglages | `data/maquettes_document/`, déjà synchronisé entre postes |
| Informations ajoutées | Clé séparée dans `candidats-meta.json` : l'écran actuel réécrit `infos` et les effacerait |
| Signature | Espace Strato du candidat, hors des documents joints aux candidatures |
| Brouillons | Local, effacés après accord ou refus, et au plus tard après 7 jours |

La pièce jointe commune déjà présente dans `maquettes_document` n'est ni listée ni modifiée.

## 9. Tests

- PDF fabriqués pour les tests : champs simples, cases, listes, plusieurs pages, page tournée,
  sans champs, scanné, compressé, protégé, XFA, abîmé.
- Accents français et allemands, texte trop long, valeur sans correspondance.
- Aucun enregistrement sans accord ; fichier modifié après l'accord refusé.
- Coupure entre Strato et Drive, reprise sans doublon, jeton Drive expiré.
- Faux serveur Drive pour les tests automatiques ; l'essai avec un vrai compte Google se fera avec
  le client.
- Parcours complet dans le navigateur, de l'ajout du modèle au document final.

## 10. Laissé au réalisateur
Noms internes, format des réglages de modèle, détails visuels dans le style actuel.
