#!/usr/bin/env node
"use strict";
// Offline counts only. No IDs, record contents, or recipient addresses leave this command.
const fs = require("node:fs");
const path = require("node:path");
const readline = require("node:readline");
const vm = require("node:vm");

function loadIdentity(source) {
  const start = source.indexOf("\nfunction contactIdentityValue(");
  const end = source.indexOf("\nfunction normalizeContactRecord(", start);
  if (start < 0 || end <= start) throw Error("Legacy identity functions not found");
  // Use the canonical JS functions without executing the site, DOM, or networking.
  const sandbox = vm.createContext(Object.create(null), {codeGeneration: {strings:false, wasm:false}});
  vm.runInContext(source.slice(start, end), sandbox, {timeout: 1000});
  return sandbox;
}

function indexedIdentity(identity) {
  const used = new Set(), next = new Map();
  return record => {
    const canonical = identity.synchronizeContactIdentity({...record});
    const baseId = identity.contactBaseId(canonical);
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

function* references(state) {
  const collection = (v) => Array.isArray(v) ? v : [];
  function* rows(v, keys, lists = []) {
    for (const row of collection(v)) {
      if (!row || typeof row !== "object") continue;
      for (const k of keys) yield row[k];
      for (const k of lists) yield* collection(row[k]);
    }
  }
  yield ["permanenceRequests", rows(state.permanenceRequests, ["contactId"])];
  yield ["teamTasks", rows(state.teamTasks, ["linkedContactId"])];
  yield ["calendarEvents", (function*() {
    yield* rows(state.calendarEvents, [], ["contactIds"]);
    for (const event of collection(state.calendarEvents)) {
      for (const attendees of Object.values(event?.attendanceByDate || {})) yield* rows(attendees, ["contactId"]);
    }
  })()];
  yield ["campaignEvents", (function*() {
    for (const event of collection(state.campaignEvents)) yield* rows(event?.participants, ["contactId"]);
  })()];
  yield ["deathCases", (function*() {
    yield* rows(state.deathCases, ["deceasedId"]);
    for (const item of collection(state.deathCases)) yield* rows(item?.relatives, ["contactId"]);
  })()];
  yield ["specialLetters", rows(state.specialLetters, ["contactId"])];
  yield ["trombinoscopePeople", rows(state.trombinoscopePeople, ["linkedContactId"])];
  yield ["institutions", rows(state.institutions, ["mayorContactId","legacyContactId"], ["deputyContactIds"])];
  yield ["savedContactSearches", rows(state.savedContactSearches, [], ["includeIds","excludeIds","snapshotIds"])];
}

function parseDeletionOrdinals(values) {
  if (!Array.isArray(values) || !values.length || values.length>20000
    || values.some(v=>!Number.isSafeInteger(v) || v<1)) {
    throw Error("Deletion candidate ordinals are invalid");
  }
  return new Set(values);
}

async function audit(input, metadata, source, requestedOrdinals = null) {
  // A zero value marks ambiguity. The index only contains identities and ordinals.
  const match = new Map(), historical = new Map();
  const project = indexedIdentity(loadIdentity(source));
  const selected = requestedOrdinals === null ? null : parseDeletionOrdinals(requestedOrdinals);
  const candidates = new Map(), selectedAliases = new Map();

  const counts = {contacts:0, absentOrInvalidIds:0, legacyIdDuplicateGroups:0,
                  changedByLegacyNormalization:0, conflictingIdentityGroups:0, references:{}};
  const add = (map, id, ordinal) => {
    const old = map.get(id);
    if (old === undefined) map.set(id, ordinal);
    else if (old !== ordinal) map.set(id, 0);
    return old !== undefined && old !== 0 && old !== ordinal;
  };
  for await (const line of readline.createInterface({input, crlfDelay:Infinity})) {
    const tab = line.indexOf("\t");
    const ordinal = Number(line.slice(0, tab));
    const encoded = line.slice(tab + 1);
    if (tab < 1 || !/^[1-9]\d*$/.test(line.slice(0,tab)) || ordinal !== counts.contacts + 1
        || !/^(?:[\da-fA-F]{2})+$/.test(encoded)) throw Error("Invalid snapshot row sequence or encoding");
    const record = JSON.parse(new TextDecoder("utf-8",{fatal:true}).decode(Buffer.from(encoded,"hex")));
    if (!record || Array.isArray(record) || typeof record !== "object") throw Error("Invalid contact object");
    const legacy = typeof record.id === "string" && record.id ? record.id
                : Number.isSafeInteger(record.id) ? String(record.id) : null;
    const canonical = project(record);
    counts.contacts++;
    if (legacy === null) {
      counts.absentOrInvalidIds++;
    } else {
      if (add(historical, legacy, ordinal)) counts.legacyIdDuplicateGroups++;
      if (legacy !== canonical) counts.changedByLegacyNormalization++;
      if (add(match, legacy, ordinal)) counts.conflictingIdentityGroups++;
    }
    if (add(match, canonical, ordinal)) counts.conflictingIdentityGroups++;
    if (selected?.has(ordinal)) {
      const row = {missingLegacyId:legacy===null,ambiguousIdentity:false,linked:false};
      candidates.set(ordinal,row);
      for (const id of new Set([legacy,canonical])) {
        if (id===null) continue;
        if (!selectedAliases.has(id)) selectedAliases.set(id,[]);
        selectedAliases.get(id).push(row);
      }
    }

  }
  for (const [id, rows] of selectedAliases) {
    if (match.get(id)===0) rows.forEach(row=>{ row.ambiguousIdentity=true; });
  }
  for (const [collection, values] of references(metadata)) {
    const result = {total:0, resolved:0, ambiguous:0, missing:0};
    for (const value of values) {
      const id = typeof value === "string" ? value : Number.isSafeInteger(value) ? String(value) : "";
      if (!id) continue;
      result.total++;
      (selectedAliases.get(id) || []).forEach(row=>{ row.linked=true; });

      const hit = match.get(id);
      if (hit === undefined) result.missing++;
      else if (hit === 0) result.ambiguous++;
      else result.resolved++;
    }
    counts.references[collection] = result;
  }
  if (selected) {
    const rows=[...candidates.values()];
    counts.deletionCheck={selected:selected.size,found:rows.length,notFound:selected.size-rows.length,
      missingLegacyId:rows.filter(r=>r.missingLegacyId).length,
      ambiguousIdentity:rows.filter(r=>r.ambiguousIdentity).length,
      linked:rows.filter(r=>r.linked).length,
      noKnownObstacle:rows.filter(r=>!r.missingLegacyId&&!r.ambiguousIdentity&&!r.linked).length};
  }
  return counts;
}

if (require.main === module) {
  (async () => {
    const [input, meta, list] = process.argv.slice(2);
    if (!input || !meta || process.argv.length > 5) throw Error("Usage: contact_identity_audit.cjs contacts.tsv metadata.json [candidate-ordinals.json]");
    const candidateOrdinals = list ? JSON.parse(fs.readFileSync(list,"utf8")) : null;
    if (list) parseDeletionOrdinals(candidateOrdinals);
    const metadata = JSON.parse(fs.readFileSync(meta,"utf8"));
    if (!metadata || Array.isArray(metadata) || typeof metadata !== "object" || Object.hasOwn(metadata,"localContacts")) {
      throw Error("Metadata must omit the contact collection");
    }
    const source = fs.readFileSync(path.join(__dirname,"..","app.js"),"utf8");
    console.log(JSON.stringify(await audit(fs.createReadStream(input), metadata, source, candidateOrdinals),null,2));
  })().catch(() => {
    // JSON parser/stream errors can include raw personal data or private paths.
    console.error("Identity rehearsal failed; no data was written.");
    process.exitCode = 1;
  });
}
module.exports = {audit,indexedIdentity,loadIdentity};
