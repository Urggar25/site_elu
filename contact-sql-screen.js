/* Adapter for the existing Contacts view. Never stores partial SQL rows in adminState.localContacts. */
const sqlContactScreen = {refs:new Map(),refsPending:false,refsError:"",exactOrdinal:"",active:false, csrf:"", page:null, lastPeople:null, key:"", pending:false, error:"", request:0, keywords:[], baseline:null, busy:false};
function sqlScreenReset() {
  sqlContactScreen.pageController?.abort();
  Object.assign(sqlContactScreen,{active:false,csrf:"",page:null,lastPeople:null,key:"",pending:false,error:"",keywords:[],baseline:null,busy:false});
  sqlContactScreen.request++;sqlContactScreen.refs.clear();sqlContactScreen.refsPending=false;sqlContactScreen.refsError="";sqlContactScreen.exactOrdinal="";
}
function sqlScreenUseState(data) {
  sqlContactScreen.pageController?.abort();
  const first=!sqlContactScreen.active;
  sqlContactScreen.active=true;
  sqlContactScreen.csrf=String(data.csrf||"");
  sqlContactScreen.keywords=Array.isArray(data.keywords)?data.keywords:[];
  sqlContactScreen.key="";sqlContactScreen.page=null;sqlContactScreen.pending=false;sqlContactScreen.error="";
  sqlContactScreen.request++;sqlContactScreen.refs.clear();sqlContactScreen.refsPending=false;sqlContactScreen.refsError="";
  if(first){activeAdminSection="contacts";selectedContactId="";clearContactSelection();adminFilters.activeSavedContactSearchId="";}
}
function sqlScreenFilterPayload(filters) {
  const fields=new Map(contactFields().map(f=>[f.id,f]));
  const rule=(field,op,value)=>{
    const raw=String(value??"").trim();
    const special=["before","after"].includes(op)||(op==="contains"&&(fields.get(field)?.type==="boolean"||(field==="birthDate"&&/^\d+(?:\s*-\s*\d+)?$/.test(raw))));
    return {field,op,value:special?raw:normalizeName(raw)};
  };
  return {q:normalizeName(filters.q||""),includeDeceased:!!filters.includeDeceased,
    keywordIds:filters.keywordIds||[],keywordExcludeIds:filters.keywordExcludeIds||[],keywordMode:filters.keywordMode,
    rules:[...Object.entries(filters.fields||{}).filter(([id])=>fields.has(id)).map(([id,v])=>rule(id,filters.ops?.[id]||"contains",v)),
      ...normalizeContactExtraRules(filters.extraRules).map(r=>rule(r.field,r.op,r.value))],
    fieldJoinMode:filters.fieldJoinMode,activityKind:filters.activityKind,sortBy:filters.sortBy,sortOrder:filters.sortOrder,
    page:filters.page,perPage:filters.perPage};
}
async function sqlScreenRequest(input,signal) {
  const response=await fetch(API_BASE+"/admin.php?action=sql-screen",{method:"POST",credentials:"include",
    headers:{"Content-Type":"application/json","X-Contact-Screen-Token":sqlContactScreen.csrf},body:JSON.stringify(input),signal});
  const data=await response.json().catch(()=>({}));
  if(response.status===401){expireCurrentSession();throw new Error("Session expirée.");}
  if(!response.ok||data.ok!==true)throw new Error(data.error||"Requête SQL indisponible.");
  return data;
}
function sqlScreenRow(row) {
  // The ordinal is only a selection key in this frozen working database; never write it into a business reference.
  const contact=synchronizeContactIdentity({...row.contact});
  synchronizeDeathKeyword(contact);
  return {...contact,id:"sql-row:"+row.ordinal,sqlHistoricalId:row.historicalId,sqlLinkId:row.linkId||"",sqlOrdinal:String(row.ordinal),sqlRevision:String(row.revision)};
}
function sqlScreenCurrentPayload(filters=contactSearchFilters()) {
  const payload=sqlScreenFilterPayload(filters);
  if(sqlContactScreen.exactOrdinal)payload.selectedOrdinals=[sqlContactScreen.exactOrdinal];
  else if(adminFilters.activeSavedContactSearchId){Object.assign(payload,{q:"",rules:[],keywordIds:[],keywordExcludeIds:[],activityKind:"",includeDeceased:true,savedListId:adminFilters.activeSavedContactSearchId});}
  return payload;
}
function sqlScreenPage(filters) {
  const payload=sqlScreenCurrentPayload(filters);
  const key=JSON.stringify(payload);
  if(sqlContactScreen.key!==key){
    const request=++sqlContactScreen.request;
    sqlContactScreen.pageController?.abort();
    const controller=new AbortController();sqlContactScreen.pageController=controller;
    sqlContactScreen.key=key;sqlContactScreen.page=null;sqlContactScreen.pending=true;sqlContactScreen.error="";
    sqlScreenRequest({action:"page",filters:payload},controller.signal).then(data=>{
      if(!sqlContactScreen.active||request!==sqlContactScreen.request)return;
      sqlContactScreen.page={...data,rows:(data.rows||[]).map(sqlScreenRow)};
      sqlContactScreen.lastPeople=data.people;
    }).catch(error=>{
      if(!sqlContactScreen.active||request!==sqlContactScreen.request)return;
      sqlContactScreen.error=error.message;
    }).finally(()=>{
      if(!sqlContactScreen.active||request!==sqlContactScreen.request)return;
      sqlContactScreen.pending=false;
      if(activeAdminSection==="contacts"&&adminApiLoaded)renderAdmin();
    });
  }
  return sqlContactScreen.page||{rows:[],total:0,people:sqlContactScreen.lastPeople??0,page:filters.page};
}
function sqlScreenRememberForm() {
  if(!sqlContactScreen.active)return;
  const form=document.querySelector("#admin-view [data-contact-update]");
  if(!form){sqlContactScreen.baseline=null;return;}
  const values=sqlScreenFormValues(form);
  sqlContactScreen.baseline={key:form.dataset.contactUpdate,values};
}
function sqlScreenFormValues(form,creating=false) {
  const data=new FormData(form),values={};
  contactFields().filter(f=>f.id!=="id"&&(!creating||!["deathDateApprox","emailCampaignStatus"].includes(f.id))).forEach(field=>{
    values[field.id]=contactValueFromForm(data,field);
  });
  return values;
}
function sqlScreenDirty() {
  if(!sqlContactScreen.active)return false;
  const form=document.querySelector("#admin-view [data-contact-update]");
  if(form&&sqlContactScreen.baseline?.key===form.dataset.contactUpdate)
    return JSON.stringify(sqlScreenFormValues(form))!==JSON.stringify(sqlContactScreen.baseline.values);
  const create=document.querySelector("#admin-view [data-contact-create]");
  if(create) return [...new FormData(create).entries()].some(([key,value])=>key!=="country"&&String(value||"").trim()!=="");
  return false;
}
function sqlScreenReceipt() {
  return crypto.randomUUID().replace(/-/g,"");
}
async function sqlScreenMutate(input,form=null) {
  if(sqlContactScreen.busy)return false;
  sqlContactScreen.busy=true;adminStateSaveCount++;
  const buttons=form?[...form.querySelectorAll("button[type=submit]")]:[];
  buttons.forEach(b=>b.disabled=true);
  try{
    const data=await sqlScreenRequest({...input,receipt:sqlScreenReceipt()});
    if(data.verified!==true)throw new Error("Écriture non confirmée.");
    if(input.action==="create"){
      selectedContactId="sql-row:"+data.ordinal;
      adminFilters.contacts={page:1,perPage:contactSearchFilters().perPage};
      activeAdminSection="contacts";
    }
    if(input.action==="retire"){selectedContactId="";selectedContactIds.delete("sql-row:"+input.ordinal);}
    await loadAdminStateFromApi();
    stateSyncChannel?.postMessage({type:"admin",version:adminStateVersion});
    showToast(input.action==="retire"?"Fiche retirée et vérifiée.":"Fiche enregistrée et vérifiée en SQL.");
    return true;
  }catch(error){showToast(error.message+" — vérifiez avant de recommencer.");return false;}
  finally{sqlContactScreen.busy=false;adminStateSaveCount=Math.max(0,adminStateSaveCount-1);buttons.forEach(b=>b.disabled=false);}
}
function sqlScreenSave(id,form) {
  const contact=contactById(id);
  if(!contact||sqlContactScreen.baseline?.key!==id){showToast("Rechargez la fiche avant de la modifier.");return;}
  const fields=sqlScreenFormValues(form),old=sqlContactScreen.baseline.values;
  const patch=Object.fromEntries(Object.entries(fields).filter(([key,v])=>JSON.stringify(v)!==JSON.stringify(old[key])));
  if(!Object.keys(patch).length){showToast("Aucune modification.");return;}
  return sqlScreenMutate({action:"edit",ordinal:contact.sqlOrdinal,revision:contact.sqlRevision,fields:patch},form);
}
function sqlScreenCreate(form) {
  const fields=sqlScreenFormValues(form,true);
  if(!String(fields.lastName||"").trim()){showToast("Renseignez le nom du contact.");return;}
  return sqlScreenMutate({action:"create",fields},form);
}
function sqlScreenRetire(id) {
  const c=contactById(id);
  if(!c||!isAdmin())return;
  return sqlScreenMutate({action:"retire",ordinal:c.sqlOrdinal,revision:c.sqlRevision});
}
function sqlScreenMarkDeath(id) {
  const c=contactById(id);if(!c)return;
  return sqlScreenMutate({action:"edit",ordinal:c.sqlOrdinal,revision:c.sqlRevision,fields:{keywords:["décès"]}});
}
function sqlScreenKeywordChoices() {
  const choices=new Map(normalizeKeywords(adminState.contactKeywords||[]).map(word=>[slugify(word.id||word.label),{...word,id:slugify(word.id||word.label),legacy:false,count:0}]));
  for(const row of sqlContactScreen.keywords){
    const id=String(row.id||"");if(!id||id==="item")continue;
    const item=choices.get(id)||{id,label:id,color:"#708199",legacy:true};
    choices.set(id,{...item,count:Number(row.total)||0});
  }
  return [...choices.values()].sort((a,b)=>a.label.localeCompare(b.label,"fr",{sensitivity:"base"}));
}
function sqlScreenSectionAllowed(section) {
  return ["contacts","contact-io","death","documents","mail-templates","mobile-menu","parliament","activity","users","calendar","campaign-events","permanence","team","saved-contact-searches","mail-campaigns","institutions","institution-migration","adjoint","special-letters","dashboard","trombinoscope","templates","keywords","contact-fields","campaign-terrain","homepage","content","photo-library","support","social","map-settings","addons","sql-migration"].includes(section);
}

