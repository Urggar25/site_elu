#!/usr/bin/env node
"use strict";
// Only run on frozen staging data. Output is an internal index manifest, not a report to share.
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const readline = require("node:readline");
const {once} = require("node:events");
const {indexedIdentity,loadIdentity} = require("./contact_identity_audit.cjs");
const {createHash} = require("node:crypto");

function legacyFunctions(source) {
  const names = ["slugify","normalizeName","contactKeywordValues","normalizedContactKeywordIds",
    "contactIdentityValue","normalizeContactDateValue","synchronizeContactIdentity","isDeathKeyword",
    "contactHasDeathKeyword","synchronizeDeathKeyword","isContactDeceased","contactMatchesKeywords"];
  const snippets = names.map(name=>{
    const start=source.indexOf("\nfunction "+name+"("), end=source.indexOf("\n}",start+1);
    if(start<0 || end<start) throw Error("Legacy filter function missing");
    return source.slice(start,end+2);
  });
  const sandbox=vm.createContext(Object.create(null),{codeGeneration:{strings:false,wasm:false}});
  vm.runInContext(snippets.join("\n"),sandbox,{timeout:1000});
  return sandbox;
}

function contactSearchProjection(raw, legacy) {
  if (!raw || typeof raw!=="object" || Array.isArray(raw)) throw Error("Invalid source record");
  const contact=legacy.synchronizeContactIdentity({...raw});
  legacy.synchronizeDeathKeyword(contact);
  const keywords=Array.from(new Set(legacy.contactKeywordValues(contact).map(v=>legacy.slugify(v))))
    .filter(id=>id!=="item").sort();
  if (keywords.some(id=>id.length>768)) throw Error("Keyword too long: review before index build");
  return {institution:raw.entityType==="institution", deceased:legacy.isContactDeceased(contact),keywords};
}
async function project(input, sink, legacy, allocateId) {
  let n=0;
  const utf8=new TextDecoder("utf-8",{fatal:true});
  for await (const line of readline.createInterface({input,crlfDelay:Infinity})) {
    const sep=line.indexOf("\t"), ordinal=line.slice(0,sep), hex=line.slice(sep+1);
    if (sep<1 || ordinal!==String(++n) || !/^(?:[\da-fA-F]{2})+$/.test(hex)) throw Error("Unexpected snapshot row");
    const bytes=Buffer.from(hex,"hex");
    const contact=JSON.parse(utf8.decode(bytes));
    const row=contactSearchProjection(contact,legacy);
    const rawId = typeof contact.id === "string" && contact.id ? contact.id
      : Number.isSafeInteger(contact.id) ? String(contact.id) : null;
    const canonicalId=allocateId(contact);
    row.aliases=[...new Set([rawId,canonicalId].filter(Boolean))].sort();
    if (row.aliases.some(id=>Buffer.byteLength(id)>768)) throw Error("Oversized alias");
    row.ordinal=ordinal;
    row.sha256=createHash("sha256").update(bytes).digest("hex");
    if (!sink.write(JSON.stringify(row)+"\n")) await once(sink,"drain");
  }
  if (!n) throw Error("No records to index");
  return n;
}
if (require.main===module) {
  (async()=>{
    if(process.argv.length!==3) throw Error("Expected one private snapshot file");
    const source=fs.readFileSync(path.join(__dirname,"..","app.js"),"utf8");
    await project(fs.createReadStream(process.argv[2]),process.stdout,legacyFunctions(source),indexedIdentity(loadIdentity(source)));
  })().catch(()=>{
    console.error("Projection impossible. Ne pas importer le fichier partiel.");
    process.exitCode=1;
  });
}
module.exports={legacyFunctions,contactSearchProjection,project};
