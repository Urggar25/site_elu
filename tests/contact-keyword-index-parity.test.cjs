"use strict";
const assert=require("node:assert/strict");
const path=require("node:path"), fs=require("node:fs");
const {Readable, Writable}=require("node:stream");
const {legacyFunctions,contactSearchProjection,project}=require("../migration/contact_keyword_projection.cjs");
const {indexedIdentity,loadIdentity}=require("../migration/contact_identity_audit.cjs");
const source=fs.readFileSync(path.join(__dirname,"../app.js"),"utf8");
const legacy=legacyFunctions(source);
const contacts=[
  {keywords:["Éducation","sport"]},
  {tags:[{label:"Éducation"}]},
  {keywords:["DÉCÈS","sport"]},
  {entityType:"institution",keywords:["education","sport"]},
  {keywords:"Éducation, sport;Archive"},
  {keywords:["sport"],tags:["!"]},
  {},
  {keywords:["Education supérieure","sports"]},
  {tags:["décès!"]},
];
const projected=contacts.map(c=>contactSearchProjection(c,legacy));
function appFilters({wanted=[],excluded=[],mode="OR",dead=false}) {
  return contacts.flatMap((c,i)=>{
    const legacyRow=legacy.synchronizeContactIdentity({...c});
    legacy.synchronizeDeathKeyword(legacyRow);
    return c.entityType!=="institution" && (dead || !legacy.isContactDeceased(legacyRow))
      && legacy.contactMatchesKeywords(legacyRow,wanted,mode,excluded) ? [i+1] : [];
  });
}
function lookup({wanted=[],excluded=[],mode="OR",dead=false}) {
  const pos=legacy.normalizedContactKeywordIds(wanted),neg=legacy.normalizedContactKeywordIds(excluded);
  return projected.flatMap((row,i)=>!row.institution && (dead||!row.deceased)
    && !neg.some(k=>row.keywords.includes(k))
    && (!pos.length||(mode==="AND"?pos.every(k=>row.keywords.includes(k)):pos.some(k=>row.keywords.includes(k)))) ? [i+1] : []);
}
for (const options of [{},{dead:true},{wanted:["Éducation","sport"]},{wanted:["Éducation","sport"],mode:"AND"},
  {wanted:["Éducation","sport"],excluded:["archive"]},{excluded:["archive"]},{wanted:["décès"],dead:true},
  {wanted:["Éducation"],excluded:["éducation"]},{wanted:["item"]},{wanted:["sport","sport"],mode:"AND"}]) {
  assert.deepEqual(lookup(options),appFilters(options),JSON.stringify(options));
}
assert.deepEqual(projected[2].keywords,["deces"],"deceased normalization opens no stale tag");
assert.deepEqual(projected[7].keywords,["education-superieure","sports"],"not substrings");
(async()=>{
  const completed=[];
  const sink=new Writable({write(chunk,_encoding,callback){completed.push(JSON.parse(chunk.toString()));callback();}});
  const encoded=contacts.map((c,i)=>String(i+1)+"\t"+Buffer.from(JSON.stringify(c)).toString("hex")+"\n");
  assert.equal(await project(Readable.from(encoded),sink,legacy,indexedIdentity(loadIdentity(source))),contacts.length);
  assert.match(completed[0].sha256,/^[a-f0-9]{64}$/);
  assert.equal(completed[2].deceased,true);
  await assert.rejects(project(Readable.from([encoded[2]]),sink,legacy,indexedIdentity(loadIdentity(source))),/row/);
  console.log("Projection mots-clés : parité avec le filtre historique sur 10 combinaisons.");
})().catch(err=>{console.error(err);process.exitCode=1;});