async function sqlScreenExport(format) {
  if(sqlContactScreen.busy||!["csv","json"].includes(format))return;
  const scope=document.querySelector("input[name=contactExportScope]:checked")?.value||"all";
  let filters={includeDeceased:true,keywordIds:[],keywordExcludeIds:[],rules:[]};
  if(scope==="filtered"||(scope==="selected"&&isAllFilteredContactSelectionActive(contactSearchFilters())))filters=sqlScreenFilterPayload(contactSearchFilters());
  else if(scope==="selected"){
    if(!selectedContactIds.size){showToast("Sélection vide.");return;}
    filters.selectedOrdinals=[...selectedContactIds].map(id=>{
      if(!/^sql-row:\d+$/.test(id))throw new Error("Sélection SQL invalide.");
      return id.slice(8);
    });
  }
  sqlContactScreen.busy=true;
  const buttons=[...document.querySelectorAll("[data-contact-export]")];
  buttons.forEach(b=>b.disabled=true);
  try{
    const response=await fetch(API_BASE+"/admin.php?action=sql-screen",{method:"POST",credentials:"include",
      headers:{"Content-Type":"application/json","X-Contact-Screen-Token":sqlContactScreen.csrf},
      body:JSON.stringify({action:"export",format,filters,headers:contactFields().map(f=>f.id)})});
    if(response.status===401){expireCurrentSession();throw new Error("Session expirée.");}
    if(!response.ok||!response.headers.get("Content-Disposition")?.includes("attachment")){
      const data=await response.json().catch(()=>({}));throw new Error(data.error||"Export SQL indisponible.");
    }
    const blob=await response.blob();
    const length=response.headers.get("Content-Length");
    if(length&&blob.size!==Number(length))throw new Error("Export incomplet.");
    const url=URL.createObjectURL(blob),link=document.createElement("a");
    link.href=url;link.download="contacts-locaux."+format;document.body.append(link);link.click();link.remove();
    setTimeout(()=>URL.revokeObjectURL(url),1000);
    showToast((response.headers.get("X-Contact-Count")||"")+" contacts exportés.");
  }catch(error){showToast(error.message);}
  finally{sqlContactScreen.busy=false;buttons.forEach(b=>b.disabled=false);}
}

