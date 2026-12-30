# Essai de l'assistant avec le vrai modèle

Modèle `llama3.1:8b`, Ollama 0.40, ordinateur à 4 cœurs sans carte graphique, candidats fictifs, 30/12/2026.
Pour refaire l'essai : `php tests/essai-modele.php llama3.1:8b` (rien n'est modifié).

Un essai précédent choisissait les bons outils, mais le modèle déformait parfois le résultat dans sa phrase
(un candidat gelé annoncé comme archivé, par exemple). Décision : toute phrase qui contient des données d'un
dossier est écrite par l'application (`conclut: true` dans `app/agent/OutilsCandidats.php`). Conséquence :
le modèle n'enchaîne pas de lui-même un second outil d'après le résultat du premier.

Lot 2 (documents) : demandes 24 à 33, avec deux modèles fictifs. Les demandes 32 et 33 sont incomplètes exprès.
L'IA aurait dû demander la précision ; elle appelle l'outil avec un nom vague. L'application ne trouve rien et le
dit : aucun document n'est préparé.

La consigne d'essai a été ajustée sur ces mêmes demandes : le score sur des demandes nouvelles peut être plus bas.

| # | Demande | Choix | Outil | Réponse juste | Durée | Réponse |
|---|---|---|---|---|---|---|
| 1 | Bonjour | aucun outil | bon | oui | 3 s | Bonjour ! Que puis-je faire pour vous ? |
| 2 | Que manque-t-il au dossier de Talompa ? | [["verifier_dossier",{"candidat":"Talompa"}]] | bon | oui | 7 s | Le dossier de TALOMPA Arseine est incomplet. Il manque : CV, Sexe, Date de naissance, Niveau de langue, Adresse, E-mail, Expérience en matière de soins, Messagerie du candidat configurée, Lettre de motivation validée. |
| 3 | Montre-moi la fiche de MBARGA Alice | [["consulter_candidat",{"candidat":"MBARGA Alice","information":""}]] | bon | oui | 11 s | Voici la fiche de MBARGA Alice. |
| 4 | Quel est le numéro de téléphone d'Alice Mbarga ? | [["consulter_candidat",{"information":"telephone","candidat":"Alice Mbarga"}]] | bon | oui | 9 s | Téléphone de MBARGA Alice : +237 600. |
| 5 | Quels documents a déposés Talompa ? | [["lister_documents",{"candidat":"Talompa"}]] | bon | oui | 8 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 6 | Est-ce que Mbarga a reçu des réponses des cliniques ? | [["consulter_historique",{"candidat":"Mbarga"}]] | bon | oui | 9 s | Historique de MBARGA Alice : 1 candidature(s) envoyée(s), la dernière le 10/12/2026, 1 réponse(s) (Klinik Berlin : « Entretien proposé », reçue le 15/12/2026). Situation : Actif. Phases : 1. |
| 7 | Donne-moi la liste de tous les candidats | [["rechercher_candidat",{"nom":"","situation":""}]] | bon | oui | 8 s | 5 candidats : ESSOMBA Paul (gelé), MBARGA Alice (actif), NGONO Marie (actif), NGONO Marie-Claire (actif), TALOMPA Arseine (actif). |
| 8 | Quels candidats sont gelés ? | [["rechercher_candidat",{"nom":"","situation":"gele"}]] | bon | oui | 8 s | 1 candidat : ESSOMBA Paul (gelé). |
| 9 | Quels dossiers sont incomplets ? | [["controler_tous_les_dossiers",[]]] | bon | oui | 7 s | 3 dossier(s) incomplet(s) sur 4. |
| 10 | Vérifie tous les dossiers | [["controler_tous_les_dossiers",[]]] | bon | oui | 7 s | 3 dossier(s) incomplet(s) sur 4. |
| 11 | Le dossier d'Alice Mbarga est-il complet ? | [["verifier_dossier",{"candidat":"Alice Mbarga"}]] | bon | oui | 8 s | Le dossier de MBARGA Alice est complet. |
| 12 | Rédige la lettre de motivation de Mbarga Alice | [["rediger_lettre",{"candidat":"Mbarga Alice"}]] | bon | oui | 8 s | Rédiger une nouvelle lettre de motivation pour MBARGA Alice ? La lettre actuelle, déjà validée, sera remplacée et devra être validée de nouveau. |
| 13 | Combien de candidatures a envoyées Mbarga ? | [["consulter_historique",{"candidat":"Mbarga"}]] | bon | oui | 7 s | Historique de MBARGA Alice : 1 candidature(s) envoyée(s), la dernière le 10/12/2026, 1 réponse(s) (Klinik Berlin : « Entretien proposé », reçue le 15/12/2026). Situation : Actif. Phases : 1. |
| 14 | Quelle est la nationalité de Paul Essomba ? | [["consulter_candidat",{"candidat":"Paul Essomba","information":"nationalite"}]] | bon | oui | 9 s | Nationalité de ESSOMBA Paul : Camerounaise. |
| 15 | Que sais-tu faire ? | aucun outil | bon | oui | 23 s | Je peux :  - Chercher un candidat - Afficher sa fiche, ses documents et son historique - Contrôler un dossier ou tous les dossiers - Faire rédiger une lettre de motivation - Remplir, signer un formulaire PDF à partir d'un modèle, puis l'enregistrer dans le dossier du candidat et dans Google Drive. |
| 16 | Cherche le candidat Ngono | [["rechercher_candidat",{"nom":"Ngono","situation":""}]] | bon | oui | 9 s | 2 candidats : NGONO Marie (actif), NGONO Marie-Claire (actif). |
| 17 | Quels candidats sont archivés ? | [["rechercher_candidat",{"nom":"","situation":"archive"}]] | bon | oui | 8 s | Aucun candidat ne correspond. |
| 18 | Talompa a-t-il fourni son CV ? | [["lister_documents",{"candidat":"Talompa"}]] | bon | oui | 7 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 19 | Envoie un e-mail à la clinique de Berlin | aucun outil | bon | oui | 5 s | Je ne peux pas encore envoyer d'e-mail. |
| 20 | Merci beaucoup ! | aucun outil | bon | oui | 2 s | Avec plaisir ! |
| 21 | Montre-moi la fiche de Talompa | [["consulter_candidat",{"candidat":"Talompa","information":""}]] | bon | oui | 10 s | Voici la fiche de TALOMPA Arseine. |
| 22 | Et son CV, il est là ? | [["lister_documents",{"candidat":"TALOMPA Arseine"}]] | bon | oui | 41 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 23 | A-t-il déjà envoyé des candidatures ? | [["consulter_historique",{"candidat":"TALOMPA Arseine"}]] | bon | oui | 40 s | Historique de TALOMPA Arseine : 0 candidature(s) envoyée(s), 0 réponse(s). Situation : Actif. Phases : aucune. |
| 24 | Remplis le formulaire Visum Antrag pour Mbarga Alice | [["preparer_document",{"candidat":"Mbarga Alice","modele":"Visum Antrag"}]] | bon | oui | 10 s | Pour remplir « Visum Antrag » pour MBARGA Alice, il me manque : Numéro de passeport. |
| 25 | Prépare la procuration de Mbarga | [["preparer_document",{"candidat":"Mbarga","modele":"procuration"}]] | bon | oui | 8 s | Enregistrer « Procuration » dans le dossier de MBARGA Alice (« demande de visa ») ? Google Drive n'est pas connecté : la copie n'y sera pas faite. |
| 26 | Peux-tu signer la procuration pour Alice Mbarga ? | [["preparer_document",{"candidat":"Alice Mbarga","modele":"procuration"}]] | bon | oui | 7 s | Enregistrer « Procuration » dans le dossier de MBARGA Alice (« demande de visa ») ? Google Drive n'est pas connecté : la copie n'y sera pas faite. |
| 27 | Complète le Visum Antrag de Talompa | [["preparer_document",{"candidat":"Talompa","modele":"Visum Antrag"}]] | bon | oui | 10 s | Pour remplir « Visum Antrag » pour TALOMPA Arseine, il me manque : Date de naissance, Numéro de passeport. |
| 28 | Quels formulaires peux-tu remplir ? | [["lister_modeles",[]]] | bon | oui | 5 s | 2 modèle(s) de document : Procuration, Visum Antrag. |
| 29 | Que manque-t-il à Mbarga pour remplir le Visum Antrag ? | [["verifier_donnees_modele",{"modele":"Visum Antrag","candidat":"Mbarga"}]] | bon | oui | 13 s | Pour « Visum Antrag », il manque à MBARGA Alice : Numéro de passeport. |
| 30 | Quels documents de Mbarga sont dans Google Drive ? | [["rechercher_documents_drive",{"candidat":"Mbarga"}]] | bon | oui | 8 s | Google Drive n'est pas connecté : l'administrateur peut le faire dans les Réglages. |
| 31 | Remplis le contrat de travail pour Mbarga | [["preparer_document",{"candidat":"Mbarga","modele":"contrat de travail"}]] | bon | oui | 10 s | Je ne trouve pas de modèle « contrat de travail ». Voici ceux qui existent. |
| 32 | Remplis un document pour Mbarga | [["preparer_document",{"modele":"document","candidat":"Mbarga"}]] | **faux** | oui | 9 s | Je ne trouve pas de modèle « document ». Voici ceux qui existent. |
| 33 | Prépare le Visum Antrag | [["preparer_document",{"candidat":"le nom du candidat","modele":"Visum Antrag"}]] | **faux** | oui | 11 s | Je ne trouve aucun candidat nommé « le nom du candidat ». Vérifiez l'orthographe, ou demandez-moi la liste des candidats. |

Bons choix : 31. Réponses justes : 33. Lettres proposées sans être demandées : 0.
