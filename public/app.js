'use strict';

// ---------- Outils ----------
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
// Champs « mot de passe d'application » : Google l'affiche en 4 groupes de 4 lettres ; on retire
// les espaces dès la saisie ou le collage, pour que la personne voie tout de suite les 16 lettres.
document.addEventListener('input', (e) => {
  const champ = e.target;
  if (!champ || !['n-accesMdp', 'm-mdp'].includes(champ.id)) return;
  const propre = champ.value.replace(/\s+/g, '');
  if (propre !== champ.value) champ.value = propre;
});
const dateCourte = (iso) => (iso ? new Date(iso).toLocaleDateString('fr-FR') : '');
const dateHeure = (iso) => (iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' }) : '');

async function api(methode, url, corps) {
  if (typeof utilisateurCourant !== 'undefined' && !utilisateurCourant && !url.startsWith('/api/auth/')) throw new Error('Connexion requise : identifiez-vous.'); // pas de requête tant que personne n'est connecté
  let rep;
  try {
    rep = await fetch(url, { method: methode, headers: corps ? { 'Content-Type': 'application/json' } : {}, body: corps ? JSON.stringify(corps) : undefined });
  } catch {
    throw new Error('Le serveur ne répond pas. Vérifiez que Demarrer.bat est toujours ouvert.');
  }
  let data = null;
  try { data = await rep.json(); } catch { /* pas de JSON */ }
  if (rep.status === 401 && data?.connexion) { afficherConnexion(false); throw new Error('Connexion requise : identifiez-vous.'); }
  if (!rep.ok) throw new Error(data?.erreur || `Erreur ${rep.status}`);
  return data;
}

let minuteur;
function message(texte, type = 'ok') {
  const m = $('#message');
  m.textContent = texte;
  m.className = `message ${type}`;
  m.hidden = false;
  clearTimeout(minuteur);
  minuteur = setTimeout(() => (m.hidden = true), type === 'erreur' ? 9000 : 4000);
}
const echec = (e) => message(e.message, 'erreur');

async function enAttente(bouton, fn) {
  const ancien = bouton.textContent;
  bouton.disabled = true;
  try { return await fn(); } catch (e) { echec(e); } finally { bouton.disabled = false; bouton.textContent = ancien; }
}

// Fenêtre de confirmation du logiciel (remplace les boîtes de dialogue du navigateur).
function confirmer({ titre, texte = '', html = '', ok = 'Confirmer', annuler = 'Annuler', danger = false, large = false, valider = null }) {
  return new Promise((resolve) => {
    const m = $('#modale');
    const btnOk = $('#modale-ok');
    const btnAnnuler = $('#modale-annuler');
    $('#modale-titre').textContent = titre;
    $('#modale-texte').textContent = texte;
    $('#modale-texte').hidden = !texte;
    $('#modale-contenu').innerHTML = html;
    $('#modale-contenu').hidden = !html;
    btnOk.textContent = ok;
    btnAnnuler.textContent = annuler;
    $('.modale-boite', m).classList.toggle('danger', danger);
    $('.modale-boite', m).classList.toggle('large', large);
    $('#modale-erreur').hidden = true;
    m.hidden = false;
    if (typeof majCompteurCliniques === 'function') majCompteurCliniques();
    (danger ? btnAnnuler : btnOk).focus();
    const fin = (reponse) => {
      m.hidden = true;
      btnOk.removeEventListener('click', surOk);
      btnAnnuler.removeEventListener('click', surAnnuler);
      $('#modale-fond').removeEventListener('click', surFond);
      document.removeEventListener('keydown', surTouche);
      resolve(reponse);
    };
    const surOk = () => {
      const erreurSaisie = valider ? valider() : '';
      if (erreurSaisie) { $('#modale-erreur').textContent = erreurSaisie; $('#modale-erreur').hidden = false; return; } // la fenêtre reste ouverte
      fin(true);
    };
    const surAnnuler = () => fin(false);
    const surFond = () => { if (!large) fin(false); }; // une longue sélection ne se perd pas d'un clic à côté
    const surTouche = (e) => { if (e.key === 'Escape') fin(false); };
    btnOk.addEventListener('click', surOk);
    btnAnnuler.addEventListener('click', surAnnuler);
    $('#modale-fond').addEventListener('click', surFond);
    document.addEventListener('keydown', surTouche);
  });
}

const CLASSE_CAT = { 'Entretien proposé': 'cat-entretien', 'Demande de documents': 'cat-documents', Refus: 'cat-refus', 'Accusé de réception': 'cat-accuse', Autre: 'cat-autre' };
const etiquette = (c) => `<span class="cat ${CLASSE_CAT[c] || 'cat-autre'}">${esc(c)}</span>`;

// ---------- Onglets ----------
// Demande une valeur à l'utilisateur dans la fenêtre du logiciel (null si annulé)
async function demanderTexte({ titre, texte = '', champ = '', type = 'text' }) {
  const ok = await confirmer({ titre, texte, html: `<label class="champ-f"><span>${esc(champ)}</span><input type="${type}" id="demande-valeur" autocomplete="new-password"></label>`, ok: 'Valider' });
  return ok ? $('#demande-valeur')?.value ?? '' : null;
}

let utilisateurCourant = null;
let applicationDemarree = false;
function afficherConnexion(premier) {
  utilisateurCourant = null;
  $('#application').hidden = true;
  $('#ecran-accueil').hidden = true;
  $('#ecran-connexion').hidden = false;
  $('#form-connexion').dataset.premier = premier ? '1' : '';
  $('#cx-confirmation').hidden = !premier;
  $('#cx-mdp2').required = !!premier;
  $('#cx-mdp').autocomplete = premier ? 'new-password' : 'current-password';
  $('#connexion-texte').textContent = premier
    ? 'Bienvenue. Créez le compte administrateur : c\'est lui qui réglera le logiciel et ajoutera les autres comptes.'
    : 'Identifiez-vous pour continuer.';
  $('#cx-ok').textContent = premier ? 'Créer le compte administrateur' : 'Se connecter';
  $('#cx-titre').textContent = premier ? 'Bienvenue' : 'Connexion';
  $('#cx-aide-mdp').hidden = !premier;
  document.querySelector('.cx-pied').hidden = !!premier;
  $('#cx-erreur').hidden = true;
  $('#cx-nom').focus();
}
$('#form-connexion').addEventListener('submit', async (e) => {
  e.preventDefault();
  const premier = !!e.currentTarget.dataset.premier;
  const err = $('#cx-erreur');
  err.hidden = true;
  if (premier && $('#cx-mdp').value !== $('#cx-mdp2').value) { err.textContent = 'Les deux mots de passe ne sont pas identiques.'; err.hidden = false; return; }
  $('#cx-ok').disabled = true;
  try {
    await api(premier ? 'POST' : 'POST', premier ? '/api/auth/premier-admin' : '/api/auth/connexion', { nom: $('#cx-nom').value, motDePasse: $('#cx-mdp').value });
    $('#cx-mdp').value = ''; $('#cx-mdp2').value = '';
    await demarrerApplication();
  } catch (x) { err.textContent = x.message; err.hidden = false; }
  $('#cx-ok').disabled = false;
});
// ----- Œil « voir le mot de passe » sur tous les champs de mot de passe (y compris ceux créés plus tard) -----
const SVG_OEIL = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
const SVG_OEIL_BARRE = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.6 10.6 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.2M6.6 6.6C3.9 8.4 2 12 2 12s3.6 7 10 7c1.7 0 3.2-.4 4.5-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';
function equiperMotsDePasse(racine = document) {
  racine.querySelectorAll('input[type="password"]:not([data-oeil])').forEach((champ) => {
    champ.dataset.oeil = '1';
    const boite = document.createElement('span');
    boite.className = 'mdp-champ';
    champ.parentNode.insertBefore(boite, champ);
    boite.appendChild(champ);
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'oeil';
    b.tabIndex = 0;
    b.setAttribute('aria-label', 'Afficher le mot de passe');
    b.setAttribute('aria-pressed', 'false');
    b.innerHTML = SVG_OEIL;
    b.addEventListener('mousedown', (e) => e.preventDefault()); // le champ garde le focus
    b.addEventListener('click', () => {
      const voir = champ.type === 'password';
      champ.type = voir ? 'text' : 'password';
      b.innerHTML = voir ? SVG_OEIL_BARRE : SVG_OEIL;
      b.setAttribute('aria-label', voir ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
      b.setAttribute('aria-pressed', String(voir));
    });
    boite.appendChild(b);
  });
}
equiperMotsDePasse();
new MutationObserver(() => equiperMotsDePasse()).observe(document.body, { childList: true, subtree: true });
$('#btn-deconnexion').addEventListener('click', async () => {
  try { await fetch('/api/auth/deconnexion', { method: 'POST' }); } catch { /* ignoré */ }
  location.reload();
});
async function demarrerApplication() {
  $('#chargement-initial').hidden = false; // reste affiché (ou réapparaît après une connexion) jusqu'à ce que la page soit prête avec ses données
  let etat = null;
  try { etat = await (await fetch('/api/auth/etat')).json(); } catch { /* serveur arrêté */ }
  if (!etat) { $('#chargement-initial').hidden = true; afficherConnexion(false); $('#cx-erreur').textContent = 'Le serveur ne répond pas.'; $('#cx-erreur').hidden = false; return; }
  if (!etat.connecte) { $('#chargement-initial').hidden = true; afficherConnexion(etat.premierLancement); return; }
  utilisateurCourant = etat.utilisateur;
  const admin = utilisateurCourant.role === 'admin';
  $('[data-vue="reglages"]').hidden = !admin;
  // Après la connexion : l'accueil (choix de l'espace), pas directement le système.
  $('#ac-nom').textContent = `${utilisateurCourant.nom} · ${utilisateurCourant.roleLibelle}`;
  $('#ecran-connexion').hidden = true;
  afficherAccueil();
  $('#chargement-initial').hidden = true;
}

// ----- Accueil : un espace par activité -----
function afficherAccueil() {
  $('#application').hidden = true;
  $('#ac-bientot').hidden = true;
  $('#ac-menu').hidden = false;
  $('#ecran-accueil').hidden = false;
}
async function ouvrirFormationPflege() {
  const admin = utilisateurCourant?.role === 'admin';
  let vue = localStorage.getItem('vue') || 'tableau';
  const sous = localStorage.getItem('sous') || undefined;
  if ((vue === 'reglages' && !admin) || vue === 'envoi') vue = 'tableau';
  $('#chargement-initial').hidden = false;
  try { await afficher(vue, sous); } catch { /* une erreur de chargement est déjà signalée par la page elle-même */ }
  $('#ecran-accueil').hidden = true;
  $('#application').hidden = false;
  $('#chargement-initial').hidden = true;
  rafraichirNotif();
}
$('#ecran-accueil').addEventListener('click', (e) => {
  const t = e.target.closest('[data-espace]');
  if (!t) return;
  if (t.dataset.espace === 'formation-pflege') { ouvrirFormationPflege(); return; }
  $('#ac-bientot-titre').textContent = t.querySelector('b').textContent;
  $('#ac-menu').hidden = true;
  $('#ac-bientot').hidden = false;
});
$('#ac-retour').addEventListener('click', afficherAccueil);
$('#btn-accueil').addEventListener('click', afficherAccueil);

const vues = {};
// Candidats et Cliniques sont découpés en sous-pages, chacune avec sa ligne dans le menu de gauche.
const SOUS_DEFAUT = { candidats: 'presenter', cliniques: 'liste' };
// Déroule le groupe du menu demandé (Candidats ou Cliniques) et replie l'autre.
function deroulerGroupe(nom) {
  $$('#onglets [data-groupe]').forEach((g) => {
    const ouvert = g.dataset.groupe === nom;
    g.setAttribute('aria-expanded', String(ouvert));
    $(`#sous-${g.dataset.groupe}`).hidden = !ouvert;
  });
}
function marquerMenu(nom, sous) {
  deroulerGroupe(''); // par défaut, Candidats et Cliniques restent repliés ; le groupe de la page ouverte est surligné
  $$('#onglets [data-groupe]').forEach((g) => g.classList.toggle('parent-actif', g.dataset.groupe === nom));
  $$('#onglets button').forEach((b) => b.classList.toggle('actif', b.dataset.vue === nom && (!b.dataset.sous || b.dataset.sous === sous)));
  localStorage.setItem('vue', nom);
  if (sous) localStorage.setItem('sous', sous); else localStorage.removeItem('sous');
}
async function afficher(nom, sous) {
  if (typeof piloteTimer !== 'undefined') clearInterval(piloteTimer); // le suivi du pilote ne tourne que sur le tableau de bord
  if (SOUS_DEFAUT[nom]) { if (!$(`#onglets [data-vue="${nom}"][data-sous="${sous}"]`)) sous = SOUS_DEFAUT[nom]; } else sous = undefined;
  marquerMenu(nom, sous);
  $$('.vue').forEach((v) => (v.hidden = v.id !== `vue-${nom}`));
  // La page change d'onglet immédiatement, mais son contenu met un instant à arriver du serveur :
  // on couvre la zone de contenu d'un petit écran de chargement le temps que les données arrivent,
  // plutôt que de laisser voir une page vide.
  const chargement = $('#chargement-vue');
  chargement.hidden = false;
  try {
    await vues[nom]?.(sous);
  } finally {
    chargement.hidden = true;
  }
}
$('#onglets').addEventListener('click', (e) => {
  const b = e.target.closest('button');
  if (!b) return;
  if (b.dataset.groupe) { deroulerGroupe(b.getAttribute('aria-expanded') === 'true' ? '' : b.dataset.groupe); return; }
  if (b.dataset.vue) afficher(b.dataset.vue, b.dataset.sous);
});

function majBadge() { /* plus de mode essai : l'envoi est toujours réel */ }

// =====================================================================
// Écran 1 : Candidats
// =====================================================================
let candidats = [];
let fileRedaction = []; // ids des candidats dont la lettre attend d'être rédigée en arrière-plan (le 1er : en cours)
let choisi = null;
// État de la rédaction par l'IA (mis à jour par majBarreIA) : barre de progression dans la liste et la fiche.
let iaActif = false, iaCandidat = '', iaPourcent = 0, iaSignature = '';
let ongletCand = 'presenter'; // ajouter | presenter | archives | detail
let ongletListe = 'presenter'; // dernière liste consultée : c'est là que « Retour à la liste » ramène

// Affiche l'une des sous-pages de Candidats (ou la page détail d'un candidat)
const TITRES_CAND = { ajouter: 'Ajouter un candidat', presenter: 'Présenter les candidats', archives: 'Candidats archivés' };
function afficherOngletCand(nom) {
  ongletCand = nom;
  if (nom !== 'detail') ongletListe = nom;
  $$('#vue-candidats .panneau-cand').forEach((p) => { p.hidden = p.id !== `cand-${nom}`; });
  $('#cand-titre').textContent = TITRES_CAND[ongletListe];
  if (!$('#vue-candidats').hidden) marquerMenu('candidats', ongletListe);
  if (nom === 'ajouter') formulaireNouveau();
}
$('#btn-retour').addEventListener('click', () => { afficherOngletCand(ongletListe); chargerCandidats(); });

function ouvrirDetail(id) {
  choisi = id;
  afficherOngletCand('detail');
  ouvrirCandidat(id);
}

async function chargerCandidats(opts = {}) {
  try {
    const d = await api('GET', '/api/candidats');
    candidats = d.candidats;
    fileRedaction = d.fileRedaction || [];
    const n = (s) => candidats.filter((c) => c.situation === s).length;
    $('#cand-resume').textContent = candidats.length
      ? `${candidats.length} candidat${candidats.length > 1 ? 's' : ''} : ${n('actif')} actif${n('actif') > 1 ? 's' : ''}, ${n('presente')} candidaté${n('presente') > 1 ? 's' : ''}, ${n('gele')} gelé${n('gele') > 1 ? 's' : ''}, ${n('archive')} archivé${n('archive') > 1 ? 's' : ''}`
      : 'Aucun candidat pour le moment';
    dessinerPresenter();
    dessinerArchives();
    if (ongletCand === 'detail' && opts.detail !== false) {
      if (choisi && candidats.some((c) => c.id === choisi)) await ouvrirCandidat(choisi);
      else afficherOngletCand(ongletListe);
    }
  } catch (e) { echec(e); }
}

const classeEtat = (c) => ({ 'Document manquant': 'manque', 'Lettre à générer': 'agenerer', 'Lettre générée': 'generee', 'Lettre validée': 'validee' })[c.etat];
const pastilleStatut = (c) => `<span class="pastille statut-${c.situation}">${esc(c.situationLibelle)}</span>`;
const dateFr = (iso) => (iso ? new Date(iso).toLocaleDateString('fr-FR') : '–');

// Pourquoi un candidat ne peut pas être lancé dans une phase ('' = il peut).
// Il faut : tous les documents (BACC, traduction du BACC, certificat de langue, CV, passeport) et une lettre template VALIDÉE.
const DOCS_COMPLETS = [['bac', 'BACC'], ['traduction', 'traduction du BACC'], ['langue', 'certificat de langue'], ['cv', 'CV'], ['passeport', 'passeport']];
const docsManquants = (c) => DOCS_COMPLETS.filter(([t]) => !c.documents?.[t]?.present).map(([, l]) => l);
// Page détail : « Dossier complet » (les 5 documents sont là) ou « Dossier incomplet » (avec ce qui manque).
const badgeDossier = (c) => (docsManquants(c).length
  ? `<span class="statut-dossier incomplet" title="${esc(`Manque : ${docsManquants(c).join(', ')}`)}">Dossier incomplet</span>`
  : '<span class="statut-dossier complet" title="BACC, traduction du BACC, certificat de langue, CV et passeport sont présents">Dossier complet</span>');
// Mot de passe enregistré mais refusé par le contrôle (pas les 16 lettres d'un mot de passe d'application).
function mdpMauvaisFormat(c) { return !!(c.acces?.email && c.acces?.motDePasse && c.acces?.motDePasseValide === false); }

function motifNonPresentable(c) {
  if (c.situation === 'gele') return 'Gelé : dégelez-le d\'abord';
  if (c.situation === 'archive') return 'Archivé';
  const manque = docsManquants(c);
  if (manque.length) return `Documents incomplets : manque ${manque.join(', ')}`;
  if (!c.statut) return 'Lettre template à générer, puis à valider';
  if (c.aRegenerer) return 'Informations modifiées : régénérez la lettre template, puis validez-la';
  if (c.statut !== 'validee') return 'Lettre template à valider (page détail, onglet Candidature)';
  if (!c.accesPret) return mdpMauvaisFormat(c)
    ? 'Mot de passe d\'application au mauvais format : il faut les 16 lettres données par Google (fiche, onglet Messagerie)'
    : 'Messagerie non configurée : ajoutez son adresse et son mot de passe d\'application dans sa fiche';
  return '';
}

// ----- Onglet « Présenter les candidats » -----
function dessinerPresenter() {
  const zone = $('#zone-presenter');
  const liste = candidats.filter((c) => c.situation !== 'archive');
  if (!liste.length) {
    zone.innerHTML = '<div class="vide-grand"><h2>Aucun candidat</h2><p>Ajoutez un premier candidat avec « Ajouter un candidat ».</p></div>';
    return;
  }
  zone.innerHTML = `
    <p class="aide">Cliquez sur un nom pour ouvrir la page détail du candidat. Pour lancer une candidature : « Phase de candidature », puis « Nouvelle phase de candidature ».</p>
    <div class="tableau-scroll"><table class="table-candidats">
      <thead><tr><th>Candidat</th><th>Statut</th><th>Lettre</th><th class="num">Candidatures envoyées</th><th class="num">Réponses</th><th class="num">Cliniques</th><th>Dernier envoi</th></tr></thead>
      <tbody>${liste.map((c) => `<tr class="${c.situation === 'gele' ? 'inactive' : ''}">
          <td><button type="button" class="lien-nom" data-voir="${esc(c.id)}">${esc(c.nom)}</button></td>
          <td>${pastilleStatut(c)}${c.motifStatut ? `<small class="motif-statut">Motif : ${esc(c.motifStatut)}</small>` : ''}</td>
          <td><span class="etat ${classeEtat(c)}">${esc(c.etat)}</span></td>
          <td class="num">${c.candidatures}</td>
          <td class="num">${c.reponses ? `<b>${c.reponses}</b>` : '0'}</td>
          <td class="num">${c.cliniquesContactees} contactée${c.cliniquesContactees > 1 ? 's' : ''}<small class="aide"> · ${c.cliniquesRestantes} à contacter</small></td>
          <td>${dateFr(c.dernierEnvoi)}</td>
        </tr>`).join('')}</tbody>
    </table></div>`;
}
$('#zone-presenter').addEventListener('click', (e) => {
  const voir = e.target.closest('[data-voir]');
  if (voir) ouvrirDetail(voir.dataset.voir);
});

// ----- Sous-page « Candidats archivés » : motif, date, et bouton Restaurer -----
function dessinerArchives() {
  const zone = $('#zone-archives');
  const liste = candidats.filter((c) => c.situation === 'archive');
  if (!liste.length) {
    zone.innerHTML = '<div class="vide-grand"><h2>Aucun candidat archivé</h2><p>Les candidats archivés apparaissent ici, avec le motif de leur archivage.</p></div>';
    return;
  }
  zone.innerHTML = `
    <p class="aide">${liste.length} candidat${liste.length > 1 ? 's' : ''} archivé${liste.length > 1 ? 's' : ''}. « Restaurer » le rend de nouveau actif : il réapparaît dans « Présenter les candidats ».</p>
    <div class="tableau-scroll"><table class="table-candidats">
      <thead><tr><th>Candidat</th><th>Motif de l'archivage</th><th>Archivé le</th><th></th></tr></thead>
      <tbody>${liste.map((c) => `<tr>
          <td><button type="button" class="lien-nom" data-voir="${esc(c.id)}">${esc(c.nom)}</button></td>
          <td>${esc(c.motifStatut || '–')}</td>
          <td>${dateFr(c.dateStatut)}</td>
          <td class="actions-ligne"><button type="button" class="secondaire" data-act="restaurer" data-id="${esc(c.id)}">Restaurer</button></td>
        </tr>`).join('')}</tbody>
    </table></div>`;
}
$('#zone-archives').addEventListener('click', (e) => {
  const voir = e.target.closest('[data-voir]');
  const act = e.target.closest('[data-act]');
  if (voir) ouvrirDetail(voir.dataset.voir);
  else if (act) actionCandidat(act.dataset.act, act.dataset.id);
});

// Fenêtre qui demande le motif du gel ou de l'archivage (obligatoire). Retourne le motif, ou null si annulé.
async function demanderMotif(c, act) {
  const gel = act === 'geler';
  const ok = await confirmer({
    titre: gel ? `Geler « ${c.nom} » ?` : `Archiver « ${c.nom} » ?`,
    texte: gel
      ? 'Il ne sera plus inclus dans les phases de candidature, jusqu\'à ce que vous le dégeliez.'
      : 'Il quitte la liste des candidats et ne sera plus inclus dans les phases de candidature. Vous le retrouverez dans « Candidats archivés ».',
    html: `<label class="champ-motif">${gel ? 'Motif du gel' : 'Motif de l\'archivage'}<textarea id="motif-statut" rows="3" maxlength="500" placeholder="${gel ? 'Ex. : attend son nouveau certificat de langue' : 'Ex. : a trouvé une place de formation'}"></textarea></label>`,
    ok: gel ? 'Geler' : 'Archiver',
    valider: () => ($('#motif-statut').value.trim() ? '' : (gel ? 'Indiquez le motif du gel.' : 'Indiquez le motif de l\'archivage.')),
  });
  return ok ? $('#motif-statut').value.trim() : null;
}

// Actions sur un candidat : modifier, geler, archiver, restaurer, supprimer, présenter
async function actionCandidat(act, id) {
  const c = candidats.find((x) => x.id === id);
  if (!c) return;
  try {
    if (act === 'modifier') { choisi = id; afficherOngletCand('detail'); await formulaireModifier(id); return; }
    if (act === 'presenter') { await ouvrirPresenter([id]); return; }
    if (act === 'generer') {
      if (c.statut && !(await confirmer({ titre: `Régénérer la lettre template de « ${c.nom} » ?`, texte: c.statut === 'validee' ? 'Sa lettre actuelle, déjà validée, sera remplacée par une nouvelle version que vous devrez relire et valider à nouveau.' : 'Sa lettre actuelle sera remplacée par une nouvelle version.', ok: 'Régénérer', danger: c.statut === 'validee' }))) return;
      const r = await api('POST', `/api/candidats/${encodeURIComponent(id)}/rediger-fond`);
      message(r.file.length > 1
        ? `La lettre template de « ${c.nom} » est en file d'attente (${r.file.indexOf(id) + 1}e). Les lettres sont rédigées une par une en arrière-plan : vous pouvez continuer à travailler.`
        : `L'IA rédige la lettre template de « ${c.nom} » en arrière-plan (environ 15 minutes). Vous pouvez continuer à travailler.`);
      await chargerCandidats();
      return;
    }
    if (act === 'arreter-generer') { await arreterRedaction(); return; }
    if (act === 'annuler-generer') { if (!(await confirmer({ titre: `Retirer « ${c.nom} » de la file d'attente ?`, texte: 'Sa lettre template ne sera pas rédigée.', ok: 'Retirer' }))) return; await api('DELETE', `/api/candidats/${encodeURIComponent(id)}/rediger-fond`); message(`« ${c.nom} » est retiré de la file d'attente.`); await chargerCandidats(); return; }
    if (['geler', 'degeler', 'archiver', 'restaurer'].includes(act)) {
      let motif = '';
      if (act === 'geler' || act === 'archiver') { motif = await demanderMotif(c, act); if (motif === null) return; }
      await api('POST', `/api/candidats/${encodeURIComponent(id)}/statut`, { statut: act === 'geler' ? 'gele' : act === 'archiver' ? 'archive' : 'actif', motif });
      message({ geler: `« ${c.nom} » est gelé : il ne sera plus inclus dans les phases de candidature.`, degeler: `« ${c.nom} » est dégelé.`, archiver: `« ${c.nom} » est archivé.`, restaurer: `« ${c.nom} » est restauré.` }[act]);
      if (ongletCand === 'detail' && (act === 'archiver')) afficherOngletCand(ongletListe);
      await chargerCandidats();
      return;
    }
    if (act === 'supprimer') {
      if (!(await confirmer({ titre: `Supprimer « ${c.nom} » ?`, texte: 'Son dossier et sa lettre sont retirés de l\'application (mis dans la corbeille du logiciel) : il ne sera plus jamais envoyé. L\'historique des envois déjà faits est conservé.', ok: 'Supprimer', danger: true }))) return;
      await api('DELETE', `/api/candidats/${encodeURIComponent(id)}`);
      message(`« ${c.nom} » a été supprimé.`);
      if (choisi === id) { choisi = null; if (ongletCand === 'detail') afficherOngletCand(ongletListe); }
      await chargerCandidats();
    }
  } catch (e) { echec(e); }
}


// ----- Modifier un candidat (nom, prénom et toutes ses informations) -----
async function formulaireModifier(id) {
  const d = await api('GET', `/api/candidats/${encodeURIComponent(id)}`);
  const f = d.fiche || {};
  const c = d.candidat;
  const v = (k) => esc(f[k] || '');
  const sexe = f.feminin ? 'Féminin' : f.masculin ? 'Masculin' : '';
  const champ = (k, lib, type = 'text', extra = '') => `<label class="champ-f"><span>${lib}</span><input type="${type}" id="m-${k}" name="m-${k}" autocomplete="off" value="${v(k)}" ${extra}></label>`;
  const telBrut = (f.telephone || '').trim();
  const paysTel = PAYS.find((x) => telBrut.startsWith(x.indicatif));
  const telIndicatif = paysTel ? paysTel.indicatif : '';
  const telNumero = paysTel ? telBrut.slice(paysTel.indicatif.length).trim() : telBrut;
  $('#detail-candidat').innerHTML = `
    <form class="formulaire-candidat" id="form-modifier" autocomplete="off">
      <div class="form-entete">
        <h2>Modifier ${esc(c.nom)}</h2>
        <p>Les fichiers du candidat ne sont pas modifiés : vos corrections sont enregistrées à part et passent en priorité. Si une lettre existe déjà, il faudra la régénérer puis la valider à nouveau.</p>
      </div>
      <section class="bloc">
        <header><span class="etape">1</span><div><h3>Identité</h3><p>Ces informations apparaissent dans l'en-tête de la lettre.</p></div></header>
        <div class="grille-champs">
          <label class="champ-f"><span class="requis">Nom</span><input type="text" id="m-nom" name="m-nom" autocomplete="off" required value="${v('nom')}"></label>
          <label class="champ-f"><span class="requis">Prénom</span><input type="text" id="m-prenom" name="m-prenom" autocomplete="off" required value="${v('prenom')}"></label>
          <label class="champ-f"><span>Sexe <small>(accord « candidat / candidate »)</small></span><select id="m-sexe"><option value="" ${sexe === '' ? 'selected' : ''}>Non précisé</option><option ${sexe === 'Féminin' ? 'selected' : ''}>Féminin</option><option ${sexe === 'Masculin' ? 'selected' : ''}>Masculin</option></select></label>
          <label class="champ-f"><span>Date de naissance</span><input type="date" id="m-naissance" value="${esc(versDateIso(f.naissance || ''))}"></label>
          <label class="champ-f"><span>Nationalité</span><select id="m-nationalite">${optionsSelect(PAYS, 'nationalite', f.nationalite || '')}</select><input type="text" id="m-nationalite-autre" placeholder="Préciser la nationalité" value="${v('nationalite')}" ${!f.nationalite || PAYS.some((x) => x.nationalite === f.nationalite) ? 'hidden' : ''}></label>
          <label class="champ-f"><span>Niveau de langue</span><select id="m-niveauLangue"><option value="">Non précisé</option>${['B1', 'B2'].map((n) => `<option ${f.niveauLangue === n ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
          <label class="champ-f"><span>Téléphone <small>(facultatif)</small></span><span class="champ-tel"><select id="m-telephone-indicatif">${optionsSelect(PAYS, 'indicatif', telIndicatif, (x) => `${x.indicatif} ${x.pays}`)}</select><input type="tel" id="m-telephone" value="${esc(telNumero)}"></span></label>
          ${champ('email', 'E-mail', 'email')}
          <label class="champ-f"><span>Pays <small>(ajouté à l'adresse)</small></span><select id="m-pays">${optionsSelect(PAYS, 'pays', '')}</select><input type="text" id="m-pays-autre" placeholder="Préciser le pays" hidden></label>
          <label class="champ-f pleine"><span>Adresse</span><input type="text" id="m-adresse" name="m-adresse" autocomplete="off" value="${v('adresse')}"></label>
        </div>
      </section>
      <section class="bloc">
        <header><span class="etape">2</span><div><h3>Parcours et motivation</h3><p>Ce que l'IA utilise pour rédiger la lettre.</p></div></header>
        <div class="grille-champs">
          <label class="champ-f pleine"><span>Motivation <small>(3 lignes maximum)</small></span><textarea id="m-motivation" rows="3" maxlength="400" data-lignes="3" autocomplete="off">${v('motivation')}</textarea></label>
          <label class="champ-f pleine"><span>Expérience en matière de soins <small>(stages, aide à un proche…)</small></span><textarea id="m-experiences" rows="3" autocomplete="off">${v('experiences')}</textarea></label>
          <label class="champ-f pleine"><span>Assistance technique pour la procédure d'immigration</span><textarea id="m-immigration" rows="2" autocomplete="off">${v('immigration')}</textarea></label>
          <label class="champ-f"><span>Disponibilité d'une place dans une école de formation</span><textarea id="m-placeEcole" rows="2" autocomplete="off">${v('placeEcole')}</textarea></label>
          <label class="champ-f"><span>Disponibilité d'une place dans une clinique</span><textarea id="m-placeClinique" rows="2" autocomplete="off">${v('placeClinique')}</textarea></label>
        </div>
      </section>
      <div class="barre-actions">
        <button type="button" id="m-annuler">Annuler</button>
        <button type="submit" class="principal" id="m-enregistrer">Enregistrer les modifications</button>
      </div>
    </form>`;
  $('#m-annuler').addEventListener('click', () => ouvrirCandidat(id));
  ['nationalite', 'pays'].forEach((cle) => $(`#m-${cle}`).addEventListener('change', (e) => {
    $(`#m-${cle}-autre`).hidden = e.target.value !== '__autre__';
    if (e.target.value === '__autre__') $(`#m-${cle}-autre`).focus();
  }));
  $('#form-modifier').addEventListener('submit', async (e) => {
    e.preventDefault();
    const corps = {};
    for (const k of ['nom', 'prenom', 'sexe', 'niveauLangue', 'email', 'motivation', 'experiences', 'immigration', 'placeEcole', 'placeClinique']) corps[k] = $(`#m-${k}`).value;
    corps.naissance = depuisDateIso($('#m-naissance').value);
    const nVal = $('#m-nationalite').value;
    corps.nationalite = nVal === '__autre__' ? $('#m-nationalite-autre').value.trim() : nVal;
    corps.telephone = $('#m-telephone').value.trim() ? `${$('#m-telephone-indicatif').value} ${$('#m-telephone').value.trim()}`.trim() : '';
    const pVal = $('#m-pays').value;
    const paysChoisi = pVal === '__autre__' ? $('#m-pays-autre').value.trim() : pVal;
    corps.adresse = [$('#m-adresse').value.trim(), paysChoisi].filter(Boolean).join(', ');
    const bouton = $('#m-enregistrer');
    bouton.disabled = true;
    try {
      const r = await api('PUT', `/api/candidats/${encodeURIComponent(id)}/infos`, corps);
      message(r.lettreAReviser ? 'Informations enregistrées. Régénérez la lettre pour en tenir compte.' : 'Informations enregistrées.');
      await chargerCandidats();
    } catch (err) { echec(err); bouton.disabled = false; }
  });
  $('#m-nom').focus();
}

// ----- Lancer une phase de candidature : on choisit les candidats ET les cliniques, l'agent rédige puis envoie -----
// Un candidat peut candidater plusieurs fois : une clinique qui l'a déjà reçu n'est jamais recontactée pour lui.
async function ouvrirPresenter(ids = null) {
  let liste;
  try {
    const [dc, dk] = await Promise.all([api('GET', '/api/candidats'), api('GET', '/api/cliniques')]);
    candidats = dc.candidats;
    liste = dk.cliniques.filter((k) => k.valide && k.actif);
  } catch (e) { echec(e); return; }
  if (!liste.length) { message('Aucune clinique active : ajoutez-en dans la page Cliniques.', 'erreur'); return; }
  // Sans candidat imposé : on les choisit dans la fenêtre (ceux qui ne peuvent pas partir sont grisés, avec la raison).
  const choix = !ids;
  const proposes = choix ? candidats.filter((c) => c.situation !== 'archive') : ids.map((id) => candidats.find((c) => c.id === id)).filter(Boolean);
  if (choix && !proposes.some((c) => !motifNonPresentable(c))) { message('Aucun candidat prêt : il faut une lettre template générée, tous les documents et la messagerie configurée (voir la page détail de chaque candidat).', 'erreur'); return; }
  const detailCand = (c) => `${c.cliniquesContactees
    ? `a déjà candidaté sur ${c.cliniquesContactees} clinique${c.cliniquesContactees > 1 ? 's' : ''}`
    : 'n\'a encore candidaté nulle part'} · ${c.statut === 'validee' ? 'lettre template validée' : 'lettre template générée, à valider'}`;
  const cliniquesHtml = `
    <h3 class="sous-titre-modale">Cliniques où candidater</h3>
    <p class="compteur-cliniques" id="cl-compteur"></p>
    <p class="aide">Cochez les cliniques de votre choix : l'agent ne candidate que là.</p>
    <label class="case"><input type="checkbox" id="cl-renvoyer" checked> Candidater aussi aux cliniques que ces candidats ont déjà contactées</label>
    <label class="case"><input type="checkbox" id="cl-demarrer" checked> Commencer les envois tout de suite (sinon la phase est seulement préparée)</label>
    <div class="actions-mini"><button type="button" class="mini" id="cl-tout">Tout cocher</button><button type="button" class="mini" id="cl-aucun">Tout décocher</button><input type="text" id="cl-rech" placeholder="Rechercher par nom, ville ou e-mail…" autocomplete="off"></div>
    <div class="liste-choix cl-liste">${liste.map((k, i) => `<label class="ligne-choix"><input type="checkbox" class="cl-cb" data-id="${esc(k.id)}"><span class="num-clinique">${i + 1}.</span><span><b>${esc(k.nom)}</b><small>${esc([k.ville, k.email].filter(Boolean).join(' · '))}</small></span></label>`).join('')}</div>`;
  // Deux formulaires l'un après l'autre : 1. les candidats, 2. les cliniques (« Retour » ramène au 1er).
  let choisisIds = ids ? [...ids] : [];
  for (;;) {
    if (choix) {
      const deja = new Set(choisisIds);
      const n0 = choisisIds.length;
      const ok1 = await confirmer({
        titre: 'Nouvelle phase de candidature : 1. Candidats',
        texte: 'Cochez les candidats à inclure dans cette phase. Vous choisirez les cliniques à l\'étape suivante.',
        html: `<h3 class="sous-titre-modale">Candidats <small id="ca-compteur">${n0 ? `${n0} coché${n0 > 1 ? 's' : ''}` : ''}</small></h3>
          <div class="liste-choix ca-liste">${proposes.map((c) => { const motif = motifNonPresentable(c); return `<label class="ligne-choix${motif ? ' grise' : ''}"><input type="checkbox" class="ca-cb" data-id="${esc(c.id)}" ${motif ? 'disabled' : (deja.has(c.id) ? 'checked' : '')}><span><b>${esc(c.nom)}</b><small>${esc(motif || detailCand(c))}</small></span></label>`; }).join('')}</div>`,
        ok: 'Suivant : les cliniques →', large: true,
        valider: () => ($$('#modale-contenu .ca-cb:checked').length ? '' : 'Cochez au moins un candidat.'),
      });
      if (!ok1) return;
      choisisIds = $$('#modale-contenu .ca-cb:checked').map((c) => c.dataset.id);
    }
    const choisis = choisisIds.map((id) => candidats.find((c) => c.id === id)).filter(Boolean);
    const resume = `<h3 class="sous-titre-modale">Candidat${choisis.length > 1 ? 's' : ''} <small>${choisis.length}</small></h3>
      <div class="liste-choix">${choisis.map((c) => `<div class="ligne-choix"><span><b>${esc(c.nom)}</b><small>${detailCand(c)}</small></span></div>`).join('')}</div>`;
    const ok2 = await confirmer({
      titre: choix ? 'Nouvelle phase de candidature : 2. Cliniques' : `Lancer la phase pour ${choisis[0]?.nom}`,
      texte: 'Dès que vous cliquez sur « Créer la phase », les envois commencent : l\'agent reprend la lettre template validée de chaque candidat, avec le nom de chaque clinique. Aucune nouvelle validation n\'est demandée.',
      html: resume + cliniquesHtml,
      ok: 'Créer la phase', annuler: choix ? '← Retour aux candidats' : 'Annuler', large: true,
      valider: () => ($$('#modale-contenu .cl-cb:checked').length ? '' : 'Cochez au moins une clinique : c\'est vous qui choisissez où l\'agent candidate.'),
    });
    if (ok2) break;
    if (!choix) return;
  }
  ids = choisisIds;
  const cochees = $$('#modale-contenu .cl-cb:checked').map((c) => c.dataset.id);
  const renvoyer = !!$('#cl-renvoyer')?.checked;
  const demarrer = $('#cl-demarrer') ? $('#cl-demarrer').checked : true;
  try {
    const r = await api('POST', '/api/phases', { candidats: ids, cliniques: cochees, renvoyer, demarrer });
    message(`Phase ${demarrer ? 'créée, envois en cours' : 'préparée'} : ${r.phase.candidats.length} candidat${r.phase.candidats.length > 1 ? 's' : ''}, ${cochees.length} clinique${cochees.length > 1 ? 's' : ''} choisie${cochees.length > 1 ? 's' : ''}${r.ignores.length ? ` (${r.ignores.length} candidat${r.ignores.length > 1 ? 's' : ''} ignoré${r.ignores.length > 1 ? 's' : ''} : ${r.ignores.map((i) => `${i.nom}, ${i.raison}`).join(' ; ')})` : ''}.`);
    phaseOuverte = null;
    afficher('tableau');
  } catch (e) { echec(e); }
}
// Outils de la fenêtre de lancement : tout cocher, tout décocher (parmi les cliniques affichées), rechercher, compteur
function majCompteurCliniques() {
  const cases = $$('#modale-contenu .cl-cb');
  const n = cases.filter((c) => c.checked).length;
  const compteur = $('#cl-compteur');
  if (compteur) compteur.innerHTML = `<b>${n}</b> clinique${n > 1 ? 's' : ''} sélectionnée${n > 1 ? 's' : ''} sur ${cases.length}`;
}
$('#modale-contenu').addEventListener('click', (e) => {
  if (e.target.id !== 'cl-tout' && e.target.id !== 'cl-aucun') return;
  $$('#modale-contenu .cl-liste label:not([hidden]) .cl-cb').forEach((c) => { c.checked = e.target.id === 'cl-tout'; });
  $('#modale-erreur').hidden = true;
  majCompteurCliniques();
});
$('#modale-contenu').addEventListener('input', (e) => {
  if (e.target.id !== 'cl-rech') return;
  const q = sansAccent(e.target.value);
  $$('#modale-contenu .cl-liste label').forEach((l) => { l.hidden = !!q && !sansAccent(l.innerText).includes(q); });
});
$('#modale-contenu').addEventListener('change', (e) => {
  if (e.target.classList.contains('cl-cb')) { majCompteurCliniques(); $('#modale-erreur').hidden = true; }
  if (e.target.classList.contains('ca-cb')) {
    const n = $$('#modale-contenu .ca-cb:checked').length;
    $('#ca-compteur').textContent = n ? `${n} coché${n > 1 ? 's' : ''}` : '';
    $('#modale-erreur').hidden = true;
  }
});

let ongletDetail = 'candidature';
let dernierCandidatOuvert = null;

async function ouvrirCandidat(id) {
  const zone = $('#detail-candidat');
  if (dernierCandidatOuvert !== id) { ongletDetail = 'candidature'; dernierCandidatOuvert = id; }
  try {
    const [d, st, cl] = await Promise.all([
      api('GET', `/api/candidats/${encodeURIComponent(id)}`),
      api('GET', `/api/statistiques?candidat=${encodeURIComponent(id)}`).catch(() => null),
      api('GET', '/api/cliniques').catch(() => null),
    ]);
    dessinerDetail(d, st, cl);
  } catch (e) { zone.innerHTML = `<div class="erreur-boite">${esc(e.message)}</div>`; }
}

const DOCS = [['bac', 'Baccalauréat'], ['langue', 'Certificat de langue'], ['cv', 'CV'], ['fiche', 'Fiche du candidat'], ['traduction', 'Traduction du BACC'], ['passeport', 'Passeport']];

async function envoyerDocument(id, type, fichier) {
  const point = fichier.name.lastIndexOf('.');
  const extension = point >= 0 ? fichier.name.slice(point).toLowerCase() : '';
  let rep;
  try {
    rep = await fetch(`/api/candidats/${encodeURIComponent(id)}/documents/${type}`, { method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Extension': extension }, body: fichier });
  } catch { throw new Error('Le serveur ne répond pas.'); }
  const data = await rep.json().catch(() => null);
  if (!rep.ok) throw new Error(data?.erreur || `Erreur ${rep.status}`);
  return data;
}

// ----- Formulaire « Ajouter un candidat » -----
function formulaireNouveau() {
  const champ = (id, lib, type = 'text', extra = '') => `<label class="champ-f"><span class="requis">${lib}</span><input type="${type}" id="n-${id}" required ${extra}></label>`;
  const depot = (t, lib, requis, aide = '') => `
    <label class="zone-depot" id="zd-${t}">
      <span class="zd-texte"><span class="zd-titre">${lib} <em class="${requis ? 'obligatoire' : 'facultatif'}">${requis ? 'Obligatoire' : 'Facultatif'}</em></span>
      <span class="zd-nom" id="zn-${t}">${aide || 'Aucun fichier choisi'}</span></span>
      <span class="zd-btn">Choisir</span>
      <input type="file" id="f-${t}" accept=".pdf,.docx,.txt,.jpg,.jpeg,.png,image/jpeg,image/png">
    </label>`;
  $('#zone-ajout').innerHTML = `
    <form class="formulaire-candidat" id="form-nouveau" autocomplete="off">
      <div class="form-entete">
        <h2>Ajouter un candidat</h2>
        <p>Le dossier « NOM Prénom » est créé automatiquement. Plus la fiche est complète, meilleure est la lettre rédigée par l'IA.</p>
      </div>

      <section class="bloc">
        <header><span class="etape">1</span><div><h3>Identité</h3><p>Ces informations apparaissent dans l'en-tête de la lettre.</p></div></header>
        <div class="grille-champs">
          <label class="champ-f"><span class="requis">Nom</span><input type="text" id="n-nom" required placeholder="DUPONT"></label>
          <label class="champ-f"><span class="requis">Prénom</span><input type="text" id="n-prenom" required placeholder="Marie"></label>
          <label class="champ-f"><span class="requis">Sexe <small>(accord « candidat / candidate »)</small></span><select id="n-sexe" required><option value="">Choisir…</option><option>Féminin</option><option>Masculin</option></select></label>
          <label class="champ-f"><span class="requis">Date de naissance</span><input type="date" id="n-naissance" required></label>
          <label class="champ-f"><span class="requis">Nationalité</span><select id="n-nationalite" required>${optionsSelect(PAYS, 'nationalite', '')}</select><input type="text" id="n-nationalite-autre" placeholder="Préciser la nationalité" hidden></label>
          <label class="champ-f"><span class="requis">Niveau de langue</span><select id="n-niveauLangue" required><option value="">Choisir…</option><option>B1</option><option>B2</option></select></label>
          <label class="champ-f"><span>Téléphone <small>(facultatif)</small></span><span class="champ-tel"><select id="n-telephone-indicatif">${optionsSelect(PAYS, 'indicatif', '', (x) => `${x.indicatif} ${x.pays}`)}</select><input type="tel" id="n-telephone" placeholder="657420543"></span></label>
          ${champ('email', 'E-mail', 'email', 'placeholder="prenom.nom@exemple.com"')}
          <label class="champ-f"><span class="requis">Pays</span><select id="n-pays" required>${optionsSelect(PAYS, 'pays', '')}</select><input type="text" id="n-pays-autre" placeholder="Préciser le pays" hidden></label>
          <label class="champ-f pleine"><span class="requis">Adresse complète <small>(rue, ville, code postal)</small></span><input type="text" id="n-adresse" required placeholder="14 rue des Lilas, 69003 Lyon"></label>
        </div>
      </section>

      <section class="bloc">
        <header><span class="etape">2</span><div><h3>Fiche de motivation</h3><p>Sert à rédiger la lettre.</p></div></header>
        <div class="grille-champs">
          <label class="champ-f pleine"><span class="requis">Motivation <small>(3 lignes maximum)</small></span><textarea id="n-motivation" rows="3" maxlength="400" data-lignes="3" autocomplete="off" required></textarea></label>
          <label class="champ-f pleine"><span class="requis">Expérience en matière de soins <small>(stages, aide à un proche…)</small></span><textarea id="n-experiences" rows="3" autocomplete="off" required></textarea></label>
          <label class="champ-f pleine"><span>Assistance technique pour la procédure d'immigration <small>(facultatif)</small></span><textarea id="n-immigration" rows="2" autocomplete="off"></textarea></label>
          <label class="champ-f"><span>Disponibilité d'une place dans une école de formation <small>(facultatif)</small></span><textarea id="n-placeEcole" rows="2" autocomplete="off"></textarea></label>
          <label class="champ-f"><span>Disponibilité d'une place dans une clinique <small>(facultatif)</small></span><textarea id="n-placeClinique" rows="2" autocomplete="off"></textarea></label>
        </div>
      </section>

      <section class="bloc">
        <header><span class="etape">3</span><div><h3>Messagerie d'envoi</h3><p>Chaque candidature part de la propre adresse du candidat. Les réponses des cliniques arrivent dans sa boîte.</p></div></header>
        <div class="grille-champs">
          <label class="champ-f"><span class="requis">Adresse e-mail d'envoi <small>(Gmail)</small></span><input type="email" id="n-accesEmail" required placeholder="prenom.nom@gmail.com"></label>
          <label class="champ-f"><span class="requis">Mot de passe d'application</span><input type="password" id="n-accesMdp" required autocomplete="new-password" placeholder="16 lettres fournies par Google"></label>
        </div>
        <details class="avance">
          <summary>Comment obtenir le mot de passe d'application ?</summary>
          <ol class="pas-a-pas">
            <li>Connectez-vous au compte Google du candidat et ouvrez la rubrique <b>Sécurité</b>.</li>
            <li>Activez la <b>validation en 2 étapes</b> si ce n'est pas déjà fait.</li>
            <li>Cherchez <b>Mots de passe des applications</b> et créez-en un (nom libre).</li>
            <li>Google affiche 16 lettres : copiez-les dans le champ ci-dessus. Ce n'est pas le mot de passe habituel du candidat.</li>
            <li>Dans Gmail, vérifiez que l'accès <b>IMAP</b> est activé (Paramètres, Transfert et POP/IMAP) pour que le logiciel lise les réponses.</li>
          </ol>
        </details>
      </section>

      <section class="bloc">
        <header><span class="etape">4</span><div><h3>Documents</h3><p>PDF, Word (.docx), texte, ou photo (JPG, PNG) convertie en PDF. Le baccalauréat et le passeport sont exigés pour créer le candidat ; les autres documents peuvent être ajoutés plus tard.</p></div></header>
        ${depot('bac', 'Baccalauréat', true)}${depot('langue', 'Certificat de langue', true)}${depot('cv', 'CV', true)}
        ${depot('traduction', 'Traduction du BACC', true)}${depot('passeport', 'Passeport', true)}
        ${depot('fiche', 'Fiche du candidat (fichier)', false, 'Remplace la fiche de motivation ci-dessus')}
      </section>

      <div class="barre-actions">
        <button type="button" id="btn-annuler-nouveau">Annuler</button>
        <button type="submit" class="principal" id="btn-creer">Créer le candidat</button>
      </div>
    </form>`;
  $$('.zone-depot input[type=file]').forEach((entree) => entree.addEventListener('change', () => {
    const t = entree.id.slice(2);
    const f = entree.files[0];
    $(`#zn-${t}`).textContent = f ? f.name : 'Aucun fichier choisi';
    $(`#zd-${t}`).classList.toggle('rempli', !!f);
    $(`#zd-${t} .zd-btn`).textContent = f ? 'Changer' : 'Choisir';
  }));
  $('#btn-annuler-nouveau').addEventListener('click', () => afficherOngletCand('presenter'));
  ['nationalite', 'pays'].forEach((id) => $(`#n-${id}`).addEventListener('change', (e) => {
    $(`#n-${id}-autre`).hidden = e.target.value !== '__autre__';
    if (e.target.value === '__autre__') $(`#n-${id}-autre`).focus();
  }));
  $('#form-nouveau').addEventListener('submit', async (e) => {
    e.preventDefault();
    const v = (id) => $(`#n-${id}`).value.trim();
    const autreOu = (id) => (v(id) === '__autre__' ? v(`${id}-autre`) : v(id));
    const fichiers = ['bac', 'langue', 'cv', 'fiche', 'traduction', 'passeport'].map((t) => [t, $(`#f-${t}`).files[0]]).filter(([, f]) => f);
    const fichierFiche = fichiers.some(([t]) => t === 'fiche');
    // Baccalauréat et passeport : exigés dès la création du candidat.
    const absents = [['bac', 'le baccalauréat'], ['passeport', 'le passeport']].filter(([t]) => !$(`#f-${t}`).files[0]);
    if (absents.length) {
      message(`Ajoutez ${absents.map(([, l]) => l).join(' et ')} avant de créer le candidat.`, 'erreur');
      $(`#zd-${absents[0][0]}`).scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    const bouton = $('#btn-creer');
    bouton.disabled = true; bouton.textContent = 'Création…';
    let cree;
    try {
      const champs = ['sexe', 'niveauLangue', 'email', 'motivation', 'experiences', 'immigration', 'placeEcole', 'placeClinique'];
      const fiche = Object.fromEntries(champs.map((k) => [k, v(k)]));
      fiche.naissance = depuisDateIso(v('naissance'));
      fiche.nationalite = autreOu('nationalite');
      fiche.telephone = v('telephone') ? `${v('telephone-indicatif')} ${v('telephone')}`.trim() : '';
      fiche.adresse = [v('adresse'), autreOu('pays')].filter(Boolean).join(', ');
      cree = (await api('POST', '/api/candidats', { nom: v('nom'), prenom: v('prenom'), fiche: fichierFiche ? { niveauLangue: fiche.niveauLangue } : fiche, acces: { email: v('accesEmail'), motDePasse: $('#n-accesMdp').value } })).candidat;
    } catch (err) { echec(err); bouton.disabled = false; bouton.textContent = 'Créer le candidat'; return; }
    const echecs = [];
    for (const [type, f] of fichiers) {
      try { await envoyerDocument(cree.id, type, f); } catch (err) { echecs.push(`${f.name} : ${err.message}`); }
    }
    await chargerCandidats();
    ouvrirDetail(cree.id); // on arrive sur la page détail du nouveau candidat
    if (echecs.length) message(`Candidat créé, mais certains documents n'ont pas été enregistrés : ${echecs.join(' ; ')}`, 'erreur');
    else message(`Candidat « ${cree.nom} » ajouté.`);
  });
  $('#n-email').addEventListener('change', () => { if (!$('#n-accesEmail').value) $('#n-accesEmail').value = $('#n-email').value; });
  $('#n-nom').focus();
}

// Pays usuels pour cette activité (candidats + indicatif téléphonique + nationalité) : complète
// la liste si besoin, "Autre" permet toujours de saisir une valeur libre non prévue ici.
const PAYS = [
  { pays: 'Cameroun', nationalite: 'camerounaise', indicatif: '+237' },
  { pays: 'Côte d\'Ivoire', nationalite: 'ivoirienne', indicatif: '+225' },
  { pays: 'Sénégal', nationalite: 'sénégalaise', indicatif: '+221' },
  { pays: 'Mali', nationalite: 'malienne', indicatif: '+223' },
  { pays: 'Togo', nationalite: 'togolaise', indicatif: '+228' },
  { pays: 'Bénin', nationalite: 'béninoise', indicatif: '+229' },
  { pays: 'Burkina Faso', nationalite: 'burkinabée', indicatif: '+226' },
  { pays: 'Niger', nationalite: 'nigérienne', indicatif: '+227' },
  { pays: 'Guinée', nationalite: 'guinéenne', indicatif: '+224' },
  { pays: 'Nigeria', nationalite: 'nigériane', indicatif: '+234' },
  { pays: 'Ghana', nationalite: 'ghanéenne', indicatif: '+233' },
  { pays: 'Gabon', nationalite: 'gabonaise', indicatif: '+241' },
  { pays: 'Congo', nationalite: 'congolaise', indicatif: '+242' },
  { pays: 'République démocratique du Congo', nationalite: 'congolaise (RDC)', indicatif: '+243' },
  { pays: 'Tchad', nationalite: 'tchadienne', indicatif: '+235' },
  { pays: 'Maroc', nationalite: 'marocaine', indicatif: '+212' },
  { pays: 'Algérie', nationalite: 'algérienne', indicatif: '+213' },
  { pays: 'Tunisie', nationalite: 'tunisienne', indicatif: '+216' },
  { pays: 'Madagascar', nationalite: 'malgache', indicatif: '+261' },
  { pays: 'Allemagne', nationalite: 'allemande', indicatif: '+49' },
  { pays: 'France', nationalite: 'française', indicatif: '+33' },
  { pays: 'Belgique', nationalite: 'belge', indicatif: '+32' },
  { pays: 'Suisse', nationalite: 'suisse', indicatif: '+41' },
];
const optionsSelect = (liste, cle, val, libelle = (x) => x[cle]) => {
  const correspond = liste.some((x) => x[cle] === val);
  return '<option value="">Choisir…</option>'
    + liste.map((x) => `<option value="${esc(x[cle])}" ${x[cle] === val ? 'selected' : ''}>${esc(libelle(x))}</option>`).join('')
    + `<option value="__autre__" ${val && !correspond ? 'selected' : ''}>Autre…</option>`;
};
// "12 Mai 1980" / "12/05/1980" -> "1980-05-12" (pour préremplir un <input type="date"> avec une
// ancienne fiche saisie en texte libre) ; renvoie '' si le format n'est pas reconnu.
const MOIS_FR = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
function versDateIso(t) {
  if (!t) return '';
  let m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(t.trim());
  if (m) return `${m[3]}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}`;
  m = /^(\d{1,2})\s+([a-zéû]+)\s+(\d{4})$/i.exec(t.trim());
  if (m) {
    const i = MOIS_FR.indexOf(m[2].toLowerCase());
    if (i >= 0) return `${m[3]}-${String(i + 1).padStart(2, '0')}-${m[1].padStart(2, '0')}`;
  }
  return /^\d{4}-\d{2}-\d{2}$/.test(t.trim()) ? t.trim() : '';
}
// "1980-05-12" -> "12 mai 1980" (format envoyé au serveur, lisible par l'IA comme avant).
function depuisDateIso(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
  return m ? `${parseInt(m[3], 10)} ${MOIS_FR[parseInt(m[2], 10) - 1]} ${m[1]}` : (iso || '');
}

const CHAMPS_INFOS = [
  ['prenom', 'Prénom'], ['nom', 'Nom'], ['sexe', 'Sexe'], ['naissance', 'Date de naissance'], ['nationalite', 'Nationalité'],
  ['niveauLangue', 'Niveau de langue'], ['telephone', 'Téléphone'], ['email', 'E-mail'], ['adresse', 'Adresse'],
  ['motivation', 'Motivation'], ['experiences', 'Expérience en matière de soins'],
  ['immigration', 'Assistance technique pour la procédure d\'immigration'],
  ['placeEcole', 'Disponibilité d\'une place dans une école de formation'],
  ['placeClinique', 'Disponibilité d\'une place dans une clinique'],
];
const LONGS = new Set(['adresse', 'motivation', 'experiences', 'immigration', 'placeEcole', 'placeClinique']);

// Champ « 3 lignes maximum » : on bloque la 4e ligne pendant la saisie
document.addEventListener('input', (e) => {
  const t = e.target;
  if (!(t instanceof HTMLTextAreaElement) || !t.dataset.lignes) return;
  const max = Number(t.dataset.lignes);
  const lignes = t.value.split('\n');
  if (lignes.length > max) t.value = lignes.slice(0, max).join('\n');
});

const GUIDE_APPLICATION = `<details class="avance">
          <summary>Comment obtenir le mot de passe d'application ?</summary>
          <ol class="pas-a-pas">
            <li>Connectez-vous au compte Google du candidat et ouvrez la rubrique <b>Sécurité</b>.</li>
            <li>Activez la <b>validation en 2 étapes</b> si ce n'est pas déjà fait.</li>
            <li>Cherchez <b>Mots de passe des applications</b> et créez-en un (nom libre).</li>
            <li>Google affiche 16 lettres : copiez-les dans le champ ci-dessus. Ce n'est pas le mot de passe habituel du candidat.</li>
            <li>Dans Gmail, vérifiez que l'accès <b>IMAP</b> est activé (Paramètres, Transfert et POP/IMAP) pour que le logiciel lise les réponses.</li>
          </ol>
        </details>`;

function dessinerDetail(d, st, cl) {
  const { candidat: c, redaction: r, fiche, documents, avertissements, controle } = d;
  const zone = $('#detail-candidat');
  const manque = c.manquants.length > 0;
  const s = st?.parCandidat?.[0] || { envoyes: 0, reponses: 0, taux: 0, entretiens: 0, detail: [], invalides: 0 };
  const validee = r?.statut === 'validee';
  const nbMots = (r?.lettre || '').trim().split(/\s+/).filter(Boolean).length;
  const dernierEnvoi = s.detail.filter((x) => x.statut === 'envoye').map((x) => x.date).sort().at(-1);
  const cliniquesApercu = (cl?.cliniques || []).filter((k) => k.valide);

  // « Lancer la candidature » : seulement avec tous les documents et une lettre template validée (voir motifNonPresentable)
  const motifPresenter = motifNonPresentable(c);
  const peutPresenter = !motifPresenter;

  // Parcours : documents, rédaction, validation, envoi
  const etapes = [
    ['Documents', manque ? 'actuel' : 'fait', manque ? `${c.manquants.length} manquant${c.manquants.length > 1 ? 's' : ''}` : 'Complets'],
    ['Rédaction', r ? 'fait' : (manque ? 'attente' : 'actuel'), r ? 'Lettre rédigée' : 'À générer'],
    ['Validation', validee ? 'fait' : (r ? 'actuel' : 'attente'), validee ? (r.validationAuto ? 'Validée (auto)' : 'Validée') : 'À valider'],
    ['Envoi', s.envoyes ? 'fait' : (validee ? 'actuel' : 'attente'), s.envoyes ? `${s.envoyes} envoyé${s.envoyes > 1 ? 's' : ''}` : 'En attente'],
  ];

  const coordonnees = [['E-mail', fiche?.email], ['Téléphone', fiche?.telephone], ['Adresse', fiche?.adresse], ['Nationalité', fiche?.nationalite], ['Niveau de langue', fiche?.niveauLangue]].filter(([, v]) => v);

  const ongletsDef = [['candidature', 'Candidature'], ['documents', 'Documents'], ['envois', `Envois et réponses${s.envoyes ? ` (${s.envoyes})` : ''}`], ['messagerie', c.accesPret ? 'Messagerie' : 'Messagerie (à configurer)'], ['infos', 'Informations'], ['formulaires', 'Formulaires'], ['visa', 'Visa']];

  // ----- Panneau Candidature -----
  const classeMots = nbMots < 200 ? 'court' : nbMots <= 300 ? 'ok' : 'long';
  const pctMots = Math.min(100, Math.round((nbMots / 300) * 100));
  const panneauCandidature = r ? `
      <div class="bandeau-info">
        <span>Générée le ${esc(dateHeure(r.date))} · IA : ${esc(r.fournisseur)}</span>
        ${validee ? `<span class="pastille ok">${r.validationAuto ? 'Validée automatiquement' : 'Validée'}${r.dateValidation ? ` le ${esc(dateHeure(r.dateValidation))}` : ''}</span>` : '<span class="pastille neutre">Non validée</span>'}
        ${controle ? `<span class="pastille ko" title="${esc(controle)}">À corriger : ${esc(controle)}</span>` : '<span class="pastille ok">Contrôle qualité conforme</span>'}
      </div>
      <div class="edition">
        <section class="feuille">
          <header class="feuille-tete">
            <div><h4>Lettre de motivation</h4><p>Jointe en PDF à chaque envoi, au nom de la clinique</p></div>
            <div class="jauge" title="Objectif : entre 220 et 280 mots (une page)">
              <span class="pastille ${classeMots}" id="mots">${nbMots} mots</span>
              <span class="jauge-barre"><i id="jauge-remplie" class="${classeMots}" style="width:${pctMots}%"></i></span>
              <small>objectif 220 à 280 (une page)</small>
            </div>
          </header>
          <textarea id="z-lettre" rows="22" spellcheck="true">${esc(r.lettre)}</textarea>
        </section>
        <section class="feuille">
          <header class="feuille-tete"><div><h4>E-mail d'accompagnement</h4><p>« [CLINIQUE] » est remplacé par le nom de chaque clinique</p></div></header>
          <label class="champ-f"><span>Objet</span><input type="text" id="z-objet" value="${esc(r.objet)}"></label>
          <label class="champ-f"><span>Message</span><textarea id="z-corps" rows="13" spellcheck="true">${esc(r.corps)}</textarea></label>
        </section>
      </div>
      <div class="barre-detail">
        <div class="barre-ligne apercu">
          <span class="apercu-choix">Aperçu du template de la lettre de motivation <small>(« [CLINIQUE] » sera remplacé par le nom de chaque clinique)</small></span>
          <button id="btn-apercu">Voir le template (PDF)</button>
        </div>
        <div class="barre-ligne principales">
          <div class="groupe">
            <button id="btn-generer" class="secondaire" ${manque || (iaActif && iaCandidat === c.nom) ? 'disabled' : ''}>Régénérer avec l'IA</button>
            <span id="etat-enreg" class="etat-enreg" role="status" aria-live="polite"></span>
          </div>
          <div class="groupe">
            <span id="generation" ${iaActif && iaCandidat === c.nom ? '' : 'hidden'}><span class="prog-ia" data-prog-ia="${esc(c.nom)}"><span class="barre-prog"><div style="width:${iaActif && iaCandidat === c.nom ? iaPourcent : 0}%"></div></span><small>${iaActif && iaCandidat === c.nom ? iaPourcent : 0} %</small></span> <small>L'IA régénère la lettre…</small> <button type="button" class="mini danger btn-arret-gen">Arrêter</button></span>
            ${validee ? '<button id="btn-valider" class="valide" disabled>Lettre validée</button>' : '<button id="btn-valider" class="principal">Valider la lettre</button>'}
          </div>
        </div>
      </div>
      <p class="aide">Vos modifications sont enregistrées automatiquement. Toute modification annule la validation : validez à nouveau après avoir corrigé.</p>` : `
      <div class="vide-grand">
        <h2>Aucune lettre pour le moment</h2>
        <p>${manque ? `Il manque : ${esc(c.manquants.join(', '))}. Ajoutez-le dans l'onglet Documents.` : 'L\'IA lit les 4 documents du candidat et rédige la lettre, l\'objet et le texte de l\'e-mail.'}</p>
        <div class="actions" style="justify-content:center">
          <button id="btn-generer" class="principal" ${manque || (iaActif && iaCandidat === c.nom) ? 'disabled' : ''}>Générer avec l'IA</button>
          <span id="generation" ${iaActif && iaCandidat === c.nom ? '' : 'hidden'}><span class="prog-ia" data-prog-ia="${esc(c.nom)}"><span class="barre-prog"><div style="width:${iaActif && iaCandidat === c.nom ? iaPourcent : 0}%"></div></span><small>${iaActif && iaCandidat === c.nom ? iaPourcent : 0} %</small></span> <small>L'IA rédige… cela peut durer plusieurs minutes</small> <button type="button" class="mini danger btn-arret-gen">Arrêter</button></span>
        </div>
      </div>`;

  // ----- Panneau Documents -----
  const lu = Object.fromEntries((documents || []).map((x) => [x.type, x]));
  const panneauDocuments = `
      <div class="documents-liste">${DOCS.map(([t, lib]) => {
        const present = c.documents[t].present;
        const info = lu[t];
        const pastille = !present ? `<span class="pastille ${t === 'traduction' ? 'neutre' : 'ko'}">${t === 'traduction' ? 'Facultatif' : 'Manquant'}</span>`
          : t === 'traduction' ? '<span class="pastille neutre">Jointe à l\'envoi</span>'
          : info?.scanne ? '<span class="pastille ko">Non lisible (scan)</span>' : '<span class="pastille ok">Lu par l\'IA</span>';
        return `<div class="depot"><b>${lib}</b>
          <span class="nom-fichier">${present ? esc(c.documents[t].fichier) : 'Aucun fichier'}${info && !info.scanne ? ` <small>(${info.caracteres} caractères lus)</small>` : ''}</span>
          ${pastille}
          <button class="secondaire" data-doc="${t}">${present ? 'Remplacer' : 'Ajouter'}</button></div>`;
      }).join('')}</div>
      ${(avertissements || []).map((a) => `<div class="avertissement">${esc(a)}</div>`).join('')}
      <p class="aide">La fiche n'est jamais envoyée aux cliniques. Formats acceptés : PDF, Word (.docx), texte, ou photo (JPG, PNG) convertie automatiquement en PDF. Une photo ou un scan n'est pas lu par l'IA mais reste joint à l'envoi.</p>`;

  // ----- Panneau Envois -----
  const panneauEnvois = s.detail.length ? `
      <div class="tableau-scroll"><table>
        <thead><tr><th>Clinique</th><th>Envoyé le</th><th>Statut</th><th>Réponse</th><th>Résumé</th></tr></thead>
        <tbody>${s.detail.map((x) => `<tr>
          <td>${esc(x.clinique)}<br><small class="aide">${esc(x.email)}</small></td><td>${esc(dateHeure(x.date))}${x.lettre ? `<br><a href="/api/envois/${encodeURIComponent(x.envoiId)}/lettre.pdf" target="_blank" rel="noopener">Lettre envoyée (PDF)</a>` : ''}</td>
          <td>${x.statut === 'erreur' ? `<span class="cat cat-refus" title="${esc(x.erreur)}">Erreur</span>` : x.adresseInvalide ? '<span class="cat cat-refus">Adresse invalide</span>' : '<span class="cat cat-entretien">Envoyé</span>'}</td>
          <td>${x.reponse ? etiquette(x.reponse.categorie) : '<span class="aide">Aucune</span>'}</td>
          <td>${esc(x.reponse?.resume || '')}</td></tr>`).join('')}</tbody></table></div>`
    : '<div class="vide-grand"><h2>Aucun envoi</h2><p>Les candidatures envoyées pour ce candidat apparaîtront ici avec les réponses des cliniques.</p></div>';

  // ----- Panneau Messagerie -----
  const panneauMessagerie = `
      <p>${c.accesPret ? '<span class="pastille ok">Messagerie configurée</span>' : mdpMauvaisFormat(c) ? '<span class="pastille ko">Mot de passe d\'application au mauvais format</span>' : '<span class="pastille ko">Messagerie à configurer</span>'}</p>
      ${mdpMauvaisFormat(c) ? '<div class="avertissement">Le mot de passe enregistré n\'est pas un mot de passe d\'application : Gmail le refusera et aucun mail ne partira. Créez-en un dans Compte Google → Sécurité → Mots de passe des applications, puis collez ici les 16 lettres.</div>' : ''}
      <p class="aide">Les candidatures de ${esc(c.nom)} partent de sa propre adresse, avec son mot de passe d'application. Les cliniques lui répondent directement. Ces accès restent sur cet ordinateur : ils ne sont jamais copiés sur l'espace documents.</p>
      <div class="grille-champs">
        <label class="champ-f"><span>Adresse e-mail d'envoi <small>(Gmail)</small></span><input type="email" id="m-email" value="${esc(c.acces?.email || '')}" placeholder="prenom.nom@gmail.com"></label>
        <label class="champ-f"><span>Mot de passe d'application</span><input type="password" id="m-mdp" autocomplete="new-password" placeholder="${c.acces?.motDePasse && !mdpMauvaisFormat(c) ? 'Enregistré (laisser vide pour le conserver)' : '16 lettres fournies par Google'}"></label>
      </div>
      ${GUIDE_APPLICATION}
      <div class="actions"><button type="button" class="principal" id="m-enregistrer">Enregistrer</button><button type="button" class="secondaire" id="m-verifier">Vérifier la connexion</button></div>
      <div class="resultat" id="m-res"></div>`;

  // ----- Panneau Informations -----
  const panneauInfos = fiche ? `
      <dl class="infos">${CHAMPS_INFOS.map(([k, lib]) => `<div class="${LONGS.has(k) ? 'long' : ''}"><dt>${lib}</dt><dd>${fiche[k] ? esc(fiche[k]) : '<span class="aide">Non renseigné</span>'}</dd></div>`).join('')}</dl>
      <p class="aide">Ces informations sont lues dans la fiche (${esc(c.documents.fiche.fichier || '')}). Pour les modifier, remplacez le fichier dans l'onglet Documents.</p>`
    : '<div class="vide-grand"><h2>Pas de fiche</h2><p>Ajoutez la fiche du candidat dans l\'onglet Documents.</p></div>';

  zone.innerHTML = `
    <div class="fiche-tete">
      <div class="fiche-titre"><h2>${esc(c.nom)}</h2>${badgeDossier(c)}<span class="etat ${classeEtat(c)}">${esc(c.etat)}</span>${pastilleStatut(c)}</div>
      ${docsManquants(c).length ? `<p class="manque-dossier">Il manque : <b>${esc(docsManquants(c).join(', '))}</b>. Ajoutez-les dans l'onglet Documents.</p>` : ''}
      <div class="fiche-actions">
        <button type="button" class="principal" id="btn-presenter-un" ${peutPresenter ? '' : 'disabled'} title="${esc(peutPresenter ? 'Créer une phase de candidature pour ce candidat' : motifPresenter)}">Lancer la candidature de ce candidat</button>${peutPresenter ? '' : `<small class="aide motif-lancer">${esc(motifPresenter)}</small>`}
        ${c.situation === 'archive'
          ? `<button type="button" class="secondaire" data-act="restaurer" data-id="${esc(c.id)}">Restaurer</button>`
          : `<button type="button" class="secondaire" data-act="modifier" data-id="${esc(c.id)}">Modifier</button>
        <button type="button" class="secondaire" data-act="${c.situation === 'gele' ? 'degeler' : 'geler'}" data-id="${esc(c.id)}">${c.situation === 'gele' ? 'Dégeler' : 'Geler'}</button>
        <button type="button" class="secondaire" data-act="archiver" data-id="${esc(c.id)}">Archiver</button>`}
        <button type="button" class="secondaire danger" data-act="supprimer" data-id="${esc(c.id)}">Supprimer</button>
      </div>
      ${c.aRegenerer ? '<div class="avertissement">Les informations du candidat ont changé : régénérez la lettre pour en tenir compte, puis validez-la à nouveau.</div>' : ''}
      ${c.situation === 'gele' ? `<div class="avertissement">Candidat gelé${c.dateStatut ? ` le ${dateFr(c.dateStatut)}` : ''} : il est exclu des phases de candidature. Cliquez sur « Dégeler » pour le rétablir.${c.motifStatut ? `<br><b>Motif du gel :</b> ${esc(c.motifStatut)}` : ''}</div>` : ''}
      ${c.situation === 'archive' ? `<div class="avertissement">Candidat archivé${c.dateStatut ? ` le ${dateFr(c.dateStatut)}` : ''} : il est exclu des phases de candidature. Cliquez sur « Restaurer » pour le rétablir.${c.motifStatut ? `<br><b>Motif de l'archivage :</b> ${esc(c.motifStatut)}` : ''}</div>` : ''}
      ${coordonnees.length ? `<dl class="coordonnees">${coordonnees.map(([l, v]) => `<div><dt>${l}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl>` : ''}
    </div>
    <h3 class="titre-section-fiche">Étape de candidature</h3>
    <ol class="parcours">${etapes.map(([t, e, sous], i) => `<li class="${e}"><span class="num">${i + 1}</span><span class="txt"><b>${t}</b><small>${esc(sous)}</small></span></li>`).join('')}</ol>
    <h3 class="titre-section-fiche">Statistique de candidature</h3>
    <div class="mini-tuiles">
      <div><b>${c.candidatures}</b><span>Fois où il a postulé</span></div>
      <div><b>${c.cliniquesContactees}</b><span>Cliniques contactées <small>(sur ${c.cliniquesActives} active${c.cliniquesActives > 1 ? 's' : ''})</small></span></div>
      <div><b>${s.reponses}</b><span>Réponses</span></div>
      <div><b>${s.taux} %</b><span>Taux de réponse</span></div>
      <div><b>${s.entretiens}</b><span>Entretiens</span></div>
      <div><b>${dernierEnvoi ? esc(dateCourte(dernierEnvoi)) : '–'}</b><span>Dernier envoi</span></div>
    </div>
    <nav class="onglets-detail" id="onglets-detail">${ongletsDef.map(([k, lib]) => `<button data-onglet="${k}" class="${k === ongletDetail ? 'actif' : ''}">${lib}</button>`).join('')}</nav>
    <div class="panneau-onglet" data-panneau="candidature" ${ongletDetail === 'candidature' ? '' : 'hidden'}>${panneauCandidature}</div>
    <div class="panneau-onglet" data-panneau="documents" ${ongletDetail === 'documents' ? '' : 'hidden'}>${panneauDocuments}</div>
    <div class="panneau-onglet" data-panneau="envois" ${ongletDetail === 'envois' ? '' : 'hidden'}>${panneauEnvois}</div>
    <div class="panneau-onglet" data-panneau="messagerie" ${ongletDetail === 'messagerie' ? '' : 'hidden'}>${panneauMessagerie}</div>
    <div class="panneau-onglet" data-panneau="infos" ${ongletDetail === 'infos' ? '' : 'hidden'}>${panneauInfos}</div>
    <div class="panneau-onglet" data-panneau="formulaires" ${ongletDetail === 'formulaires' ? '' : 'hidden'}></div>
    <div class="panneau-onglet" data-panneau="visa" ${ongletDetail === 'visa' ? '' : 'hidden'}></div>`;
  const panneauFormulaires = $('[data-panneau="formulaires"]', zone);
  if (ongletDetail === 'formulaires') Documents.onglet(c, panneauFormulaires);
  const panneauVisa = $('[data-panneau="visa"]', zone);
  if (ongletDetail === 'visa') Bureau.onglet(c, panneauVisa);

  // Les onglets sont tous présents dans la page : changer d'onglet ne perd pas les corrections en cours.
  $$('[data-act]', zone).forEach((b) => b.addEventListener('click', () => actionCandidat(b.dataset.act, b.dataset.id)));
  $('#btn-presenter-un').addEventListener('click', () => ouvrirPresenter([c.id]));
  const enregistrerMessagerie = async () => {
    const corps = { email: $('#m-email').value };
    if ($('#m-mdp').value.trim()) corps.motDePasse = $('#m-mdp').value;
    await api('PUT', `/api/candidats/${encodeURIComponent(c.id)}/acces`, corps);
  };
  $('#m-enregistrer').addEventListener('click', (e) => enAttente(e.target, async () => {
    try { await enregistrerMessagerie(); message('Messagerie enregistrée.'); ongletDetail = 'messagerie'; await chargerCandidats(); } catch (err) { echec(err); }
  }));
  $('#m-verifier').addEventListener('click', (e) => enAttente(e.target, async () => {
    const zoneRes = $('#m-res');
    zoneRes.innerHTML = '<span class="chargement"><span class="rond"></span> Vérification en cours…</span>';
    try {
      await enregistrerMessagerie();
      const r = await api('POST', `/api/candidats/${encodeURIComponent(c.id)}/acces/verifier`);
      zoneRes.innerHTML = `<div class="resultat-ok">Connexion réussie avec ${esc(r.email)}.</div>`;
    } catch (err) { zoneRes.innerHTML = `<div class="erreur-boite">${esc(err.message)}</div>`; }
  }));

  $('#onglets-detail').addEventListener('click', (e) => {
    const b = e.target.closest('button');
    if (!b) return;
    ongletDetail = b.dataset.onglet;
    $$('#onglets-detail button').forEach((x) => x.classList.toggle('actif', x === b));
    $$('.panneau-onglet', zone).forEach((p) => (p.hidden = p.dataset.panneau !== ongletDetail));
    if (ongletDetail === 'formulaires' && !panneauFormulaires.innerHTML) Documents.onglet(c, panneauFormulaires);
    if (ongletDetail === 'visa' && !panneauVisa.innerHTML) Bureau.onglet(c, panneauVisa);
  });

  $$('[data-doc]', zone).forEach((b) => b.addEventListener('click', () => {
    const type = b.dataset.doc;
    const entree = document.createElement('input');
    entree.type = 'file';
    entree.accept = '.pdf,.docx,.txt,.jpg,.jpeg,.png,image/jpeg,image/png';
    entree.addEventListener('change', async () => {
      const f = entree.files[0];
      if (!f) return;
      if (c.documents[type].present && !(await confirmer({ titre: 'Remplacer ce document ?', texte: `« ${c.documents[type].fichier} » sera remplacé par « ${f.name} ». L'ancien fichier sera supprimé du dossier du candidat.`, ok: 'Remplacer', danger: true }))) return;
      try { ongletDetail = 'documents'; await envoyerDocument(c.id, type, f); message('Document enregistré.'); await chargerCandidats(); } catch (err) { echec(err); }
    });
    entree.click();
  }));

  $$('.btn-arret-gen').forEach((x) => x.addEventListener('click', () => arreterRedaction()));
  $('#btn-generer').addEventListener('click', async (e) => {
    const b = e.target;
    if (validee && !(await confirmer({ titre: 'Régénérer la lettre ?', texte: 'La lettre actuelle, déjà validée, sera remplacée par une nouvelle version que vous devrez relire et valider à nouveau.', ok: 'Régénérer', danger: true }))) return;
    b.disabled = true;
    $('#generation').hidden = false;
    $$('#generation [data-prog-ia] .barre-prog > div').forEach((d) => { d.style.width = '0%'; });
    $$('#generation [data-prog-ia] small').forEach((t) => { t.textContent = '0 %'; });
    try {
      // En arrière-plan : la page reste utilisable et la barre avance (le serveur portable ne traite qu'une demande à la fois).
      const res = await api('POST', `/api/candidats/${encodeURIComponent(c.id)}/rediger-fond`);
      const rang = res.file.indexOf(c.id);
      message(rang > 0 ? `La lettre est en file d'attente (${rang + 1}e) : elle sera régénérée après les précédentes.` : "L'IA régénère la lettre template. La barre de progression avance jusqu'à la fin ; la lettre s'affichera ensuite automatiquement.");
      majBarreIA();
    } catch (err) { echec(err); b.disabled = false; $('#generation').hidden = true; }
  });

  if (r) {
    const lire = () => ({ objet: $('#z-objet').value, corps: $('#z-corps').value, lettre: $('#z-lettre').value });
    $('#z-lettre').addEventListener('input', (e) => {
      const n = e.target.value.trim().split(/\s+/).filter(Boolean).length;
      const classe = n < 200 ? 'court' : n <= 300 ? 'ok' : 'long';
      $('#mots').textContent = `${n} mots`;
      $('#mots').className = `pastille ${classe}`;
      $('#jauge-remplie').className = classe;
      $('#jauge-remplie').style.width = `${Math.min(100, Math.round((n / 300) * 100))}%`;
    });
    // État de l'enregistrement, visible en direct à côté des boutons (au lieu d'une simple notification à la fin).
    const etatEnreg = (classe, html) => { const z = $('#etat-enreg'); if (z) { z.className = `etat-enreg ${classe}`; z.innerHTML = html; } };
    const heure = () => new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    const enregistrer = async () => {
      etatEnreg('en-cours', '<span class="rond petit"></span> Enregistrement des modifications…');
      try {
        const res = await api('PUT', `/api/candidats/${encodeURIComponent(c.id)}/redaction`, lire());
        etatEnreg('ok', res.validationAnnulee ? `✓ Enregistré à ${heure()} — validation annulée : validez à nouveau` : `✓ Modifications enregistrées à ${heure()}`);
        return res;
      } catch (err) {
        etatEnreg('ko', `✗ Échec de l'enregistrement : ${esc(err.message)}`);
        throw err;
      }
    };
    // Pendant la saisie : on signale que des modifications attendent d'être enregistrées.
    ['#z-lettre', '#z-objet', '#z-corps'].forEach((sel) => $(sel).addEventListener('input', () => etatEnreg('attente', '● Modifications non enregistrées — elles le seront dès que vous quitterez le champ')));
    // Plus de bouton « Enregistrer » : une modification est enregistrée dès qu'on quitte le champ.
    ['#z-lettre', '#z-objet', '#z-corps'].forEach((sel) => $(sel).addEventListener('change', async () => {
      try {
        const res = await enregistrer();
        if (res.validationAnnulee) { message('Modifications enregistrées. La validation est annulée : validez à nouveau.', 'ok'); await chargerCandidats(); }
      } catch (err) { echec(err); }
    }));
    $('#btn-apercu').addEventListener('click', (e) => enAttente(e.target, async () => {
      await enregistrer();
      window.open(`/api/candidats/${encodeURIComponent(c.id)}/apercu.pdf?clinique=${encodeURIComponent('[CLINIQUE]')}`, '_blank');
      await chargerCandidats();
    }));
    $('#btn-valider').addEventListener('click', (e) => enAttente(e.target, async () => {
      await enregistrer();
      const r = await api('POST', `/api/candidats/${encodeURIComponent(c.id)}/valider`);
      message(r.phase
        ? `Lettre validée. Rien n'est envoyé : pour l'envoyer, ouvrez la phase « ${r.phase.phase} » et cliquez sur « Envoyer les lettres validées ».`
        : 'Lettre validée. Rien n\'est envoyé : l\'envoi se lance depuis une phase de candidature.');
      await chargerCandidats();
    }));
  }
}
vues.candidats = async (sous) => { if (sous) afficherOngletCand(sous); await chargerCandidats(); };

// =====================================================================
// Écran 3 : Phase de candidature
// Chaque lancement (candidats choisis → rédaction → envoi) est une phase que l'on peut rouvrir.
// =====================================================================
let sousVue = 'candidat';
let stats = null;
let infosReponses = null;
let phaseOuverte = null; // identifiant de la phase affichée en détail (null = liste des phases)
let piloteTimer = null; // rafraîchissement automatique de l'écran pendant qu'une phase travaille

const LIBELLES_PHASE = { preparee: 'Préparée', validation: 'Lettres à valider', en_cours: 'En cours', terminee: 'Terminée', terminee_erreurs: 'Terminée, à vérifier', incomplete: 'Incomplète', arretee: 'Arrêtée', interrompue: 'Interrompue' };
const CLASSES_PHASE = { preparee: 'neutre', validation: 'court', en_cours: 'en_cours', terminee: 'ok', terminee_erreurs: 'court', incomplete: 'court', arretee: 'neutre', interrompue: 'neutre' };
const pastillePhase = (statut, gelee = false) => `<span class="pastille ${CLASSES_PHASE[statut] || 'neutre'}">${esc(LIBELLES_PHASE[statut] || statut)}</span>${gelee ? ' <span class="pastille neutre">Gelée</span>' : ''}`;
const LIBELLES_ETAPE = { a_valider: 'Lettre à valider', valide: 'Lettre validée', attente: 'En attente', redaction: 'Préparation de la lettre', pret: 'Lettre prête', envoi: 'Envoi en cours', termine: 'Terminé', a_relire: 'Lettre à relire', erreur: 'Erreur', ignore: 'Ignoré', limite: 'Limite du jour' };
const CLASSES_ETAPE = { a_valider: 'court', valide: 'ok', attente: 'neutre', redaction: 'en_cours', pret: 'ok', envoi: 'en_cours', termine: 'ok', a_relire: 'court', erreur: 'ko', ignore: 'neutre', limite: 'court' };
const heureCourte = (iso) => new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
const peutReprendre = (p) => ['arretee', 'interrompue', 'incomplete', 'terminee_erreurs'].includes(p.statut);

function filtres() {
  const p = new URLSearchParams();
  if (phaseOuverte) p.set('phase', phaseOuverte);
  if ($('#filtre-candidat').value) p.set('candidat', $('#filtre-candidat').value);
  if ($('#filtre-du').value) p.set('du', $('#filtre-du').value);
  if ($('#filtre-au').value) p.set('au', $('#filtre-au').value);
  return p.toString();
}

function dessinerTuiles(cible, t) {
  const tuile = (v, titre, precis, cl = '') => `<div class="tuile ${cl}"><div class="valeur">${v}</div><div class="titre">${titre}</div><div class="precis">${precis || '&nbsp;'}</div></div>`;
  $(cible).innerHTML =
    tuile(t.envoyes, 'E-mails envoyés', t.erreurs ? `${t.erreurs} en erreur` : '') +
    tuile(t.delivres, 'Délivrés', `${t.invalides} adresse${t.invalides > 1 ? 's' : ''} invalide${t.invalides > 1 ? 's' : ''}`) +
    tuile(t.reponses, 'Réponses reçues', 'hors accusés de réception', 'bleu') +
    tuile(`${t.taux} %`, 'Taux de réponse', `${t.reponses} / ${t.delivres}`, 'vert') +
    tuile(t.entretiens, 'Entretiens proposés', '', 'vert');
}

// Tableau « un candidat par ligne » : étape, avancement des envois et détail
function tableauCandidatsPhase(liste) {
  if (!liste?.length) return '<p class="vide">Aucun candidat dans cette phase.</p>';
  return `<div class="tableau-scroll"><table class="table-candidats">
    <thead><tr><th>Candidat</th><th>Étape</th><th>Avancement des envois</th><th>Détail</th></tr></thead>
    <tbody>${liste.map((c) => {
      const pct = c.prevus ? Math.min(100, Math.round(((c.envoyes || 0) / c.prevus) * 100)) : (c.etape === 'termine' ? 100 : 0);
      return `<tr>
        <td><b>${esc(c.nom)}</b></td>
        <td><span class="pastille ${CLASSES_ETAPE[c.etape] || 'neutre'}">${esc(LIBELLES_ETAPE[c.etape] || c.etape)}</span></td>
        <td><div class="mini-barre"><i style="width:${pct}%"></i></div><small class="aide">${c.envoyes || 0} sur ${c.prevus || 0} envoyé${(c.envoyes || 0) > 1 ? 's' : ''}</small></td>
        <td>${esc(c.detail || '')}</td></tr>`;
    }).join('')}</tbody></table></div>`;
}

function journalHtml(journal) {
  const liste = $('#historique .pilote-journal');
  const enBas = !liste || liste.scrollTop + liste.clientHeight >= liste.scrollHeight - 30;
  $('#historique').innerHTML = `<h2>Historique de la phase</h2>
    <ul class="pilote-journal">${(journal || []).slice(-200).map((j) => `<li><time>${heureCourte(j.date)}</time><span class="${j.niveau}">${esc(j.message)}</span></li>`).join('') || '<li class="vide">Aucune action pour le moment.</li>'}</ul>`;
  const nouvelle = $('#historique .pilote-journal');
  if (enBas) nouvelle.scrollTop = nouvelle.scrollHeight; else if (liste) nouvelle.scrollTop = liste.scrollTop;
}

// ----- Liste des phases -----
async function afficherPhases() {
  phaseOuverte = null;
  $('#phases-liste').hidden = false;
  $('#phase-detail').hidden = true;
  const [d, global] = await Promise.all([api('GET', '/api/phases'), api('GET', '/api/statistiques')]);
  dessinerTuiles('#tuiles-global', global.total);

  // Phase en cours : suivi en direct
  const zone = $('#phase-courante');
  if (d.courante) {
    const p = await api('GET', `/api/phases/${d.courante}`);
    const fait = p.candidatsDetail.filter((c) => ['termine', 'ignore', 'erreur', 'a_relire', 'limite', 'a_valider', 'valide'].includes(c.etape)).length;
    const pct = p.prevus ? Math.min(100, Math.round((p.envoyes / p.prevus) * 100)) : 0;
    zone.hidden = false;
    zone.innerHTML = `
      <div class="pilote-tete">
        <h2>${esc(p.nom)} ${pastillePhase(p.statut, p.gelee)}</h2>
        <div class="boutons"><button class="secondaire" id="ouvrir-courante">Voir le détail</button><button class="secondaire danger" id="arreter-courante">Arrêter la phase</button></div>
      </div>
      <p class="pilote-infos">L'agent travaille : il prépare les lettres à partir des templates ou envoie les candidatures validées. Gardez l'application ouverte. ${fait} candidat${fait > 1 ? 's' : ''} sur ${p.candidatsDetail.length} traité${fait > 1 ? 's' : ''} · ${p.envoyes} e-mail${p.envoyes > 1 ? 's' : ''} envoyé${p.envoyes > 1 ? 's' : ''} sur ${p.prevus} prévu${p.prevus > 1 ? 's' : ''}.</p>
      <div class="barre-progres"><i style="width:${pct}%"></i></div>
      ${tableauCandidatsPhase(p.candidatsDetail)}`;
    $('#ouvrir-courante').addEventListener('click', () => afficherPhase(p.id));
    $('#arreter-courante').addEventListener('click', () => arreterLaPhase());
  } else zone.hidden = true;

  // Toutes les phases
  const lignes = d.phases;
  $('#table-phases').innerHTML = lignes.length ? `<div class="tableau-scroll"><table class="table-candidats table-phases">
    <thead><tr><th>Phase</th><th>Statut</th><th class="num">Candidats</th><th class="num">Cliniques</th><th class="num">E-mails envoyés</th><th class="num">Réponses</th><th class="num">Taux</th><th class="num">Entretiens</th></tr></thead>
    <tbody>${lignes.map((p) => `<tr class="cliquable" data-phase="${esc(p.id)}">
      <td><b>${esc(p.nom)}</b><br><small class="aide">${esc(dateHeure(p.debut))}</small></td>
      <td>${pastillePhase(p.statut, p.gelee)}</td>
      <td class="num">${p.nbCandidats}</td><td class="num">${p.cliniques}</td>
      <td class="num">${p.envoyes}${p.prevus && p.statut === 'en_cours' ? `<small class="aide"> / ${p.prevus}</small>` : ''}</td>
      <td class="num">${p.reponses}</td><td class="num">${p.taux} %</td><td class="num">${p.entretiens}</td></tr>`).join('')}</tbody></table></div>
    <p class="aide">Cliquez sur une phase pour voir tout ce qui s'est passé : envois, réponses, historique.</p>`
    : '<div class="vide-grand"><h2>Aucune phase pour le moment</h2><p>Ajoutez vos candidats et vos cliniques, puis cliquez sur « Nouvelle phase de candidature » : choisissez les candidats et lancez.</p></div>';
}
$('#table-phases').addEventListener('click', (e) => {
  const tr = e.target.closest('tr[data-phase]');
  if (tr) afficherPhase(tr.dataset.phase);
});
$('#btn-nouvelle-phase').addEventListener('click', () => ouvrirPresenter());
$('#btn-retour-phases').addEventListener('click', () => { afficherPhases().catch(echec); });

async function arreterLaPhase() {
  if (!(await confirmer({ titre: 'Arrêter la phase ?', texte: 'L\'agent s\'arrête après l\'opération en cours (la lettre ou l\'e-mail qu\'il est en train de traiter). Vous pourrez ensuite reprendre la phase : les cliniques déjà contactées seront ignorées.', ok: 'Arrêter la phase', danger: true }))) return;
  try { await api('POST', '/api/phases/arreter'); message('Arrêt demandé : la phase s\'arrête après l\'opération en cours.'); } catch (e) { echec(e); }
}

// ----- Lettres à relire et à valider (validation humaine obligatoire avant tout envoi) -----
let signatureLettres = '';
const blocsTexte = (t) => String(t || '').split(/\n\s*\n/);
const estAppel = (b) => /^madame,? monsieur,?$/i.test(b.trim());

// Même règle que le PDF : l'appel seul en 1er paragraphe, puis « ich … » en minuscule après la virgule.
function normaliserAppelLettre(t) {
  t = String(t || '').replace(/^\s*(Sehr geehrte Damen und Herren,)[ \t]*\n?[ \t]*(?=\S)/, '$1\n\n');
  return t.replace(/^(Sehr geehrte Damen und Herren,\s*\n\s*\n\s*)(Ich|Mein|Meine|Meinen|Meinem|Meiner|Hiermit|Mit|Als|Nach|Seit|Durch|Gerne|Gern|Bereits|Zurzeit|Derzeit|Im|In|Mich|Mir|Zunächst|Zuerst|Schon|Nachdem|Da|Wie|Vor)\b/, (m, a, b) => a + b.toLowerCase());
}

function htmlTexteLettre(champ, texte, modifiable) {
  if (champ === 'lettre') texte = normaliserAppelLettre(texte);
  return blocsTexte(texte).map((b, i) => estAppel(b) || !b.trim() ? `<p class="par-fixe">${esc(b)}</p>` : `
    <div class="par" data-champ="${champ}" data-index="${i}">
      <p>${esc(b).replace(/\n/g, '<br>')}</p>
    </div>`).join('');
}

const urlPdfLettre = (id, clinique, telecharger = false) => `/api/candidats/${encodeURIComponent(id)}/apercu.pdf?clinique=${encodeURIComponent(clinique || 'Clinique Exemple')}${telecharger ? '&telecharger=1' : ''}`;

async function dessinerLettres(p, force = false) {
  const zone = $('#phase-lettres');
  const concernes = (p.candidatsDetail || []).filter((c) => ['a_valider', 'valide'].includes(c.etape));
  const visible = !p.synthetique && concernes.length > 0;
  zone.hidden = !visible;
  if (!visible) { signatureLettres = ''; return; }
  const signature = JSON.stringify([p.statut, p.gelee, concernes.map((c) => [c.id, c.etape])]);
  if (!force && signature === signatureLettres) return;
  if (!force && zone.querySelector('.sugg-zone')) return; // une modification est en cours de saisie : on ne redessine pas
  signatureLettres = signature;
  const modifiable = !p.gelee;
  const details = await Promise.all(concernes.map((c) => api('GET', `/api/candidats/${encodeURIComponent(c.id)}`).catch(() => null)));
  const valides = concernes.filter((c) => c.etape === 'valide').length;
  const nomClinique = (p.cliniquesNoms || [])[0] || 'Clinique Exemple';
  zone.dataset.clinique = nomClinique;
  zone.dataset.nbCliniques = String(p.cliniques || (p.cliniquesNoms || []).length || 1);
  zone.innerHTML = `
    <div class="titre-ligne"><div><h2>Lettres à valider</h2>
      <p class="aide">Relisez et validez chaque lettre. <b>Valider n'envoie rien</b> : l'envoi part quand vous cliquez sur « Envoyer les lettres validées ».</p></div>
      ${modifiable && valides < concernes.length ? '<button type="button" class="secondaire" id="valider-toutes">Valider toutes les lettres</button>' : ''}</div>
    ${concernes.map((c, k) => {
      const d = details[k];
      if (!d || !d.redaction) return `<div class="lettre-carte"><b>${esc(c.nom)}</b> <span class="pastille court">Lettre introuvable</span></div>`;
      const r = d.redaction;
      const ok = c.etape === 'valide';
      return `<details class="lettre-carte" data-cand="${esc(c.id)}" ${ok ? '' : 'open'}>
        <summary><b>${esc(c.nom)}</b> <span class="pastille ${ok ? 'ok' : 'court'}">${ok ? 'Validée' : 'À valider'}</span>${d.controle ? ` <small class="aide">Contrôle automatique : ${esc(d.controle)}</small>` : ''}</summary>
        <div class="lettre-corps">
          <p class="aide">Objet : <b>${esc(r.objet)}</b></p>
          <h4>Texte de l'e-mail</h4>${htmlTexteLettre('corps', r.corps, modifiable)}
          <h4>Lettre de motivation</h4>${htmlTexteLettre('lettre', r.lettre, modifiable)}
          <p class="aide">Le nom de la clinique remplace automatiquement [CLINIQUE] au moment de l'envoi.</p>
          <p class="pieces"><b>Envoyé avec l'e-mail (pièces jointes) :</b> <span class="piece pdf">${esc((d.piecesJointes || [])[0] || 'Lettre de motivation (PDF)')}</span>${(d.piecesJointes || []).slice(1).map((n) => `<span class="piece">${esc(n)}</span>`).join('')}</p>
          <div class="actions">
            ${modifiable ? `${ok ? '' : `<button type="button" class="principal" data-valider="${esc(c.id)}">Valider</button>`}<button type="button" class="secondaire" data-main="${esc(c.id)}">Modifier à la main</button>` : ''}
            <button type="button" class="secondaire" data-pdf="${esc(c.id)}">Voir la lettre en PDF</button>
            <a class="bouton secondaire" href="${urlPdfLettre(c.id, nomClinique, true)}">Télécharger le PDF</a>
          </div>
          <div class="pdf-visionneuse" hidden></div>
        </div></details>`;
    }).join('')}`;
}

$('#phase-lettres').addEventListener('click', async (e) => {
  const zone = $('#phase-lettres');
  const valider = e.target.closest('[data-valider]');
  const main = e.target.closest('[data-main]');
  const sugg = e.target.closest('[data-sugg]');
  try {
    if (valider) {
      await enAttente(valider, async () => { await api('POST', `/api/candidats/${encodeURIComponent(valider.dataset.valider)}/valider`); });
      message('Lettre validée. Rien n\'est envoyé : cliquez sur « Envoyer les lettres validées » quand vous êtes prête.');
      await afficherPhase(phaseOuverte);
    } else if (e.target.closest('[data-pdf]')) {
      const b = e.target.closest('[data-pdf]');
      const vis = b.closest('.lettre-corps').querySelector('.pdf-visionneuse');
      if (!vis.hidden) { vis.hidden = true; vis.innerHTML = ''; b.textContent = 'Voir la lettre en PDF'; return; }
      const nom = ($('#phase-lettres').dataset.clinique) || 'Clinique Exemple';
      vis.innerHTML = `<iframe title="Lettre de motivation en PDF" src="${urlPdfLettre(b.dataset.pdf, nom)}"></iframe><p class="aide">Aperçu avec le nom de la première clinique de la phase. À l'envoi, le nom de chaque clinique est inscrit automatiquement.</p>`;
      vis.hidden = false;
      b.textContent = 'Masquer la lettre en PDF';
    } else if (main) {
      afficher('candidats'); ouvrirDetail(main.dataset.main);
    } else if (e.target.id === 'valider-toutes') {
      if (!(await confirmer({ titre: 'Valider toutes les lettres ?', texte: 'Confirmez que vous avez relu chacune de ces lettres. Rien n\'est envoyé : l\'envoi part ensuite avec « Envoyer les lettres validées ».', ok: 'Oui, tout valider' }))) return;
      for (const el of $$('[data-cand]', zone)) {
        if (el.querySelector('.pastille.ok')) continue;
        await api('POST', `/api/candidats/${encodeURIComponent(el.dataset.cand)}/valider`).catch(() => {});
      }
      message('Lettres validées.');
      await afficherPhase(phaseOuverte);
    } else if (sugg) {
      const par = sugg.closest('.par');
      if (par.querySelector('.sugg-zone')) return;
      const form = document.createElement('div');
      form.className = 'sugg-zone';
      form.innerHTML = '<label>Que faut-il changer dans ce paragraphe ?<textarea rows="2" placeholder="Ex. : parler davantage de mon stage, rendre le ton plus formel, raccourcir…"></textarea></label><div class="actions"><button type="button" class="principal" data-appliquer>Appliquer à ce paragraphe</button><button type="button" class="secondaire" data-annuler>Annuler</button></div>';
      par.appendChild(form);
      form.querySelector('textarea').focus();
    } else if (e.target.closest('[data-annuler]')) {
      e.target.closest('.sugg-zone').remove();
    } else if (e.target.closest('[data-appliquer]')) {
      const bouton = e.target.closest('[data-appliquer]');
      const par = bouton.closest('.par');
      const consigne = par.querySelector('textarea').value.trim();
      if (!consigne) { message('Écrivez la modification souhaitée.', 'erreur'); return; }
      const cand = par.closest('[data-cand]').dataset.cand;
      await enAttente(bouton, async () => {
        await api('POST', `/api/candidats/${encodeURIComponent(cand)}/redaction/paragraphe`, { champ: par.dataset.champ, index: Number(par.dataset.index), consigne });
      });
      message('Paragraphe modifié. La lettre doit être validée à nouveau.');
      par.querySelector('.sugg-zone')?.remove();
      await afficherPhase(phaseOuverte);
      await dessinerLettres(await api('GET', `/api/phases/${encodeURIComponent(phaseOuverte)}`), true);
    }
  } catch (err) { echec(err); }
});

// ----- Détail d'une phase -----
async function afficherPhase(id, leger = false) {
  phaseOuverte = id;
  $('#phases-liste').hidden = true;
  $('#phase-detail').hidden = false;
  if (!leger) {
    const liste = (await api('GET', '/api/candidats')).candidats;
    const sel = $('#filtre-candidat');
    const avant = sel.value;
    sel.innerHTML = '<option value="">Tous</option>' + liste.map((c) => `<option value="${esc(c.id)}">${esc(c.nom)}</option>`).join('');
    sel.value = avant;
  }
  const [p, st, rep] = await Promise.all([api('GET', `/api/phases/${encodeURIComponent(id)}`), api('GET', `/api/statistiques?${filtres()}`), api('GET', '/api/reponses')]);
  stats = st;
  infosReponses = rep;
  majBadge(rep.mode);
  $('#phase-titre').innerHTML = `${esc(p.nom)} ${pastillePhase(p.statut, p.gelee)}`;
  $('#phase-meta').textContent = p.synthetique
    ? 'Envois faits avant l\'existence des phases.'
    : `Du ${dateHeure(p.debut)}${p.fin ? ` au ${dateHeure(p.fin)}` : (p.statut === 'en_cours' ? ' (en cours)' : '')}${p.gelee ? ' · phase gelée : plus aucune action possible' : ''} · ${p.candidats.length} candidat${p.candidats.length > 1 ? 's' : ''} · ${p.cliniques} clinique${p.cliniques > 1 ? 's' : ''}`;
  $('#derniere-verif').textContent = st.etat.derniereErreur
    ? `Erreur : ${st.etat.derniereErreur}`
    : `Dernière vérification de la boîte mail : ${st.etat.derniereVerification ? dateHeure(st.etat.derniereVerification) : 'jamais'}`;
  $('#btn-export').href = `/api/export?phase=${encodeURIComponent(id)}`;
  const actif = !p.synthetique && !p.gelee;
  const nbValidees = (p.candidatsDetail || []).filter((c) => c.etape === 'valide').length;
  $('#btn-arreter-phase').hidden = !(p.enCours && actif);
  $('#btn-demarrer-phase').hidden = !(actif && !p.enCours && p.statut === 'preparee');
  $('#btn-reprendre-phase').hidden = !(actif && peutReprendre(p) && !p.enCours);
  $('#btn-envoyer-phase').hidden = !(actif && !p.enCours && p.statut === 'validation');
  $('#btn-envoyer-phase').disabled = !nbValidees;
  $('#btn-envoyer-phase').textContent = nbValidees ? `Envoyer les lettres validées (${nbValidees})` : 'Envoyer les lettres validées';
  $('#btn-geler-phase').hidden = !(actif && !p.enCours);
  $('#btn-verifier').hidden = !!p.gelee;
  $('#btn-saisie').hidden = !!p.gelee;
  await dessinerLettres(p, !leger);
  $('#phase-suivi').hidden = !!p.synthetique;
  if (!p.synthetique) {
    $('#phase-suivi').innerHTML = `<h2>Avancement par candidat</h2>${tableauCandidatsPhase(p.candidatsDetail)}${(p.ignores || []).length ? `<p class="aide">Non traités au lancement : ${p.ignores.map((i) => `${esc(i.nom)} (${esc(i.raison)})`).join(' ; ')}.</p>` : ''}`;
  }
  dessinerTuiles('#tuiles', st.total);
  journalHtml(p.journal);
  if (!leger) { dessinerGraphique(); dessinerCategories(); dessinerResultats(); }
  return p;
}

function dessinerGraphique() {
  const s = stats.parSemaine;
  if (!s.length) { $('#graphique').innerHTML = '<p class="vide">Aucun envoi pour le moment.</p>'; return; }
  const L = Math.max(560, s.length * 90), H = 240, m = { h: 20, b: 40, g: 34 };
  const max = Math.max(1, ...s.flatMap((x) => [x.envoyes, x.reponses]));
  const haut = Math.max(4, Math.ceil(max / 4) * 4);
  const zoneH = H - m.h - m.b, pas = (L - m.g) / s.length, larg = Math.min(26, pas / 3);
  const y = (v) => m.h + zoneH - (v / haut) * zoneH;
  let svg = `<svg viewBox="0 0 ${L} ${H}" width="100%" role="img" aria-label="Envois et réponses par semaine" style="max-height:280px">`;
  for (let i = 0; i <= 4; i++) {
    const v = (haut / 4) * i;
    svg += `<line x1="${m.g}" x2="${L}" y1="${y(v)}" y2="${y(v)}" stroke="#e6edf2"/><text x="${m.g - 6}" y="${y(v) + 4}" font-size="11" text-anchor="end" fill="#5f7280">${Math.round(v)}</text>`;
  }
  s.forEach((x, i) => {
    const cx = m.g + pas * i + pas / 2;
    svg += `<rect x="${cx - larg - 2}" y="${y(x.envoyes)}" width="${larg}" height="${m.h + zoneH - y(x.envoyes)}" rx="3" fill="#0f766e"><title>${x.envoyes} envoyé(s)</title></rect>`;
    svg += `<rect x="${cx + 2}" y="${y(x.reponses)}" width="${larg}" height="${m.h + zoneH - y(x.reponses)}" rx="3" fill="#2563eb"><title>${x.reponses} réponse(s)</title></rect>`;
    svg += `<text x="${cx - larg / 2 - 2}" y="${y(x.envoyes) - 4}" font-size="11" text-anchor="middle" fill="#1d2b36">${x.envoyes}</text>`;
    svg += `<text x="${cx + 2 + larg / 2}" y="${y(x.reponses) - 4}" font-size="11" text-anchor="middle" fill="#1d2b36">${x.reponses}</text>`;
    svg += `<text x="${cx}" y="${H - 18}" font-size="11" text-anchor="middle" fill="#5f7280">Sem. ${new Date(x.semaine).toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' })}</text>`;
  });
  $('#graphique').innerHTML = svg + '</svg><div class="legende"><span><i style="background:#0f766e"></i>E-mails envoyés</span><span><i style="background:#2563eb"></i>Réponses</span></div>';
}

function dessinerCategories() {
  $('#categories').innerHTML = `<div class="etiquettes">${Object.entries(stats.parCategorie).map(([c, n]) =>
    `<div class="etiquette ${CLASSE_CAT[c] || 'cat-autre'}"><span>${esc(c)}</span><span>${n}</span></div>`).join('')}</div>`;
}

function dessinerResultats() {
  $('#detail-resultat').innerHTML = '';
  const zone = $('#resultats');
  const lignes = sousVue === 'candidat' ? stats.parCandidat : stats.parClinique;
  if (!lignes.length) { zone.innerHTML = '<p class="vide">Aucun résultat.</p>'; return; }
  zone.innerHTML = `<div class="tableau-scroll"><table>
    <thead><tr><th>${sousVue === 'candidat' ? 'Candidat' : 'Clinique'}</th><th class="num">Envoyés</th><th class="num">Réponses</th><th class="num">Taux</th><th class="num">Entretiens</th>${sousVue === 'candidat' ? '<th>Dernière réponse</th>' : ''}</tr></thead>
    <tbody>${lignes.map((l, i) => `<tr class="${sousVue === 'candidat' ? 'cliquable' : ''}" data-i="${i}">
      <td>${esc(l.nom)}${sousVue === 'clinique' ? `<br><small class="aide">${esc(l.email)}</small>` : ''}</td>
      <td class="num">${l.envoyes}</td><td class="num">${l.reponses}</td><td class="num">${l.taux} %</td><td class="num">${l.entretiens}</td>
      ${sousVue === 'candidat' ? `<td>${l.derniere ? `${etiquette(l.derniere.categorie)} ${esc(l.derniere.clinique)}` : '–'}</td>` : ''}</tr>`).join('')}</tbody></table></div>
    ${sousVue === 'candidat' ? '<p class="aide">Cliquez sur un candidat pour voir le détail clinique par clinique.</p>' : ''}`;
}
$('#resultats').addEventListener('click', (e) => {
  const tr = e.target.closest('tr.cliquable');
  if (!tr) return;
  const c = stats.parCandidat[Number(tr.dataset.i)];
  $('#detail-resultat').innerHTML = `<h3>Détail – ${esc(c.nom)}</h3><div class="tableau-scroll"><table>
    <thead><tr><th>Clinique</th><th>Envoyé le</th><th>Statut</th><th>Réponse</th><th>Résumé</th></tr></thead>
    <tbody>${c.detail.map((d) => `<tr>
      <td>${esc(d.clinique)}<br><small class="aide">${esc(d.email)}</small></td><td>${esc(dateCourte(d.date))}</td>
      <td>${d.statut === 'erreur' ? `<span class="cat cat-refus" title="${esc(d.erreur)}">Erreur</span>` : d.adresseInvalide ? '<span class="cat cat-refus">Adresse invalide</span>' : '<span class="cat cat-entretien">Envoyé</span>'}</td>
      <td>${d.reponse ? etiquette(d.reponse.categorie) + (d.reponse.saisieManuelle ? ' <small class="aide">(saisie à la main)</small>' : '') : '–'}</td>
      <td>${esc(d.reponse?.resume || '')}</td></tr>`).join('')}</tbody></table></div>`;
});
$$('.sous-onglets button').forEach((b) => b.addEventListener('click', () => {
  sousVue = b.dataset.sous;
  $$('.sous-onglets button').forEach((x) => x.classList.toggle('actif', x === b));
  dessinerResultats();
}));
['#filtre-candidat', '#filtre-du', '#filtre-au'].forEach((s) => $(s).addEventListener('change', () => { if (phaseOuverte) afficherPhase(phaseOuverte).catch(echec); }));

$('#btn-arreter-phase').addEventListener('click', arreterLaPhase);
$('#btn-demarrer-phase').addEventListener('click', async () => {
  try {
    await api('POST', `/api/phases/${encodeURIComponent(phaseOuverte)}/demarrer`);
    message('Phase démarrée : les lettres templates sont reprises, elles attendent votre validation.');
    await afficherPhase(phaseOuverte);
  } catch (e) { echec(e); }
});
$('#btn-reprendre-phase').addEventListener('click', async () => {
  try {
    await api('POST', `/api/phases/${encodeURIComponent(phaseOuverte)}/demarrer`);
    message('Phase relancée : elle reprend là où elle s\'était arrêtée.');
    await afficherPhase(phaseOuverte);
  } catch (e) { echec(e); }
});
$('#btn-envoyer-phase').addEventListener('click', async () => {
  if (!(await confirmer({ titre: 'Envoyer les candidatures validées ?', texte: 'Les e-mails des lettres validées vont partir vers les cliniques de cette phase, depuis l\'adresse de chaque candidat. Vérifiez que les lettres sont bonnes : l\'envoi est réel.', ok: 'Envoyer', danger: true }))) return;
  try {
    await api('POST', `/api/phases/${encodeURIComponent(phaseOuverte)}/envoyer`);
    message('Envoi lancé.');
    await afficherPhase(phaseOuverte);
  } catch (e) { echec(e); }
});
$('#btn-geler-phase').addEventListener('click', async () => {
  if (!(await confirmer({ titre: 'Geler cette phase ?', texte: 'Une phase gelée ne peut plus être démarrée, relancée, modifiée ni validée : elle reste consultable. Cette action est définitive.', ok: 'Geler la phase', danger: true }))) return;
  try {
    await api('POST', `/api/phases/${encodeURIComponent(phaseOuverte)}/geler`);
    message('Phase gelée.');
    await afficherPhase(phaseOuverte);
  } catch (e) { echec(e); }
});
$('#btn-verifier').addEventListener('click', (e) => enAttente(e.target, async () => {
  const r = await api('POST', '/api/reponses/verifier');
  message(r.message || `Boîte lue : ${r.nouvelles} nouvelle(s) réponse(s), ${r.adressesInvalides} adresse(s) invalide(s).`);
  await afficherPhase(phaseOuverte);
}));
$('#btn-saisie').addEventListener('click', () => {
  const p = $('#panneau-saisie');
  if (!p.hidden) { p.hidden = true; return; }
  const envois = infosReponses.envois.filter((e) => (phaseOuverte === 'hors-phase' ? !e.phase : e.phase === phaseOuverte));
  if (!envois.length) return message('Aucun e-mail envoyé dans cette phase : rien à rattacher.', 'erreur');
  const options = envois.map((e) => `<option value="${esc(e.id)}">${esc(e.candidat)} – ${esc(e.clinique)} (${esc(dateCourte(e.date))})</option>`).join('');
  p.innerHTML = `
    <h2>Marquer une réponse à la main</h2>
    <p class="aide">Pour une réponse reçue par téléphone, courrier, etc.</p>
    <div class="formulaire">
      <label>Envoi concerné<select id="saisie-envoi">${options}</select></label>
      <label>Catégorie<select id="saisie-cat">${infosReponses.categories.map((c) => `<option>${esc(c)}</option>`).join('')}</select></label>
      <label style="flex:1;min-width:220px">Note (facultatif)<input type="text" id="saisie-note" placeholder="Ex. : appel de Mme Durand, entretien le 12/11"></label>
      <button id="saisie-ok" class="principal">Enregistrer la réponse</button>
    </div>
`;
  p.hidden = false;
  $('#saisie-ok').addEventListener('click', (e) => enAttente(e.target, async () => {
    await api('POST', '/api/reponses/manuelle', { envoiId: $('#saisie-envoi').value, categorie: $('#saisie-cat').value, resume: $('#saisie-note').value });
    message('Réponse enregistrée.'); p.hidden = true; await afficherPhase(phaseOuverte);
  }));
});

// Rafraîchissement doux pendant qu'une phase travaille (l'écran se met à jour tout seul)
async function rafraichirPhases() {
  try {
    if (phaseOuverte) {
      const p = await api('GET', `/api/phases/${encodeURIComponent(phaseOuverte)}`);
      if (p.enCours || ['en_cours'].includes(p.statut)) await afficherPhase(phaseOuverte, true);
    } else if ($('#phases-liste') && !$('#phases-liste').hidden) {
      const d = await api('GET', '/api/phases');
      if (d.courante || !$('#phase-courante').hidden) await afficherPhases();
    }
  } catch { /* le serveur est occupé : on réessaiera */ }
}
vues.tableau = async () => {
  clearInterval(piloteTimer);
  try { if (phaseOuverte) await afficherPhase(phaseOuverte); else await afficherPhases(); } catch (e) { echec(e); }
  piloteTimer = setInterval(rafraichirPhases, 3000);
};

// Surveillance permanente (toutes les pages) : point « en cours » dans le menu et message « travail terminé »
let phaseVue = null;
async function surveillerPhases() {
  try {
    const d = await api('GET', '/api/phases');
    $('#onglets [data-vue=tableau]').classList.toggle('en-cours', !!d.courante);
    if (phaseVue && !d.courante) {
      const fin = d.phases.find((p) => p.id === phaseVue);
      if (fin) {
        const texte = { terminee: `Travail terminé : « ${fin.nom} » est finie (${fin.envoyes} candidature${fin.envoyes > 1 ? 's' : ''} envoyée${fin.envoyes > 1 ? 's' : ''}).`, terminee_erreurs: `Travail terminé avec des points à vérifier : « ${fin.nom} ».`, incomplete: `« ${fin.nom} » est incomplète : la limite d'e-mails du jour est atteinte. Reprenez-la demain.`, arretee: `« ${fin.nom} » est arrêtée.` }[fin.statut];
        if (texte) message(texte, fin.statut === 'terminee' ? 'ok' : 'erreur');
      }
    }
    phaseVue = d.courante;
  } catch { /* serveur indisponible */ }
  setTimeout(surveillerPhases, 4000);
}
surveillerPhases();


// =====================================================================
// Écran 4 : Réglages
// =====================================================================
// =====================================================================
// Écran : Réglages (tout se règle ici, en langage courant)
// =====================================================================
let reglagesEtat = null; // { valeurs, secrets }
let reglagesSale = false;
const effacerSecrets = new Set();

const choix = (nom, valeur, titre, aide) => `
  <label class="choix"><input type="radio" name="${nom}" data-k="${nom}" value="${valeur}">
    <span class="choix-corps"><b>${titre}</b><small>${aide}</small></span></label>`;
const champR = (cle, libelle, type = 'text', extra = '', aide = '') => `
  <label class="champ-f"><span>${libelle}</span><input type="${type}" data-k="${cle}" name="reglage-${cle}" autocomplete="off" data-lpignore="true" ${extra}>${aide ? `<small class="aide">${aide}</small>` : ''}</label>`;

function valeurR(cle) {
  const els = $$(`[data-k="${cle}"]`, $('#reglages-formulaire'));
  if (!els.length) return undefined;
  if (els[0].type === 'radio') return els.find((e) => e.checked)?.value;
  if (els[0].type === 'checkbox') return els[0].checked;
  return els[0].value;
}

function visibilitesR() {
  $$('[data-si]', $('#reglages-formulaire')).forEach((el) => {
    const [cle, valeurs] = el.dataset.si.split('=');
    el.hidden = !valeurs.split('|').includes(String(valeurR(cle)));
  });
  const t = Number(valeurR('iaTemperature'));
  const lib = $('#libelle-style');
  if (lib) lib.textContent = t <= 0.25 ? 'Très sobre' : t <= 0.5 ? 'Équilibré' : t <= 0.75 ? 'Plutôt créatif' : 'Très créatif';
}

function marquerSale(oui = true) {
  reglagesSale = oui;
  $('#reglages-etat').textContent = oui ? 'Modifications non enregistrées' : '';
  $('#reglages-enregistrer').disabled = !oui;
  $('#reglages-annuler').hidden = !oui;
}

function dessinerReglages() {
  const { valeurs: v, secrets } = reglagesEtat;
  // Liste déroulante des modèles installés sur l'ordinateur (aucune saisie, donc aucune faute possible).
  const selectModele = (cle, libelle, aide, facultatif) => {
    const courant = String(v[cle] || '');
    const options = (facultatif ? ['<option value="">Aucun</option>'] : [])
      .concat((reglagesEtat.modeles || []).map((m) => `<option value="${esc(m)}" ${m === courant || `${m}` === `${courant}:latest` ? 'selected' : ''}>${esc(m)}</option>`));
    return `<label class="champ-f"><span>${libelle}</span><select data-k="${cle}" name="reglage-${cle}" autocomplete="off">${options.join('')}</select><small class="aide">${aide}</small></label>`;
  };
  const secret = (cle, libelle, aide) => `
    <label class="champ-f"><span>${libelle}</span>
      <input type="password" data-k="${cle}" autocomplete="new-password" placeholder="${secrets[cle] && !effacerSecrets.has(cle) ? 'Enregistré (laisser vide pour le conserver)' : ''}">
      ${secrets[cle] && !effacerSecrets.has(cle) ? `<small class="aide">Un mot de passe est déjà enregistré. <a href="#" data-effacer="${cle}">Le supprimer</a></small>` : (aide ? `<small class="aide">${aide}</small>` : '')}
    </label>`;
  $('#reglages-formulaire').innerHTML = `
  <nav class="reglages-nav" aria-label="Sections des réglages"><a href="#bloc-ia">Rédaction</a><a href="#bloc-envoi">Envoi</a><a href="#carte-comptes">Comptes</a><a href="#bloc-rythme">Rythme</a><a href="#carte-espace">Espace documents</a></nav>
  <section class="carte bloc-reglage" id="bloc-ia">
    <header><h2>Rédaction des lettres</h2><p>Les lettres sont écrites par une intelligence artificielle installée sur cet ordinateur : rien n'est envoyé sur Internet.</p></header>
    ${(reglagesEtat.modeles || []).length ? `
    <div class="grille-champs">
      ${selectModele('iaModele', 'Modèle principal', 'Il écrit les lettres de motivation.', false)}
      ${selectModele('iaModeleSecours', 'Modèle de secours', 'Facultatif. Il prend le relais si le modèle principal échoue ou si la lettre est refusée au contrôle.', true)}
      ${selectModele('iaModeleReponses', 'Modèle pour les réponses des cliniques', 'Facultatif. Il lit et classe les réponses reçues : un modèle plus léger suffit.', true)}
    </div>` : `
    <div class="avertissement">Aucun modèle d'IA trouvé : vérifiez qu'Ollama est lancé sur cet ordinateur, puis rechargez cette page.</div>
    <div class="grille-champs">${champR('iaModele', 'Modèle principal', 'text', `value="${esc(v.iaModele)}"`, 'Le nom du modèle installé sur cet ordinateur.')}</div>`}
    <div class="grille-champs">
      <label class="champ-f"><span>Style de rédaction : <b id="libelle-style"></b></span>
        <input type="range" data-k="iaTemperature" min="0" max="1" step="0.05" value="${v.iaTemperature}"><small class="aide">Plus c'est sobre, plus la lettre reste proche des documents du candidat.</small></label>
      ${champR('delaiMinutes', 'Temps d\'attente maximum pour une lettre (minutes)', 'number', `min="1" max="60" value="${Math.round(v.iaDelaiSecondes / 60) || 1}"`, 'Une IA installée sur l\'ordinateur peut demander plusieurs minutes.')}
    </div>
    <div class="sous-bloc">
      <h3>Sur quoi l'agent se base pour écrire la lettre</h3>
      <p class="aide">L'agent écrit la lettre de motivation, en allemand et sur une seule page, uniquement à partir de ces trois sources :</p>
      <ul class="liste-simple">
        <li><b>Le CV</b> du candidat : sa formation et son parcours.</li>
        <li><b>Les données personnelles</b> de la fiche : nom, prénom, date de naissance, nationalité, adresse, téléphone, e-mail.</li>
        <li><b>La fiche de motivation</b> : motivation, expérience en matière de soins, assistance pour l'immigration, place dans une école de formation, place dans une clinique.</li>
      </ul>
      <p class="aide">Il n'invente rien : une information absente de ces documents n'est jamais écrite. Le baccalauréat et le certificat de langue sont joints à l'e-mail mais ne servent pas à écrire la lettre.</p>
    </div>
    <div class="actions"><button type="button" class="secondaire" id="test-ia">Vérifier que l'IA répond</button><div class="resultat" id="res-ia"></div></div>
  </section>

  <section class="carte bloc-reglage" id="bloc-envoi">
    <header><h2>Envoi des e-mails</h2><p>Chaque candidat envoie ses candidatures depuis sa propre adresse e-mail, avec son mot de passe d'application : ils se règlent dans la fiche du candidat (onglet Messagerie). Les cliniques lui répondent directement et le logiciel lit les réponses dans sa boîte.</p></header>
    <div class="grille-champs">
      <label class="champ-f"><span>Messagerie utilisée par les candidats</span>
        <select data-k="messagerie"><option value="gmail">Gmail (Google)</option><option value="autre">Une autre messagerie</option></select></label>
    </div>
    <div class="grille-champs" data-si="messagerie=autre">
      ${champR('smtpHote', 'Serveur d\'envoi', 'text', `value="${esc(v.smtpHote)}" placeholder="smtp.exemple.com"`)}
      ${champR('smtpPort', 'Port d\'envoi', 'number', `value="${esc(v.smtpPort)}" min="1" max="65535"`)}
      ${champR('imapHote', 'Serveur de réception', 'text', `value="${esc(v.imapHote)}" placeholder="imap.exemple.com"`)}
      ${champR('imapPort', 'Port de réception', 'number', `value="${esc(v.imapPort)}" min="1" max="65535"`)}
      <label class="case pleine"><input type="checkbox" data-k="smtpSecurise" ${v.smtpSecurise ? 'checked' : ''}> Utiliser une connexion sécurisée (recommandé)</label>
    </div>
  </section>

  <section class="carte bloc-reglage" id="carte-comptes">
    <header><h2>Comptes</h2><p>Qui peut utiliser le logiciel. L'administrateur a accès à tout, y compris aux Réglages ; le travailleur à toutes les pages sauf les Réglages.</p></header>
    <div id="comptes-liste"></div>
    <div class="sous-bloc">
      <h3>Ajouter un compte</h3>
      <div class="ligne-champs quatre">
        <label class="champ-f"><span>Nom d'utilisateur</span><input type="text" id="compte-nom" name="nouveau-compte-nom" autocomplete="off" readonly onfocus="this.removeAttribute('readonly')" placeholder="Prénom Nom"></label>
        <label class="champ-f"><span>Mot de passe <small>(8 caractères au moins)</small></span><input type="password" id="compte-mdp" autocomplete="new-password"></label>
        <label class="champ-f"><span>Type de compte</span><select id="compte-role"><option value="travailleur">Travailleur</option><option value="admin">Administrateur</option></select></label>
        <button type="button" class="principal" id="compte-ajouter">Ajouter le compte</button>
      </div>
    </div>
    <div class="sous-bloc">
      <h3>Mon mot de passe</h3>
      <div class="ligne-champs trois">
        <label class="champ-f"><span>Mot de passe actuel</span><input type="password" id="mdp-ancien" autocomplete="current-password"></label>
        <label class="champ-f"><span>Nouveau mot de passe <small>(8 caractères au moins)</small></span><input type="password" id="mdp-nouveau" autocomplete="new-password"></label>
        <button type="button" class="secondaire" id="mdp-changer">Changer mon mot de passe</button>
      </div>
    </div>
  </section>

  <section class="carte bloc-reglage" id="bloc-rythme">
    <header><h2>Rythme des envois</h2><p>Ces limites protègent votre messagerie contre le blocage pour « spam ».</p></header>
    <div class="grille-champs">
      ${champR('pauseSecondes', 'Délai entre deux e-mails (secondes)', 'number', `value="${esc(v.pauseSecondes)}" min="0" max="600"`, 'Conseillé : 30 secondes.')}
      ${champR('limiteJour', 'Nombre maximum d\'e-mails par jour et par candidat', 'number', `value="${esc(v.limiteJour)}" min="1" max="2000"`, 'Compté séparément pour chaque candidat (chacun envoie depuis sa propre boîte Gmail). Gmail bloque au-delà d\'environ 500 par jour.')}
      ${champR('verifMinutes', 'Lire les réponses des cliniques toutes les (minutes)', 'number', `value="${esc(v.verifMinutes)}" min="1" max="1440"`, 'Les réponses sont lues dans la boîte de chaque candidat.')}
    </div>
  </section>

  <section class="carte bloc-reglage" id="carte-espace">
    <header><h2>Espace documents</h2><p>Les documents des candidats (CV, certificats) et les lettres envoyées sont copiés sur notre espace en ligne, pour les retrouver depuis un autre poste.</p></header>
    <div id="espace-etat" class="drive-etat"></div>
    <div class="grille-champs">
      <label class="case pleine"><input type="checkbox" data-k="espaceAuto" ${v.espaceAuto ? 'checked' : ''}> Copier automatiquement, quelques instants après chaque modification</label>
    </div>
    <p class="aide">Vos mots de passe et réglages restent sur cet ordinateur : ils ne sont jamais copiés sur l'espace documents.</p>
  </section>

  <section class="carte bloc-reglage">
    <details class="avance"><summary>Options avancées</summary>
      <div class="grille-champs">${champR('dossierCandidats', 'Dossier où sont rangés les candidats', 'text', `value="${esc(v.dossierCandidats)}"`, 'Un dossier par candidat. Ne changez cela que si vous savez ce que vous faites.')}</div>
    </details>
  </section>`;

  // Valeurs des champs à choix
  for (const k of []) {
    const r = $(`[data-k="${k}"][value="${String(v[k])}"]`, $('#reglages-formulaire'));
    if (r) r.checked = true;
  }
  $('[data-k="messagerie"]').value = v.messagerie;
  visibilitesR();
  brancherReglages();
}

let espaceMinuteur = null;
function dateEspace(iso) { try { return new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' }); } catch { return ''; } }
async function rafraichirEspace() {
  const zone = $('#espace-etat');
  if (!zone) { clearInterval(espaceMinuteur); espaceMinuteur = null; return; }
  let d;
  try { d = await api('GET', '/api/espace'); } catch { return; }
  const sy = d.synchro;
  let detail = '';
  if (sy.actif) {
    const pct = sy.total ? Math.min(100, Math.round((sy.fait / sy.total) * 100)) : 0;
    detail = `<div class="chargement"><span class="rond"></span> ${esc(sy.etape || 'Copie en cours…')}${sy.total ? ` (${sy.fait}/${sy.total} · ${pct} %)` : ''}</div>`
      + (sy.total ? `<div class="barre-prog"><div style="width:${pct}%"></div></div>` : '');
  }
  else if (sy.derniere) detail = `<div class="${sy.derniere.ok ? 'resultat-ok' : 'erreur-boite'}">Dernière copie le ${esc(dateEspace(sy.derniere.date))} : ${esc(sy.derniere.resume || '')}</div>`;
  else detail = '<p class="aide">Aucune copie effectuée pour l\'instant.</p>';
  const boutons = `<button type="button" class="secondaire" data-espace="synchroniser" ${sy.actif ? 'disabled' : ''}>Copier maintenant</button>`;
  const html = `${detail}<div class="actions">${boutons}</div>`;
  if (zone.dataset.rendu !== html) { zone.dataset.rendu = html; zone.innerHTML = html; }
}
function brancherEspace() {
  const zone = $('#espace-etat');
  zone.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-espace]');
    if (!b || b.disabled) return;
    try {
      await api('POST', '/api/espace/synchroniser');
    } catch (err) { message(err.message, 'erreur'); }
    rafraichirEspace();
  });
  rafraichirEspace();
  clearInterval(espaceMinuteur);
  espaceMinuteur = setInterval(rafraichirEspace, 1500);
}

// ----- Comptes utilisateurs (administrateur) -----
async function chargerComptes() {
  const zone = $('#comptes-liste');
  if (!zone) return;
  let d;
  try { d = await api('GET', '/api/utilisateurs'); } catch (e) { return; }
  zone.innerHTML = `<ul class="liste-comptes">${d.utilisateurs.map((u) => `<li class="${u.actif ? '' : 'compte-inactif'}">
    <span class="initiale" aria-hidden="true">${esc(u.nom.trim().charAt(0).toUpperCase())}</span>
    <span class="compte-nom"><b>${esc(u.nom)}</b>${u.id === utilisateurCourant?.id ? ' <small class="aide">(vous)</small>' : ''}</span>
    <span class="pastille ${u.role === 'admin' ? 'ok' : 'neutre'}">${esc(d.roles[u.role])}</span>
    <span class="pastille ${u.actif ? 'ok' : 'neutre'}">${u.actif ? 'Actif' : 'Désactivé'}</span>
    <span class="compte-actions">
      <button class="mini" data-compte-mdp="${esc(u.id)}">Nouveau mot de passe</button>
      <button class="mini" data-compte-role="${esc(u.id)}" data-role="${u.role === 'admin' ? 'travailleur' : 'admin'}">Devenir ${u.role === 'admin' ? 'travailleur' : 'administrateur'}</button>
      ${u.id === utilisateurCourant?.id ? '' : `<button class="mini danger" data-compte-actif="${esc(u.id)}" data-actif="${u.actif ? 'non' : 'oui'}">${u.actif ? 'Désactiver' : 'Réactiver'}</button>`}
    </span></li>`).join('')}</ul>`;
}
function brancherComptes() {
  chargerComptes();
  const zone = $('#carte-comptes');
  zone.addEventListener('click', async (e) => {
    try {
      const mdp = e.target.closest('[data-compte-mdp]');
      const role = e.target.closest('[data-compte-role]');
      const actif = e.target.closest('[data-compte-actif]');
      if (mdp) {
        const saisi = await demanderTexte({ titre: 'Nouveau mot de passe', texte: 'Saisissez le nouveau mot de passe de ce compte (8 caractères au moins). La personne sera déconnectée.', champ: 'Nouveau mot de passe', type: 'password' });
        if (saisi === null) return;
        await api('PUT', `/api/utilisateurs/${encodeURIComponent(mdp.dataset.compteMdp)}`, { motDePasse: saisi });
        message('Mot de passe changé.');
      } else if (role) {
        await api('PUT', `/api/utilisateurs/${encodeURIComponent(role.dataset.compteRole)}`, { role: role.dataset.role });
        message('Type de compte modifié.');
      } else if (actif) {
        await api('PUT', `/api/utilisateurs/${encodeURIComponent(actif.dataset.compteActif)}`, { actif: actif.dataset.actif === 'oui' });
        message(actif.dataset.actif === 'oui' ? 'Compte réactivé.' : 'Compte désactivé.');
      } else if (e.target.id === 'compte-ajouter') {
        await api('POST', '/api/utilisateurs', { nom: $('#compte-nom').value, motDePasse: $('#compte-mdp').value, role: $('#compte-role').value });
        $('#compte-nom').value = ''; $('#compte-mdp').value = '';
        message('Compte ajouté.');
      } else if (e.target.id === 'mdp-changer') {
        await api('POST', '/api/auth/mot-de-passe', { ancien: $('#mdp-ancien').value, nouveau: $('#mdp-nouveau').value });
        $('#mdp-ancien').value = ''; $('#mdp-nouveau').value = '';
        message('Votre mot de passe a été changé.');
      } else return;
      await chargerComptes();
    } catch (err) { echec(err); }
  });
}

function brancherReglages() {
  brancherEspace();
  brancherComptes();
  const f = $('#reglages-formulaire');
  if (!f.dataset.ecoute) { // écouteurs posés une seule fois (le formulaire est redessiné)
    f.dataset.ecoute = '1';
    const modif = (e) => { if (e.target.closest('#carte-comptes')) return; visibilitesR(); marquerSale(); };
    f.addEventListener('input', modif);
    f.addEventListener('change', modif);
  }
  $$('[data-effacer]', f).forEach((a) => a.addEventListener('click', (e) => {
    e.preventDefault();
    effacerSecrets.add(a.dataset.effacer);
    reglagesEtat.secrets[a.dataset.effacer] = true;
    dessinerReglages();
    marquerSale();
  }));
  $('#test-ia').addEventListener('click', (e) => testerApresSauvegarde(e.target, '#res-ia', '/api/tester/ia', null, (r) =>
    `<div class="resultat-ok">Ça fonctionne : ${esc(r.fournisseur)}${r.modele ? ` (${esc(r.modele)})` : ''}, réponse en ${Math.max(1, Math.round(r.duree / 1000))} s.<br>« ${esc(r.reponse)} »</div>`));
}

function lireFormulaireReglages() {
  const o = {};
  for (const el of $$('[data-k]', $('#reglages-formulaire'))) {
    const k = el.dataset.k;
    if (el.type === 'radio') { if (el.checked) o[k] = el.value; }
    else if (el.type === 'checkbox') o[k] = el.checked;
    else if (el.type === 'number' || el.type === 'range') o[k] = el.value === '' ? '' : Number(el.value);
    else o[k] = el.value;
  }
  o.iaDelaiSecondes = Math.round(Number(valeurR('delaiMinutes') || 3) * 60);
  delete o.delaiMinutes;
  o.repondreAuCandidat = String(o.repondreAuCandidat) === 'true';
  if (effacerSecrets.size) o.effacer = [...effacerSecrets];
  return o;
}

async function enregistrerReglages() {
  const corps = lireFormulaireReglages();
  const d = await api('PUT', '/api/reglages', corps);
  reglagesEtat = { valeurs: d.valeurs, secrets: d.secrets, modeles: reglagesEtat.modeles };
  effacerSecrets.clear();
  majBadge(d.mode);
  dessinerReglages();
  marquerSale(false);
  return true;
}

async function testerApresSauvegarde(bouton, sortie, url, corps, rendu) {
  const zone = $(sortie);
  zone.innerHTML = '<span class="chargement"><span class="rond"></span> Test en cours…</span>';
  await enAttente(bouton, async () => {
    try {
      if (reglagesSale && !(await enregistrerReglages())) { zone.innerHTML = ''; return; }
      zone.innerHTML = '<span class="chargement"><span class="rond"></span> Test en cours…</span>';
      zone.innerHTML = rendu(await api('POST', url, corps));
    } catch (e) { zone.innerHTML = `<div class="erreur-boite">Ça ne fonctionne pas : ${esc(e.message)}</div>`; }
  });
}

async function vueReglages() {
  try {
    const d = await api('GET', '/api/reglages');
    const m = await api('GET', '/api/ia/modeles').catch(() => ({ modeles: [] }));
    reglagesEtat = { valeurs: d.valeurs, secrets: d.secrets, modeles: m.modeles };
    effacerSecrets.clear();
    majBadge(d.mode);
    dessinerReglages();
    marquerSale(false);
    // Si le modèle enregistré n'existe pas sur l'ordinateur, la liste propose un modèle valide : à enregistrer.
    const choixModele = $('select[data-k="iaModele"]');
    if (choixModele && ![choixModele.value, `${choixModele.value}:latest`].includes(d.valeurs.iaModele) && choixModele.value !== d.valeurs.iaModele) marquerSale(true);
  } catch (e) { echec(e); }
}
$('#reglages-enregistrer').addEventListener('click', async (e) => {
  await enAttente(e.target, async () => { if (await enregistrerReglages()) message('Réglages enregistrés.'); });
  marquerSale(reglagesSale); // le bouton reste grisé tant qu'il n'y a rien à enregistrer
});
$('#reglages-annuler').addEventListener('click', vueReglages);
vues.reglages = vueReglages;

// =====================================================================
// Écran : Cliniques (ajout, modification, suppression)
// =====================================================================
let listeCliniques = [];
const sansAccent = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

// Affiche l'une des sous-pages de Cliniques : liste, ajouter (ou modifier), importer.
// « menu » : la ligne du menu à allumer (la modification d'une clinique garde « Liste des cliniques »).
function afficherSousClinique(nom, menu = nom) {
  $('#clinique-detail').hidden = true;
  $$('#vue-cliniques .panneau-cli').forEach((p) => { p.hidden = p.id !== `cliniques-${nom}`; });
  marquerMenu('cliniques', menu);
  window.scrollTo({ top: 0 });
}
async function vueCliniques(sous) {
  if (sous === 'ajouter') formulaireClinique();
  else if (sous) afficherSousClinique(sous);
  try {
    const d = await api('GET', '/api/cliniques');
    majBadge(d.mode);
    listeCliniques = d.cliniques;
    dessinerGestionCliniques();
  } catch (e) { echec(e); }
}

function dessinerGestionCliniques() {
  const q = sansAccent($('#recherche-clinique').value);
  const total = listeCliniques.length;
  const actives = listeCliniques.filter((c) => c.actif).length;
  $('#cliniques-resume').textContent = total
    ? `${total} clinique${total > 1 ? 's' : ''}, dont ${actives} qui reçoi${actives > 1 ? 'vent' : 't'} les candidatures`
    : 'Aucune clinique pour le moment';
  const lignes = listeCliniques.filter((c) => !q || sansAccent([c.nom, c.ville, c.email, c.contact].join(' ')).includes(q));
  const table = $('#table-gestion-cliniques');
  if (!total) {
    table.innerHTML = '<tbody><tr><td><div class="vide-grand"><h2>Aucune clinique</h2><p>Ajoutez les cliniques à qui envoyer les candidatures : nom et adresse e-mail suffisent.</p></div></td></tr></tbody>';
    return;
  }
  table.innerHTML = `
    <thead><tr><th class="num">N°</th><th>Clinique</th><th>E-mail</th><th>Ville</th><th>Contact</th><th class="num">Envoyées</th><th>Statut</th><th></th></tr></thead>
    <tbody>${lignes.map((c) => `<tr class="${c.actif ? '' : 'inactive'}">
      <td class="num">${listeCliniques.indexOf(c) + 1}</td>
      <td title="${esc([c.adresse, c.notes].filter(Boolean).join(' — '))}"><a href="#" class="lien-detail" data-detail="${esc(c.id)}"><b>${esc(c.nom)}</b></a></td>
      <td>${esc(c.email)}${c.valide ? '' : ' <span class="pastille ko">invalide</span>'}${c.telephone ? `<br><small class="aide">${esc(c.telephone)}</small>` : ''}</td>
      <td>${esc(c.ville)}</td><td>${esc(c.contact)}</td>
      <td class="num">${c.nbEnvois || 0}</td>
      <td><span class="pastille ${c.actif ? 'ok' : 'neutre'}">${c.actif ? 'Active' : 'Gelée'}</span></td>
      <td class="actions-ligne"><button class="secondaire" data-modifier="${esc(c.id)}">Modifier</button><button class="secondaire" data-geler="${esc(c.id)}">${c.actif ? 'Geler' : 'Réactiver'}</button><button class="secondaire danger" data-supprimer="${esc(c.id)}">Supprimer</button></td>
    </tr>`).join('') || '<tr><td colspan="8" class="vide">Aucune clinique ne correspond à la recherche.</td></tr>'}</tbody>`;
}

function formulaireClinique(c = null) {
  const zone = $('#form-clinique');
  const v = (k) => esc(c?.[k] || '');
  afficherSousClinique('ajouter', c ? 'liste' : 'ajouter');
  $('#cli-form-titre').textContent = c ? `Modifier la clinique « ${c.nom} »` : 'Ajouter une clinique';
  zone.innerHTML = `
    <form class="formulaire-candidat" id="form-clinique-saisie" autocomplete="off">
      <div class="grille-champs">
        <label class="champ-f"><span class="requis">Nom de la clinique</span><input type="text" id="c-nom" required value="${v('nom')}" placeholder="Klinikum Beispiel"></label>
        <label class="champ-f"><span class="requis">Adresse e-mail</span><input type="email" id="c-email" required value="${v('email')}" placeholder="bewerbung@klinikum-beispiel.de"></label>
        <label class="champ-f"><span>Ville</span><input type="text" id="c-ville" value="${v('ville')}" placeholder="Hambourg"></label>
        <label class="champ-f"><span>Personne à contacter <small>(facultatif)</small></span><input type="text" id="c-contact" value="${v('contact')}" placeholder="Frau Schmidt"></label>
        <label class="champ-f"><span>Téléphone</span><input type="tel" id="c-telephone" value="${v('telephone')}"></label>
        <label class="champ-f"><span>Adresse postale</span><input type="text" id="c-adresse" value="${v('adresse')}"></label>
        <label class="champ-f pleine"><span>Notes</span><textarea id="c-notes" rows="2" placeholder="Ex. : a demandé à être contactée par e-mail uniquement">${v('notes')}</textarea></label>
        <label class="case pleine"><input type="checkbox" id="c-actif" ${c?.actif === false ? '' : 'checked'}> Envoyer les candidatures à cette clinique <small class="aide">(décochez pour la geler : elle ne reçoit plus rien, sans être supprimée)</small></label>
      </div>
      <div class="actions" style="justify-content:flex-end">
        <button type="button" id="c-annuler">Annuler</button>
        <button type="submit" class="principal" id="c-enregistrer">${c ? 'Enregistrer les modifications' : 'Ajouter la clinique'}</button>
      </div>
    </form>`;
  $('#c-nom').focus();
  $('#c-annuler').addEventListener('click', () => afficherSousClinique('liste'));
  $('#form-clinique-saisie').addEventListener('submit', async (e) => {
    e.preventDefault();
    const corps = {
      nom: $('#c-nom').value, email: $('#c-email').value, ville: $('#c-ville').value, contact: $('#c-contact').value,
      telephone: $('#c-telephone').value, adresse: $('#c-adresse').value, notes: $('#c-notes').value, actif: $('#c-actif').checked,
    };
    const bouton = $('#c-enregistrer');
    bouton.disabled = true;
    try {
      await api(c ? 'PUT' : 'POST', c ? `/api/cliniques/${encodeURIComponent(c.id)}` : '/api/cliniques', corps);
      message(c ? 'Clinique modifiée.' : `Clinique « ${corps.nom.trim()} » ajoutée.`);
      await vueCliniques('liste');
    } catch (err) { echec(err); bouton.disabled = false; }
  });
}
$('#recherche-clinique').addEventListener('input', dessinerGestionCliniques);
// ----- Page détail d'une clinique -----
async function ouvrirClinique(id) {
  const zone = $('#clinique-detail');
  let d;
  try { d = await api('GET', `/api/cliniques/${encodeURIComponent(id)}/detail`); } catch (e) { echec(e); return; }
  const c = d.clinique;
  const t = d.total;
  const ligneInfo = (titre, valeur) => valeur ? `<div class="info"><span>${titre}</span><b>${esc(valeur)}</b></div>` : '';
  $$('#vue-cliniques .panneau-cli').forEach((p) => { p.hidden = true; });
  zone.hidden = false;
  zone.innerHTML = `
    <button type="button" class="secondaire retour" id="clinique-retour">Retour aux cliniques</button>
    <div class="titre-ligne">
      <div><h2 class="titre-page">${esc(c.nom)} <span class="pastille ${c.actif ? 'ok' : 'neutre'}">${c.actif ? 'Active' : 'Gelée'}</span></h2>
        <p class="aide">${esc([c.ville, c.email].filter(Boolean).join(' · '))}</p></div>
      <div class="boutons"><button class="secondaire" id="clinique-modifier">Modifier</button>
        <button class="secondaire" id="clinique-activer">${c.actif ? 'Geler' : 'Réactiver'}</button></div>
    </div>
    <div class="tuiles">
      <div class="tuile"><div class="valeur">${t.envoyees}</div><div class="titre">Candidatures envoyées</div><div class="precis">${t.candidats} candidat${t.candidats > 1 ? 's' : ''}</div></div>
      <div class="tuile bleu"><div class="valeur">${t.reponses}</div><div class="titre">Réponses reçues</div><div class="precis">hors accusés de réception</div></div>
      <div class="tuile vert"><div class="valeur">${t.entretiens}</div><div class="titre">Entretiens proposés</div><div class="precis">&nbsp;</div></div>
      <div class="tuile"><div class="valeur" style="font-size:1.1rem">${t.dernier ? esc(dateHeure(t.dernier)) : '—'}</div><div class="titre">Dernier envoi</div><div class="precis">&nbsp;</div></div>
    </div>
    <div class="carte">
      <h2>Informations</h2>
      <div class="infos-grille">${ligneInfo('Adresse e-mail', c.email)}${ligneInfo('Ville', c.ville)}${ligneInfo('Personne à contacter', c.contact)}${ligneInfo('Téléphone', c.telephone)}${ligneInfo('Adresse postale', c.adresse)}${ligneInfo('Notes', c.notes)}</div>
    </div>
    <div class="carte">
      <h2>Candidatures envoyées et réponses</h2>
      ${d.lignes.length ? `<div class="tableau-scroll"><table class="table-candidats">
        <thead><tr><th>Candidat</th><th>Phase</th><th>Date</th><th>État</th><th>Réponse de la clinique</th></tr></thead>
        <tbody>${d.lignes.map((l) => `<tr>
          <td><b>${esc(l.candidatNom)}</b></td><td>${esc(l.phase)}</td><td>${esc(dateHeure(l.date))}${l.lettre ? `<br><a href="/api/envois/${encodeURIComponent(l.envoiId)}/lettre.pdf" target="_blank" rel="noopener">Lettre envoyée (PDF)</a>` : ''}</td>
          <td><span class="pastille ${l.statut === 'envoye' ? 'ok' : 'ko'}">${l.statut === 'envoye' ? 'Envoyée' : 'Échec'}</span>${l.erreur ? `<br><small class="aide">${esc(l.erreur)}</small>` : ''}</td>
          <td>${l.reponse ? `<span class="pastille ${l.reponse.categorie === 'Entretien proposé' ? 'ok' : l.reponse.categorie === 'Refus' ? 'ko' : 'neutre'}">${esc(l.reponse.categorie)}</span> <small class="aide">${esc(l.reponse.resume || l.reponse.extrait || '')}</small>` : '<small class="aide">Pas de réponse</small>'}</td></tr>`).join('')}</tbody></table></div>`
        : '<p class="vide">Aucune candidature n\'a encore été envoyée à cette clinique.</p>'}
    </div>`;
  $('#clinique-retour').addEventListener('click', () => afficherSousClinique('liste'));
  $('#clinique-modifier').addEventListener('click', () => formulaireClinique(c));
  $('#clinique-activer').addEventListener('click', async () => {
    if (await gelerClinique(c)) await ouvrirClinique(c.id);
  });
  window.scrollTo({ top: 0 });
}

// Geler une clinique : elle ne reçoit plus de candidatures (elle reste dans la liste, avec son historique).
// « Réactiver » la rétablit. Renvoie true si le changement a été fait.
async function gelerClinique(c) {
  if (c.actif && !(await confirmer({ titre: `Geler « ${c.nom} » ?`, texte: 'Elle ne recevra plus de candidatures et ne sera plus proposée dans les nouvelles phases. Ses candidatures déjà envoyées restent dans l\'historique. Vous pourrez la réactiver à tout moment.', ok: 'Geler' }))) return false;
  try {
    await api('PUT', `/api/cliniques/${encodeURIComponent(c.id)}`, { ...c, actif: !c.actif });
    message(c.actif ? `« ${c.nom} » est gelée.` : `« ${c.nom} » est réactivée.`);
    await vueCliniques();
    return true;
  } catch (err) { echec(err); return false; }
}
$('#table-gestion-cliniques').addEventListener('click', async (e) => {
  const det = e.target.closest('[data-detail]');
  if (det) { e.preventDefault(); await ouvrirClinique(det.dataset.detail); return; }
  const gel = e.target.closest('[data-geler]');
  if (gel) { const c = listeCliniques.find((x) => x.id === gel.dataset.geler); if (c) await enAttente(gel, () => gelerClinique(c)); return; }
  const mod = e.target.closest('[data-modifier]');
  const sup = e.target.closest('[data-supprimer]');
  if (mod) formulaireClinique(listeCliniques.find((x) => x.id === mod.dataset.modifier));
  if (sup) {
    const c = listeCliniques.find((x) => x.id === sup.dataset.supprimer);
    if (!c || !(await confirmer({ titre: `Supprimer « ${c.nom} » ?`, texte: 'Les candidatures déjà envoyées à cette clinique restent dans l\'historique.', ok: 'Supprimer', danger: true }))) return;
    try { await api('DELETE', `/api/cliniques/${encodeURIComponent(c.id)}`); message('Clinique supprimée.'); await vueCliniques(); } catch (err) { echec(err); }
  }
});
$('#btn-import').addEventListener('click', () => {
  const entree = document.createElement('input');
  entree.type = 'file';
  entree.accept = '.xlsx,.xls,.csv';
  entree.addEventListener('change', async () => {
    const f = entree.files[0];
    if (!f) return;
    try {
      const rep = await fetch('/api/cliniques/import', { method: 'POST', headers: { 'Content-Type': 'application/octet-stream' }, body: f });
      const d = await rep.json().catch(() => ({}));
      if (!rep.ok) throw new Error(d.erreur || `Erreur ${rep.status}`);
      message(`${d.ajoutees} clinique${d.ajoutees > 1 ? 's' : ''} ajoutée${d.ajoutees > 1 ? 's' : ''}${d.ignorees.length ? `, ${d.ignorees.length} ignorée${d.ignorees.length > 1 ? 's' : ''} (${d.ignorees.slice(0, 2).join(' ; ')}${d.ignorees.length > 2 ? '…' : ''})` : ''}.`, d.ajoutees ? 'ok' : 'erreur');
      await vueCliniques('liste');
    } catch (err) { echec(err); }
  });
  entree.click();
});
vues.cliniques = vueCliniques;

// ---------- Démarrage ----------
demarrerApplication();


// =====================================================================
// Menu hamburger (petits écrans)
// =====================================================================
(() => {
  const menu = $('.menu');
  const bouton = $('#btn-menu');
  const fermer = () => { menu.classList.remove('ouvert'); bouton.setAttribute('aria-expanded', 'false'); bouton.setAttribute('aria-label', 'Ouvrir le menu'); };
  bouton.addEventListener('click', () => {
    const ouvert = menu.classList.toggle('ouvert');
    bouton.setAttribute('aria-expanded', String(ouvert));
    bouton.setAttribute('aria-label', ouvert ? 'Fermer le menu' : 'Ouvrir le menu');
  });
  $('#onglets').addEventListener('click', (e) => { if (e.target.closest('[data-vue]')) fermer(); }); // on choisit une page : le menu se referme
  window.addEventListener('resize', () => { if (window.innerWidth > 900) fermer(); });
})();

// =====================================================================
// Barre de chargement de la rédaction par l'IA
// =====================================================================
const duree = (s) => (s >= 60 ? `${Math.floor(s / 60)} min ${String(s % 60).padStart(2, '0')} s` : `${s} s`);
let iaTimer = null;
let iaEtaitActif = false;

async function majBarreIA() {
  let p;
  try { p = await api('GET', '/api/ia/progression'); } catch { return; }
  // Une rédaction démarre, se termine ou passe au candidat suivant : on rafraîchit la liste (et la fiche ouverte).
  iaActif = !!p.actif; iaCandidat = p.candidat || ''; iaPourcent = iaActif ? Math.round(p.pourcent || 0) : 0;
  const signature = `${iaActif}|${iaCandidat}|${p.debut || ''}`;
  if (signature !== iaSignature) {
    const premier = !iaSignature, ancien = iaSignature.split('|')[1] || '';
    iaSignature = signature; iaEtaitActif = iaActif;
    const nomFiche = (candidats.find((x) => x.id === choisi) || {}).nom;
    if (!premier || iaActif) chargerCandidats({ detail: !!nomFiche && (nomFiche === ancien || nomFiche === iaCandidat) });
  }
  // Barres de progression de la ligne du candidat et de sa fiche.
  $$('[data-prog-ia]').forEach((el) => {
    if (el.dataset.progIa && el.dataset.progIa !== iaCandidat) return; // barre d'un autre candidat (en file d'attente)
    const barre = el.querySelector('.barre-prog > div'); if (barre) barre.style.width = `${iaPourcent}%`;
    const txt = el.querySelector('small'); if (txt) txt.textContent = `${iaPourcent} %`;
  });
  const zone = $('#bandeau-ia');
  const termine = p.etape === 'termine' || p.etape === 'erreur';
  const recent = termine && p.ageFin !== null && p.ageFin < 12; // le résultat reste affiché quelques secondes
  if (!p.actif && !recent) { zone.hidden = true; return; }
  zone.hidden = false;
  zone.className = `bandeau-ia${p.etape === 'termine' ? ' ok' : p.etape === 'erreur' ? ' ko' : ''}`;
  const titre = $('#bia-titre'), detail = $('#bia-detail');
  if (p.etape === 'termine') {
    titre.textContent = `La lettre de ${p.candidat} est rédigée`;
    detail.textContent = `Terminé en ${duree(p.secondes)}. Relisez-la avant de la valider.`;
  } else if (p.etape === 'erreur') {
    titre.textContent = /arrêtée à votre demande/.test(p.erreur || '') ? `Rédaction de la lettre de ${p.candidat} arrêtée` : `La rédaction de la lettre de ${p.candidat} a échoué`;
    detail.textContent = p.erreur;
  } else {
    titre.textContent = `L'IA rédige la lettre de motivation de ${p.candidat}`;
    detail.textContent = p.etape === 'preparation'
      ? (p.tentative > 1 ? 'Préparation de la nouvelle tentative…' : 'Lecture des documents et préparation de la demande à l\'IA…')
      : `Rédaction en cours avec ${p.modele}${p.tentative > 1 ? ' (seconde tentative)' : ''}`;
  }
  $('#bia-barre').style.width = `${p.pourcent}%`;
  $('#bia-pourcent').innerHTML = `<b>${p.pourcent} %</b>`;
  $('#bia-temps').textContent = p.actif
    ? `Écoulé : ${duree(p.secondes)}${p.restant != null ? ` · Temps restant estimé : environ ${duree(Math.max(5, Math.round(p.restant / 5) * 5))}` : ''}`
    : '';
  $('#bia-conseil').textContent = p.actif ? 'Gardez cette page ouverte : la rédaction peut prendre plusieurs minutes.' : '';
  $('#bia-arreter').hidden = !p.actif;
}
// « Arrêter la rédaction » : l'IA s'arrête tout de suite, rien n'est enregistré, la file est vidée.
$('#bia-arreter').addEventListener('click', () => arreterRedaction());
async function arreterRedaction() {
  if (!(await confirmer({ titre: 'Arrêter la rédaction ?', texte: 'La lettre en cours n' + "'" + 'est pas enregistrée (l' + "'" + 'ancienne lettre, s' + "'" + 'il y en a une, est conservée). Les lettres en attente ne seront pas rédigées non plus.', ok: 'Arrêter', danger: true }))) return;
  try { await api('POST', '/api/ia/arreter'); } catch (e) { echec(e); return; }
  message('Rédaction arrêtée.');
  fileRedaction = [];
  majBarreIA();
  if (typeof chargerCandidats === 'function') chargerCandidats();
}
// Surveillance permanente, plus rapide quand une rédaction est en cours.
function surveillerIA() {
  clearTimeout(iaTimer);
  majBarreIA().finally(() => { iaTimer = setTimeout(surveillerIA, $('#bandeau-ia').hidden ? 2500 : 1200); });
}
surveillerIA();

// =====================================================================
// Charger le modèle d'IA en mémoire sans rédiger de lettre (ex. avant une démonstration), accessible
// à tous les comptes : la première lettre d'une phase démarre alors tout de suite, sans temps de
// chargement du modèle.
// =====================================================================
async function rafraichirIaEtat() {
  // Point vert sur le bouton quand le modèle est chargé, rouge sinon (plus de texte sous le bouton).
  let d;
  try { d = await api('GET', '/api/ia/etat'); } catch { return; }
  const bouton = $('#btn-charger-ia');
  bouton.classList.toggle('ia-on', !!d.actif);
  bouton.classList.toggle('ia-off', !d.actif);
  bouton.title = d.actif ? `Modèle actif (${d.modele})` : 'Modèle non chargé : la 1re lettre sera plus lente';
}
setInterval(rafraichirIaEtat, 3000);
rafraichirIaEtat();
$('#btn-charger-ia').addEventListener('click', async (e) => {
  await enAttente(e.target, async () => {
    try {
      const d = await api('POST', '/api/ia/charger');
      message(`Modèle chargé en ${Math.max(1, Math.round(d.duree / 1000))} s. Il est prêt à rédiger immédiatement.`);
      await rafraichirIaEtat();
    } catch (err) { echec(err); }
  });
});

// =====================================================================
// Mise à jour de l'application (accessible à tous les comptes, pas seulement l'administrateur :
// chaque poste doit pouvoir se mettre à jour lui-même sans passer par un terminal)
// =====================================================================
// Version du logiciel installée sur ce poste (affichée sous le bouton de mise à jour).
let versionApp = null;
const texteVersion = (v) => `Version ${v.version}${v.date ? ` · ${new Date(`${v.date}T12:00:00`).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' })}` : ''}`;
function signalerEssai() {
  document.body.insertAdjacentHTML('beforeend', '<div class="bandeau-essai">Version d\'essai : données sur cet ordinateur, aucun e-mail envoyé</div>');
  $('#btn-maj').hidden = true;
}
async function afficherVersion() {
  try { versionApp = await (await fetch('/api/version')).json(); $('#version-app').textContent = texteVersion(versionApp); if (versionApp.essai) signalerEssai(); } catch { /* sans gravité */ }
}
afficherVersion();

$('#btn-maj').addEventListener('click', async () => {
  const ok = await confirmer({
    titre: 'Mettre à jour l\'application ?',
    texte: `${versionApp ? `Version actuelle de ce poste : ${versionApp.version}. ` : ''}La dernière version est téléchargée puis installée sur cet ordinateur (plusieurs dizaines de secondes selon la connexion). Vos candidats, vos documents et vos réglages ne sont pas touchés. La page se recharge automatiquement une fois terminé.`,
    ok: 'Mettre à jour',
  });
  if (!ok) return;
  const bouton = $('#btn-maj');
  const ancien = bouton.textContent;
  bouton.disabled = true;
  bouton.textContent = 'Mise à jour en cours…';
  try {
    const r = await api('POST', '/api/mise-a-jour');
    const avant = versionApp ? versionApp.version : '';
    bouton.textContent = r.version && r.version.version !== avant ? `Version ${r.version.version} installée, relancement…` : 'Déjà à jour, relancement…';
    setTimeout(() => location.reload(), 2000);
  } catch (e) {
    echec(e);
    bouton.disabled = false;
    bouton.textContent = ancien;
  }
});

// =====================================================================
// Quitter l'application (arrête aussi le mode automatique)
// =====================================================================
$('#btn-quitter').addEventListener('click', async () => {
  const ok = await confirmer({
    titre: 'Quitter l\'application ?',
    texte: 'Si une phase de candidature est en cours, elle sera interrompue (vous pourrez la reprendre plus tard : les cliniques déjà contactées seront ignorées).\n\nFermer simplement la fenêtre ne coupe pas le travail de l\'agent ; « Quitter » arrête tout.',
    ok: 'Quitter', danger: true,
  });
  if (!ok) return;
  try {
    let rep = await fetch('/api/arreter', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
    if (rep.status === 409) {
      const d = await rep.json().catch(() => ({}));
      const encore = await confirmer({ titre: 'Un travail est en cours', texte: `${d.erreur} Quitter maintenant l'interrompra.`, ok: 'Quitter quand même', danger: true });
      if (!encore) return;
      rep = await fetch('/api/arreter', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ forcer: true }) });
    }
    if (!rep.ok) throw new Error('L\'arrêt a échoué.');
    document.body.insertAdjacentHTML('beforeend', '<div class="ecran-arret"><h2>L\'application est arrêtée</h2><p>Vous pouvez fermer cette fenêtre. Pour reprendre, ouvrez de nouveau « Candidatures IA ».</p></div>');
    setTimeout(() => window.close(), 1200);
  } catch (e) { echec(e); }
});


// ----- Cloche de notifications : réponses des cliniques et fins de phase -----
// La liste vient du serveur (données partagées). Ce qui a été vu est retenu sur ce poste, par utilisateur.
const notif = { liste: [], vus: new Set(), premier: true, minuteur: null };
const cleNotif = () => `notif-vus-${utilisateurCourant?.nom || 'x'}`;
function chargerVusNotif() {
  try {
    const brut = localStorage.getItem(cleNotif());
    notif.vus = new Set(brut ? JSON.parse(brut) : []);
    return brut !== null;
  } catch { notif.vus = new Set(); return false; }
}
function sauverVusNotif() {
  const ids = notif.liste.map((n) => n.id).filter((id) => notif.vus.has(id));
  localStorage.setItem(cleNotif(), JSON.stringify(ids));
}
const ICONES_NOTIF = {
  reponse: '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Zm0 2v.4l8 5 8-5V7H4Zm16 2.75-7.47 4.67a1 1 0 0 1-1.06 0L4 9.75V17h16V9.75Z"/></svg>',
  ok: '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M9.55 17.6 4.4 12.45l1.4-1.4 3.75 3.75 8.65-8.65 1.4 1.4L9.55 17.6Z"/></svg>',
  alerte: '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12 2 1 21h22L12 2Zm0 4.2L19.53 19H4.47L12 6.2ZM11 10v5h2v-5h-2Zm0 6v2h2v-2h-2Z"/></svg>',
  stop: '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M7 7h10v10H7z"/></svg>',
};
function styleNotif(n) {
  if (n.type === 'phase') {
    if (n.statut === 'terminee') return { ton: 'ok', icone: ICONES_NOTIF.ok, etiquette: '' };
    if (n.statut === 'terminee_erreurs') return { ton: 'ko', icone: ICONES_NOTIF.alerte, etiquette: '' };
    return { ton: 'alerte', icone: ICONES_NOTIF.stop, etiquette: '' };
  }
  const ton = n.categorie === 'Entretien proposé' ? 'ok' : n.categorie === 'Refus' ? 'ko' : n.categorie === 'Demande de documents' ? 'alerte' : 'bleu';
  return { ton, icone: ICONES_NOTIF.reponse, etiquette: n.categorie || 'Réponse' };
}
function ilYa(iso) {
  const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
  if (s < 60) return "à l'instant";
  if (s < 3600) return `il y a ${Math.floor(s / 60)} min`;
  if (s < 86400) return `il y a ${Math.floor(s / 3600)} h`;
  const j = Math.floor(s / 86400);
  return j === 1 ? 'hier' : `il y a ${j} jours`;
}
function jourNotif(iso) {
  const d = new Date(iso); const auj = new Date(); auj.setHours(0, 0, 0, 0);
  const jour = new Date(d); jour.setHours(0, 0, 0, 0);
  const ecart = Math.round((auj - jour) / 86400000);
  if (ecart === 0) return "Aujourd'hui";
  if (ecart === 1) return 'Hier';
  return d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' });
}
let filtreNotif = 'tout';
function dessinerNotif() {
  const nonLus = notif.liste.filter((n) => !notif.vus.has(n.id));
  const compteur = $('#cloche-compteur');
  compteur.hidden = !nonLus.length;
  compteur.textContent = nonLus.length > 99 ? '99+' : String(nonLus.length);
  $('#btn-cloche').classList.toggle('a-du-nouveau', nonLus.length > 0);
  $('#btn-cloche').setAttribute('aria-label', nonLus.length ? `Notifications : ${nonLus.length} non lue${nonLus.length > 1 ? 's' : ''}` : 'Notifications');
  $('#pn-nb').hidden = !nonLus.length;
  $('#pn-nb').textContent = `${nonLus.length} non lue${nonLus.length > 1 ? 's' : ''}`;
  $('#pn-tout-lu').hidden = !nonLus.length;
  $$('[data-filtre-notif]').forEach((b) => {
    const k = b.dataset.filtreNotif;
    const nb = notif.liste.filter((n) => (k === 'tout' || n.type === k) && !notif.vus.has(n.id)).length;
    b.classList.toggle('actif', k === filtreNotif);
    b.setAttribute('aria-selected', String(k === filtreNotif));
    b.innerHTML = `${k === 'tout' ? 'Tout' : k === 'reponse' ? 'Réponses' : 'Phases'}${nb ? ` <span class="pn-f-nb">${nb}</span>` : ''}`;
  });
  const liste = notif.liste.filter((n) => filtreNotif === 'tout' || n.type === filtreNotif);
  if (!liste.length) {
    $('#pn-liste').innerHTML = `<div class="pn-vide"><div class="pn-vide-icone">${ICONES_NOTIF.ok}</div><b>Rien de nouveau</b><span>${filtreNotif === 'phase' ? 'Les fins de phase de candidature apparaîtront ici.' : filtreNotif === 'reponse' ? 'Les réponses des cliniques apparaîtront ici.' : 'Les réponses des cliniques et les fins de phase apparaîtront ici.'}</span></div>`;
    return;
  }
  let html = ''; let jourCourant = '';
  for (const n of liste) {
    const jour = jourNotif(n.date);
    if (jour !== jourCourant) { html += `<div class="pn-jour">${esc(jour)}</div>`; jourCourant = jour; }
    const st = styleNotif(n);
    const lu = notif.vus.has(n.id);
    html += `<button type="button" class="pn-item ${lu ? '' : 'non-lu'}" data-notif="${esc(n.id)}" title="${esc(dateHeure(n.date))}">
        <span class="pn-icone ton-${st.ton}">${st.icone}</span>
        <span class="pn-corps">
          <span class="pn-ligne1"><span class="pn-titre">${esc(n.titre)}</span><span class="pn-quand">${esc(ilYa(n.date))}</span></span>
          <span class="pn-texte">${esc(n.texte)}</span>
          ${st.etiquette ? `<span class="pn-etiquette ton-${st.ton}">${esc(st.etiquette)}</span>` : ''}
        </span>
        ${lu ? '' : '<span class="pn-point" aria-label="Non lue"></span>'}
      </button>`;
  }
  $('#pn-liste').innerHTML = html;
}
async function rafraichirNotif() {
  if ($('#application').hidden || !utilisateurCourant) return;
  let liste;
  try { liste = (await api('GET', '/api/notifications')).notifications || []; } catch { return; }
  if (notif.premier) {
    // Toute première ouverture sur ce poste : seules les nouveautés des 3 derniers jours sont signalées.
    if (!chargerVusNotif()) {
      const seuil = Date.now() - 3 * 86400000;
      liste.forEach((n) => { if (new Date(n.date).getTime() < seuil) notif.vus.add(n.id); });
    }
  } else {
    const connus = new Set(notif.liste.map((n) => n.id));
    const nouvelles = liste.filter((n) => !connus.has(n.id) && !notif.vus.has(n.id));
    if (nouvelles.length) { const c = $('#btn-cloche'); c.classList.remove('sonne'); void c.offsetWidth; c.classList.add('sonne'); }
    if (nouvelles.length === 1) message(`${nouvelles[0].titre} — ${nouvelles[0].texte}`);
    else if (nouvelles.length > 1) message(`${nouvelles.length} nouvelles notifications (cloche en haut à droite).`);
  }
  notif.premier = false;
  notif.liste = liste;
  sauverVusNotif();
  dessinerNotif();
}
function ouvrirPanneauNotif(ouvrir) {
  $('#panneau-notif').hidden = !ouvrir;
  $('#btn-cloche').setAttribute('aria-expanded', String(ouvrir));
}
$('#btn-cloche').addEventListener('click', (e) => {
  e.stopPropagation();
  ouvrirPanneauNotif($('#panneau-notif').hidden);
  if (!$('#panneau-notif').hidden) rafraichirNotif();
});
$('.pn-filtres').addEventListener('click', (e) => {
  e.stopPropagation();
  const b = e.target.closest('[data-filtre-notif]');
  if (!b) return;
  filtreNotif = b.dataset.filtreNotif;
  dessinerNotif();
});
$('#pn-tout-lu').addEventListener('click', (e) => {
  e.stopPropagation();
  notif.liste.forEach((n) => notif.vus.add(n.id));
  sauverVusNotif();
  dessinerNotif();
});
$('#pn-liste').addEventListener('click', async (e) => {
  const b = e.target.closest('[data-notif]');
  if (!b) return;
  const n = notif.liste.find((x) => x.id === b.dataset.notif);
  if (!n) return;
  notif.vus.add(n.id);
  sauverVusNotif();
  dessinerNotif();
  ouvrirPanneauNotif(false);
  try {
    if (n.type === 'phase') { await afficher('tableau'); await afficherPhase(n.phase); }
    else if (n.candidat) { await afficher('candidats', 'presenter'); ongletDetail = 'envois'; dernierCandidatOuvert = n.candidat; ouvrirDetail(n.candidat); }
  } catch (err) { echec(err); }
});
document.addEventListener('click', (e) => {
  if (!$('#panneau-notif').hidden && !e.target.closest('.cloche-zone')) ouvrirPanneauNotif(false);
});
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') ouvrirPanneauNotif(false); });
// Vérifie toutes les 30 secondes tant que l'application est ouverte (rien n'est fait sur l'accueil).
notif.minuteur = setInterval(rafraichirNotif, 30000);
