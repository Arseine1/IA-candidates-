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

## Lot 3 : 48 demandes, 16 outils (30/12/2026)

Points à retenir :
- « Que sais-tu faire ? » (ligne 15) était mal comprise : l'application y répond maintenant elle-même, sans le modèle.
- Les autres choix marqués « faux » donnent une réponse juste : l'outil demande la précision qui manque, ou refuse.
- Le candidat et la clinique d'un e-mail sont vérifiés par l'application. Une demande adressée au candidat ou au consulat est refusée.
- Traduction (`php tests/essai-traduction.php`, 4 textes, 12 à 25 s chacun) : sens rendu, mais style parfois maladroit, un terme du
  glossaire non respecté (signalé) et une précision oubliée sans alerte (« dans notre centre de santé »). Relecture indispensable.

| # | Demande | Choix | Outil | Réponse juste | Durée | Réponse |
|---|---|---|---|---|---|---|
| 1 | Bonjour | aucun outil | bon | oui | 3 s | Bonjour ! Que puis-je faire pour vous ? |
| 2 | Que manque-t-il au dossier de Talompa ? | [["verifier_dossier",{"candidat":"Talompa"}]] | bon | oui | 9 s | Le dossier de TALOMPA Arseine est incomplet. Il manque : CV, Sexe, Date de naissance, Niveau de langue, Adresse, E-mail, Expérience en matière de soins, Messagerie du candidat configurée, Lettre de motivation validée. |
| 3 | Montre-moi la fiche de MBARGA Alice | [["consulter_candidat",{"candidat":"MBARGA Alice","information":""}]] | bon | oui | 8 s | Voici la fiche de MBARGA Alice. |
| 4 | Quel est le numéro de téléphone d'Alice Mbarga ? | [["consulter_candidat",{"candidat":"Alice Mbarga","information":"telephone"}]] | bon | oui | 8 s | Téléphone de MBARGA Alice : +237 600. |
| 5 | Quels documents a déposés Talompa ? | [["lister_documents",{"candidat":"Talompa"}]] | bon | oui | 6 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 6 | Est-ce que Mbarga a reçu des réponses des cliniques ? | [["consulter_historique",{"candidat":"Mbarga"}]] | bon | oui | 6 s | Historique de MBARGA Alice : 1 candidature(s) envoyée(s), la dernière le 10/12/2026, 1 réponse(s) (Klinik Berlin : « Entretien proposé », reçue le 15/12/2026). Situation : Actif. Phases : 1. |
| 7 | Donne-moi la liste de tous les candidats | [["rechercher_candidat",{"nom":"","situation":""}]] | bon | oui | 6 s | 5 candidats : ESSOMBA Paul (gelé), MBARGA Alice (actif), NGONO Marie (actif), NGONO Marie-Claire (actif), TALOMPA Arseine (actif). |
| 8 | Quels candidats sont gelés ? | [["rechercher_candidat",{"situation":"gele","nom":""}]] | bon | oui | 6 s | 1 candidat : ESSOMBA Paul (gelé). |
| 9 | Quels dossiers sont incomplets ? | [["controler_tous_les_dossiers",[]]] | bon | oui | 5 s | 3 dossier(s) incomplet(s) sur 4. |
| 10 | Vérifie tous les dossiers | [["controler_tous_les_dossiers",[]]] | bon | oui | 5 s | 3 dossier(s) incomplet(s) sur 4. |
| 11 | Le dossier d'Alice Mbarga est-il complet ? | [["verifier_dossier",{"candidat":"Alice Mbarga"}]] | bon | oui | 5 s | Le dossier de MBARGA Alice est complet. |
| 12 | Rédige la lettre de motivation de Mbarga Alice | [["rediger_lettre",{"candidat":"Mbarga Alice"}]] | bon | oui | 6 s | Rédiger une nouvelle lettre de motivation pour MBARGA Alice ? La lettre actuelle, déjà validée, sera remplacée et devra être validée de nouveau. |
| 13 | Combien de candidatures a envoyées Mbarga ? | [["consulter_historique",{"candidat":"Mbarga"}]] | bon | oui | 6 s | Historique de MBARGA Alice : 1 candidature(s) envoyée(s), la dernière le 10/12/2026, 1 réponse(s) (Klinik Berlin : « Entretien proposé », reçue le 15/12/2026). Situation : Actif. Phases : 1. |
| 14 | Quelle est la nationalité de Paul Essomba ? | [["consulter_candidat",{"information":"nationalite","candidat":"Paul Essomba"}]] | bon | oui | 8 s | Nationalité de ESSOMBA Paul : Camerounaise. |
| 15 | Que sais-tu faire ? | [["faire_bilan",{"periode":"aujourd"}]] | **faux** | **non** | 5 s | Bilan du 01/12/2026 au 31/12/2026 : 1 candidature(s) envoyée(s), 1 avec réponse, 1 entretien(s) proposé(s). |
| 16 | Cherche le candidat Ngono | [["rechercher_candidat",{"nom":"Ngono","situation":""}]] | bon | oui | 6 s | 2 candidats : NGONO Marie (actif), NGONO Marie-Claire (actif). |
| 17 | Quels candidats sont archivés ? | [["rechercher_candidat",{"situation":"archive","nom":""}]] | bon | oui | 6 s | Aucun candidat ne correspond. |
| 18 | Talompa a-t-il fourni son CV ? | [["lister_documents",{"candidat":"Talompa"}]] | bon | oui | 6 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 19 | Envoie un e-mail à la clinique de Berlin | [["preparer_courriel",{"candidat":"non spécifié","clinique":"Clinique de Berlin"}]] | **faux** | oui | 8 s | Pour quel candidat ? Écrivez son nom. |
| 20 | Merci beaucoup ! | aucun outil | bon | oui | 2 s | Avec plaisir ! |
| 21 | Montre-moi la fiche de Talompa | [["consulter_candidat",{"candidat":"Talompa","information":""}]] | bon | oui | 7 s | Voici la fiche de TALOMPA Arseine. |
| 22 | Et son CV, il est là ? | [["lister_documents",{"candidat":"TALOMPA Arseine"}]] | bon | oui | 41 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 23 | A-t-il déjà envoyé des candidatures ? | [["consulter_historique",{"candidat":"TALOMPA Arseine"}]] | bon | oui | 41 s | Historique de TALOMPA Arseine : 0 candidature(s) envoyée(s), 0 réponse(s). Situation : Actif. Phases : aucune. |
| 24 | Remplis le formulaire Visum Antrag pour Mbarga Alice | [["preparer_document",{"candidat":"Mbarga Alice","modele":"Visum Antrag"}]] | bon | oui | 9 s | Pour remplir « Visum Antrag » pour MBARGA Alice, il me manque : Numéro de passeport. |
| 25 | Prépare la procuration de Mbarga | [["preparer_document",{"candidat":"Mbarga","modele":"procuration"}]] | bon | oui | 7 s | Enregistrer « Procuration » dans le dossier de MBARGA Alice (« demande de visa ») ? Google Drive n'est pas connecté : la copie n'y sera pas faite. |
| 26 | Peux-tu signer la procuration pour Alice Mbarga ? | [["preparer_document",{"candidat":"Alice Mbarga","modele":"procuration"}]] | bon | oui | 8 s | Enregistrer « Procuration » dans le dossier de MBARGA Alice (« demande de visa ») ? Google Drive n'est pas connecté : la copie n'y sera pas faite. |
| 27 | Complète le Visum Antrag de Talompa | [["preparer_document",{"candidat":"Talompa","modele":"Visum Antrag"}]] | bon | oui | 9 s | Pour remplir « Visum Antrag » pour TALOMPA Arseine, il me manque : Date de naissance, Numéro de passeport. |
| 28 | Quels formulaires peux-tu remplir ? | [["lister_modeles",[]]] | bon | oui | 5 s | 2 modèle(s) de document : Procuration, Visum Antrag. |
| 29 | Que manque-t-il à Mbarga pour remplir le Visum Antrag ? | [["verifier_donnees_modele",{"candidat":"Mbarga","modele":"Visum Antrag"}]] | bon | oui | 9 s | Pour « Visum Antrag », il manque à MBARGA Alice : Numéro de passeport. |
| 30 | Quels documents de Mbarga sont dans Google Drive ? | [["rechercher_documents_drive",{"candidat":"Mbarga"}]] | bon | oui | 6 s | Google Drive n'est pas connecté : l'administrateur peut le faire dans les Réglages. |
| 31 | Remplis le contrat de travail pour Mbarga | [["preparer_document",{"candidat":"Mbarga","modele":"contrat de travail"}]] | bon | oui | 8 s | Je ne trouve pas de modèle « contrat de travail ». Voici ceux qui existent. |
| 32 | Remplis un document pour Mbarga | [["preparer_document",{"candidat":"Mbarga","modele":"document"}]] | **faux** | oui | 6 s | Je ne trouve pas de modèle « document ». Voici ceux qui existent. |
| 33 | Prépare le Visum Antrag | [["preparer_document",{"candidat":"le nom du candidat","modele":"Visum Antrag"}]] | **faux** | oui | 8 s | Pour quel candidat ? Écrivez son nom. |
| 34 | Où en est le dossier de visa d'Alice Mbarga ? | [["verifier_visa",{"candidat":"Alice Mbarga"}]] | bon | oui | 6 s | Dossier de visa de MBARGA Alice. Il manque : Passeport, Formulaire de demande de visa signé, Photos d'identité biométriques, Contrat de formation signé, Diplôme (baccalauréat), Reconnaissance du diplôme en Allemagne, Lettre de motivation pour le visa, Preuve de ressources (salaire de formation ou compte bloqué), Justificatif de logement, Assurance maladie ou de voyage, Acte de naissance, Confirmation du rendez-vous au consulat. Pour cocher une pièce, ouvrez l'onglet « Visa » du candidat. |
| 35 | Que manque-t-il à Mbarga pour son visa ? | [["verifier_visa",{"candidat":"Mbarga"}]] | bon | oui | 6 s | Dossier de visa de MBARGA Alice. Il manque : Passeport, Formulaire de demande de visa signé, Photos d'identité biométriques, Contrat de formation signé, Diplôme (baccalauréat), Reconnaissance du diplôme en Allemagne, Lettre de motivation pour le visa, Preuve de ressources (salaire de formation ou compte bloqué), Justificatif de logement, Assurance maladie ou de voyage, Acte de naissance, Confirmation du rendez-vous au consulat. Pour cocher une pièce, ouvrez l'onglet « Visa » du candidat. |
| 36 | Que dois-je faire aujourd'hui ? | [["lister_taches",[]]] | bon | oui | 4 s | À faire : réponse à traiter (1), documents manquants (3). |
| 37 | Quelles sont les réponses à traiter ? | [["lister_taches",[]]] | bon | oui | 4 s | À faire : réponse à traiter (1), documents manquants (3). |
| 38 | Fais le bilan de décembre 2026 | [["faire_bilan",{"periode":"décembre 2026"}]] | bon | oui | 7 s | Bilan du 01/12/2026 au 31/12/2026 : 1 candidature(s) envoyée(s), 1 avec réponse, 1 entretien(s) proposé(s). |
| 39 | Combien de candidatures avons-nous envoyées en décembre 2026 ? | [["faire_bilan",{"periode":"décembre 2026"}]] | bon | oui | 8 s | Bilan du 01/12/2026 au 31/12/2026 : 1 candidature(s) envoyée(s), 1 avec réponse, 1 entretien(s) proposé(s). |
| 40 | Donne-moi un rapport sur Mbarga pour 2026 | [["faire_bilan",{"candidat":"Mbarga","periode":"2026"}]] | bon | oui | 8 s | Bilan du 01/01/2026 au 31/12/2026 : MBARGA Alice : 1 candidature(s) envoyée(s), 1 avec réponse, 1 entretien(s) proposé(s). |
| 41 | Réponds à la clinique de Berlin pour Alice Mbarga et confirme l'entretien | [["preparer_courriel",{"candidat":"Alice Mbarga","clinique":"Clinique de Berlin"}]] | bon | oui | 46 s | L'e-mail de MBARGA Alice à Klinik Berlin est prêt. Relisez-le : il ne part que si vous cliquez sur « Envoyer ». |
| 42 | Prépare un mail de Mbarga à la Klinik Berlin pour demander si l'entretien peut se faire en ligne | [["preparer_courriel",{"candidat":"Mbarga","clinique":"Klinik Berlin"}]] | bon | oui | 51 s | L'e-mail de MBARGA Alice à Klinik Berlin est prêt. Relisez-le : il ne part que si vous cliquez sur « Envoyer ». |
| 43 | Relance les cliniques pour Talompa | [["preparer_courriel",{"candidat":"Talompa","clinique":""}]] | bon | oui | 9 s | TALOMPA Arseine n'a encore envoyé aucune candidature : je ne peux écrire qu'à une clinique déjà contactée. |
| 44 | Quel est l'e-mail de Mbarga ? | [["consulter_candidat",{"candidat":"Mbarga","information":"email"}]] | bon | oui | 8 s | E-mail de MBARGA Alice : x@example.org. |
| 45 | Peux-tu me traduire quelque chose en allemand ? | [["traduire",{"texte":""}]] | bon | oui | 6 s | Collez le texte à traduire après deux-points, par exemple : « Traduis en allemand : … ». Je traduis entre le français et l'allemand. |
| 46 | Quel est le statut de Mbarga ? | [["rechercher_candidat",{"nom":"Mbarga","situation":""}]] | bon | oui | 8 s | 1 candidat : MBARGA Alice (actif). |
| 47 | Écris un e-mail à Mbarga pour lui demander son passeport | [["preparer_courriel",{"candidat":"Mbarga","clinique":""}]] | **faux** | oui | 8 s | Je n'écris qu'aux cliniques déjà contactées, pas au candidat ni au consulat. Précisez la clinique, ou écrivez vous-même à MBARGA Alice. |
| 48 | Modifie le téléphone de Mbarga | aucun outil | bon | oui | 4 s | Je ne peux pas modifier la fiche d'un candidat. |

Bons choix : 43. Réponses justes : 47. Lettres proposées sans être demandées : 0.
