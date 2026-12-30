'use strict';
// Documents PDF : page « Modèles de documents », onglet « Formulaires » du candidat, signature et réglages Google Drive.
// Utilise les outils de app.js ($, esc, api, confirmer...). Le PDF choisi est lu ici même : aucun service extérieur.
const Documents = (() => {
  const LIB = '/lib/';
  const adresse = (id) => `/api/candidats/${encodeURIComponent(id)}`;

  // ---------- Lecture et affichage des PDF ----------
  let pdfjs = null;
  async function moteur() {
    if (!pdfjs) {
      pdfjs = await import(`${LIB}pdfjs/pdf.min.js`);
      pdfjs.GlobalWorkerOptions.workerSrc = `${LIB}pdfjs/pdf.worker.min.js`;
    }
    return pdfjs;
  }
  function pdfLib() {
    if (window.PDFLib) return Promise.resolve(window.PDFLib);
    return new Promise((ok, ko) => {
      const s = document.createElement('script');
      s.src = `${LIB}pdf-lib.min.js`;
      s.onload = () => ok(window.PDFLib);
      s.onerror = () => ko(new Error("Le lecteur de PDF n'a pas pu être chargé. Rechargez la page."));
      document.head.append(s);
    });
  }
  const ouvrirPdf = async (octets) => (await moteur()).getDocument({ data: octets.slice(), standardFontDataUrl: `${LIB}pdfjs/standard_fonts/`, wasmUrl: `${LIB}pdfjs/wasm/`, isEvalSupported: false }).promise;
  // Dessine toutes les pages dans « zone » ; renvoie les cadres de page (pour y poser les zones du modèle).
  async function dessinerPages(zone, octets) {
    const doc = await ouvrirPdf(octets);
    zone.innerHTML = '';
    const cadres = [];
    for (let n = 1; n <= doc.numPages; n++) {
      const page = await doc.getPage(n);
      const base = page.getViewport({ scale: 1 });
      const vue = page.getViewport({ scale: Math.min(2.5, 1400 / base.width) });
      const cadre = document.createElement('div');
      cadre.className = 'doc-page';
      cadre.dataset.page = n;
      const toile = document.createElement('canvas');
      toile.width = Math.round(vue.width);
      toile.height = Math.round(vue.height);
      toile.setAttribute('role', 'img');
      toile.setAttribute('aria-label', `Page ${n} sur ${doc.numPages}`);
      cadre.append(toile);
      zone.append(cadre);
      cadres.push(cadre);
      await page.render({ canvasContext: toile.getContext('2d'), viewport: vue }).promise;
    }
    doc.loadingTask.destroy();
    return cadres;
  }
  async function octetsDe(url, options) {
    let r;
    try { r = await fetch(url, options); } catch { throw new Error('Le serveur ne répond pas.'); }
    if (!r.ok) throw new Error((await r.json().catch(() => null))?.erreur || `Erreur ${r.status}`);
    return new Uint8Array(await r.arrayBuffer());
  }
  async function apercu(zone, url) {
    zone.innerHTML = '<span class="chargement"><span class="rond"></span> Préparation de l\'aperçu…</span>';
    try { await dessinerPages(zone, await octetsDe(url)); } catch (e) { zone.innerHTML = `<div class="erreur-boite">${esc(e.message)} <a href="${esc(url)}" target="_blank" rel="noopener">Ouvrir le PDF</a></div>`; }
  }

  // ---------- Préparation d'un nouveau modèle ----------
  const CONSEIL = 'Ouvrez-le, choisissez « Imprimer » puis « Enregistrer au format PDF », et ajoutez le fichier obtenu.';
  async function analyser(fichier) {
    if (fichier.size > 20 * 1024 * 1024) throw new Error('Ce PDF dépasse 20 Mo.');
    const octets = new Uint8Array(await fichier.arrayBuffer());
    const L = await pdfLib();
    const charger = async () => {
      try {
        const d = await L.PDFDocument.load(octets, { updateMetadata: false });
        d.getPages(); // un fichier coupé se charge parfois, mais n'a plus de pages
        return d;
      } catch (e) {
        throw new Error(/encrypt/i.test(`${e?.message}`) ? `Ce PDF est protégé. ${CONSEIL}` : 'Ce fichier est abîmé ou n\'est pas un PDF.');
      }
    };
    let doc = await charger();
    const N = L.PDFName;
    const formulaire = doc.catalog.lookup(N.of('AcroForm'));
    // À vérifier avant tout : la bibliothèque efface ce type de formulaire sans prévenir.
    if (formulaire?.get?.(N.of('XFA'))) throw new Error(`Ce formulaire utilise un ancien format d'Adobe (XFA) qui ne peut pas être rempli. ${CONSEIL}`);
    let champs = [];
    try { champs = formulaire ? lireChamps(L, doc) : []; } catch { champs = []; }
    try { if (formulaire) aplatir(L, doc); await doc.save({ useObjectStreams: false }); } catch {
      doc = await charger(); // champs mal construits : on garde la page et on retire les champs
      for (const p of doc.getPages()) p.node.delete(N.of('Annots'));
      doc.catalog.delete(N.of('AcroForm'));
    }
    const fond = await doc.save({ useObjectStreams: false });
    return { fond, zones: await placer(fond, champs) };
  }
  function lireChamps(L, doc) {
    const pages = doc.getPages();
    const N = L.PDFName;
    const sortie = [];
    for (const c of doc.getForm().getFields()) {
      const genre = [['PDFTextField', 'texte'], ['PDFDropdown', 'texte'], ['PDFOptionList', 'texte'], ['PDFCheckBox', 'case'], ['PDFRadioGroup', 'case'], ['PDFSignature', 'signature']].find(([t]) => c instanceof L[t])?.[1];
      if (!genre) continue;
      let info = '';
      try { info = c.acroField.dict.lookup(N.of('TU'))?.decodeText?.() || ''; } catch { /* sans description */ }
      const options = c instanceof L.PDFRadioGroup ? c.getOptions() : [];
      c.acroField.getWidgets().forEach((w, i) => {
        const page = pages.findIndex((p) => p.ref === w.P() || (p.node.Annots()?.asArray() || []).some((a) => doc.context.lookup(a) === w.dict));
        if (page < 0) return;
        let nom = info || c.getName();
        if (options.length) nom += ` : ${options[i] ?? w.getOnValue()?.decodeText?.() ?? i + 1}`;
        const z = { page: page + 1, rect: w.getRectangle(), nom: nom.slice(0, 120), type: genre };
        if (c instanceof L.PDFTextField) {
          z.multiligne = c.isMultiline();
          if (c.isCombed() && c.getMaxLength()) z.peigne = c.getMaxLength();
        }
        sortie.push(z);
      });
    }
    return sortie;
  }
  function aplatir(L, doc) {
    const form = doc.getForm();
    // Boutons, signatures et champs mal construits : retirés à la main, sinon ils font échouer tout le reste.
    const retirer = (c) => {
      const cases = c.acroField.getWidgets().map((w) => w.dict);
      for (const p of doc.getPages()) for (const r of p.node.Annots()?.asArray().slice() || []) if (cases.includes(doc.context.lookup(r))) p.node.removeAnnot(r);
      form.acroForm.removeField(c.acroField);
    };
    for (const c of form.getFields()) {
      if (c instanceof L.PDFButton || c instanceof L.PDFSignature) { retirer(c); continue; }
      try {
        if (c instanceof L.PDFTextField) c.setText('');
        else if (c instanceof L.PDFCheckBox) c.uncheck();
        else c.clear();
      } catch { retirer(c); }
    }
    form.flatten();
  }
  // Coordonnées du PDF → fraction de la page telle qu'elle s'affiche (pages tournées ou rognées comprises).
  async function placer(fond, champs) {
    const doc = await ouvrirPdf(fond);
    const zones = [];
    for (const { rect: r, ...c } of champs) {
      const v = (await doc.getPage(c.page)).getViewport({ scale: 1 });
      const [[x1, y1], [x2, y2]] = [v.convertToViewportPoint(r.x, r.y), v.convertToViewportPoint(r.x + r.width, r.y + r.height)];
      const z = borner({ ...c, x: Math.min(x1, x2) / v.width, y: Math.min(y1, y2) / v.height, l: Math.abs(x2 - x1) / v.width, h: Math.abs(y2 - y1) / v.height });
      if (z.l > 0.002 && z.h > 0.002) zones.push({ ...nouvelle(z.type), ...z, ...proposer(z) });
    }
    doc.loadingTask.destroy();
    return zones;
  }
  const borner = (z) => {
    const x = Math.min(0.99, Math.max(0, z.x)); const y = Math.min(0.99, Math.max(0, z.y));
    return { ...z, x, y, l: Math.min(1 - x, z.l), h: Math.min(1 - y, z.h) };
  };
  const nouvelle = (type) => ({ type, nom: '', source: type === 'signature' ? 'signature' : '', confirme: type === 'signature', obligatoire: true, format: '', texte: '', question: '', coche: '', correspondances: {}, multiligne: false, peigne: 0, taille: 0 });

  // Devine le contenu d'après le nom du champ (français ou allemand). Toujours à confirmer par l'utilisateur.
  const simple = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/ß/g, 'ss').replace(/([aou])e/g, '$1'); // « Angehörige » et « Angehoerige » se valent
  const INDICES = [
    [/unterschrift|signature/, 'signature'], [/geburtsdat|date.{0,4}naissance|geboren am|birth ?date|date.{0,4}birth/, 'info:naissance', 'jj.mm.aaaa'], [/geburtsort|lieu.{0,4}naissance|geburtsname|nom.{0,4}naissance|kontonummer/, ''],
    [/vor-? ?und nachname|name, vorname|nom et prenom|full ?name/, 'nomComplet'], [/vorname|prenom|first ?name/, 'info:prenom'], [/nachname|familienname|zuname|last ?name|surname|^nom\b|^name$/, 'info:nom'],
    [/staatsangehorig|nationalit/, 'info:nationalite'], [/geschlecht|\bsexe\b/, 'info:sexe'], [/e-?mail|courriel/, 'info:email'], [/telefon|telephone|mobil|handy|\btel\b/, 'info:telephone'],
    [/anschrift|adresse|wohnort/, 'info:adresse'], [/sprachniveau|niveau de langue/, 'info:niveauLangue'], [/^(datum|date)\b/, 'date', 'jj.mm.aaaa'],
  ];
  let reference = { champs: [], infos: [], categories: {}, formats: [] };
  function proposer(z) {
    const n = simple(z.nom);
    if (z.type === 'signature') return {};
    if (z.type === 'case') {
      if (/weiblich|feminin/.test(n)) return { source: 'info:sexe', coche: 'Féminin', confirme: false };
      if (/mannlich|masculin/.test(n)) return { source: 'info:sexe', coche: 'Masculin', confirme: false };
      return {};
    }
    const perso = reference.champs.find((c) => n.includes(simple(c.libelle)));
    if (perso) return { source: `perso:${perso.id}`, confirme: false };
    const i = INDICES.find(([re]) => re.test(n));
    if (i?.[1] === 'signature') return { type: 'signature', source: 'signature', confirme: false };
    return i?.[1] ? { source: i[1], format: i[2] || '', confirme: false } : {};
  }

  async function envoyer(octets) {
    const id = [...crypto.getRandomValues(new Uint8Array(12))].map((b) => b.toString(16).padStart(2, '0')).join('');
    const pas = 4 * 1024 * 1024;
    for (let i = 0; i < octets.length; i += pas) await octetsDe(`/api/documents/envois/${id}`, { method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Position': i }, body: octets.slice(i, i + pas) });
    return id;
  }

  // ---------- Liste des modèles ----------
  const liste = $('#modeles-liste');
  const editeur = $('#modele-editeur');
  let M = null; // modèle en cours d'édition
  async function charger() { reference = await api('GET', '/api/documents/modeles'); return reference; }
  async function dessinerListe() {
    await charger();
    M = null;
    editeur.hidden = true;
    liste.hidden = false;
    const ligne = (m) => `<tr><td><b>${esc(m.nom)}</b></td><td>${esc(reference.categories[m.categorie])}</td><td>${m.pages.length}</td><td>${m.zones.length}</td><td>${esc(dateCourte(m.modifieLe || m.creeLe))}</td>
      <td class="doc-actions">${m.archive ? `<button type="button" class="mini" data-remettre="${esc(m.id)}">Remettre</button>` : `<button type="button" class="mini" data-modifier="${esc(m.id)}">Modifier</button><button type="button" class="mini danger" data-retirer="${esc(m.id)}">Retirer</button>`}</td></tr>`;
    const tableau = (l) => `<div class="tableau-scroll"><table><thead><tr><th>Nom</th><th>Rangé dans</th><th>Pages</th><th>Zones</th><th>Modifié le</th><th></th></tr></thead><tbody>${l.map(ligne).join('')}</tbody></table></div>`;
    const actifs = reference.modeles.filter((m) => !m.archive);
    const retires = reference.modeles.filter((m) => m.archive);
    $('#modeles-tableau').innerHTML = actifs.length ? tableau(actifs) : '<p class="vide">Aucun modèle pour le moment.</p>';
    $('#modeles-retires').innerHTML = retires.length ? `<details><summary>Modèles retirés (${retires.length})</summary>${tableau(retires)}</details>` : '';
  }
  async function ajouter(fichier) {
    if (!fichier) return;
    const depot = $('#modele-depot');
    depot.classList.add('occupe');
    $('#modele-depot-texte').textContent = 'Lecture du PDF…';
    try {
      const { fond, zones } = await analyser(fichier);
      const envoi = await envoyer(fond);
      await editer({ id: null, envoi, fond, nom: fichier.name.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').trim().slice(0, 80), categorie: 'visa', zones });
    } catch (e) { echec(e); } finally { depot.classList.remove('occupe'); $('#modele-depot-texte').textContent = 'Déposez un PDF ici, ou cliquez pour le choisir'; }
  }

  // ---------- Éditeur de zones ----------
  const TYPES = { texte: 'Texte', case: 'Case à cocher', signature: 'Signature' };
  const TAILLES = { texte: [0.3, 0.025], case: [0.022, 0.016], signature: [0.28, 0.06] };
  async function editer(m) {
    M = { ...m, zones: m.zones.map((z) => ({ ...nouvelle(z.type), ...z, correspondances: { ...z.correspondances } })), choisie: -1, outil: '', modifie: !m.id, cadres: [] };
    liste.hidden = true;
    editeur.hidden = false;
    $('#modele-titre').textContent = m.id ? 'Modifier le modèle' : 'Nouveau modèle';
    $('#modele-nom').value = M.nom;
    $('#modele-categorie').innerHTML = Object.entries(reference.categories).map(([k, v]) => `<option value="${esc(k)}" ${k === M.categorie ? 'selected' : ''}>${esc(v)}</option>`).join('');
    const pages = $('#modele-pages');
    pages.innerHTML = '<span class="chargement"><span class="rond"></span> Ouverture du PDF…</span>';
    dessinerPanneau();
    window.scrollTo(0, 0);
    try { M.cadres = await dessinerPages(pages, M.fond); } catch { pages.innerHTML = '<div class="erreur-boite">Ce PDF ne peut pas être affiché.</div>'; return; }
    dessinerZones();
    choisir(M.zones.findIndex((z) => !z.confirme));
  }
  const libelleSource = (z) => {
    if (z.type === 'signature') return 'Signature';
    if (!z.source) return 'À préciser';
    const [genre, cle] = z.source.split(':');
    const nom = genre === 'info' ? reference.infos.find((c) => c.id === cle)?.libelle : genre === 'perso' ? reference.champs.find((c) => c.id === cle)?.libelle : null;
    return nom || { nomComplet: 'Prénom et nom', date: 'Date du jour', fixe: z.type === 'case' ? 'Toujours cochée' : z.texte || 'Texte fixe', question: z.question || 'Question', vide: 'Laissée vide' }[z.source] || 'Information supprimée';
  };
  function dessinerZones() {
    M.cadres.forEach((c) => $$('.doc-zone', c).forEach((x) => x.remove()));
    M.zones.forEach((z, i) => {
      const d = document.createElement('div');
      d.className = `doc-zone zone-${z.type} ${z.confirme ? '' : 'a-confirmer'} ${z.source === 'vide' ? 'vide-voulue' : ''} ${i === M.choisie ? 'choisie' : ''}`;
      d.dataset.zone = i;
      d.tabIndex = 0;
      d.setAttribute('role', 'button');
      d.setAttribute('aria-label', `${TYPES[z.type]} : ${libelleSource(z)}`);
      d.title = `${z.nom ? `${z.nom} → ` : ''}${libelleSource(z)}`;
      Object.assign(d.style, { left: `${z.x * 100}%`, top: `${z.y * 100}%`, width: `${z.l * 100}%`, height: `${z.h * 100}%` });
      d.innerHTML = `<span>${z.type === 'case' ? '' : esc(libelleSource(z))}</span><i data-coin></i>`;
      M.cadres[z.page - 1]?.append(d);
    });
  }
  function choisir(i, montrer = true) {
    M.choisie = i;
    dessinerZones();
    dessinerPanneau();
    if (montrer && i >= 0) $(`.doc-zone[data-zone="${i}"]`)?.scrollIntoView({ block: 'nearest' });
  }
  const optionsSource = (z) => {
    const o = (v, l) => `<option value="${esc(v)}" ${z.source === v ? 'selected' : ''}>${esc(l)}</option>`;
    return `${z.source ? '' : '<option value="">Choisissez…</option>'}
      <optgroup label="Fiche du candidat">${z.type === 'case' ? '' : o('nomComplet', 'Prénom et nom')}${reference.infos.map((c) => o(`info:${c.id}`, c.libelle)).join('')}</optgroup>
      <optgroup label="Informations ajoutées">${reference.champs.map((c) => o(`perso:${c.id}`, c.libelle)).join('')}<option value="+">Créer une information…</option></optgroup>
      <optgroup label="Autre">${z.type === 'case' ? '' : o('date', 'Date du jour')}${o('fixe', z.type === 'case' ? 'Toujours cocher' : 'Texte fixe')}${o('question', 'Question posée à chaque fois')}${o('vide', 'Laisser vide')}</optgroup>`;
  };
  function dessinerPanneau() {
    const z = M.zones[M.choisie];
    const reste = M.zones.filter((x) => !x.confirme);
    const proposees = reste.filter((x) => x.source);
    const sans = reste.filter((x) => !x.source);
    $('#modele-etat').innerHTML = !M.zones.length ? '<p class="aide">Choisissez un type de zone ci-dessus, puis tracez-la sur le document.</p>'
      : reste.length ? `<p><b>${reste.length}</b> zone${reste.length > 1 ? 's' : ''} à vérifier sur ${M.zones.length}.</p>
        ${proposees.length > 1 ? `<button type="button" class="mini" data-tout="confirmer">Confirmer les ${proposees.length} propositions</button>` : ''}
        ${sans.length > 1 ? `<button type="button" class="mini" data-tout="vider">Laisser vides les ${sans.length} sans contenu</button>` : ''}`
      : `<p class="pastille ok">${M.zones.length} zone${M.zones.length > 1 ? 's' : ''} prête${M.zones.length > 1 ? 's' : ''}</p>`;
    $$('#vue-modeles [data-outil-zone]').forEach((b) => b.classList.toggle('actif', b.dataset.outilZone === M.outil));
    $('#modele-pages').classList.toggle('trace', !!M.outil);
    const p = $('#modele-zone');
    if (!z) { p.innerHTML = M.zones.length ? '<p class="aide">Cliquez sur une zone du document pour la régler.</p>' : ''; return; }
    const champ = (k, l, plus = '') => `<label class="champ-f"><span>${l}</span><input type="text" data-z="${k}" value="${esc(z[k])}" ${plus}></label>`;
    const texte = z.type === 'texte' && z.source && z.source !== 'vide';
    p.innerHTML = `<div class="doc-zone-tete"><h3>${TYPES[z.type]}</h3><button type="button" class="mini danger" data-zone-action="supprimer">Supprimer la zone</button></div>
      ${z.nom ? `<p class="aide">Nom dans le PDF : ${esc(z.nom)}</p>` : ''}
      ${z.type === 'signature' ? '' : `<label class="champ-f"><span>${z.type === 'case' ? 'Cocher selon' : 'Contenu'}</span><select data-z="source">${optionsSource(z)}</select></label>`}
      ${z.source === 'fixe' && z.type === 'texte' ? champ('texte', 'Texte à écrire', 'maxlength="1000"') : ''}
      ${z.source === 'question' ? champ('question', 'Question à poser', 'maxlength="200" placeholder="Quelle est la date de départ ?"') : ''}
      ${z.type === 'case' && z.source && !['fixe', 'vide'].includes(z.source) ? champ('coche', 'Cocher si la réponse est <small>(plusieurs : séparez par ;)</small>', 'maxlength="200" placeholder="Féminin"') : ''}
      ${texte && z.source !== 'fixe' ? `<label class="champ-f"><span>Format de date</span><select data-z="format"><option value="">Ce n'est pas une date</option>${reference.formats.map((f) => `<option ${z.format === f ? 'selected' : ''}>${esc(f)}</option>`).join('')}</select></label>` : ''}
      ${['fixe', 'date', 'vide', ''].includes(z.source) ? '' : `<label class="doc-case"><input type="checkbox" data-z="obligatoire" ${z.obligatoire ? 'checked' : ''}> Obligatoire <small>(sans elle, le document n'est pas préparé)</small></label>`}
      ${texte ? `<details ${Object.keys(z.correspondances).length || z.multiligne || z.peigne || z.taille ? 'open' : ''}><summary>Options</summary>
        <label class="champ-f"><span>Remplacer une valeur par une autre <small>(une par ligne)</small></span><textarea rows="3" data-z="correspondances" placeholder="Féminin = weiblich">${esc(Object.entries(z.correspondances).map(([a, b]) => `${a} = ${b}`).join('\n'))}</textarea></label>
        <label class="doc-case"><input type="checkbox" data-z="multiligne" ${z.multiligne ? 'checked' : ''}> Écrire sur plusieurs lignes</label>
        <label class="champ-f"><span>Une lettre par case <small>(nombre de cases, 0 sinon)</small></span><input type="number" min="0" max="60" data-z="peigne" value="${z.peigne}"></label>
        <label class="champ-f"><span>Taille du texte <small>(0 : automatique)</small></span><input type="number" min="0" max="24" data-z="taille" value="${z.taille}"></label></details>` : ''}
      ${z.confirme ? '' : `<div class="doc-confirmer"><p>${z.source ? 'Proposition faite d\'après le nom du champ. Est-elle juste ?' : 'Indiquez ce que cette zone doit contenir.'}</p>${z.source ? '<button type="button" class="principal" data-zone-action="confirmer">Confirmer</button>' : ''}</div>`}`;
  }
  const suivante = () => choisir(M.zones.findIndex((z) => !z.confirme));

  $('#modele-zone').addEventListener('change', async (e) => {
    const k = e.target.dataset.z;
    const z = M?.zones[M.choisie];
    if (!k || !z) return;
    let v = e.target.type === 'checkbox' ? e.target.checked : e.target.type === 'number' ? Number(e.target.value) || 0 : e.target.value.trim();
    if (k === 'source' && v === '+') {
      const libelle = await demanderTexte({ titre: 'Créer une information', texte: 'Elle apparaîtra sur la fiche de tous les candidats, dans l\'onglet « Formulaires ».', champ: 'Nom, par exemple « Numéro de passeport »' });
      v = z.source;
      if (libelle) { try { const { champ } = await api('POST', '/api/documents/champs', { libelle }); await charger(); v = `perso:${champ.id}`; } catch (err) { echec(err); } }
      if (v === z.source) { dessinerPanneau(); return; }
    }
    if (k === 'correspondances') v = Object.fromEntries(v.split('\n').map((l) => l.split('=').map((x) => x.trim())).filter(([a, b]) => a && b));
    z[k] = v;
    if (k === 'source') { z.confirme = !!v; if (v === 'info:naissance' && z.type === 'texte' && !z.format) z.format = 'jj.mm.aaaa'; if (v === 'date' && !z.format) z.format = 'jj.mm.aaaa'; }
    M.modifie = true;
    dessinerZones();
    if (['source', 'format'].includes(k)) dessinerPanneau();
  });
  $('#vue-modeles').addEventListener('click', async (e) => {
    const b = e.target.closest('button');
    if (!b) return;
    const d = b.dataset;
    if (d.modifier) enAttente(b, async () => { const m = reference.modeles.find((x) => x.id === d.modifier); await editer({ ...m, fond: await octetsDe(`/api/documents/modeles/${m.id}/pdf`) }); });
    else if (d.retirer || d.remettre) {
      if (d.retirer && !await confirmer({ titre: 'Retirer ce modèle ?', texte: 'Il ne sera plus proposé. Les documents déjà remplis sont conservés, et vous pourrez le remettre.', ok: 'Retirer', danger: true })) return;
      enAttente(b, async () => { await api('POST', `/api/documents/modeles/${d.retirer || d.remettre}/archive`, { archive: !!d.retirer }); await dessinerListe(); });
    } else if (d.outilZone) { M.outil = M.outil === d.outilZone ? '' : d.outilZone; dessinerPanneau(); }
    else if (d.zoneAction === 'supprimer') { M.zones.splice(M.choisie, 1); M.modifie = true; choisir(-1); }
    else if (d.zoneAction === 'confirmer') { M.zones[M.choisie].confirme = true; M.modifie = true; suivante(); }
    else if (d.tout) {
      M.zones.forEach((z) => { if (!z.confirme && d.tout === 'confirmer' && z.source) z.confirme = true; if (!z.confirme && d.tout === 'vider' && !z.source) Object.assign(z, { source: 'vide', confirme: true }); });
      M.modifie = true;
      suivante();
    } else if (b.id === 'modele-annuler') {
      if (M.modifie && !await confirmer({ titre: 'Quitter sans enregistrer ?', texte: 'Les zones que vous venez de régler seront perdues.', ok: 'Quitter', danger: true })) return;
      dessinerListe().catch(echec);
    } else if (b.id === 'modele-tester') enAttente(b, tester);
    else if (b.id === 'modele-enregistrer') enAttente(b, async () => {
      const corps = { ...aEnvoyer(), envoi: M.envoi };
      await api(M.id ? 'PUT' : 'POST', `/api/documents/modeles${M.id ? `/${M.id}` : ''}`, corps);
      message('Modèle enregistré.');
      await dessinerListe();
    });
  });
  const aEnvoyer = () => ({ nom: $('#modele-nom').value, categorie: $('#modele-categorie').value, zones: M.zones });
  async function tester() {
    const pdf = await octetsDe('/api/documents/exemple', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...aEnvoyer(), modele: M.id || '', envoi: M.envoi || '' }) });
    const p = confirmer({ titre: 'Essai avec un candidat inventé', html: '<div id="essai-pages" class="doc-pages doc-apercu"></div>', ok: 'Fermer', annuler: 'Revenir aux zones', large: true });
    await dessinerPages($('#essai-pages'), pdf);
    await p;
  }
  $('#modele-nom').addEventListener('input', () => { if (M) M.modifie = true; });

  // Tracer, déplacer, agrandir : souris, doigt ou clavier.
  let geste = null;
  const position = (cadre, e) => { const r = cadre.getBoundingClientRect(); return [(e.clientX - r.left) / r.width, (e.clientY - r.top) / r.height]; };
  $('#modele-pages').addEventListener('pointerdown', (e) => {
    const cadre = e.target.closest('.doc-page');
    if (!cadre || !M || e.button) return;
    const [px, py] = position(cadre, e);
    const el = e.target.closest('.doc-zone');
    if (M.outil) {
      M.zones.push({ ...nouvelle(M.outil), page: Number(cadre.dataset.page), x: px, y: py, l: 0, h: 0 });
      geste = { genre: 'tracer', i: M.zones.length - 1, cadre, px, py };
    } else if (el) {
      const i = Number(el.dataset.zone);
      if (i !== M.choisie) choisir(i, false);
      geste = { genre: e.target.dataset.coin !== undefined ? 'agrandir' : 'deplacer', i, cadre, px, py, depart: { ...M.zones[i] } };
    } else { choisir(-1); return; }
    e.preventDefault();
    $('#modele-pages').setPointerCapture(e.pointerId);
  });
  $('#modele-pages').addEventListener('pointermove', (e) => {
    if (!geste) return;
    const [x, y] = position(geste.cadre, e).map((v) => Math.min(1, Math.max(0, v)));
    const z = M.zones[geste.i];
    if (geste.genre === 'tracer') Object.assign(z, { x: Math.min(x, geste.px), y: Math.min(y, geste.py), l: Math.abs(x - geste.px), h: Math.abs(y - geste.py) });
    else if (geste.genre === 'agrandir') Object.assign(z, { l: Math.max(0.008, x - z.x), h: Math.max(0.006, y - z.y) });
    else Object.assign(z, { x: Math.min(1 - z.l, Math.max(0, geste.depart.x + x - geste.px)), y: Math.min(1 - z.h, Math.max(0, geste.depart.y + y - geste.py)) });
    if (geste.genre === 'tracer' || Math.hypot(x - geste.px, y - geste.py) > 0.002) M.modifie = true;
    dessinerZones();
  });
  const finGeste = () => {
    if (!geste) return;
    const { genre, i } = geste;
    geste = null;
    if (genre !== 'tracer') return;
    const z = M.zones[i];
    if (z.l < 0.008 || z.h < 0.005) [z.l, z.h] = TAILLES[z.type]; // simple clic : taille habituelle
    M.zones[i] = borner(z);
    M.outil = '';
    choisir(i, false);
  };
  $('#modele-pages').addEventListener('pointerup', finGeste);
  $('#modele-pages').addEventListener('pointercancel', finGeste);
  $('#modele-pages').addEventListener('keydown', (e) => {
    const el = e.target.closest('.doc-zone');
    if (!el || !M) return;
    const i = Number(el.dataset.zone);
    const z = M.zones[i];
    const pas = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
    if (e.key === 'Enter' || e.key === ' ') choisir(i, false);
    else if (e.key === 'Delete') { M.zones.splice(i, 1); choisir(-1); }
    else if (pas && e.shiftKey) Object.assign(z, borner({ ...z, l: Math.max(0.008, z.l + pas[0] * 0.003), h: Math.max(0.006, z.h + pas[1] * 0.002) }));
    else if (pas) Object.assign(z, { x: Math.min(1 - z.l, Math.max(0, z.x + pas[0] * 0.003)), y: Math.min(1 - z.h, Math.max(0, z.y + pas[1] * 0.002)) });
    else return;
    e.preventDefault();
    M.modifie = true;
    dessinerZones();
    $(`.doc-zone[data-zone="${i}"]`)?.focus();
  });

  const entree = $('#modele-fichier');
  entree.addEventListener('change', () => { ajouter(entree.files[0]); entree.value = ''; });
  const depot = $('#modele-depot');
  ['dragover', 'dragleave', 'drop'].forEach((t) => depot.addEventListener(t, (e) => { e.preventDefault(); depot.classList.toggle('survol', t === 'dragover'); if (t === 'drop') ajouter(e.dataTransfer.files[0]); }));
  vues.modeles = async () => { if (!M?.modifie) await dessinerListe(); }; // un modèle en cours de réglage n'est pas perdu en changeant de page

  // ---------- Signature ----------
  // Fenêtre commune à la fiche et à la conversation. Renvoie vrai si une signature a été enregistrée.
  async function saisirSignature(candidat, nom) {
    const attente = confirmer({
      titre: `Signature de ${nom}`, large: true, ok: 'Enregistrer la signature',
      html: `<label class="champ-f"><span>Photo ou scan de la signature <small>(JPG ou PNG, à l'encre foncée sur papier blanc)</small></span><input type="file" id="sig-fichier" accept="image/jpeg,image/png"></label>
        <div id="sig-reglage" hidden><p class="aide">Tracez un cadre autour de la signature pour ne garder qu'elle.</p><div class="sig-photo"><canvas id="sig-photo"></canvas></div>
        <label class="champ-f"><span>Effacer le fond</span><input type="range" id="sig-seuil" min="0" max="100" value="45"></label><p class="aide">Résultat</p><canvas id="sig-resultat" class="sig-resultat"></canvas></div>
        <label class="doc-case"><input type="checkbox" id="sig-accord"> Je confirme que ${esc(nom)} accepte que sa signature soit apposée sur ses documents.</label>`,
      valider: () => (!image ? 'Choisissez une image.' : !$('#sig-accord').checked ? "Cochez la case : l'accord du candidat est nécessaire." : ''),
    });
    let image = null;
    let cadre = null;
    let debut = null;
    const photo = $('#sig-photo');
    const resultat = $('#sig-resultat');
    const dessiner = () => {
      const c = photo.getContext('2d');
      c.drawImage(image, 0, 0, photo.width, photo.height);
      if (cadre) { c.fillStyle = 'rgba(11,59,58,.45)'; c.beginPath(); c.rect(0, 0, photo.width, photo.height); c.rect(cadre.x, cadre.y, cadre.l, cadre.h); c.fill('evenodd'); }
      const r = cadre || { x: 0, y: 0, l: photo.width, h: photo.height };
      const k = image.width / photo.width;
      const e = Math.min(1, 1000 / (r.l * k), 500 / (r.h * k));
      resultat.width = Math.max(1, Math.round(r.l * k * e));
      resultat.height = Math.max(1, Math.round(r.h * k * e));
      const s = resultat.getContext('2d', { willReadFrequently: true });
      s.drawImage(image, r.x * k, r.y * k, r.l * k, r.h * k, 0, 0, resultat.width, resultat.height);
      // Plus un point est clair, plus il devient transparent ; le bord du trait reste doux.
      const d = s.getImageData(0, 0, resultat.width, resultat.height);
      const seuil = 255 - Number($('#sig-seuil').value) * 1.9;
      if (Number($('#sig-seuil').value) > 0) for (let i = 0; i < d.data.length; i += 4) {
        const clair = 0.3 * d.data[i] + 0.59 * d.data[i + 1] + 0.11 * d.data[i + 2];
        d.data[i + 3] *= Math.min(1, Math.max(0, (seuil - clair) / 40));
      }
      s.putImageData(d, 0, 0);
    };
    $('#sig-fichier').addEventListener('change', async (e) => {
      const f = e.target.files[0];
      if (!f) return;
      try { image = await createImageBitmap(f); } catch { image = null; $('#sig-reglage').hidden = true; echec(new Error('Cette image est illisible.')); return; }
      const k = Math.min(1, 900 / image.width);
      photo.width = Math.round(image.width * k);
      photo.height = Math.round(image.height * k);
      cadre = null;
      $('#sig-reglage').hidden = false;
      dessiner();
    });
    $('#sig-seuil').addEventListener('input', () => image && dessiner());
    const point = (e) => { const r = photo.getBoundingClientRect(); return [Math.min(photo.width, Math.max(0, (e.clientX - r.left) / r.width * photo.width)), Math.min(photo.height, Math.max(0, (e.clientY - r.top) / r.height * photo.height))]; };
    photo.addEventListener('pointerdown', (e) => { debut = point(e); photo.setPointerCapture(e.pointerId); });
    photo.addEventListener('pointermove', (e) => { if (!debut) return; const [x, y] = point(e); cadre = { x: Math.min(x, debut[0]), y: Math.min(y, debut[1]), l: Math.abs(x - debut[0]), h: Math.abs(y - debut[1]) }; if (cadre.l > 8 && cadre.h > 8) dessiner(); });
    photo.addEventListener('pointerup', () => { debut = null; if (cadre && (cadre.l < 9 || cadre.h < 9)) cadre = null; dessiner(); });
    if (!await attente) return false;
    try {
      const png = await new Promise((ok) => { resultat.toBlob(ok, 'image/png'); });
      await octetsDe(`${adresse(candidat)}/signature`, { method: 'POST', headers: { 'Content-Type': 'image/png', 'X-Accord': '1' }, body: png });
      message('Signature enregistrée.');
      return true;
    } catch (e) { echec(e); return false; }
  }

  // ---------- Formulaire des informations manquantes ou à corriger (fiche et conversation) ----------
  function saisie(champs, candidat, nom, bouton) {
    const signature = champs.some((c) => c.cle === 'signature');
    const autres = champs.filter((c) => c.cle !== 'signature');
    return `<form class="doc-saisie" data-candidat="${esc(candidat)}" data-nom="${esc(nom)}">
      ${autres.map((c) => `<label class="champ-f"><span>${esc(c.libelle)}</span><input type="text" name="${esc(c.cle)}" value="${esc(c.brut || '')}" data-avant="${esc(c.brut || '')}" maxlength="1000" autocomplete="off"></label>`).join('')}
      ${autres.some((c) => c.cle.startsWith('perso:')) ? '<label class="doc-case"><input type="checkbox" name="garder" checked> Garder ces informations sur la fiche du candidat</label>' : ''}
      ${signature ? '<button type="button" class="secondaire" data-signer>Ajouter la signature</button>' : ''}
      <button type="submit" class="principal">${esc(bouton)}</button></form>`;
  }
  // Seules les valeurs saisies ou modifiées sont envoyées.
  const lireSaisie = (f) => ({ garder: !!f.garder?.checked, reponses: Object.fromEntries($$('input[type=text]', f).filter((i) => i.value.trim() !== i.dataset.avant).map((i) => [i.name, i.value.trim()])) });
  const corrigeables = (l) => l.filter((x) => /^(info|perso|question):/.test(x.cle));
  const valeurs = (l, alertes) => `${alertes.length ? `<ul class="doc-alertes">${alertes.map((a) => `<li>${esc(a)}</li>`).join('')}</ul>` : ''}
    <table class="doc-valeurs"><tbody>${l.map((x) => `<tr><th scope="row">${esc(x.libelle)}</th><td>${x.valeur ? esc(x.valeur) : '<span class="aide">vide</span>'}</td><td><small>${esc(x.origine)}</small></td></tr>`).join('')}</tbody></table>`;
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-signer]');
    if (!b) return;
    const f = b.closest('form');
    if (await saisirSignature(f.dataset.candidat, f.dataset.nom)) b.outerHTML = '<p class="pastille ok">Signature ajoutée</p>';
  });

  // ---------- Onglet « Formulaires » du candidat ----------
  const ETATS = { ok: ['ok', 'Dans Google Drive'], attente: ['neutre', 'Copie Drive en attente'], echec: ['ko', 'Copie Drive impossible'], non_connecte: ['neutre', 'Sans copie Drive'] };
  async function onglet(c, zone) {
    let d;
    try { d = await api('GET', `${adresse(c.id)}/formulaires`); } catch (e) { zone.innerHTML = `<div class="erreur-boite">${esc(e.message)}</div>`; return; }
    if (!zone.isConnected) return;
    const s = d.signature;
    zone.innerHTML = `
      <section class="doc-bloc"><h3>Remplir un document</h3>
        ${d.modeles.length ? `<div class="doc-ligne"><select id="f-modele" aria-label="Document à remplir">${d.modeles.map((m) => `<option value="${esc(m.id)}">${esc(m.nom)}</option>`).join('')}</select><button type="button" class="principal" id="f-preparer">Préparer</button></div>` : '<p class="aide">Aucun modèle : ajoutez d\'abord un PDF dans la page « Modèles de documents ».</p>'}
        <div id="f-suite"></div></section>
      <section class="doc-bloc"><h3>Signature</h3>
        ${s.presente ? `<div class="doc-ligne"><img class="sig-resultat" src="${adresse(c.id)}/signature?${Date.now()}" alt="Signature de ${esc(c.nom)}"><div><p class="aide">Accord du candidat confirmé par ${esc(s.accord?.par || '?')} le ${esc(dateCourte(s.accord?.date))}.</p></div></div>` : '<p class="aide">Aucune signature. Elle est nécessaire pour les documents à signer.</p>'}
        <div class="doc-ligne"><button type="button" class="secondaire" id="f-signer">${s.presente ? 'Remplacer' : 'Ajouter la signature'}</button>${s.presente ? '<button type="button" class="secondaire danger" id="f-designer">Supprimer</button>' : ''}</div></section>
      ${d.champs.length ? `<section class="doc-bloc"><h3>Informations pour les formulaires</h3><form id="f-infos"><div class="grille-champs">${d.champs.map((x) => `<label class="champ-f"><span>${esc(x.libelle)}</span><input type="text" name="${esc(x.id)}" value="${esc(d.perso[x.id] || '')}" maxlength="500" autocomplete="off"></label>`).join('')}</div><button type="submit" class="secondaire">Enregistrer ces informations</button></form></section>` : ''}
      <section class="doc-bloc"><h3>Documents remplis</h3>${d.documents.length ? `<div class="tableau-scroll"><table><thead><tr><th>Document</th><th>Rangé dans</th><th>Date</th><th>Google Drive</th></tr></thead><tbody>${d.documents.map((x) => { const [k, l] = ETATS[x.drive.etat]; return `<tr><td><a href="/api/documents/remplis/${esc(x.id)}/pdf" target="_blank" rel="noopener">${esc(x.nom)}</a></td><td>${x.categorie === 'visa' ? 'demande de visa' : 'candidatures'}</td><td>${esc(dateHeure(x.date))}</td><td>${lienDrive(x.drive.lien) ? `<a href="${esc(x.drive.lien)}" target="_blank" rel="noopener">Ouvrir</a>` : `<span class="pastille ${k}" title="${esc(x.drive.erreur || '')}">${l}</span>`}</td></tr>`; }).join('')}</tbody></table></div>` : '<p class="aide">Aucun document rempli.</p>'}</section>`;
    const redessiner = () => onglet(c, zone);
    $('#f-signer', zone).addEventListener('click', async () => { if (await saisirSignature(c.id, c.nom)) redessiner(); });
    $('#f-designer', zone)?.addEventListener('click', async (e) => {
      if (await confirmer({ titre: 'Supprimer la signature ?', texte: 'Les documents déjà signés sont conservés.', ok: 'Supprimer', danger: true })) enAttente(e.target, async () => { await api('DELETE', `${adresse(c.id)}/signature`); redessiner(); });
    });
    $('#f-infos', zone)?.addEventListener('submit', (e) => {
      e.preventDefault();
      const f = e.target;
      enAttente(e.submitter, async () => { await api('PUT', `${adresse(c.id)}/infos-perso`, { valeurs: Object.fromEntries($$('input', f).map((i) => [i.name, i.value])) }); message('Informations enregistrées.'); });
    });
    const suite = $('#f-suite', zone);
    let reponses = {};
    const preparer = async (ajout = {}) => {
      reponses = { ...reponses, ...ajout.reponses };
      const r = await api('POST', '/api/documents/preparer', { candidat: c.id, modele: $('#f-modele', zone).value, reponses, garder: ajout.garder });
      if (r.manques) { suite.innerHTML = `<p>Il manque :</p>${saisie(r.manques, c.id, c.nom, 'Continuer')}`; return; }
      const b = r.brouillon;
      suite.innerHTML = `<div class="doc-pret"><div class="doc-pages doc-apercu" id="f-apercu"></div>${valeurs(b.liste, b.alertes)}
        <div class="doc-ligne"><button type="button" class="principal" id="f-enregistrer">Enregistrer dans le dossier</button><button type="button" class="secondaire" id="f-corriger">Corriger</button><button type="button" class="secondaire" id="f-abandonner">Abandonner</button></div><div id="f-correction"></div></div>`;
      const oublier = () => api('DELETE', `/api/documents/brouillons/${b.id}`).catch(() => {});
      $('#f-enregistrer').addEventListener('click', (e) => enAttente(e.target, async () => {
        const { document: x } = await api('POST', `/api/documents/brouillons/${b.id}/enregistrer`, { empreinte: b.empreinte });
        message(x.drive.etat === 'ok' ? 'Document enregistré, aussi dans Google Drive.' : 'Document enregistré dans le dossier du candidat.');
        redessiner();
      }));
      $('#f-corriger').addEventListener('click', () => { $('#f-correction').innerHTML = saisie(corrigeables(b.liste), c.id, c.nom, 'Préparer de nouveau'); $('#f-correction form').addEventListener('submit', oublier); });
      $('#f-abandonner').addEventListener('click', () => { oublier(); reponses = {}; suite.innerHTML = ''; });
      await apercu($('#f-apercu'), `/api/documents/brouillons/${b.id}/pdf`);
    };
    $('#f-preparer', zone)?.addEventListener('click', (e) => { reponses = {}; enAttente(e.target, preparer); });
    suite.addEventListener('submit', (e) => { e.preventDefault(); const v = lireSaisie(e.target); enAttente(e.submitter, () => preparer(v)); });
  }
  const lienDrive = (u) => /^https:\/\/(drive|docs)\.google\.com\//.test(u || '');

  // ---------- Réglages > Google Drive ----------
  async function reglagesDrive() {
    const zone = $('#reglages-drive');
    let d;
    try { d = await api('GET', '/api/drive'); } catch (e) { zone.innerHTML = `<header><h2>Google Drive</h2></header><div class="erreur-boite">${esc(e.message)}</div>`; return; }
    zone.innerHTML = `<header><h2>Google Drive</h2><p>Les documents remplis y sont copiés, dans « Candidatures IA », un dossier par candidat. L'application ne voit que les fichiers qu'elle a créés.</p></header>
      ${d.erreur ? `<div class="erreur-boite">${esc(d.erreur)}</div>` : ''}
      ${d.connecte ? `<p><span class="pastille ok">Connecté</span> ${esc(d.compte)}</p>${d.aCopier ? `<p>${d.aCopier} document(s) pas encore copié(s). <button type="button" class="mini" id="drive-copier">Copier maintenant</button></p>` : ''}
        <div class="actions"><button type="button" class="secondaire" id="drive-connecter">Reconnecter</button><button type="button" class="secondaire danger" id="drive-deconnecter">Déconnecter</button></div>`
      : `<details ${d.identifiants ? '' : 'open'}><summary>Préparer l'accès (une seule fois)</summary><ol class="doc-guide">
          <li>Ouvrez <a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">console.cloud.google.com</a> avec le compte Google de l'agence et créez un projet.</li>
          <li>Dans ce projet, <a href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener">activez « Google Drive API »</a>.</li>
          <li>Dans « Google Auth Platform », donnez un nom à l'application, choisissez « Externe », puis dans « Audience » cliquez sur « Publier l'application ». Sinon, la connexion expire tous les 7 jours.</li>
          <li>Dans « Clients », créez un client de type « Application de bureau ». Copiez ici son identifiant et son code secret.</li></ol></details>
        <div class="grille-champs"><label class="champ-f"><span>Identifiant client</span><input type="text" id="drive-client" autocomplete="off" placeholder="${d.identifiants ? 'Enregistré (laisser vide pour le conserver)' : '….apps.googleusercontent.com'}"></label>
          <label class="champ-f"><span>Code secret du client</span><input type="password" id="drive-secret" autocomplete="new-password" placeholder="${d.identifiants ? 'Enregistré (laisser vide pour le conserver)' : ''}"></label></div>
        <div class="actions"><button type="button" class="principal" id="drive-connecter">Connecter Google Drive</button></div>
        <p class="aide">À faire une fois sur chaque ordinateur. L'accès reste sur cet ordinateur.</p>`}`;
  }
  $('#reglages-drive').addEventListener('click', async (e) => {
    const b = e.target;
    if (b.id === 'drive-connecter') {
      const onglet2 = window.open('', '_blank'); // ouvert dès le clic, sinon le navigateur le bloque
      await enAttente(b, async () => {
        try {
          if ($('#drive-client')?.value.trim() || $('#drive-secret')?.value.trim()) await api('PUT', '/api/drive', { client: $('#drive-client').value, secret: $('#drive-secret').value });
          const { adresse: a } = await api('POST', '/api/drive/connexion');
          if (onglet2) onglet2.location = a; else window.location = a;
          window.addEventListener('focus', () => reglagesDrive(), { once: true });
        } catch (err) { onglet2?.close(); throw err; }
      });
    }
    if (b.id === 'drive-copier') enAttente(b, async () => { const r = await api('POST', '/api/drive/copier'); message(`${r.copies} document(s) copié(s) dans Google Drive.`); await reglagesDrive(); });
    if (b.id === 'drive-deconnecter' && await confirmer({ titre: 'Déconnecter Google Drive ?', texte: 'Les fichiers déjà copiés y restent. Les prochains documents ne seront plus copiés.', ok: 'Déconnecter', danger: true })) enAttente(b, async () => { await api('DELETE', '/api/drive'); await reglagesDrive(); });
  });
  const reglagesAvant = vues.reglages;
  vues.reglages = async (...a) => { await reglagesAvant?.(...a); await reglagesDrive(); };

  return { onglet, apercu, saisie, lireSaisie, valeurs, corrigeables, lienDrive };
})();