async function sqlScreenImportJson(file) {
  if(sqlContactScreen.busy||!confirm("Importer ce lot JSON dans la copie SQL ? Les ID exacts seront mis à jour ; les lignes sans ID créeront des fiches."))return;
  sqlContactScreen.busy=true;adminStateSaveCount++;
  try {
    const data=new FormData();data.append("file",file);
    const result=await adminFileApiRequest("import-contacts-json",data);
    if(result.verified!==true)throw new Error("Import non confirmé.");
    await loadAdminStateFromApi();
    showToast(result.imported+" fiche(s) importée(s), "+result.created+" créée(s), "+result.edited+" modifiée(s).");
  }catch(error){showToast(error.message+" — vérifiez avant de recommencer.");}
  finally{sqlContactScreen.busy=false;adminStateSaveCount=Math.max(0,adminStateSaveCount-1);}
}

function sqlScreenRefRow(row) {
  const c=sqlScreenRow(row);
  return {...c,id:row.linkId};
}
function sqlScreenRefIds(section=activeAdminSection) {
  const ids=new Set(),add=id=>{if(typeof id==="string"&&id)ids.add(id);};
  if(section==="death")for(const item of adminState.deathCases||[]){
    add(item.deceasedId);
    for(const relative of item.relatives||[])add(relative.contactId);
  }
  if(section==="calendar"||section==="campaign-events"){
    for(const item of adminState.calendarEvents||[]){
      add(item.contactId);for(const id of item.contactIds||[])add(id);
      for(const rows of Object.values(item.attendanceByDate||{}))for(const row of rows)add(row.contactId);
    }
    for(const item of adminState.campaignEvents||[])for(const row of item.participants||[])add(row.contactId);
  }
  if(section==="special-letters")for(const item of adminState.specialLetters||[])add(item.contactId);
  if(section==="trombinoscope")for(const item of adminState.trombinoscopePeople||[])add(item.linkedContactId);
  if(section==="permanence"||section==="team"||section==="dashboard"){
    for(const item of adminState.permanenceRequests||[])add(item.contactId);
    for(const item of adminState.teamTasks||[])add(item.linkedContactId);
  }
  if(section==="saved-contact-searches"){const item=(adminState.savedContactSearches||[]).find(row=>row.id===savedListEditorId);for(const field of ["includeIds","excludeIds"])for(const id of item?.[field]||[])add(id);}
  return [...ids];
}
function sqlScreenEnsureDeathRefs() {
  const missing=sqlScreenRefIds().filter(id=>!sqlContactScreen.refs.has(id));
  if(!missing.length)return true;
  if(sqlContactScreen.refsPending||sqlContactScreen.refsError)return false;
  sqlContactScreen.refsPending=true;
  const generation=sqlContactScreen.request;
  (async()=>{
    if(missing.length>10000)throw new Error("Trop de références pour la recette ; chargement interrompu.");
    for(let i=0;i<missing.length;i+=200){
      const ids=missing.slice(i,i+200),data=await sqlScreenRequest({action:"lookup",ids});
      if(!sqlContactScreen.active||generation!==sqlContactScreen.request)return;
      const found=new Map((data.rows||[]).map(row=>[row.linkId,sqlScreenRefRow(row)]));
      for(const id of ids)sqlContactScreen.refs.set(id,found.get(id)||null);
    }
  })().catch(error=>{if(generation===sqlContactScreen.request)sqlContactScreen.refsError=error.message;})
  .finally(()=>{
    if(!sqlContactScreen.active||generation!==sqlContactScreen.request)return;
    sqlContactScreen.refsPending=false;
    if(["death","special-letters","calendar","campaign-events","permanence","team","saved-contact-searches","dashboard","trombinoscope"].includes(activeAdminSection))renderAdmin();
  });
  return false;
}
async function sqlScreenPicker(key,root) {
  const picker=adminFilters.contactPickers?.[key]||{},selectedId=String(picker.selectedId||root.querySelector("[data-contact-picker-value]")?.value||"");
  const selectedContact=contactById(selectedId),mode=root.dataset.contactPickerMode||"default",fields=contactPickerSearchFilters(picker),query=String(picker.q||"");
  const signature=JSON.stringify({fields,query,selectedId});
  root.dataset.sqlPickerSignature=signature;
  const results=root.querySelector(".contact-picker-results"),selected=root.querySelector(".contact-picker-selected");
  if(selected)selected.innerHTML=renderContactPickerSelected(selectedContact);
  if(!results)return;
  const hasSearch=mode==="death"?contactPickerHasSearch(fields):normalizeName(query).length>=2;
  if(!hasSearch){results.innerHTML=renderContactPickerResultArea(key,selectedContact?[selectedContact]:[],selectedId,mode==="death"?fields:query);return;}
  results.innerHTML="<small>Recherche SQL…</small>";
  const filters={includeDeceased:mode==="death",linkOnly:true,page:1,perPage:100,rules:[],keywordIds:[],keywordExcludeIds:[]};
  if(mode==="death"){
    if(normalizeName(fields.firstName).length>=2)filters.rules.push({field:"firstName",op:"contains",value:normalizeName(fields.firstName)});
    if(normalizeName(fields.name).length>=2)filters.pickerName=normalizeName(fields.name);
    if(normalizeName(fields.city).length>=2)filters.pickerCity=normalizeName(fields.city);
  }else filters.q=normalizeName(query);
  try{
    const data=await sqlScreenRequest({action:"page",filters});
    if(!root.isConnected||root.dataset.sqlPickerSignature!==signature)return;
    const excluded=new Set(contactPickerExcludeIds(root));
    const matches=(data.rows||[]).filter(row=>row.linkId&&!excluded.has(row.linkId)).slice(0,25).map(sqlScreenRefRow);
    for(const contact of matches)sqlContactScreen.refs.set(contact.id,contact);
    const combined=selectedContact&&!matches.some(c=>c.id===selectedId)?[selectedContact,...matches]:matches;
    results.innerHTML=renderContactPickerResultArea(key,combined,selectedId,mode==="death"?fields:query);
  }catch(error){if(root.isConnected&&root.dataset.sqlPickerSignature===signature)results.textContent=error.message;}
}
function sqlScreenOpenReference(id) {
  const contact=sqlContactScreen.refs.get(id);
  if(!contact){showToast("Référence absente ou ambiguë.");return;}
  sqlContactScreen.exactOrdinal=contact.sqlOrdinal;
  selectedContactId="sql-row:"+contact.sqlOrdinal;
  adminFilters.contacts={page:1,perPage:25,includeDeceased:"1"};
  clearContactSelection();activeAdminSection="contacts";contactMobileDetailOpen=true;renderAdmin();
}
async function sqlScreenSaveDeath(updates,operation,previousState) {
  if(sqlContactScreen.busy)return false;
  sqlContactScreen.busy=true;adminStateSaveCount++;
  try {
    const cleaned=updates.map(update=>{
      if(update.collection==="localContacts")return {...update,value:{id:update.id,deathDateApprox:update.value.deathDateApprox||""}};
      const old=previousState?.deathCases?.find(row=>row.id===update.lookupId);
      return old?{...update,expectedUpdatedAt:old.updatedAt||""}:update;
    });
    const data=await sqlScreenRequest({action:"death-entity",entityUpdates:cleaned,operation,version:adminStateVersion});
    if(data.verified!==true)throw new Error("Dossier non vérifié.");
    await loadAdminStateFromApi();
    stateSyncChannel?.postMessage({type:"admin",version:adminStateVersion});
    showToast("Dossier enregistré et vérifié en SQL.");return true;
  }catch(error){
    if(previousState)adminState=normalizeAdminState(previousState);
    await loadAdminStateFromApi();showToast(error.message);return false;
  }finally{sqlContactScreen.busy=false;adminStateSaveCount=Math.max(0,adminStateSaveCount-1);}
}

