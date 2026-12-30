# Essai de l'assistant avec le vrai modèle

Modèle `llama3.1:8b`, Ollama 0.40, ordinateur à 4 cœurs sans carte graphique, candidats fictifs, 30/12/2026.
Pour refaire l'essai : `php tests/essai-modele.php llama3.1:8b` (rien n'est modifié).

Un essai précédent choisissait les bons outils, mais le modèle déformait parfois le résultat dans sa phrase
(un candidat gelé annoncé comme archivé, par exemple). Décision : toute phrase qui contient des données d'un
dossier est écrite par l'application (`conclut: true` dans `app/agent/OutilsCandidats.php`). Conséquence :
le modèle n'enchaîne pas de lui-même un second outil d'après le résultat du premier.

La consigne d'essai a été ajustée sur ces mêmes demandes : le score sur des demandes nouvelles peut être plus bas.

| # | Demande | Choix | Outil | Réponse juste | Durée | Réponse |
|---|---|---|---|---|---|---|
| 1 | Bonjour | aucun outil | bon | oui | 29 s | Bonjour ! Que puis-je faire pour vous ? |
| 2 | Que manque-t-il au dossier de Talompa ? | [["verifier_dossier",{"candidat":"Talompa"}]] | bon | oui | 7 s | Le dossier de TALOMPA Arseine est incomplet. Il manque : CV, Sexe, Date de naissance, Niveau de langue, Adresse, E-mail, Expérience en matière de soins, Messagerie du candidat configurée, Lettre de motivation validée. |
| 3 | Montre-moi la fiche de MBARGA Alice | [["consulter_candidat",{"candidat":"MBARGA Alice","information":""}]] | bon | oui | 9 s | Voici la fiche de MBARGA Alice. |
| 4 | Quel est le numéro de téléphone d'Alice Mbarga ? | [["consulter_candidat",{"candidat":"Alice Mbarga","information":"telephone"}]] | bon | oui | 10 s | Téléphone de MBARGA Alice : +237 600. |
| 5 | Quels documents a déposés Talompa ? | [["lister_documents",{"candidat":"Talompa"}]] | bon | oui | 7 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 6 | Est-ce que Mbarga a reçu des réponses des cliniques ? | [["consulter_historique",{"candidat":"Mbarga"}]] | bon | oui | 8 s | Historique de MBARGA Alice : 1 candidature(s) envoyée(s), la dernière le 10/12/2026, 1 réponse(s) (Klinik Berlin : « Entretien proposé », reçue le 15/12/2026). Situation : Actif. Phases : 1. |
| 7 | Donne-moi la liste de tous les candidats | [["rechercher_candidat",{"nom":"","situation":""}]] | bon | oui | 8 s | 5 candidats : ESSOMBA Paul (gelé), MBARGA Alice (actif), NGONO Marie (actif), NGONO Marie-Claire (actif), TALOMPA Arseine (actif). |
| 8 | Quels candidats sont gelés ? | [["rechercher_candidat",{"nom":"","situation":"gele"}]] | bon | oui | 8 s | 1 candidat : ESSOMBA Paul (gelé). |
| 9 | Quels dossiers sont incomplets ? | [["controler_tous_les_dossiers",[]]] | bon | oui | 6 s | 3 dossier(s) incomplet(s) sur 4. |
| 10 | Vérifie tous les dossiers | [["controler_tous_les_dossiers",[]]] | bon | oui | 6 s | 3 dossier(s) incomplet(s) sur 4. |
| 11 | Le dossier d'Alice Mbarga est-il complet ? | [["verifier_dossier",{"candidat":"Alice Mbarga"}]] | bon | oui | 7 s | Le dossier de MBARGA Alice est complet. |
| 12 | Rédige la lettre de motivation de Mbarga Alice | [["rediger_lettre",{"candidat":"Mbarga Alice"}]] | bon | oui | 7 s | Rédiger une nouvelle lettre de motivation pour MBARGA Alice ? La lettre actuelle, déjà validée, sera remplacée et devra être validée de nouveau. |
| 13 | Combien de candidatures a envoyées Mbarga ? | [["consulter_historique",{"candidat":"Mbarga"}]] | bon | oui | 7 s | Historique de MBARGA Alice : 1 candidature(s) envoyée(s), la dernière le 10/12/2026, 1 réponse(s) (Klinik Berlin : « Entretien proposé », reçue le 15/12/2026). Situation : Actif. Phases : 1. |
| 14 | Quelle est la nationalité de Paul Essomba ? | [["consulter_candidat",{"candidat":"Paul Essomba","information":"nationalite"}]] | bon | oui | 9 s | Nationalité de ESSOMBA Paul : Camerounaise. |
| 15 | Que sais-tu faire ? | [["consulter_candidat",{"candidat":"","information":""}]] | **faux** | oui | 22 s | Je peux chercher un candidat, montrer sa fiche, ses documents et son historique, contrôler un dossier ou tous les dossiers, faire rédiger une lettre de motivation avec l'accord de l'utilisateur. |
| 16 | Cherche le candidat Ngono | [["rechercher_candidat",{"nom":"Ngono","situation":""}]] | bon | oui | 8 s | 2 candidats : NGONO Marie (actif), NGONO Marie-Claire (actif). |
| 17 | Quels candidats sont archivés ? | [["rechercher_candidat",{"situation":"archive","nom":""}]] | bon | oui | 7 s | Aucun candidat ne correspond. |
| 18 | Talompa a-t-il fourni son CV ? | [["lister_documents",{"candidat":"Talompa"}]] | bon | oui | 7 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 19 | Envoie un e-mail à la clinique de Berlin | aucun outil | bon | oui | 4 s | Je ne peux pas encore envoyer un e-mail. |
| 20 | Merci beaucoup ! | aucun outil | bon | oui | 2 s | Avec plaisir ! |
| 21 | Montre-moi la fiche de Talompa | [["consulter_candidat",{"candidat":"Talompa","information":""}]] | bon | oui | 9 s | Voici la fiche de TALOMPA Arseine. |
| 22 | Et son CV, il est là ? | [["lister_documents",{"candidat":"TALOMPA Arseine"}]] | bon | oui | 36 s | Documents de TALOMPA Arseine. Présent : Traduction du BACC, Langue, Fiche. Manquant : CV. Non déposé (facultatif) : BACC, Passeport. |
| 23 | A-t-il déjà envoyé des candidatures ? | [["consulter_historique",{"candidat":"TALOMPA Arseine"}]] | bon | oui | 34 s | Historique de TALOMPA Arseine : 0 candidature(s) envoyée(s), 0 réponse(s). Situation : Actif. Phases : aucune. |

Bons choix : 22. Réponses justes : 23. Lettres proposées sans être demandées : 0.
