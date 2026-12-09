#!/usr/bin/env node
"use strict";
// The browser projection of the "Migration SQL" screen must equal the CLI projection, record for record.
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const assert = require("node:assert/strict");
const {createHash, webcrypto} = require("node:crypto");
const {legacyFunctions, contactSearchProjection} = require("./contact_keyword_projection.cjs");
const {indexedIdentity, loadIdentity} = require("./contact_identity_audit.cjs");

const source = fs.readFileSync(path.join(__dirname, "..", "app.js"), "utf8");
const legacy = legacyFunctions(source), identity = loadIdentity(source);
const globals = {};
for (const name of ["synchronizeDeathKeyword", "contactKeywordValues", "slugify", "isContactDeceased"]) globals[name] = legacy[name];
for (const name of ["synchronizeContactIdentity", "contactBaseId"]) globals[name] = identity[name];
const context = vm.createContext({...globals, crypto: webcrypto, TextEncoder, setTimeout,
  document: {addEventListener() {}, querySelector() { return null; }}});
context.window = context;
context.globalThis = context;
vm.runInContext(fs.readFileSync(path.join(__dirname, "..", "contact-sql-migration.js"), "utf8"), context);

const records = [
  {id: "C1", firstName: "Jean", lastName: "DUPONT", city: "Lure", keywords: ["Sport", "sport"]},
  {id: "C2", firstName: "Zoé", lastName: "MARTIN", city: "Lure (70)", keywords: "Culture; Bénévole"},
  {firstName: "Jean", lastName: "DUPONT", city: "Lure"},
  {firstName: "Jean", lastName: "DUPONT", city: "Lure"},
  {id: 42, firstName: "Paul", lastName: "PETIT", keywords: ["décès"]},
  {id: "", lastName: "VIDE", tags: [{label: "Ami"}]},
  {id: "INST", entityType: "institution", city: "Lure"}
];
(async () => {
  const {legacy: browserLegacy, allocator, project} = context.SqlMigration.projection;
  const fn = browserLegacy(), allocate = allocator(fn), cliAllocate = indexedIdentity(identity);
  for (const [i, record] of records.entries()) {
    const payload = JSON.stringify(record);
    const browser = await project({ordinal: String(i + 1), payload}, fn, allocate);
    const cli = contactSearchProjection(JSON.parse(payload), legacy);
    const rawId = typeof record.id === "string" && record.id ? record.id : Number.isSafeInteger(record.id) ? String(record.id) : null;
    cli.aliases = [...new Set([rawId, cliAllocate(JSON.parse(payload))].filter(Boolean))].sort();
    cli.ordinal = String(i + 1);
    cli.sha256 = createHash("sha256").update(Buffer.from(payload, "utf8")).digest("hex");
    assert.deepEqual(JSON.parse(JSON.stringify(browser)), JSON.parse(JSON.stringify(cli)), "record " + (i + 1));
  }
  console.log("Contact SQL migration browser projection OK");
})().catch((error) => { console.error(error); process.exitCode = 1; });
