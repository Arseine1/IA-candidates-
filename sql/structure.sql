-- ============================================================================
-- Structure de la base de données « Candidatures IA »
-- À exécuter une seule fois sur la base MySQL/MariaDB fournie (par ex. dans
-- phpMyAdmin : onglet « SQL », coller tout ce fichier, puis « Exécuter »).
-- Ce script crée seulement les tables ; il ne contient aucune donnée.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ---------------------------------------------------------------------------
-- Candidats
-- ---------------------------------------------------------------------------
CREATE TABLE candidats (
  id              VARCHAR(80)  NOT NULL PRIMARY KEY,   -- identifiant (ex. "talompa-arseine")
  nom             VARCHAR(120) NOT NULL,
  prenom          VARCHAR(120) NOT NULL,
  sexe            VARCHAR(20)  NULL,
  naissance       VARCHAR(20)  NULL,                   -- date de naissance (texte, ex. "01/05/2002")
  nationalite     VARCHAR(80)  NULL,
  adresse         VARCHAR(255) NULL,
  telephone       VARCHAR(40)  NULL,
  email           VARCHAR(190) NULL,                   -- e-mail indiqué dans la fiche (information, pas la messagerie d'envoi)
  motivation      TEXT         NULL,
  experiences     TEXT         NULL,                   -- expérience en matière de soins
  immigration     TEXT         NULL,                   -- assistance technique pour la procédure d'immigration
  place_ecole     TEXT         NULL,                   -- disponibilité d'une place dans une école de formation
  place_clinique  TEXT         NULL,                   -- disponibilité d'une place dans une clinique
  statut          ENUM('actif','presente','gele','archive') NOT NULL DEFAULT 'actif',
  dossier         VARCHAR(255) NULL,                    -- nom du dossier sur le disque (ex. "TALOMPA arseine")
  cree_le         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Les documents (CV, BAC, certificat de langue, lettres PDF...) ne sont PAS stockés dans cette base :
-- ils restent uniquement sur Google Drive. Cette base ne garde que les données, jamais les fichiers.

-- ---------------------------------------------------------------------------
-- Lettre rédigée par l'IA pour un candidat (une seule lettre « active » à la fois)
-- ---------------------------------------------------------------------------
CREATE TABLE redactions (
  candidat_id     VARCHAR(80) NOT NULL PRIMARY KEY,
  objet           VARCHAR(255) NOT NULL,
  corps           TEXT NOT NULL,                        -- texte de l'e-mail
  lettre          TEXT NOT NULL,                         -- lettre de motivation (PDF regénéré à partir de ce texte)
  statut          ENUM('generee','validee') NOT NULL DEFAULT 'generee',
  validation_auto TINYINT(1) NOT NULL DEFAULT 0,
  a_regenerer     TINYINT(1) NOT NULL DEFAULT 0,
  fournisseur     VARCHAR(40)  NULL,                     -- ex. "ollama"
  modele          VARCHAR(80)  NULL,                     -- ex. "llama3.1:8b"
  avertissements  JSON NULL,                             -- ex. ["BAC.pdf : document scanné, non lu par l'IA"]
  date            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  valide_le       DATETIME NULL,
  CONSTRAINT fk_redactions_candidat FOREIGN KEY (candidat_id) REFERENCES candidats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Cliniques
-- ---------------------------------------------------------------------------
CREATE TABLE cliniques (
  id          VARCHAR(40)  NOT NULL PRIMARY KEY,         -- identifiant unique (UUID)
  nom         VARCHAR(190) NOT NULL,
  email       VARCHAR(190) NOT NULL,
  ville       VARCHAR(120) NULL,
  adresse     VARCHAR(255) NULL,
  telephone   VARCHAR(40)  NULL,
  contact     VARCHAR(120) NULL,                         -- nom de la personne à contacter
  notes       TEXT NULL,
  actif       TINYINT(1) NOT NULL DEFAULT 1,
  valide      TINYINT(1) NOT NULL DEFAULT 1,
  cree_le     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Phases (lancées manuellement par la secrétaire : choix des candidats et des cliniques)
-- ---------------------------------------------------------------------------
CREATE TABLE phases (
  id        VARCHAR(40) NOT NULL PRIMARY KEY,            -- UUID
  nom       VARCHAR(190) NOT NULL,                        -- ex. "Phase du 12 novembre 2026 à 11:03"
  mode      VARCHAR(20) NOT NULL DEFAULT 'smtp',
  statut    ENUM('preparee','en_cours','validation','arretee','interrompue','incomplete','terminee','terminee_erreurs') NOT NULL,
  gelee     TINYINT(1) NOT NULL DEFAULT 0,
  renvoyer  TINYINT(1) NOT NULL DEFAULT 0,                -- autorise de recontacter une clinique déjà contactée
  cree_le   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  debut     DATETIME NULL,
  fin       DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cliniques choisies pour une phase
CREATE TABLE phase_cliniques (
  phase_id    VARCHAR(40) NOT NULL,
  clinique_id VARCHAR(40) NOT NULL,
  PRIMARY KEY (phase_id, clinique_id),
  CONSTRAINT fk_pc_phase    FOREIGN KEY (phase_id)    REFERENCES phases(id)    ON DELETE CASCADE,
  CONSTRAINT fk_pc_clinique FOREIGN KEY (clinique_id) REFERENCES cliniques(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Candidats choisis pour une phase, et leur avancement dans cette phase
CREATE TABLE phase_candidats (
  phase_id    VARCHAR(40) NOT NULL,
  candidat_id VARCHAR(80) NOT NULL,
  etape       ENUM('attente','redaction','a_valider','valide','envoi','termine','ignore','erreur','limite') NOT NULL DEFAULT 'attente',
  detail      VARCHAR(255) NULL,
  prevus      INT NOT NULL DEFAULT 0,                     -- nombre de cliniques prévues pour ce candidat
  envoyes     INT NOT NULL DEFAULT 0,
  erreurs     INT NOT NULL DEFAULT 0,
  PRIMARY KEY (phase_id, candidat_id),
  CONSTRAINT fk_pcand_phase    FOREIGN KEY (phase_id)    REFERENCES phases(id)    ON DELETE CASCADE,
  CONSTRAINT fk_pcand_candidat FOREIGN KEY (candidat_id) REFERENCES candidats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal (historique) de chaque phase
CREATE TABLE phase_journal (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  phase_id  VARCHAR(40) NOT NULL,
  date      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  niveau    ENUM('info','avertissement','erreur') NOT NULL DEFAULT 'info',
  message   TEXT NOT NULL,
  CONSTRAINT fk_pj_phase FOREIGN KEY (phase_id) REFERENCES phases(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Envois (chaque candidature réellement envoyée ou tentée vers une clinique)
-- ---------------------------------------------------------------------------
CREATE TABLE envois (
  id            VARCHAR(40) NOT NULL PRIMARY KEY,         -- UUID
  candidat_id   VARCHAR(80) NOT NULL,
  clinique_id   VARCHAR(40) NULL,
  phase_id      VARCHAR(40) NULL,
  email         VARCHAR(190) NOT NULL,                     -- adresse de la clinique au moment de l'envoi
  date          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  message_id    VARCHAR(255) NULL,                         -- identifiant du message e-mail envoyé
  mode          VARCHAR(20) NOT NULL DEFAULT 'smtp',
  statut        ENUM('envoye','erreur') NOT NULL,
  erreur        TEXT NULL,
  fichier_lettre VARCHAR(255) NULL,                        -- copie du PDF envoyé (chemin ou nom de fichier)
  CONSTRAINT fk_envois_candidat FOREIGN KEY (candidat_id) REFERENCES candidats(id) ON DELETE CASCADE,
  CONSTRAINT fk_envois_clinique FOREIGN KEY (clinique_id) REFERENCES cliniques(id) ON DELETE SET NULL,
  CONSTRAINT fk_envois_phase    FOREIGN KEY (phase_id)    REFERENCES phases(id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Réponses reçues des cliniques (lues automatiquement ou saisies à la main)
-- ---------------------------------------------------------------------------
CREATE TABLE reponses (
  id              VARCHAR(40) NOT NULL PRIMARY KEY,       -- UUID
  envoi_id        VARCHAR(40) NOT NULL,
  date            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expediteur      VARCHAR(190) NULL,
  objet           VARCHAR(255) NULL,
  extrait         VARCHAR(300) NULL,                       -- court extrait du message
  categorie       ENUM('Entretien proposé','Demande de documents','Refus','Accusé de réception','Autre') NOT NULL,
  resume          VARCHAR(255) NULL,
  saisie_manuelle TINYINT(1) NOT NULL DEFAULT 0,
  message_id      VARCHAR(255) NULL,
  CONSTRAINT fk_reponses_envoi FOREIGN KEY (envoi_id) REFERENCES envois(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- ATTENTION — Comptes et accès de messagerie
-- Ces deux tables contiennent des mots de passe (comptes du logiciel et mots de passe
-- d'application Gmail de chaque candidat). Par sécurité, il est recommandé de les laisser
-- UNIQUEMENT sur l'ordinateur du bureau (fichiers data/utilisateurs.json et
-- data/acces-candidats.json), et de ne pas les mettre sur un serveur distant partagé
-- avec d'autres personnes. Elles sont créées ici seulement si vous décidez malgré tout
-- de tout centraliser sur cette base.
-- ---------------------------------------------------------------------------
CREATE TABLE utilisateurs (
  id          VARCHAR(40) NOT NULL PRIMARY KEY,           -- UUID
  nom         VARCHAR(60) NOT NULL UNIQUE,
  role        ENUM('admin','travailleur') NOT NULL,
  sel         VARCHAR(64) NOT NULL,                        -- sel du mot de passe (hachage, jamais le mot de passe en clair)
  hash        VARCHAR(255) NOT NULL,                       -- mot de passe haché
  actif       TINYINT(1) NOT NULL DEFAULT 1,
  cree_le     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acces_candidats (
  candidat_id   VARCHAR(80) NOT NULL PRIMARY KEY,
  email         VARCHAR(190) NOT NULL,                     -- adresse Gmail du candidat
  mot_de_passe  VARCHAR(255) NOT NULL,                      -- mot de passe d'application (à chiffrer, idéalement)
  CONSTRAINT fk_acces_candidat FOREIGN KEY (candidat_id) REFERENCES candidats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
