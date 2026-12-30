'use strict';
// Visa, e-mails aux cliniques, traduction, tâches du jour et leurs réglages. Utilise les outils de app.js ($, esc, api, confirmer...).
const Bureau = (() => {
  const adresse = (id) => `/api/candidats/${encodeURIComponent(id)}`;
  const alertes = (l) => (l.length ? `<ul class="doc-alertes">${l.map((a) => `<li>${esc(a)}</li>`).join('')}</ul>` : '');
  const COULEURS = { ok: 'ok', manquant: 'ko', expire: 'ko', bientot: 'attention', date: 'attention', non_concerne: 'neutre' };

  // ---------- Traduction ----------
  const traduction = (b) => `<div class="as-bloc bu-traduction"><div class="as-bloc-titre"><span>Traduction</span><button type="button" class="mini" data-copier>Copier</button></div>${alertes(b.alertes)}<p class="bu-texte">${esc(b.texte)}</p></div>`;
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-copier]');
    if (!b) return;
    const source = b.closest('.as-bloc').querySelector('.bu-texte');
    try { await navigator.clipboard.writeText(source.textContent); message('Texte copié.'); } catch {
      getSelection().selectAllChildren(source); // copie refusée par le navigateur : le texte est sélectionné, prêt pour Ctrl+C
      message('Texte sélectionné : copiez-le avec le clavier.');
    }
  });

  // ---------- E-mail à une clinique ----------
  const modifies = {}; // corrections en cours, gardées si la conversation est redessinée
  async function courriel(zone, id, dire) {
    let b;
    try { ({ courriel: b } = await api('GET', `/api/courriels/${id}`)); } catch (e) { zone.innerHTML = `<div class="as-bloc"><p class="aide bu-marge">${esc(e.message)}</p></div>`; return; }
    if (!zone.isConnected) return;
    const parti = b.etat === 'envoye';
    const m = modifies[id] ||= { objet: b.objet, texte: b.texte, pieces: [] };
    const recu = b.recu ? `<details class="bu-recu"><summary>Message de la clinique (${esc(b.recu.categorie)}, ${esc(dateCourte(b.recu.date))})</summary><p class="bu-texte">${esc(b.recu.texte)}</p>${b.recu.texte ? '<button type="button" class="mini" data-traduire-recu>Traduire en français</button>' : ''}</details>` : '';
    const tete = `<div class="as-bloc-titre"><span>${parti ? 'E-mail envoyé' : 'E-mail à relire'}</span><small>À : ${esc(b.clinique)} (${esc(b.destinataire)})</small></div>`;
    zone.innerHTML = parti ? `<div class="as-bloc">${tete}<div class="bu-marge"><p><b>${esc(b.objet)}</b></p><p class="bu-texte">${esc(b.texte)}</p>${b.joints.length ? `<p class="aide">Pièces jointes : ${esc(b.joints.join(', '))}</p>` : ''}<p class="aide">Parti le ${esc(dateHeure(b.envoyeLe))}.${b.avertissement ? ` ${esc(b.avertissement)}` : ''}</p></div></div>`
      : `<div class="as-bloc">${tete}<form class="bu-marge bu-courriel">${alertes(b.alertes)}${recu}
        <label class="champ-f"><span>Objet</span><input type="text" name="objet" maxlength="200" value="${esc(m.objet)}"></label>
        <label class="champ-f"><span>Texte allemand, celui qui part</span><textarea name="texte" rows="11" maxlength="20000" lang="de">${esc(m.texte)}</textarea></label>
        <p class="aide" data-modifie ${m.texte === b.texte ? 'hidden' : ''}>Vous avez modifié le texte : la version française ci-dessous ne correspond plus. <button type="button" class="mini" data-retraduire>Traduire le texte modifié</button></p>
        <div><b>Version française</b><p class="bu-texte aide">${esc(b.francais)}</p></div>
        ${Object.keys(b.joignables).length ? `<fieldset><legend>Pièces à joindre</legend>${Object.entries(b.joignables).map(([k, l]) => `<label class="doc-case"><input type="checkbox" name="piece" value="${esc(k)}" ${m.pieces.includes(k) ? 'checked' : ''}> ${esc(l)}</label>`).join('')}</fieldset>` : ''}
        <div class="boutons"><button type="submit" class="principal">Envoyer</button><button type="button" class="secondaire" data-abandonner>Abandonner</button></div></form></div>`;
    $('[data-traduire-recu]', zone)?.addEventListener('click', () => dire(`Traduis en français :\n${b.recu.texte}`));
    const f = $('form', zone);
    if (!f) return;
    f.addEventListener('input', () => {
      Object.assign(m, { objet: f.objet.value, texte: f.texte.value, pieces: $$('[name=piece]:checked', f).map((x) => x.value) });
      $('[data-modifie]', f).hidden = m.texte === b.texte;
    });
    $('[data-retraduire]', f).addEventListener('click', () => dire(`Traduis en français :\n${m.texte}`));
    $('[data-abandonner]', f).addEventListener('click', async () => {
      if (!await confirmer({ titre: 'Abandonner cet e-mail ?', texte: 'Le brouillon sera effacé.', ok: 'Abandonner', danger: true })) return;
      try { await api('DELETE', `/api/courriels/${id}`); } catch (e) { echec(e); return; }
      delete modifies[id];
      zone.innerHTML = '<p class="aide">Brouillon abandonné.</p>';
    });
    f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const annonce = /\b(anbei|anhang|beigefügt|anlage)/i.test(m.texte) && !m.pieces.length ? ' Attention : le texte annonce une pièce jointe, mais aucune n\'est cochée.' : '';
      const joints = m.pieces.length ? ` Pièces jointes : ${m.pieces.map((k) => b.joignables[k]).join(', ')}.` : ' Sans pièce jointe.';
      if (!await confirmer({ titre: `Envoyer cet e-mail à ${b.clinique} ?`, texte: `Il part de la messagerie de ${b.candidat.nom} vers ${b.destinataire}.${joints}${annonce}`, ok: 'Envoyer' })) return;
      const envoi = $('[type=submit]', f);
      await enAttente(envoi, async () => {
        envoi.textContent = 'Envoi en cours…';
        await api('POST', `/api/courriels/${id}/envoyer`, { ...m, destinataire: b.destinataire });
        delete modifies[id];
        message('E-mail envoyé.');
        await courriel(zone, id, dire);
        document.dispatchEvent(new Event('a-faire'));
      });
    });
  }

  // ---------- À faire (page « Assistant ») ----------
  async function aFaire(zone, dire, remplir) {
    const dessiner = (taches) => {
      zone.innerHTML = taches.length ? `<ul class="bu-taches">${taches.map((t, i) => `<li><b>${esc(t.genre)}</b><span>${esc(t.nom)}</span><small>${esc(t.texte)}</small><div>${t.dire ? `<button type="button" class="mini" data-agir="${i}">${t.id.startsWith('reponse:') ? 'Répondre' : 'Voir'}</button>` : ''}<button type="button" class="mini" data-fait="${i}">Fait</button></div></li>`).join('')}</ul>` : '<p class="vide">Rien ne vous attend.</p>';
      zone.onclick = async (e) => {
        const { agir, fait } = e.target.dataset;
        if (agir) { const x = taches[agir]; if (x.id.startsWith('reponse:')) remplir(x.dire); else dire(x.dire); }
        if (fait) enAttente(e.target, async () => dessiner((await api('POST', '/api/bureau/a-faire', { id: taches[fait].id, fait: true })).taches));
      };
    };
    try { dessiner((await api('GET', '/api/bureau/a-faire')).taches); } catch (e) { zone.innerHTML = `<p class="aide">${esc(e.message)}</p>`; }
  }

  // ---------- Onglet « Visa » du candidat ----------
  async function onglet(c, zone) {
    let d;
    try { d = await api('GET', `${adresse(c.id)}/visa`); } catch (e) { zone.innerHTML = `<div class="erreur-boite">${esc(e.message)}</div>`; return; }
    if (!zone.isConnected) return;
    const dessiner = () => {
      const n = d.pieces.filter((p) => ['manquant', 'expire'].includes(p.code)).length;
      zone.innerHTML = `<form><label class="doc-case"><input type="checkbox" name="ouvert" ${d.ouvert ? 'checked' : ''}> Dossier de visa en cours : l'assistant rappelle les pièces manquantes</label>
        <p>${n ? `Il manque ${n} pièce(s).` : 'Aucune pièce manquante.'}</p>
        <div class="tableau-scroll"><table class="bu-visa"><thead><tr><th>Pièce</th><th>État</th><th>Votre choix</th><th>Fin de validité</th></tr></thead><tbody>${d.pieces.map((p) => `<tr data-piece="${esc(p.id)}"><td>${esc(p.libelle)}</td><td><span class="pastille ${COULEURS[p.code]}">${esc(p.etat)}</span></td>
          <td><select aria-label="${esc(p.libelle)}"><option value="">${p.automatique ? 'Automatique' : 'Pas encore'}</option>${[['present', 'Présent'], ['absent', 'Absent'], ['non_concerne', 'Non concerné']].map(([v, l]) => `<option value="${v}" ${p.choix === v ? 'selected' : ''}>${l}</option>`).join('')}</select></td>
          <td>${p.avecFin ? `<input type="date" aria-label="Fin de validité : ${esc(p.libelle)}" value="${esc(p.fin)}">` : ''}</td></tr>`).join('')}</tbody></table></div>
        <p class="aide">« Automatique » : l'application reconnaît le document du dossier ou le formulaire rempli. La liste se modifie dans les Réglages. Vérifiez-la avec les exigences du consulat.</p>
        <button type="submit" class="principal">Enregistrer</button></form>`;
      $('form', zone).addEventListener('submit', (e) => {
        e.preventDefault();
        enAttente(e.submitter, async () => {
          const pieces = Object.fromEntries($$('[data-piece]', zone).map((l) => [l.dataset.piece, { etat: $('select', l).value, fin: $('input', l)?.value || '' }]));
          d = await api('PUT', `${adresse(c.id)}/visa`, { ouvert: $('[name=ouvert]', zone).checked, pieces });
          message('Dossier de visa enregistré.');
          dessiner();
        });
      });
    };
    dessiner();
  }

  // ---------- Réglages : pièces de visa et glossaire ----------
  async function reglages() {
    const zone = $('#reglages-bureau');
    let d;
    try { d = await api('GET', '/api/bureau/reglages'); } catch (e) { zone.innerHTML = `<header><h2>Visa et traduction</h2></header><div class="erreur-boite">${esc(e.message)}</div>`; return; }
    const ligne = (p) => `<tr data-id="${esc(p.id || '')}"><td><input type="text" data-libelle aria-label="Nom de la pièce" maxlength="120" value="${esc(p.libelle)}"></td>
      <td><select data-source aria-label="Reconnue par">${Object.entries(d.sources).map(([k, l]) => `<option value="${esc(k)}" ${k === p.source ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></td>
      <td><label class="doc-case"><input type="checkbox" data-fin ${p.fin ? 'checked' : ''}> prévenir</label> <input type="number" data-alerte aria-label="Jours avant la fin" min="1" max="730" value="${esc(p.alerte)}"> jours avant</td>
      <td><button type="button" class="mini danger" data-retirer>Retirer</button></td></tr>`;
    zone.innerHTML = `<header><h2>Visa et traduction</h2><p>Listes communes à tous les ordinateurs de l'agence.</p></header>
      <h3>Pièces du dossier de visa</h3><p class="aide">Liste de départ à vérifier auprès du consulat.</p>
      <div class="tableau-scroll"><table class="bu-pieces"><thead><tr><th>Pièce</th><th>Reconnue par</th><th>Fin de validité</th><th></th></tr></thead><tbody>${d.pieces.map(ligne).join('')}</tbody></table></div>
      <button type="button" class="secondaire" id="bu-ajouter">Ajouter une pièce</button>
      <h3>Glossaire de traduction</h3><p class="aide">Un terme par ligne : français = allemand. L'IA doit utiliser ces mots.</p>
      <textarea id="bu-glossaire" rows="10" aria-label="Glossaire">${esc(d.glossaire)}</textarea>
      <div class="actions"><button type="button" class="principal" id="bu-enregistrer">Enregistrer ces listes</button></div>`;
    zone.onclick = (e) => {
      if (e.target.matches('[data-retirer]')) e.target.closest('tr').remove();
      if (e.target.id === 'bu-ajouter') { $('tbody', zone).insertAdjacentHTML('beforeend', ligne({ libelle: '', source: '', fin: false, alerte: 90 })); $('tbody tr:last-child input', zone).focus(); }
      if (e.target.id === 'bu-enregistrer') enAttente(e.target, async () => {
        await api('PUT', '/api/bureau/reglages', { glossaire: $('#bu-glossaire').value, pieces: $$('tbody tr', zone).map((l) => ({ id: l.dataset.id, libelle: $('[data-libelle]', l).value, source: $('[data-source]', l).value, fin: $('[data-fin]', l).checked, alerte: +$('[data-alerte]', l).value })) });
        message('Listes enregistrées.');
        await reglages();
      });
    };
  }
  const avant = vues.reglages;
  vues.reglages = async (...a) => { await avant?.(...a); await reglages(); };

  return { traduction, courriel, aFaire, onglet };
})();
