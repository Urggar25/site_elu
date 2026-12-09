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
console.log("Contact SQL adapter tests OK");