const sqlScreenIndependentKeys=new Set(["documents","documentFolders","mailTemplates","mobileAdminMenu","parliamentWork","calendarEvents","calendarEventCategories","campaignEvents","permanenceRequests","teamTasks","localFolders","teamFolders","permanenceKeywords","savedContactSearches","specialLetters","deathEmailTemplates","deathRelationOptions","deathCases","contactKeywords","contactFields","deletedContactFields","templates","trombinoscopeCategories","trombinoscopePeople","citizenRequests","addons","campaign","photoLibrary"]);
async function sqlScreenSaveMetadata(payload,version=adminStateVersion) {
  if(!payload||!payload.changes||payload.state||payload.entityUpdates)throw new Error("Cette sauvegarde n'est pas encore raccordée au SQL.");
  const entries=Object.entries(payload.changes);
  if(entries.some(([key])=>!sqlScreenIndependentKeys.has(key)))throw new Error("Collection non raccordée au SQL.");
  if(!entries.length)return {ok:true,verified:true,version};
  const changes={...payload.changes};
  // Word templates are stored whole in the SQL metadata; the dirty flag is a browser-side detail.
  if(Array.isArray(changes.deathEmailTemplates))changes.deathEmailTemplates=changes.deathEmailTemplates.map(({fileDataDirty,...item})=>item);
  const data=await sqlScreenRequest({action:"metadata-changes",changes,version,
    operation:payload.operation,target:payload.target,detail:payload.detail});
  if(data.verified!==true||!data.version)throw new Error("Sauvegarde SQL non confirmée.");
  adminStateVersion=String(data.version);
  return data;
}

