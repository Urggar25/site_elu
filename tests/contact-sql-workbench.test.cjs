"use strict";
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const code = fs.readFileSync(path.join(__dirname,"../assets/contact-sql-workbench.js"),"utf8");

class Element {
  constructor() {
    this.listeners = new Map();
    this.children = [];
    this.textContent = "";
    this.value = "";
  }
  addEventListener(name, fn) { this.listeners.set(name, fn); }
  append(el) { this.children.push(el); }
  replaceChildren(...children) { this.children = children; }
  focus() { this.focused = true; }
  event(name = "click") { return this.listeners.get(name)({preventDefault(){}}); }
}
async function run() {
  const elements = Object.fromEntries(["filters","contacts","list-status","editor","editor-title","edit-contact",
    "editor-status","save","reload","previous","next"].map(id=>[id,new Element()]));
  elements.editor.hidden = true;
  const inputs = new Map(["email","phone","mobile","notes"].map(key=>[key,new Element()]));
  elements["edit-contact"].elements = {namedItem: k=>inputs.get(k)};
  let filterEntries = [];
  const calls = [], queue = [];
  const send = (payload, status=200) => ({ok: status<400, status, json:async()=>payload});
  const tick = () => new Promise(resolve=>setImmediate(resolve));
  const contact = {ordinal:"2", revision:"1",contact:{firstName:"<literal>",lastName:"Test",city:"Lure",email:"start@example.invalid"}};
  queue.push(send({ok:true,records:[contact],nextCursor:"2"}));
  vm.runInNewContext(code, {
    document:{getElementById:id=>elements[id],createElement:()=>new Element(),
      querySelector:()=>({content:"fixture-token"})},
    window:{confirm:()=>true},
    FormData:class { [Symbol.iterator]() { return filterEntries[Symbol.iterator](); } },
    fetch:async (url, opts)=>{
      assert.equal(url,"contact_sql_workbench_api.php");
      assert.equal(opts.headers["X-Contact-Workbench-Token"],"fixture-token");
      assert.equal(opts.credentials,"same-origin");
      calls.push(JSON.parse(opts.body));
      assert.ok(queue.length,"Unexpected or repeated request");
      return queue.shift();
    },
  });
  await tick();
  assert.equal(elements.contacts.children[0].children[1].textContent,"<literal>");
  assert.equal(elements.next.disabled,false);
  queue.push(send({ok:true,records:[contact],nextCursor:null}));
  elements.next.event();
  await tick();
  assert.equal(calls.at(-1).after,"2");
  assert.equal(elements.previous.disabled,false);
  assert.equal(elements.next.disabled,true);

  filterEntries = [["city", "  Lure "]];
  queue.push(send({ok:true,records:[contact],nextCursor:"2"}));
  elements.filters.event("submit");
  await tick();
  assert.equal(calls.at(-1).city,"Lure");
  assert.equal(calls.at(-1).after,"0");
  assert.equal(elements.previous.disabled,true);

  queue.push(send({ok:true,record:contact}));
  elements.contacts.children[0].children[3].children[0].event();
  await tick();
  assert.equal(elements.editor.hidden,false);
  assert.equal(inputs.get("email").value,"start@example.invalid");
  assert.equal(elements["editor-title"].focused,true);
  inputs.get("email").value="changed@example.invalid";
  queue.push(send({ok:true,verified:true,revision:"2"}));
  await elements["edit-contact"].event("submit");
  assert.deepEqual(calls.at(-1),{action:"save",ordinal:"2",revision:"1",patch:{email:"changed@example.invalid"}});
  assert.match(elements["editor-status"].textContent,/Révision 2/);

  inputs.get("notes").value="Garder mon brouillon";
  queue.push(send({ok:false,error:"Fiche modifiée"},409));
  await elements["edit-contact"].event("submit");
  assert.equal(inputs.get("notes").value,"Garder mon brouillon");
  assert.equal(elements.save.disabled,true);
  const total = calls.length;
  await elements["edit-contact"].event("submit");
  assert.equal(calls.length,total,"Never repeat an uncertain save automatically");
  queue.push(send({ok:true,record:{...contact,revision:"3"}}));
  elements.reload.event();
  await tick();
  assert.equal(elements.save.disabled,false,"Explicit reload clears conflict");
  assert.match(elements["editor-status"].textContent,/Révision 3/);
  console.log("Atelier SQL : pagination, édition, conflit et rechargement explicite : OK");
}
run().catch(error=>{console.error(error);process.exitCode=1;});
