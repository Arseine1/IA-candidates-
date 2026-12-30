'use strict';
// Page « Assistant » : conversations, suivi des tâches, accords et réglages. Utilise les outils de app.js ($, esc, api, confirmer...).
(() => {
  const ACTIFS = ['en_attente', 'en_cours', 'a_valider'];
  const EXEMPLES = ['Quels dossiers sont incomplets ?', 'Montre-moi la liste des candidats', 'Quels documents peux-tu remplir ?', 'Que dois-je faire aujourd\'hui ?', 'Fais le bilan du mois', 'Que sais-tu faire ?'];
  let courante = localStorage.getItem('assistant-conversation') || '';
  let etat = null; // conversation affichée, telle que renvoyée par le serveur
  let minuteur = null;
  let rendu = '';
  let demande = 0; // ignore la réponse d'une conversation qu'on a quittée entre-temps

  const visible = () => !$('#vue-assistant').hidden && !$('#application').hidden;
  const heure = (iso) => new Date(iso).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });

  // ---------- Affichage ----------
  // $actif : dernier message, sans tâche en cours (formulaire encore utilisable) ; pour un document : accord demandé.
  function bloc(b, actif) {
    if (b.type === 'saisie') return actif ? `<div class="as-bloc-saisie" data-modele="${esc(b.modele)}">${Documents.saisie(b.champs, b.candidat, b.candidatNom, 'Continuer')}</div>` : '';
    if (b.type === 'traduction') return Bureau.traduction(b);
    if (b.type === 'courriel') return `<div data-courriel="${esc(b.id)}"></div>`;
    if (b.type === 'liens') return `<div class="as-liens">${b.liens.filter((l) => l.adresse.startsWith('/api/documents/') || l.adresse.startsWith('/api/bureau/') || Documents.lienDrive(l.adresse)).map((l) => `<a href="${esc(l.adresse)}" target="_blank" rel="noopener">${esc(l.texte)}</a>`).join('')}</div>`;
    if (b.type === 'document') return `<div class="as-bloc"><div class="as-bloc-titre"><span>${esc(b.titre)}</span></div>${actif ? `${Documents.valeurs(b.liste, b.alertes)}<div class="doc-pages doc-apercu" data-apercu="${esc(b.brouillon)}"></div>` : `<details class="as-valeurs"><summary>Informations écrites dans le document</summary>${Documents.valeurs(b.liste, b.alertes)}</details>`}</div>`;
    if (b.type === 'choix') return `<div class="as-choix">${b.options.map((o, i) => `<button type="button" class="secondaire" data-dire="${esc(o)}">${esc(b.libelles?.[i] || o)}</button>`).join('')}</div>`;
    const corps = b.type === 'fiche'
      ? `<table><tbody>${b.champs.map(([k, v]) => `<tr><th scope="row">${esc(k)}</th><td>${esc(v)}</td></tr>`).join('')}</tbody></table>`
      : `<table><thead><tr>${b.colonnes.map((c) => `<th>${esc(c)}</th>`).join('')}</tr></thead><tbody>${b.lignes.map((l) => `<tr>${l.map((v) => `<td class="${v === 'Manquant' ? 'as-manque' : ''}">${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
    return `<div class="as-bloc"><div class="as-bloc-titre"><span>${esc(b.titre)}</span><small>Source : ${esc(b.source)}</small></div><div class="as-defile">${corps}</div></div>`;
  }

  function dessinerFil() {
    const t = etat?.tache;
    const occupe = t && ACTIFS.includes(t.etat);
    let html = (etat?.messages || []).map((m, i, tous) => (m.role === 'user' ? `<div class="as-msg user">${esc(m.texte)}</div>` : `<div class="as-msg"><p class="as-texte">${esc(m.texte)}</p>${(m.blocs || []).map((b) => bloc(b, !occupe && b.type === 'saisie' && i === tous.length - 1)).join('')}</div>`)).join('');
    if (t && ACTIFS.includes(t.etat) || t?.etat === 'echouee') html += t.blocs.length ? `<div class="as-msg">${t.blocs.map((b) => bloc(b, !!t.accord)).join('')}</div>` : '';
    if (t?.accord) html += `<div class="as-accord"><p>${esc(t.accord.texte)}</p><div class="boutons"><button type="button" class="principal" data-accord="autoriser">Autoriser</button>${t.blocs.some((b) => b.type === 'document') ? '<button type="button" id="as-corriger">Corriger</button>' : ''}<button type="button" data-accord="refuser">Refuser</button></div><div id="as-correction"></div></div>`;
    else if (t && ACTIFS.includes(t.etat)) html += `<div class="as-attente"><span class="rond"></span><span>${esc(t.info || 'En attente…')}</span></div>`;
    else if (t?.etat === 'echouee') html += `<div class="erreur-boite">${esc(t.erreur)}<div class="boutons" style="margin-top:10px"><button type="button" class="secondaire" id="as-reessayer">Réessayer</button></div></div>`;
    if (!html) html = `<div class="as-accueil"><p>Je consulte les dossiers des candidats, je vous dis ce qui manque, je remplis vos documents PDF, je prépare vos e-mails aux cliniques et je traduis. Pour traduire, écrivez « Traduis en allemand : » puis collez le texte.</p><div class="as-choix">${EXEMPLES.map((x) => `<button type="button" class="secondaire" data-dire="${esc(x)}">${esc(x)}</button>`).join('')}</div></div>`;
    if (html !== rendu) {
      const zone = $('#as-messages');
      const enBas = zone.scrollHeight - zone.scrollTop - zone.clientHeight < 80;
      zone.innerHTML = rendu = html;
      $$('[data-courriel]', zone).forEach((x) => Bureau.courriel(x, x.dataset.courriel, envoyer).then(() => { if (enBas) allerALaFin(zone); }));
      $$('[data-apercu]', zone).forEach((x) => Documents.apercu(x, `/api/documents/brouillons/${x.dataset.apercu}/pdf`).then(() => t?.accord && allerALaFin(zone)));
      if (enBas || t?.accord) allerALaFin(zone);
    }
    dessinerTache(t);
    $('#as-envoyer').disabled = !!t && ACTIFS.includes(t.etat);
  }

  // Montre la fin du fil, sans dépasser la dernière question : un long tableau ne cache pas le début de la réponse.
  function allerALaFin(zone) {
    const question = $$('.as-msg.user', zone).pop();
    const accord = $('.as-accord', zone);
    zone.scrollTop = question && !accord ? question.offsetTop - 18 : zone.scrollHeight;
  }

  const LIBELLES = { ok: 'Fait', en_cours: 'En cours', attente: 'À faire', arrete: 'Non fait', refuse: 'Refusé' };
  function dessinerTache(t) {
    const zone = $('#as-tache');
    if (!t) { zone.innerHTML = '<p class="vide">Aucune tâche.</p>'; return; }
    const actif = ACTIFS.includes(t.etat);
    const faites = t.etapes.filter((e) => e.etat === 'ok').length;
    const titre = { en_attente: 'En attente', en_cours: t.info || 'En cours', a_valider: 'Votre accord est demandé', terminee: 'Terminée', echouee: 'Échouée', arretee: 'Arrêtée' }[t.etat];
    zone.innerHTML = `<p><b>${esc(titre)}</b></p>`
      + (actif && t.etapes.length > 1 ? `<div class="barre-prog"><div style="width:${Math.round((faites / t.etapes.length) * 100)}%"></div></div><small class="aide">${faites} sur ${t.etapes.length}</small>` : '')
      + (t.etapes.length ? `<ul class="as-etapes">${t.etapes.map((e) => `<li class="${esc(e.etat)}"><span>${esc(e.libelle)}</span><small>${LIBELLES[e.etat] || ''}</small></li>`).join('')}</ul>` : '')
      + (actif ? '<button type="button" class="mini danger" id="as-arreter">Arrêter</button>' : '');
  }

  async function chargerListe() {
    const { conversations } = await api('GET', '/api/agent/conversations');
    if (courante && !conversations.some((c) => c.id === courante)) choisir('');
    $('#as-conversations').innerHTML = conversations.map((c) => `<div class="as-conv ${c.id === courante ? 'actif' : ''}"><button type="button" class="as-ouvrir" data-ouvrir="${esc(c.id)}" title="${esc(c.titre)}">${esc(c.titre)}</button><button type="button" class="as-suppr" data-supprimer="${esc(c.id)}" aria-label="Supprimer la conversation ${esc(c.titre)}">×</button></div>`).join('') || '<p class="vide">Aucune conversation.</p>';
  }
  async function chargerJournal() {
    const { tous, operations } = await api('GET', '/api/agent/journal');
    $('#as-journal').innerHTML = operations.map((o) => `<div class="as-op">${esc(o.libelle)}${o.candidat ? ` : ${esc(o.candidat)}` : ''}<small>${heure(o.date)}${tous ? ` · ${esc(o.nom)}` : ''} · ${esc(o.resultat)}</small></div>`).join('') || '<p class="vide">Aucune opération.</p>';
  }

  // ---------- Suivi ----------
  function choisir(id) {
    courante = id;
    etat = null;
    if (id) localStorage.setItem('assistant-conversation', id); else localStorage.removeItem('assistant-conversation');
  }
  async function rafraichir() {
    clearTimeout(minuteur);
    const n = ++demande;
    const avant = etat?.tache;
    if (courante) {
      let d;
      try { d = await api('GET', `/api/agent/conversations/${courante}`); } catch (e) {
        if (n !== demande) return;
        if (visible() && avant) minuteur = setTimeout(rafraichir, 4000); // serveur momentanément occupé
        else echec(e);
        return;
      }
      if (n !== demande) return;
      etat = d;
    }
    dessinerFil();
    const actif = etat?.tache && ACTIFS.includes(etat.tache.etat);
    if (avant && ACTIFS.includes(avant.etat) && !actif) { chargerJournal().catch(() => {}); chargerListe().catch(() => {}); }
    if (actif && visible()) minuteur = setTimeout(rafraichir, etat.tache.etat === 'a_valider' ? 4000 : 1500);
  }
  async function ouvrir(id) {
    choisir(id);
    rendu = '';
    await Promise.all([rafraichir(), chargerListe()]);
    allerALaFin($('#as-messages'));
  }
  async function envoyer(texte) {
    texte = texte.trim();
    if (!texte || $('#as-envoyer').disabled) return;
    $('#as-envoyer').disabled = true;
    try {
      const r = await api('POST', '/api/agent/messages', { conversation: courante || undefined, texte });
      $('#as-texte').value = '';
      await ouvrir(r.conversation);
    } catch (e) { $('#as-envoyer').disabled = false; echec(e); }
  }
  async function agir(chemin, corps) {
    try { await api('POST', `/api/agent/taches/${etat.tache.id}/${chemin}`, corps); } catch (e) { echec(e); }
    await rafraichir();
  }

  // Informations complétées ou corrigées : elles vont au service des documents, sans passer par l'IA.
  $('#as-messages').addEventListener('submit', (e) => {
    const f = e.target;
    if (!f.matches('.doc-saisie')) return; // e-mail : traité par bureau.js
    e.preventDefault();
    const t = etat.tache;
    const corrige = t?.accord && f.closest('#as-correction');
    const doc = corrige ? t.blocs.find((b) => b.type === 'document') : null;
    const v = Documents.lireSaisie(f);
    enAttente(e.submitter, async () => {
      const r = await api('POST', '/api/agent/documents', { conversation: courante, candidat: f.dataset.candidat, modele: doc ? doc.modele : f.closest('[data-modele]').dataset.modele,
        reponses: { ...doc?.reponses, ...v.reponses }, garder: v.garder, ...(doc ? { tache: t.id, accord: t.accord.id } : {}) });
      if (r.manques) { message(`Il manque encore : ${r.manques.map((m) => m.libelle).join(', ')}.`, 'erreur'); return; }
      await rafraichir();
    });
  });
  $('#as-form').addEventListener('submit', (e) => { e.preventDefault(); envoyer($('#as-texte').value); });
  $('#as-texte').addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); envoyer(e.target.value); } });
  $('#as-nouvelle').addEventListener('click', async () => { await ouvrir(''); $('#as-texte').focus(); });
  $('#vue-assistant').addEventListener('click', async (e) => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.dire) envoyer(b.dataset.dire);
    else if (b.dataset.ouvrir) ouvrir(b.dataset.ouvrir).catch(echec);
    else if (b.dataset.accord) { $$('[data-accord]').forEach((x) => (x.disabled = true)); agir('accord', { accord: etat.tache.accord.id, decision: b.dataset.accord }); }
    else if (b.id === 'as-corriger') { const d = etat.tache.blocs.find((x) => x.type === 'document'); $('#as-correction').innerHTML = Documents.saisie(Documents.corrigeables(d.liste), d.candidat, '', 'Préparer de nouveau'); $('#as-correction input')?.focus(); allerALaFin($('#as-messages')); }
    else if (b.id === 'as-arreter') { b.disabled = true; agir('arreter'); }
    else if (b.id === 'as-reessayer') { b.disabled = true; agir('reessayer'); }
    else if (b.dataset.supprimer) {
      if (!await confirmer({ titre: 'Supprimer cette conversation ?', texte: 'Son contenu sera effacé de cet ordinateur.', ok: 'Supprimer', danger: true })) return;
      try { await api('DELETE', `/api/agent/conversations/${b.dataset.supprimer}`); } catch (err) { echec(err); return; }
      ouvrir(b.dataset.supprimer === courante ? '' : courante).catch(echec);
    }
  });
  vues.assistant = async () => { await chargerListe(); await ouvrir(courante); chargerAFaire(); await chargerJournal(); };
  const chargerAFaire = () => Bureau.aFaire($('#as-afaire'), envoyer, (x) => { const z = $('#as-texte'); z.value = x; z.focus(); z.setSelectionRange(x.length, x.length); });
  document.addEventListener('a-faire', () => { chargerAFaire(); chargerJournal().catch(() => {}); });

  // ---------- Réglages > Assistant ----------
  let suivi = null;
  async function dessinerReglages() {
    const zone = $('#reglages-assistant');
    clearTimeout(suivi);
    let r;
    try { r = await api('GET', '/api/agent/reglages'); } catch (e) { zone.innerHTML = `<header><h2>Assistant</h2></header><div class="erreur-boite">${esc(e.message)}</div>`; return; }
    const t = r.telechargement;
    const options = r.modeles.map((m) => `<option value="${esc(m.nom)}" ${m.nom === r.modele ? 'selected' : ''} ${m.outils ? '' : 'disabled'}>${esc(m.nom)}${m.outils ? '' : ' (incompatible)'}</option>`).join('');
    zone.innerHTML = `
      <header><h2>Assistant</h2><p>Il répond aux questions sur les candidats, avec une IA installée sur cet ordinateur.</p></header>
      ${r.ollama ? '' : '<div class="avertissement">Ollama ne répond pas : vérifiez qu\'il est ouvert sur cet ordinateur, puis rechargez cette page.</div>'}
      <div class="grille-champs">
        <label class="champ-f"><span>Modèle de l'assistant</span><select id="as-modele"><option value="">Le même que pour les lettres (${esc(r.modeleLettres)})</option>${options}</select>
          <small class="aide">Un modèle différent de celui des lettres demande plus de mémoire, ou un temps de chargement à chaque changement.</small></label>
      </div>
      <h3>Outils autorisés</h3>
      <div class="as-outils">${r.outils.map((o) => `<label><input type="checkbox" data-outil="${esc(o.nom)}" ${o.actif ? 'checked' : ''}> ${esc(o.libelle)}${o.validation ? ' <span class="pastille neutre">avec votre accord</span>' : ''}</label>`).join('')}</div>
      <div class="actions"><button type="button" class="principal" id="as-enregistrer">Enregistrer l'assistant</button></div>
      <div class="sous-bloc"><h3>Télécharger un modèle</h3>
        <div class="grille-champs"><label class="champ-f"><span>Nom du modèle</span><input type="text" id="as-nom-modele" placeholder="llama3.1:8b" autocomplete="off"><small class="aide">Plusieurs gigaoctets : gardez l'ordinateur allumé.</small></label></div>
        <button type="button" class="secondaire" id="as-telecharger" ${t?.etat === 'en_cours' ? 'disabled' : ''}>Télécharger</button>
        <div id="as-telechargement">${telechargement(t)}</div></div>`;
    if (t?.etat === 'en_cours') suivi = setTimeout(suivreTelechargement, 2000);
  }
  function telechargement(t) {
    if (!t) return '';
    if (t.etat === 'ok') return `<div class="resultat-ok">« ${esc(t.modele)} » est installé.</div>`;
    if (t.etat === 'erreur') return `<div class="erreur-boite">« ${esc(t.modele)} » : ${esc(t.message)}</div>`;
    const p = t.total ? Math.round((t.fait / t.total) * 100) : 0;
    return `<p class="aide">Téléchargement de « ${esc(t.modele)} »${t.total ? ` : ${p} %` : '…'}</p><div class="barre-prog"><div style="width:${p}%"></div></div>`;
  }
  async function suivreTelechargement() {
    if ($('#vue-reglages').hidden) return;
    try {
      const t = (await api('GET', '/api/agent/reglages')).telechargement;
      if (t?.etat !== 'en_cours') { dessinerReglages(); return; }
      $('#as-telechargement').innerHTML = telechargement(t);
    } catch { /* nouvel essai ci-dessous */ }
    suivi = setTimeout(suivreTelechargement, 2000);
  }
  $('#reglages-assistant').addEventListener('click', (e) => {
    if (e.target.id === 'as-enregistrer') enAttente(e.target, async () => {
      await api('PUT', '/api/agent/reglages', { modele: $('#as-modele').value, desactives: $$('[data-outil]').filter((c) => !c.checked).map((c) => c.dataset.outil) });
      message("Réglages de l'assistant enregistrés.");
    });
    if (e.target.id === 'as-telecharger') enAttente(e.target, async () => { await api('POST', '/api/agent/modeles', { modele: $('#as-nom-modele').value.trim() }); await dessinerReglages(); });
  });
  const reglagesHabituels = vues.reglages;
  vues.reglages = async (...a) => { await reglagesHabituels?.(...a); await dessinerReglages(); };
})();