/** Bounded picker for existing calendar and participation controls. */
async function sqlScreenBusinessSearch(input,results,excludeIds,kind) {
  const query=input.value.trim(),signature=String((Number(results.dataset.sqlSearchSerial)||0)+1);
  results.dataset.sqlSearchSerial=signature;
  if(query.length<2){results.textContent="Saisissez au moins deux caractères.";return;}
  results.textContent="Recherche SQL…";
  try{
    const data=await sqlScreenRequest({action:"page",filters:{q:normalizeName(query),linkOnly:true,includeDeceased:false,page:1,perPage:100}});
    if(!results.isConnected||results.dataset.sqlSearchSerial!==signature||input.value.trim()!==query)return;
    const excluded=new Set(excludeIds);
    const matches=(data.rows||[]).filter(row=>row.linkId&&!excluded.has(row.linkId)).slice(0,12).map(sqlScreenRefRow);
    const marker={"calendar":"data-calendar-add-contact","campaign":"data-campaign-major-add","attendance":"data-attendance-add"}[kind];
    if(!marker)throw new Error("Recherche inconnue.");
    for(const contact of matches)sqlContactScreen.refs.set(contact.id,contact);
    results.innerHTML=matches.map(contact=>'<button type="button" class="calendar-contact-result" '+marker+'="'+attr(contact.id)+'"><strong>'+text(contactDisplayName(contact))+'</strong><small>'+text([contact.city,contact.mobile||contact.phone,contact.email].filter(Boolean).join(" · "))+'</small></button>').join("")||"<small>Aucun contact correspondant.</small>";
  }catch(error){if(results.isConnected&&results.dataset.sqlSearchSerial===signature)results.textContent=error.message;}
}

async function sqlScreenListStats(root){
  if(!root)return;
  for(const node of root.querySelectorAll("[data-saved-contact-stats]")){
    if(!node.isConnected)return;
    try{
      const data=await sqlScreenRequest({action:"page",filters:{savedListId:node.dataset.savedContactStats,includeDeceased:true,perPage:1}});
      if(node.isConnected)node.textContent=data.total+" contact(s)";
    }catch(error){if(node.isConnected)node.textContent=error.message;}
  }
}
async function sqlScreenListPreview(form,result){
  const node=form.querySelector("[data-list-preview]");
  if(!node||result.error)return;
  const signature=JSON.stringify(result.item);
  node.dataset.sqlPreview=signature;
  node.textContent="Calcul SQL…";
  try{
    const data=await sqlScreenRequest({action:"list-preview",item:result.item});
    if(node.isConnected&&node.dataset.sqlPreview===signature)node.textContent=data.total+" contact(s) · "+(data.rows||[]).map(row=>contactDisplayName(sqlScreenRow(row))).join(" · ");
  }catch(error){if(node.isConnected&&node.dataset.sqlPreview===signature)node.textContent=error.message;}
}
async function sqlScreenListSuggestions(input,root,current,kind){
  const query=input.value.trim();
  root.dataset.sqlQuery=query;
  if(query.length<2){root.textContent="";return;}
  try{
    const data=await sqlScreenRequest({action:"page",filters:{q:normalizeName(query),linkOnly:true,includeDeceased:true,perPage:100}});
    if(!root.isConnected||root.dataset.sqlQuery!==query||input.value.trim()!==query)return;
    const matches=(data.rows||[]).filter(row=>row.linkId&&!current.has(row.linkId)).slice(0,12).map(sqlScreenRefRow);
    for(const c of matches)sqlContactScreen.refs.set(c.id,c);
    root.innerHTML=matches.map(c=>'<button type="button" data-list-add-member="'+attr(c.id)+'" data-list-kind="'+attr(kind)+'">'+text(contactDisplayName(c))+' <small>'+text(c.city||"")+'</small></button>').join("")||"<small>Aucun contact trouvé.</small>";
  }catch(error){if(root.isConnected&&root.dataset.sqlQuery===query)root.textContent=error.message;}
}

