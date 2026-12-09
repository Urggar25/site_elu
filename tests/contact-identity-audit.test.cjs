"use strict";
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const {Readable} = require("node:stream");
const {audit,indexedIdentity,loadIdentity} = require("../migration/contact_identity_audit.cjs");
const source = fs.readFileSync(path.join(__dirname,"../app.js"),"utf8");
const id = indexedIdentity(loadIdentity(source));
assert.equal(id({prenom:"Élodie",nom:"Du-Pas",dateNaissance:"2/3/90"}), "DU_PAS_ELODIE_02_03_1990");
assert.equal(id({firstName:"Élodie",lastName:"Du-Pas",birthDate:"1990-03-02"}), "DU_PAS_ELODIE_02_03_1990_2");
const lines = [
    {id:"old",firstName:"Élodie",lastName:"Du-Pas",birthDate:"1990-03-02"},
    {id:"old",firstName:"Élodie",lastName:"Du-Pas",birthDate:"1990-03-02"},
    {id:"DU_PAS_ELODIE_02_03_1990",firstName:"Another"},
    {firstName:"Zoé"}
].map((r,i) => (i+1)+"\t"+Buffer.from(JSON.stringify(r)).toString("hex")+"\n");
(async () => {
    const result = await audit(Readable.from(lines),{
        deathCases:[{deceasedId:"old",relatives:[{contactId:"DU_PAS_ELODIE_02_03_1990_2"}]}],
        calendarEvents:[{contactIds:["not-found"],attendanceByDate:{"2026-09-01":[{contactId:"DU_PAS_ELODIE_02_03_1990"}]}}],
        savedContactSearches:[{includeIds:["NOM_ZOE_00_00_0000"],excludeIds:["old"]}],
    },source);
    assert.equal(result.contacts,4);
    assert.equal(result.absentOrInvalidIds,1);
    assert.equal(result.legacyIdDuplicateGroups,1);
    assert.equal(result.changedByLegacyNormalization,3);
    assert.equal(result.conflictingIdentityGroups,2);
    assert.deepEqual(result.references.deathCases,{total:2,resolved:1,ambiguous:1,missing:0});
    assert.deepEqual(result.references.calendarEvents,{total:2,resolved:0,ambiguous:1,missing:1});
    assert.deepEqual(result.references.savedContactSearches,{total:2,resolved:1,ambiguous:1,missing:0});
    const candidates=await audit(Readable.from(lines),{
        deathCases:[{deceasedId:"old"}],calendarEvents:[{contactIds:["DU_PAS_ELODIE_02_03_1990"]}]
    },source,[1,2,3,4,8,1]);
    assert.deepEqual(candidates.deletionCheck,{selected:5,found:4,notFound:1,
        missingLegacyId:1,ambiguousIdentity:3,linked:3,noKnownObstacle:0});
    await assert.rejects(audit(Readable.from(lines),{},source,["1"]),/invalid/);
    await assert.rejects(audit(Readable.from([lines[2]]),{},source),/sequence/);
    console.log("Contact identity rehearsal: canonical IDs, duplicate/shadow IDs and references OK");
})().catch(error=>{console.error(error);process.exitCode=1;});
