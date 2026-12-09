"use strict";
(() => {
  const get = id => document.getElementById(id);
  const filters = get("filters"), rows = get("contacts"), listStatus = get("list-status");
  const editor = get("editor"), title = get("editor-title"), form = get("edit-contact");
  const editorStatus = get("editor-status"), save = get("save"), reload = get("reload");
  const previous = get("previous"), next = get("next");
  const create = get("create-contact"), rename = get("rename-contact"), retire = get("retire-contact");
  let pendingCreation = null, busyCreate = false;
  const receipt = () => window.crypto.randomUUID().replace(/-/g,"");
  const names = f => Object.fromEntries([...new FormData(f)].map(([key,v])=>[key,v.trim()]));

  const token = document.querySelector('meta[name="contact-workbench-token"]').content;
  const keys = ["email", "phone", "mobile", "notes"];
  let selection = null, busyEdit = false, mustReload = false;
  const keywordsEnabled = Boolean(filters.querySelector?.('[name="keywordMode"]'));
  const keywordIds = value => [...new Set(String(value || "").split(/[,;]/).map(v=>
    v.trim().normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase().replace(/[^a-z0-9]+/g,"-")
      .replace(/^-|-$/g,"") || "item").filter(id=>id!=="item"))].slice(0,100);
  let activeFilters = {}, cursors = [null], nextCursor = null, listRequest = 0, busyList = false;

  async function request(action, fields = {}) {
    const endpoint = ["create","rename","retire"].includes(action) ? "admin.php?action=sql-contact-rehearsal" : "contact_sql_workbench_api.php";
    const response = await fetch(endpoint, {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: {"Content-Type": "application/json", "X-Contact-Workbench-Token": token},
      body: JSON.stringify({action, ...fields}),
    });
    let outcome;
    try {
      outcome = await response.json();
    } catch {
      const error = new Error("Le serveur n’a pas confirmé le résultat.");
      error.status = response.status;
      throw error;
    }
    if (!response.ok || outcome?.ok !== true) {
      const error = new Error(outcome?.error || "Le serveur n’a pas confirmé le résultat.");
      error.status = response.status;
      throw error;
    }
    return outcome;
  }

  function cell(parent, text) {
    const el = document.createElement("td");
    el.textContent = typeof text === "string" ? text : "";
    parent.append(el);
    return el;
  }

  function refreshControls() {
    previous.disabled = busyList || cursors.length < 2;
    next.disabled = busyList || nextCursor === null;
    save.disabled = busyEdit || mustReload || !selection;
    reload.disabled = busyEdit || !selection;
    for (const key of keys) form.elements.namedItem(key).disabled = busyEdit;
    if (retire) retire.disabled = busyEdit || mustReload || !selection;
    if (rename) for (const field of rename.elements) field.disabled = busyEdit || mustReload;

  }

  async function loadPage(query, stack) {
    const thisRequest = ++listRequest;
    busyList = true;
    refreshControls();
    listStatus.textContent = "Recherche en cours…";
    try {
      const data = await request(keywordsEnabled ? "search-page" : "page", {limit: 30, ...query, after: stack.at(-1) || "0"});
      if (thisRequest !== listRequest) return;
      rows.replaceChildren();
      for (const item of data.records) {
        const tr = document.createElement("tr");
        const contact = item.contact;
        cell(tr, contact.lastName || contact.usageName || "");
        cell(tr, contact.firstName || "");
        cell(tr, contact.city || "");
        const action = document.createElement("button");
        action.type = "button";
        action.textContent = "Ouvrir";
        action.addEventListener("click", () => openContact(item.ordinal));
        cell(tr, "").append(action);
        rows.append(tr);
      }
      activeFilters = query;
      cursors = stack;
      nextCursor = data.nextCursor;
      listStatus.textContent = data.records.length
        ? `Page ${stack.length} · ${data.records.length} fiche(s)`
        : "Aucune fiche pour cette recherche.";
    } catch (error) {
      if (thisRequest === listRequest) listStatus.textContent = error.message || "Recherche indisponible.";
    } finally {
      if (thisRequest === listRequest) {
        busyList = false;
        refreshControls();
      }
    }
  }

  function fieldValues() {
    return Object.fromEntries(keys.map(key => [key, form.elements.namedItem(key).value]));
  }

  function abandonAllowed() {
    if (!selection) return true;
    const values = fieldValues();
    return !keys.some(key => values[key] !== selection.initial[key])
      || window.confirm("Abandonner les changements qui ne sont pas enregistrés ?");
  }

  async function openContact(ordinal) {
    if (busyEdit || !abandonAllowed()) return;
    busyEdit = true;
    refreshControls();
    try {
      const data = await request("by-ordinal", {ordinal});
      const {record} = data;
      if (!record || typeof record.revision !== "string" || record.ordinal !== ordinal) {
        throw new Error("La fiche n’a pas été confirmée.");
      }
      const c = record.contact;
      for (const key of keys) form.elements.namedItem(key).value = typeof c[key] === "string" ? c[key] : "";
      selection = {ordinal, revision: record.revision, initial: fieldValues()};
      mustReload = false;
      if (rename) {
        rename.hidden = !/^SQLTEST_[A-F0-9]{32}$/.test(c.id || "");
        for (const k of ["firstName","lastName","city"]) rename.elements.namedItem(k).value= typeof c[k]==="string" ? c[k] : "";
      }
      title.textContent = [c.firstName, c.lastName].filter(value => typeof value === "string" && value).join(" ")
        || "Fiche sans nom";
      editor.hidden = false;
      editorStatus.textContent = `Ligne ${ordinal} · Révision ${record.revision}`;
      title.focus();
    } catch (error) {
      (editor.hidden ? listStatus : editorStatus).textContent = error.message || "Fiche indisponible.";
    } finally {
      busyEdit = false;
      refreshControls();
    }
  }

  filters.addEventListener("submit", event => {
    event.preventDefault();
    const query = Object.fromEntries([...new FormData(filters)].map(([k, v]) => [k, v.trim()]).filter(([,v]) => v));
    if (keywordsEnabled) {
      query.keywordIds=keywordIds(query.keywordIds);
      query.keywordExcludeIds=keywordIds(query.keywordExcludeIds);
      query.includeDeceased=query.includeDeceased==="1";
    }
    loadPage(query, [null]);
  });
  previous.addEventListener("click", () => loadPage(activeFilters, cursors.slice(0, -1)));
  next.addEventListener("click", () => nextCursor !== null && loadPage(activeFilters, [...cursors, nextCursor]));
  reload.addEventListener("click", () => selection && openContact(selection.ordinal));
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (!selection || busyEdit || mustReload) return;
    const values = fieldValues();
    const patch = Object.fromEntries(keys.filter(key => values[key] !== selection.initial[key]).map(key => [key, values[key]]));
    if (!Object.keys(patch).length) {
      editorStatus.textContent = "Aucun changement à enregistrer.";
      return;
    }
    busyEdit = true;
    refreshControls();
    editorStatus.textContent = "Enregistrement…";
    try {
      const data = await request("save", {ordinal: selection.ordinal, revision: selection.revision, patch});
      if (data.verified !== true || typeof data.revision !== "string") {
        throw new Error("Le serveur n’a pas confirmé l’enregistrement.");
      }
      selection = {...selection, revision: data.revision, initial: values};
      editorStatus.textContent = `Enregistré dans la copie · Révision ${data.revision}`;
    } catch (error) {
      // Preserve the draft, and never retry a write with an uncertain result.
      mustReload = error.status !== 400 && error.status !== 413;
      editorStatus.textContent = (error.message || "Résultat non confirmé.") + (mustReload
        ? " Tes modifications sont encore visibles. Copie-les si besoin, puis recharge la fiche pour vérifier." : "");
    } finally {
      busyEdit = false;
      refreshControls();
    }
  });
  create?.addEventListener("submit", async event => {
    event.preventDefault();
    if (busyCreate) return;
    const status = get("create-status");
    const values = names(create);
    // If the previous result was unclear, allow only a deliberate replay with the same receipt and content.
    if (pendingCreation && JSON.stringify(values)!==JSON.stringify(pendingCreation.values)) {
      status.textContent = "Le résultat précédent reste à vérifier. Rétablis les valeurs et réessaie sans les modifier.";
      return;
    }
    pendingCreation ??= {values, receipt:receipt()};
    busyCreate=true;
    for (const field of create.elements) field.disabled=true;
    status.textContent = "Création dans la copie…";
    try {
      const result = await request("create", {...values,receipt:pendingCreation.receipt});
      if (result.verified !== true || typeof result.ordinal !== "string") throw new Error("Création non confirmée.");
      pendingCreation=null;
      create.reset();
      status.textContent = "Fiche créée dans la copie.";
      await loadPage(activeFilters,[null]);
    } catch (error) {
      if (error.status===400 || error.status===413 || error.status===409) pendingCreation=null;
      status.textContent=(error.message || "Création non confirmée.")+(pendingCreation
        ? " Si tu réessaies, les mêmes valeurs ne créeront pas de doublon." : "");
    } finally {
      busyCreate=false;
      for (const field of create.elements) field.disabled=false;
    }
  });
  async function changeLifecycle(action, data = {}) {
    if (!selection || busyEdit || mustReload || !abandonAllowed()) return;
    busyEdit=true;
    refreshControls();
    editorStatus.textContent="Vérification en cours…";
    const {ordinal,revision}=selection;
    try {
      const result=await request(action,{...data,ordinal,revision,receipt:receipt()});
      if (result.verified!==true || result.ordinal!==ordinal) throw new Error("Résultat non confirmé.");
      if (action==="retire") {
        selection=null;
        editor.hidden=true;
        await loadPage(activeFilters,[null]);
        listStatus.textContent+=" · Fiche archivée dans la copie.";
      } else {
        const outcome=await request("by-ordinal",{ordinal});
        if (typeof outcome.record?.revision!=="string") throw new Error("Relis la fiche pour vérifier sa révision.");
        const {contact,revision:currentRevision}=outcome.record;
        for (const key of keys) form.elements.namedItem(key).value=typeof contact[key]==="string"?contact[key]:"";
        selection={ordinal,revision:currentRevision,initial:fieldValues()};
        title.textContent=[contact.firstName,contact.lastName].join(" ");
        editorStatus.textContent=`Identité enregistrée dans la copie · Révision ${currentRevision}`;
      }
    } catch (error) {
      mustReload=error.status!==400 && error.status!==413;
      editorStatus.textContent=(error.message || "Résultat non confirmé.")+(mustReload
        ? " Vérifie en rechargeant la fiche avant une nouvelle modification." : "");
    } finally {
      busyEdit=false;
      refreshControls();
    }
  }
  rename?.addEventListener("submit", event => {event.preventDefault(); changeLifecycle("rename", names(rename));});
  retire?.addEventListener("click", () => {
    if (window.confirm("Archiver cette fiche dans la copie de test uniquement ?")) changeLifecycle("retire");
  });
  loadPage({}, [null]);
})();