/* Opérations de masse : le serveur recalcule le périmètre avec le même prédicat que la liste affichée. */
function sqlScreenOrdinals(ids) {
  return [...ids].map(id=>{
    if(!/^sql-row:\d+$/.test(id))throw new Error("Sélection SQL invalide : actualisez la recherche.");
    return id.slice(8);
  });
}
function sqlScreenResultsScope() {
  const page=sqlContactScreen.page;
  if(!page||sqlContactScreen.pending)throw new Error("Résultats en cours de calcul : patientez puis recommencez.");
  const payload=sqlScreenCurrentPayload();
  if(payload.selectedOrdinals)return {ordinals:payload.selectedOrdinals.map(String),expected:page.total};
  return {filters:payload,expected:page.total};
}
function sqlScreenSelectionScope() {
  if(isAllFilteredContactSelectionActive(contactSearchFilters()))return sqlScreenResultsScope();
  const ordinals=sqlScreenOrdinals(selectedContactIds);
  if(!ordinals.length)throw new Error("Sélectionnez des contacts.");
  if(ordinals.length>10000)throw new Error("Sélection manuelle limitée à 10 000 fiches : utilisez « Sélectionner les résultats ».");
  return {ordinals,expected:ordinals.length};
}
function sqlScreenSelectionCount() {
  return isAllFilteredContactSelectionActive(contactSearchFilters())?(sqlContactScreen.page?.total||0):selectedContactIds.size;
}
function sqlScreenBulkScope(scope,listId) {
  if(scope==="selected")return sqlScreenSelectionScope();
  if(scope==="results")return sqlScreenResultsScope();
  if(scope==="list"){
    if(!listId)throw new Error("Choisissez une liste.");
    return {filters:{savedListId:listId,includeDeceased:true}};
  }
  return {filters:{includeDeceased:true}};
}
/** One request, one receipt; an uncertain result is never replayed automatically. */
async function sqlScreenBulk(input,withReceipt=true) {
  if(sqlContactScreen.busy)throw new Error("Une opération est déjà en cours.");
  sqlContactScreen.busy=true;adminStateSaveCount++;
  try{
    const data=await sqlScreenRequest(withReceipt?{...input,receipt:sqlScreenReceipt()}:input);
    if(data.verified!==true)throw new Error("Opération non confirmée par le serveur.");
    return data;
  }finally{sqlContactScreen.busy=false;adminStateSaveCount=Math.max(0,adminStateSaveCount-1);}
}
async function sqlScreenAfterBulk() {
  sqlContactScreen.key="";
  await loadAdminStateFromApi();
  stateSyncChannel?.postMessage({type:"admin",version:adminStateVersion});
}
async function sqlScreenRetireSelection() {
  if(!isAdmin())return;
  let scope;
  try{scope=sqlScreenSelectionScope();}catch(error){showToast(error.message);return;}
  const count=scope.expected;
  if(!confirm("Supprimer définitivement "+count+" contact(s) ?\nLeurs liens dans l’agenda, les campagnes, les listes, les tâches, les permanences, les institutions et les dossiers décès seront retirés."))return;
  if(count>=100){
    const typed=prompt("Suppression massive de "+count+" contacts. Pour confirmer, saisissez exactement : SUPPRIMER "+count);
    if(typed!=="SUPPRIMER "+count){showToast("Suppression annulée : confirmation incorrecte.");return;}
  }
  try{
    const data=await sqlScreenBulk({action:"bulk-retire",scope});
    clearContactSelection();selectedContactId="";
    await sqlScreenAfterBulk();
    showToast(data.replayed?"Suppression déjà enregistrée.":data.retired+" contact(s) supprimé(s) et vérifié(s) ; "+data.referencesCleared+" lien(s) retiré(s).");
  }catch(error){
    showToast(error.message+" — vérifiez avant de recommencer.");
    await loadAdminStateFromApi();
  }
}
async function sqlScreenListFromSelection() {
  let scope;
  try{scope=sqlScreenSelectionScope();}catch(error){showToast(error.message);return;}
  const name=prompt("Nom de la liste manuelle");
  if(name===null)return;
  const clean=String(name).trim().slice(0,120);
  if(!clean){showToast("Saisissez un nom valide.");return;}
  try{
    let data=await sqlScreenBulk({action:"bulk-list",scope,name:clean});
    if(data.needsConfirmation){
      if(!confirm(data.skipped+" fiche(s) sur "+data.total+" n’ont pas d’identifiant unique (doublons historiques) et ne peuvent pas être ajoutées à une liste manuelle. Créer la liste sans elles ?"))return;
      data=await sqlScreenBulk({action:"bulk-list",scope,name:clean,allowPartial:true});
    }
    clearContactSelection();
    await sqlScreenAfterBulk();
    if(data.id){adminFilters.activeSavedContactSearchId=data.id;sqlContactScreen.key="";renderAdmin();}
    showToast(data.replayed?"Liste déjà créée.":"Liste manuelle créée : "+data.members+" contact(s)"+(data.skipped?" ; "+data.skipped+" fiche(s) sans identifiant unique ignorée(s).":"."));
  }catch(error){
    showToast(error.message+" — vérifiez avant de recommencer.");
    await loadAdminStateFromApi();
  }
}
async function sqlScreenKeywordPreview(scope,listId,add,remove) {
  const target=sqlScreenBulkScope(scope,listId);
  const data=await sqlScreenBulk({action:"bulk-keywords",dryRun:true,scope:target,add,remove},false);
  return {sql:true,scope:{...target,expected:data.targets},add,remove,targets:data.targets,changed:data.changed,samples:data.samples||[]};
}
function sqlScreenKeywordPreviewHtml(preview) {
  const rows=preview.samples.map(item=>'<tr><td>'+text(contactDisplayName(item.contact||{}))+'</td><td><strong>keywords</strong> : '+text((item.keywords||[]).join(", "))+'</td></tr>').join("");
  return '<section class="bulk-contact-card bulk-contact-preview"><h4>Vérification avant enregistrement</h4><p><strong>'+preview.changed+' fiche(s) à modifier</strong> parmi '+preview.targets+' contacts du périmètre.</p>'+
    (preview.add.length?'<p><strong>Ajout : </strong>'+text(preview.add.join(", "))+'</p>':"")+(preview.remove.length?'<p><strong>Retrait : </strong>'+text(preview.remove.join(", "))+'</p>':"")+
    (preview.changed?'<div class="bulk-contact-preview-table"><table><thead><tr><th>Contact</th><th>Mots-clés après modification</th></tr></thead><tbody>'+rows+'</tbody></table></div><p>Aperçu des '+preview.samples.length+' premières fiches. Le serveur revérifie le périmètre à l’enregistrement.</p><button type="button" class="primary-action" data-bulk-commit '+(bulkContactUpdate.busy?"disabled":"")+'>'+(bulkContactUpdate.busy?"Enregistrement…":"Confirmer la modification de "+preview.changed+" fiche(s)")+'</button>':'<p>Aucune fiche à modifier.</p>')+'</section>';
}
async function sqlScreenKeywordCommit(preview) {
  if(!confirm("Modifier les mots-clés de "+preview.changed+" fiche(s) ? Cette opération modifie la base."))return null;
  const data=await sqlScreenBulk({action:"bulk-keywords",scope:preview.scope,add:preview.add,remove:preview.remove});
  await sqlScreenAfterBulk();
  return data;
}
/** Restartable build of the server identity index used by the Excel update (one bounded step per call). */
async function sqlScreenExcelPrepare(progress) {
  for(let step=0;step<5000;step++){
    const data=await sqlScreenBulk({action:"bulk-identity"},false);
    if(!Number(data.remaining))return;
    await progress("Préparation de l’index d’identité : "+(Number(data.total)-Number(data.remaining))+" / "+data.total+" fiches");
  }
  throw new Error("Préparation de l’index d’identité interrompue.");
}
/**
 * Server-side matching for bulkEvaluateExcelProgressive: only the identities read in the file are
 * looked up, by batches, and only the fields the preview needs are returned.
 */
