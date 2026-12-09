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
console.log("Contact SQL adapter tests OK");
