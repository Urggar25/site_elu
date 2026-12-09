"use strict";
const fs=require("node:fs"),path=require("node:path"),vm=require("node:vm"),assert=require("node:assert/strict");
const source=fs.readFileSync(path.join(__dirname,"..","contact-sql-screen.js"),"utf8");
const ctx=vm.createContext({
  contactFields:()=>[{id:"firstName",type:"text"},{id:"birthDate",type:"date"},{id:"customFlag",type:"boolean"}],
  normalizeName:value=>String(value).trim().normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase().replace(/[^a-z0-9]+/g," ").trim(),
  normalizeContactExtraRules:x=>x||[],
  synchronizeContactIdentity:c=>c,
  synchronizeDeathKeyword:c=>c,
  contactById:id=>({id,sqlOrdinal:"8",sqlRevision:"3"}),
  showToast:()=>{}
});
vm.runInContext(source,ctx);
const result=vm.runInContext(`JSON.stringify(sqlScreenFilterPayload({
 q:"ÉLO",fields:{firstName:"Jean",birthDate:"18-65",customFlag:"true"},ops:{},page:2,perPage:25,keywordIds:["art"],
 extraRules:[{field:"firstName",op:"not_contains",value:"Éric"}]}))`,ctx);
const filters=JSON.parse(result);
assert.equal(filters.q,"elo");
assert.equal(filters.rules[1].value,"18-65");
assert.equal(filters.rules[2].value,"true");
assert.equal(filters.rules[3].value,"eric");
assert.equal(filters.page,2);
const rows=JSON.parse(vm.runInContext(`JSON.stringify([sqlScreenRow({ordinal:"3",revision:"1",historicalId:"DUP",contact:{id:"DUP",custom:1}}),sqlScreenRow({ordinal:"4",revision:"1",historicalId:"DUP",contact:{id:"DUP",custom:2}})])`,ctx));
assert.notEqual(rows[0].id,rows[1].id);
assert.equal(rows[0].sqlHistoricalId,rows[1].sqlHistoricalId);
assert.equal(rows[1].custom,2);
Object.assign(ctx,{selectedContactIds:new Set(["sql-row:3","sql-row:9"]),isAllFilteredContactSelectionActive:()=>ctx.allFiltered===true,
  contactSearchFilters:()=>({q:"",fields:{firstName:"Lure"},ops:{},page:3,perPage:25,keywordIds:[],extraRules:[]}),adminFilters:{activeSavedContactSearchId:""}});
let scope=JSON.parse(vm.runInContext("JSON.stringify(sqlScreenSelectionScope())",ctx));
assert.deepEqual(scope,{ordinals:["3","9"],expected:2});
ctx.selectedContactIds=new Set(["C1"]);
assert.throws(()=>vm.runInContext("sqlScreenSelectionScope()",ctx),/Sélection SQL invalide/);
ctx.allFiltered=true;
assert.throws(()=>vm.runInContext("sqlScreenSelectionScope()",ctx),/en cours de calcul/);
vm.runInContext("sqlContactScreen.page={total:5,rows:[]};sqlContactScreen.pending=false",ctx);
scope=JSON.parse(vm.runInContext("JSON.stringify(sqlScreenSelectionScope())",ctx));
assert.equal(scope.expected,5);
assert.equal(scope.filters.rules[0].field,"firstName");
vm.runInContext("sqlContactScreen.exactOrdinal='12'",ctx);
assert.deepEqual(JSON.parse(vm.runInContext("JSON.stringify(sqlScreenResultsScope())",ctx)),{ordinals:["12"],expected:5});
vm.runInContext("sqlContactScreen.exactOrdinal=''",ctx);
assert.deepEqual(JSON.parse(vm.runInContext("JSON.stringify(sqlScreenBulkScope('list','L1'))",ctx)),{filters:{savedListId:"L1",includeDeceased:true}});
assert.throws(()=>vm.runInContext("sqlScreenBulkScope('list','')",ctx),/Choisissez une liste/);