async function sqlScreenExcelIndex(rows,mapping,mode,scope,listId,progress) {
  const columns=bulkColumns([],mode,mapping),third=mode==="birth"?"birthDate":"city",counts=new Map();
  rows.forEach(row=>{
    const key=bulkKey(row[columns.lastName],row[columns.firstName],row[columns[third]],mode);
    if(key)counts.set(key,(counts.get(key)||0)+1);
  });
  // Une identité répétée dans le fichier est refusée sans recherche.
  const keys=[...counts].filter(([,n])=>n===1).map(([key])=>key);
  const fields=[...new Set(mapping.filter(id=>id&&!id.startsWith("match_")&&id!=="address_auto"))];
  const scopeInput=sqlScreenBulkScope(scope,listId);
  await sqlScreenExcelPrepare(progress);
  const index=new Map(),globalIndex=new Map(),contacts=new Map();
  const push=(map,key,contact)=>{if(!map.has(key))map.set(key,[]);if(!map.get(key).includes(contact))map.get(key).push(contact);};
  let scopeCount=0;
  for(let i=0;i===0||i<keys.length;i+=1000){
    await progress("Recherche des fiches existantes : "+Math.min(i,keys.length)+" / "+keys.length+" identités");
    const data=await sqlScreenBulk({action:"bulk-match",mode,keys:keys.slice(i,i+1000),fields,scope:scopeInput},false);
    scopeCount=Number(data.scopeCount)||0;
    (data.contacts||[]).forEach(row=>{
      const id="sql-row:"+row.ordinal;
      if(!contacts.has(id))contacts.set(id,{...row.contact,id,_sql:{ordinal:String(row.ordinal),revision:String(row.revision),inScope:row.inScope===true}});
    });
    (data.matches||[]).forEach(match=>{
      const contact=contacts.get("sql-row:"+match.ordinal);
      if(!contact)throw new Error("Réponse de rapprochement incohérente.");
      push(globalIndex,match.key,contact);
      if(contact._sql.inScope)push(index,match.key,contact);
    });
  }
  return {index,globalIndex,scopeCount,contacts};
}
/** Contact returned by an institution action, with what a write needs. */
function sqlInstitutionContact(row) {
  return {...row.contact,_sql:{ordinal:String(row.ordinal),revision:String(row.revision),linkable:row.linkable===true}};
}
const sqlInstitutionPatchFields=["keywords","category","mandates","entityType","institutionId"];
/**
 * One user action of the institution screens: contact patches computed against the records the
 * screen read (at their revision), creations, and institution items with their previous updatedAt.
 */
async function sqlInstitutionApply(kind,originals,changed,created,institutions,detail) {
  const updates=[];
  for(const next of changed){
    const before=originals.get(next.id);
    if(!before?._sql)throw new Error("Fiche introuvable : rechargez la page.");
    const patch={};
    sqlInstitutionPatchFields.forEach(key=>{
      if(next[key]!==undefined&&JSON.stringify(next[key])!==JSON.stringify(before[key]??null))patch[key]=next[key];
    });
    if(Object.keys(patch).length)updates.push({ordinal:before._sql.ordinal,revision:before._sql.revision,patch});
  }
  const skipped=new Set(["id","createdAt","updatedAt","comments","tags","_sql"]);
  const creates=created.map(contact=>({ref:String(contact.id),fields:Object.fromEntries(Object.entries(contact).filter(([key,value])=>!skipped.has(key)&&value!==undefined))}));
  if(!updates.length&&!creates.length&&!institutions.length)return {updated:0,created:0};
  const data=await sqlInstitutionRequest({action:"inst-apply",kind,updates,creates,institutions,detail:String(detail||"").slice(0,300)},true);
  await sqlScreenAfterBulk();
  return data;
}
/**
 * Letter generated / response received: the letter and the recipient's note are written together
 * on the server, from the version of the letter the screen displayed.
 */
