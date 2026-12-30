# Agent IA local : conception du lot 3 (visa, e-mails, traduction, bilans, tâches du jour)

Statut : décisions par défaut retenues à la demande de l'utilisateur (« ignore ça, commence le lot 3 »). Dépend des lots 0 à 2.

## 1. But
Couvrir la section 6 du cahier des charges sans service externe : Ollama reste la seule IA, et rien ne sort de l'ordinateur sans un clic de l'utilisateur.

## 2. Approches
- Laisser le modèle tout faire (chiffres, dates, destinataires) : rapide à écrire, mais un modèle de 8 milliards de paramètres se trompe.
- **Retenue : le code décide, le modèle rédige.** Les chiffres, états, destinataires et pièces viennent de l'application. Le modèle n'écrit que la traduction et le corps des e-mails, contrôlés ensuite par le code.

## 3. Décisions
**Visa.** Une liste de pièces commune, modifiable par l'administrateur, préremplie et à vérifier auprès du consulat. Une pièce peut être reconnue automatiquement (document du dossier ou formulaire du lot 2). Par candidat : présent, absent, non concerné, date de fin de validité. L'application ne lit pas la date sur le document : elle est saisie.

**E-mails.** Seulement du candidat vers une clinique à qui il a déjà écrit. Le destinataire vient de l'envoi ou de la réponse reçue, jamais du modèle. Brouillon en allemand et version française ; l'allemand est modifiable. Un brouillon contenant « [À COMPLÉTER] » ne part pas. Les nombres et dates absents de la demande et du message de la clinique sont signalés. L'envoi demande un clic puis une confirmation qui montre le destinataire. Les réponses des cliniques sont désormais gardées en entier (8000 caractères au plus).

**Traduction FR-DE.** Texte collé dans la conversation, 12000 caractères au plus. Il va droit à la traduction, sans passer par le choix d'outil. Glossaire modifiable par l'administrateur. Contrôles : nombres, dates et heures, termes imposés, longueur ; un second essai si un contrôle échoue, puis une alerte. Ce n'est pas une traduction assermentée, et l'écran le dit.

**Bilans.** Période écrite en français, lue par le code. Chiffres de `calculerStatistiques`. Résumé à l'écran et PDF.

**Tâches du jour.** Calculées à l'ouverture de l'assistant : réponses à traiter, documents manquants, pièces de visa manquantes ou bientôt périmées. Une ligne peut être marquée « Fait ». Rien n'est envoyé.

## 4. Hors périmètre
Traduction de fichiers PDF ou Word entiers, e-mails aux candidats ou au consulat, lecture automatique des dates de validité, traduction assermentée.

## 5. Données
Partagées entre les postes : `visa-pieces.json`, `visa-suivi.json`, `glossaire.json`, `a-faire.json`, `courriels-envoyes.json`. Sur le poste : les brouillons d'e-mail (`data/bureau`, effacés après 30 jours).