// Excel update in SQL mode: server matches feed the unchanged preview rules.
Object.assign(ctx,{
  document:{querySelector:()=>null,addEventListener:()=>{}},setTimeout:fn=>fn(),
  parseContactImportValue:(raw)=>raw,isDeathKeyword:v=>ctx.normalizeName(v)==="deces",
  contactKeywordValues:c=>Array.isArray(c.keywords)?c.keywords:[],
  contactDisplayName:c=>[c.firstName,c.lastName].filter(Boolean).join(" "),
  normalizeContactRecord:c=>({...c,id:"LOCAL"}),
  contactFields:()=>[{id:"firstName",type:"text"},{id:"lastName",type:"text"},{id:"city",type:"text"},{id:"email",type:"text"}],
  calls:[]
});
vm.runInContext(fs.readFileSync(path.join(__dirname,"..","bulk-contact-update.js"),"utf8"),ctx);
vm.runInContext(`sqlScreenBulk=async input=>{
  calls.push(input);
  if(input.action==="bulk-identity")return {verified:true,remaining:calls.length<2?3:0,total:9};
  const k=(n,f,c)=>bulkKey(n,f,c,"city");
  const contacts=[
    {ordinal:"2",revision:"4",inScope:true,contact:{firstName:"Zoé",lastName:"MARTIN",city:"Lure",email:""}},
    {ordinal:"5",revision:"1",inScope:false,contact:{firstName:"Paul",lastName:"DUPONT",city:"Lure"}},
    {ordinal:"6",revision:"1",inScope:true,contact:{firstName:"Léa",lastName:"PETIT",city:"Gray"}},
    {ordinal:"7",revision:"1",inScope:true,contact:{firstName:"Léa",lastName:"PETIT",city:"Gray"}}];
  const matches=[{key:k("MARTIN","Zoé","Lure"),ordinal:"2"},{key:k("DUPONT","Paul","Lure"),ordinal:"5"},{key:k("PETIT","Léa","Gray"),ordinal:"6"},{key:k("PETIT","Léa","Gray"),ordinal:"7"}]
    .filter(m=>input.keys.includes(m.key));
  return {verified:true,scopeCount:40,matches,contacts:contacts.filter(c=>matches.some(m=>m.ordinal===c.ordinal))};
}`,ctx);
(async()=>{
  const rows=[["Martin","Zoe","LURE","zoe@example.test"],["Dupont","Paul","Lure","p@example.test"],["Petit","Léa","Gray","l@example.test"],
    ["Neuf","Ana","Lure","a@example.test"],["Bis","Max","Lure","m1@example.test"],["Bis","Max","Lure","m2@example.test"]];
  ctx.rows=rows;
  const preview=JSON.parse(await vm.runInContext(`(async()=>{
    const mapping=["match_lastName","match_firstName","match_city","email"];
    const prebuilt=await sqlScreenExcelIndex(rows,mapping,"city","all","",async()=>{});
    const out=await bulkEvaluateExcelProgressive(rows,mapping,"city",[],{createMissing:true,prebuilt,resolutions:{4:"sql-row:7"}});
    return JSON.stringify({...out,contacts:[...prebuilt.contacts.keys()]});
  })()`,ctx));
  const match=JSON.parse(JSON.stringify(ctx.calls.find(c=>c.action==="bulk-match")));
  assert.equal(ctx.calls.filter(c=>c.action==="bulk-identity").length,2);
  assert.equal(match.keys.length,4,"identités répétées non recherchées");
  assert.deepEqual(match.fields,["email"]);
  assert.deepEqual(match.scope,{filters:{includeDeceased:true}});
  assert.equal(preview.scopeCount,40);
  assert.deepEqual(preview.items.map(i=>[i.id,i.changes.email]),[["sql-row:2","zoe@example.test"],["sql-row:7","l@example.test"]]);
  assert.deepEqual(preview.creates.map(c=>c.contact.lastName),["Neuf"]);
  assert.equal(preview.errors.outsideScope,1);
  assert.equal(preview.errors.duplicate,2);
  assert.equal(preview.ambiguous.length,0,"ambiguïté résolue par le choix enregistré");
  const fields=JSON.parse(vm.runInContext(`JSON.stringify(bulkSqlCreateFields({id:"X",createdAt:"t",comments:[],tags:["a"],firstName:"Ana",keywords:["a"]}))`,ctx));
  assert.deepEqual(fields,{firstName:"Ana",keywords:["a"]});
  console.log("Contact SQL adapter tests OK");
})().catch(error=>{console.error(error);process.exit(1);});
