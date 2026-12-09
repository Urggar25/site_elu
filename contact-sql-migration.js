"use strict";
/*
 * Administration > Options > Migration SQL. Drives the ten steps of api/contact_sql_migration.php.
 * The keyword/alias projection (step 5) runs here with the legacy client functions of app.js,
 * exactly those of migration/contact_keyword_projection.cjs, and each batch is checked on the server
 * against the SHA-256 of the stored contact.
 */
(function () {
  const state = { status: null, csrf: "", busy: "", log: [], error: "", report: null, loading: false };
  const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
  const fmt = (n) => Number(n || 0).toLocaleString("fr-FR");
  const base = () => (typeof API_BASE === "string" ? API_BASE : "api");
  const PHASES = { legacy: "JSON historique (stockage actuel)", locked: "Écritures suspendues (préparation)", verifying: "SQL actif — vérification administrateurs", active: "SQL actif pour tous" };
  const ACTIONS = { 1: "preconditions", 2: "prepare", 3: "lock", 4: "catchup", 5: "index", 6: "metadata", 7: "integrity", 8: "activate", 9: "functional", 10: "reopen" };
  const CONFIRM = {
    3: "Suspendre toutes les écritures de l'administration (contacts, dossiers, réglages) jusqu'à la fin de la migration ?",
    8: "Activer le stockage SQL ? Seuls les administrateurs auront accès à l'administration jusqu'à la réouverture.",
    10: "Rouvrir les écritures pour tous sur le stockage SQL ? Le retour au JSON historique ne sera plus proposé ensuite."
  };

  async function call(method, body) {
    const response = await fetch(`${base()}/admin.php?action=sql-migration`, {
      method, credentials: "include", cache: "no-store",
      headers: method === "POST" ? { "Content-Type": "application/json", "X-Sql-Migration-Token": state.csrf } : {},
      body: method === "POST" ? JSON.stringify(body) : undefined
    });
    let data = {};
    try { data = JSON.parse(await response.text()); } catch (e) { data = { ok: false, error: `Réponse invalide (${response.status}).` }; }
    if (!response.ok || !data.ok) throw new Error(data.error || `Erreur ${response.status}.`);
    if (data.csrf) state.csrf = data.csrf;
    if (data.phase) state.status = { phase: data.phase, steps: data.steps, history: data.history, progress: data.progress };
    return data;
  }

  function log(message) {
    state.log.unshift(`${new Date().toLocaleTimeString("fr-FR")} — ${message}`);
    state.log = state.log.slice(0, 40);
    paint();
  }

  async function refresh() {
    state.loading = true;
    paint();
    try { await call("GET"); state.error = ""; } catch (e) { state.error = e.message; }
    state.loading = false;
    paint();
  }

  async function post(body) { return (await call("POST", body)).result; }

  /* ---- Step 5: projection with the legacy functions ---- */
  function legacy() {
    const names = ["synchronizeContactIdentity", "contactBaseId", "synchronizeDeathKeyword", "contactKeywordValues", "slugify", "isContactDeceased"];
    const missing = names.filter((name) => typeof window[name] !== "function" && typeof globalThis[name] !== "function");
    if (missing.length) throw new Error("Fonctions de l'application indisponibles : " + missing.join(", ") + ". Rechargez la page.");
    return { synchronizeContactIdentity, contactBaseId, synchronizeDeathKeyword, contactKeywordValues, slugify, isContactDeceased };
  }
  function allocator(fn) {
    const used = new Set(), next = new Map();
    return (record) => {
      const canonical = fn.synchronizeContactIdentity({ ...record });
      const baseId = fn.contactBaseId(canonical);
      let id = baseId;
      if (used.has(id)) {
        let suffix = next.get(baseId) || 2;
        do { id = baseId + "_" + suffix++; } while (used.has(id));
        next.set(baseId, suffix);
      }
      used.add(id);
      return id;
    };
  }
  async function sha256(textValue) {
    const digest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(textValue));
    return Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, "0")).join("");
  }
  async function project(row, fn, allocate) {
    const raw = JSON.parse(row.payload);
    if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error(`Fiche ${row.ordinal} illisible.`);
    const contact = fn.synchronizeContactIdentity({ ...raw });
    fn.synchronizeDeathKeyword(contact);
    const keywords = Array.from(new Set(fn.contactKeywordValues(contact).map((v) => fn.slugify(v)))).filter((id) => id !== "item").sort();
    const rawId = typeof raw.id === "string" && raw.id ? raw.id : Number.isSafeInteger(raw.id) ? String(raw.id) : null;
    const aliases = [...new Set([rawId, allocate(raw)].filter(Boolean))].sort();
    return { ordinal: row.ordinal, sha256: await sha256(row.payload), institution: raw.entityType === "institution", deceased: !!fn.isContactDeceased(contact), keywords, aliases };
  }
  async function buildIndex() {
    const fn = legacy();
    const allocate = allocator(fn);
    // The canonical aliases depend on every previous contact: always project from the first one.
    if ((state.status?.progress?.indexed || 0) > 0 && !state.status?.progress?.indexReady) {
      await post({ action: "index-reset" });
      log("Index partiel précédent vidé, reprise depuis la première fiche.");
    }
    if (!state.status?.progress?.indexReady) {
      let after = "0";
      for (;;) {
        const page = await post({ action: "index-rows", after });
        if (!page.rows.length) break;
        const rows = [];
        for (const row of page.rows) rows.push(await project(row, fn, allocate));
        const loaded = await post({ action: "index-load", rows });
        after = page.rows[page.rows.length - 1].ordinal;
        state.busy = `Index : ${fmt(loaded.indexed)} / ${fmt(page.total)} fiches`;
        paint();
      }
      log("Index des mots-clés et des identifiants chargé.");
    }
    for (;;) {
      const result = await post({ action: "index-finish" });
      if (result.done) { log(`Index validés : ${fmt(result.keywords)} mots-clés, ${fmt(result.aliases)} identifiants.`); break; }
      state.busy = `Index d'identité : ${fmt(result.identityStale)} fiche(s) restante(s)`;
      paint();
    }
  }

  async function run(step, options = {}) {
    if (state.busy) return;
    if (CONFIRM[step] && !window.confirm(CONFIRM[step])) return;
    state.busy = `Étape ${step} en cours…`;
    state.error = "";
    state.report = null;
    paint();
    try {
      if (step === 5) await buildIndex();
      else if (step === 2) {
        for (;;) {
          const result = await post({ action: "prepare" });
          log(result.message);
          if (result.done) break;
          state.busy = result.message;
          paint();
        }
      } else {
        const result = await post({ action: ACTIONS[step], ...options });
        state.report = { step, result };
        log(`Étape ${step} : ${result.passed === false ? "non validée" : "terminée"}.`);
      }
      if (step >= 8 && typeof loadAdminStateFromApi === "function") loadAdminStateFromApi();
    } catch (e) {
      state.error = e.message;
      log(`Étape ${step} interrompue : ${e.message}`);
    } finally {
      state.busy = "";
      await refresh();
    }
  }

  async function rollback() {
    if (state.busy) return;
    const answer = window.prompt("Revenir au JSON historique ? Les modifications faites en SQL depuis l'activation seront abandonnées. Tapez ANNULER pour confirmer.");
    if (answer !== "ANNULER") return;
    state.busy = "Retour arrière…";
    paint();
    try {
      await post({ action: "rollback", confirm: "ANNULER" });
      log("Retour au JSON historique effectué.");
      if (typeof loadAdminStateFromApi === "function") loadAdminStateFromApi();
    } catch (e) { state.error = e.message; }
    state.busy = "";
    await refresh();
  }

  /* ---- Rendering ---- */
  function renderReport() {
    const report = state.report;
    if (!report) return "";
    const r = report.result || {};
    const rows = (list) => list.map((c) => `<li class="${c.ok ? "is-ok" : "is-error"}">${c.ok ? "✓" : "✗"} ${esc(c.label)}${c.detail ? ` — ${esc(c.detail)}` : ""}</li>`).join("");
    let body = "";
    if (r.checks) body += `<ul class="sql-migration-checks">${rows(r.checks)}</ul>`;
    if (r.probes) body += `<ul class="sql-migration-checks">${rows(r.probes)}</ul>`;
    if (r.warnings) {
      const w = r.warnings;
      body += `<ul class="sql-migration-checks">${(r.blocking || []).map((b) => `<li class="is-error">✗ ${esc(b)}</li>`).join("")}
        <li>Fiches : ${fmt(r.contacts)} (miroir ${fmt(r.mirror)}), liens métier contrôlés : ${fmt(r.references)}</li>
        <li>Groupes d'identifiants en double : ${fmt(w.duplicateIdGroups)} · fiches sans identifiant : ${fmt(w.missingIds)} · identifiants partagés : ${fmt(w.ambiguousAliases)}</li>
        <li>Liens vers une fiche absente : ${fmt(w.danglingLinks)} · liens ambigus : ${fmt(w.ambiguousLinks)}</li></ul>
        <p>Ces anomalies sont conservées telles quelles : aucune fiche n'est supprimée ni fusionnée.</p>
        ${r.needsAcknowledge ? `<button type="button" class="primary-action" data-sqlmig-ack>J'ai pris connaissance des anomalies, valider l'étape 7</button>` : ""}`;
    }
    if (!body) body = `<pre>${esc(JSON.stringify(r, null, 2))}</pre>`;
    return `<div class="data-panel"><h3>Résultat de l'étape ${report.step}</h3>${body}</div>`;
  }

  function html() {
    const s = state.status;
    if (!s) return `<section class="admin-panel"><h2>Migration SQL</h2><p>${esc(state.error || "Chargement…")}</p>${state.error ? `<button type="button" class="secondary-action" data-sqlmig-refresh>Réessayer</button>` : ""}</section>`;
    const next = (s.steps.find((st) => !st.done) || {}).step;
    const progress = s.progress || {};
    const steps = s.steps.map((st) => {
      const done = st.done ? `<small>fait le ${esc(new Date(st.done.at).toLocaleString("fr-FR"))} par ${esc(st.done.by)}</small>` : "";
      const button = !st.done && st.step === next && !state.busy ? `<button type="button" class="primary-action" data-sqlmig-step="${st.step}">Lancer</button>` : "";
      const rerun = st.done && [1, 7, 9].includes(st.step) && st.step + 1 === next && !state.busy ? `<button type="button" class="secondary-action" data-sqlmig-step="${st.step}">Relancer</button>` : "";
      return `<li class="${st.done ? "is-done" : st.step === next ? "is-next" : ""}"><strong>${st.step}. ${esc(st.label)}</strong> ${st.done ? "✓" : ""} ${done} ${button}${rerun}</li>`;
    }).join("");
    const counts = [
      progress.mirror != null ? `miroir ${fmt(progress.mirror)}` : "",
      progress.work != null ? `copie de travail ${fmt(progress.work)}` : "",
      progress.indexed != null ? `index ${fmt(progress.indexed)}${progress.indexReady ? " (validé)" : ""}` : "",
      progress.identityStale != null ? `identité restante ${fmt(progress.identityStale)}` : ""
    ].filter(Boolean).join(" · ");
    return `<section class="admin-panel sql-migration">
      <h2>Migration SQL des contacts</h2>
      <p>Phase : <strong>${esc(PHASES[s.phase] || s.phase)}</strong>${counts ? ` — ${esc(counts)}` : ""}</p>
      <p>Le JSON historique et la table miroir ne sont jamais modifiés. Les étapes 3 à 9 suspendent les écritures de l'administration ; prévoyez un créneau calme.</p>
      ${state.busy ? `<p class="feedback" role="status">${esc(state.busy)} Ne fermez pas cette page.</p>` : ""}
      ${state.error ? `<p class="feedback is-error" role="alert">${esc(state.error)}</p>` : ""}
      <ol class="sql-migration-steps">${steps}</ol>
      ${["locked", "verifying"].includes(s.phase) && !state.busy ? `<button type="button" class="secondary-action" data-sqlmig-rollback>Revenir au JSON historique</button>` : ""}
      ${renderReport()}
      <div class="data-panel"><h3>Journal</h3><ul>${state.log.map((l) => `<li>${esc(l)}</li>`).join("")}${(s.history || []).map((h) => `<li>${esc(new Date(h.at).toLocaleString("fr-FR"))} — ${esc(h.by)} : ${esc(h.event)}</li>`).join("")}</ul></div>
    </section>`;
  }

  function paint() {
    const root = document.querySelector("[data-sql-migration-root]");
    if (root) root.innerHTML = html();
  }

  document.addEventListener("click", (event) => {
    const target = event.target.closest("[data-sqlmig-step],[data-sqlmig-rollback],[data-sqlmig-refresh],[data-sqlmig-ack]");
    if (!target || !target.closest("[data-sql-migration-root]")) return;
    event.preventDefault();
    if (target.hasAttribute("data-sqlmig-step")) run(Number(target.getAttribute("data-sqlmig-step")));
    else if (target.hasAttribute("data-sqlmig-ack")) run(7, { acknowledge: true });
    else if (target.hasAttribute("data-sqlmig-rollback")) rollback();
    else refresh();
  });

  window.SqlMigration = {
    projection: { legacy, allocator, project },
    render() {
      if (!state.status && !state.loading && !state.error) setTimeout(refresh, 0);
      return `<div data-sql-migration-root>${html()}</div>`;
    }
  };
})();
