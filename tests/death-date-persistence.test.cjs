// Run with: node tests/death-date-persistence.test.cjs
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const path = require("node:path");
const source = fs.readFileSync(path.join(__dirname, "../app.js"), "utf8");

function extract(name) {
  const start = source.indexOf("function " + name + "(");
  assert(start >= 0, name + " missing");
  const end = source.indexOf("\n}", start);
  assert(end > start, name + " unterminated");
  return source.slice(start, end + 2);
}
const contacts = [{ id: "c1", deathDateApprox: "2026-11-28" }];
const context = { contactById: id => contacts.find(c => c.id === id), Date };
vm.createContext(context);
vm.runInContext(["validDeathDate", "deathCaseDate"].map(extract).join("\n"), context);
assert.equal(context.validDeathDate("2026-11-28"), "2026-11-28");
assert.equal(context.validDeathDate("2026-02-30"), "");
assert.equal(context.validDeathDate(""), "");
assert.equal(context.deathCaseDate({ deceasedId: "c1", deathDate: "" }), "2026-11-28");
assert.equal(context.deathCaseDate({ deceasedId: "c1", deathDate: "2026-11-27" }), "2026-11-27");
assert.equal(context.deathCaseDate({ deceasedId: "unknown", deathDate: "" }), "");
assert.match(source, /deathDate: validDeathDate\(item\.deathDate\) \|\| validDeathDate\(normalizedContactsById\.get/);
assert.match(source, /const item = \{ id: crypto\.randomUUID\(\), deceasedId: contact\.id, deathDate,/);
assert.match(source, /!rawDate \? deathCaseDate\(deathCase, contact\)/);
console.log("Death date preservation tests: OK");