async function sqlScreenLetterMark(collection,item,relativeId,event,note,label) {
  try{
    const data=await sqlScreenBulk({action:"letter-mark",collection,id:item.id,...(relativeId?{relativeId}:{}),event,base:String(item.updatedAt||""),note:String(note||"").slice(0,1000)});
    await sqlScreenAfterBulk();
    showToast(data.noted?"Courrier enregistré, note ajoutée à la fiche de "+(label||"destinataire")+".":"Courrier enregistré.");
    return true;
  }catch(error){
    await loadAdminStateFromApi();showToast(error.message||"Enregistrement impossible.");return false;
  }
}
const sqlExportIdentityFields=["firstName","prenom","lastName","nom","usageName","nomDusage","birthName","nomDeNaissance","birthDate","dateNaissance","dateDeNaissance"];
const sqlExportAddressFields=["gender","genre","streetNumber","streetNameFull","streetName","postalCode","city","mobile","phone","email","keywords","tags"];
/** Members of a saved list, read by pages from the server with only the fields an export needs. */
async function sqlScreenSavedListContacts(id,fields) {
  const wanted=[...new Set([...sqlExportIdentityFields,...sqlExportAddressFields,...fields])].filter(f=>/^[A-Za-z][A-Za-z0-9_]{0,100}$/.test(f)).slice(0,200);
  const contacts=[];let after="0",version="",total=0;
  try{
    for(let step=0;step<1000;step++){
      const data=await sqlScreenBulk({action:"bulk-rows",id,fields:wanted,after},false);
      if(after==="0"){total=Number(data.total)||0;version=String(data.version||"");}
      else if(String(data.version||"")!==version)throw new Error("Les listes ont été modifiées pendant l’export : recommencez.");
      for(const row of data.rows||[]){
        const contact=synchronizeContactIdentity({...row.contact});
        synchronizeDeathKeyword(contact);
        contacts.push({...contact,id:"sql-row:"+row.ordinal});
      }
      if(total>5000)showToast("Lecture de la liste : "+contacts.length+" / "+total+"…");
      if(!data.next)break;
      after=data.next;
    }
    if(contacts.length!==total)throw new Error("Export incomplet : la liste a changé pendant la lecture, recommencez.");
    return {contacts,error:""};
  }catch(error){return {contacts:[],error:error.message||"Lecture de la liste impossible."};}
}
/** Number of members of a saved list, without reading them. */
async function sqlScreenSavedListCount(id) {
  const data=await sqlScreenBulk({action:"bulk-rows",id,fields:["id"],after:"0",countOnly:true},false);
  return Number(data.total)||0;
}
/** Frozen copy of a saved list, built on the server from its current members. */
async function sqlScreenFreezeList(id,name) {
  const scope={filters:{savedListId:id,includeDeceased:true}};
  try{
    let data=await sqlScreenBulk({action:"bulk-list",scope,name,snapshot:true});
    if(data.needsConfirmation){
      if(!confirm(data.skipped+" fiche(s) sur "+data.total+" n’ont pas d’identifiant unique (doublons historiques) et ne peuvent pas être figées. Créer la liste sans elles ?"))return;
      data=await sqlScreenBulk({action:"bulk-list",scope,name,snapshot:true,allowPartial:true});
    }
    await sqlScreenAfterBulk();
    showToast(data.replayed?"Liste déjà créée.":data.members+" contacts figés dans une nouvelle liste"+(data.skipped?" ; "+data.skipped+" fiche(s) sans identifiant unique ignorée(s).":"."));
  }catch(error){showToast(error.message);await loadAdminStateFromApi();}
}
/** Institution actions read the derived identity index: prepare it when many records changed since. */
async function sqlInstitutionRequest(input,withReceipt=false) {
  try{return await sqlScreenBulk(input,withReceipt);}
  catch(error){
    if(!/Index d’identité à préparer/.test(String(error.message||"")))throw error;
    showToast("Préparation de l’index d’identité…");
    await sqlScreenExcelPrepare(async()=>{});
    return sqlScreenBulk(input,withReceipt);
  }
}
/** Trombinoscope: bounded search by first name, name and commune. */
async function sqlScreenTrombiSearch(root,fields) {
  const target=root.querySelector("[data-trombi-contact-results]");
  if(!target)return;
  const signature=JSON.stringify(fields);
  root.dataset.sqlTrombiSignature=signature;
  target.innerHTML="<p>Recherche SQL…</p>";
  const filters={includeDeceased:true,linkOnly:true,page:1,perPage:100,rules:[],keywordIds:[],keywordExcludeIds:[]};
  if(fields.firstName)filters.rules.push({field:"firstName",op:"contains",value:fields.firstName});
  if(fields.lastName)filters.pickerName=fields.lastName;
  if(fields.city)filters.pickerCity=fields.city;
  try{
    const data=await sqlScreenRequest({action:"page",filters});
    if(!root.isConnected||root.dataset.sqlTrombiSignature!==signature)return;
    const matches=(data.rows||[]).filter(row=>row.linkId).slice(0,30).map(sqlScreenRefRow);
    for(const contact of matches)sqlContactScreen.refs.set(contact.id,contact);
    const selectedId=root.closest("form")?.elements.linkedContactId?.value||"";
    target.innerHTML=renderTrombinoscopeContactResults(matches,selectedId);
  }catch(error){if(root.isConnected&&root.dataset.sqlTrombiSignature===signature)target.textContent=error.message;}
}
/** Campaign map: contacts counted by (commune, manual attribution) on the server. */
async function sqlScreenTerrainGroups() {
  const version=adminStateVersion;
  if(sqlContactScreen.terrain?.version===version||sqlContactScreen.terrain?.loading)return sqlContactScreen.terrain;
  sqlContactScreen.terrain={version,loading:true,groups:null,error:""};
  try{
    const data=await sqlScreenRequest({action:"terrain-groups"});
    sqlContactScreen.terrain={version,loading:false,groups:data.groups||[],error:""};
  }catch(error){sqlContactScreen.terrain={version,loading:false,groups:null,error:error.message||"Chargement impossible."};}
  if(activeAdminSection==="campaign-terrain")renderAdmin();
  return sqlContactScreen.terrain;
}
async function sqlScreenTerrainAssign(group,commune) {
  try{
    const data=await sqlScreenBulk({action:"terrain-assign",cities:group.cities,commune,expected:group.count});
    sqlContactScreen.terrain=null;
    await sqlScreenAfterBulk();
    showToast(commune==="__NONE__"?data.updated+" contact(s) exclu(s) de la carte.":commune==="__AUTO__"?"Attribution automatique rétablie pour "+data.updated+" contact(s).":data.updated+" contact(s) attribué(s) à "+commune+".");
  }catch(error){sqlContactScreen.terrain=null;showToast(error.message);await loadAdminStateFromApi();}
}
