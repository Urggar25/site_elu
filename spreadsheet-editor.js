/* Native document editor. No remote services or executable spreadsheet formulas. */
const spreadsheetMime = {xlsx:"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",csv:"text/csv"};
const spreadsheetDrafts = new Map();
function spreadsheetType(file) { return /\.csv$/i.test(file.fileName || "") ? "csv" : "xlsx"; }
function spreadsheetColumn(n) { let s=""; for(n++;n;n=Math.floor((n-1)/26)) s=String.fromCharCode(65+(n-1)%26)+s; return s; }
function spreadsheetIndex(s) { let n=0; for(const c of s) n=n*26+c.charCodeAt(0)-64; return n-1; }
function spreadsheetCsv(source, delimiter) {
  const rows=[]; let row=[], value="", quoted=false;
  source=source.replace(/^\uFEFF/,"");
  for(let i=0;i<source.length;i++) {
    const c=source[i];
    if(quoted) { if(c==='"' && source[i+1]==='"'){value+='"';i++;} else if(c==='"')quoted=false; else value+=c; }
    else if(c==='"' && !value)quoted=true;
    else if(c===delimiter){row.push(value);value="";}
    else if(c==="\r" || c==="\n"){if(c==="\r" && source[i+1]==="\n")i++;row.push(value);rows.push(row);row=[];value="";}
    else value+=c;
  }
  if(quoted)throw Error("CSV : guillemets non fermés.");
  if(row.length || value || !rows.length){row.push(value);rows.push(row);}
  return rows;
}
function spreadsheetCsvEncode(rows, delimiter) {
  return "\uFEFF"+Array.from(rows,row=>Array.from(row||[],v=>'"'+String(v??"").replace(/"/g,'""')+'"').join(delimiter)).join("\r\n");
}
function spreadsheetXml(bytes) {
  if(!bytes)throw Error("Classeur incomplet.");
  const source=new TextDecoder().decode(bytes);
  if(/<!DOCTYPE|<!ENTITY/i.test(source))throw Error("XML non autorisé.");
  const xml=new DOMParser().parseFromString(source,"application/xml");
  if(xml.querySelector("parsererror"))throw Error("Classeur XML illisible.");
  return xml;
}
function spreadsheetNodes(node,name){return Array.from(node.getElementsByTagNameNS("*",name));}
function spreadsheetChild(node,name){return Array.from(node.children).find(c=>c.localName===name);}
async function spreadsheetRead(file) {
  const type=spreadsheetType(file), bytes=dataUrlToArrayBuffer(file.fileData);
  if(bytes.byteLength>8*1024*1024)throw Error("Tableur limité à 8 Mo.");
  if(type==="csv"){
    let source;
    try{source=new TextDecoder("utf-8",{fatal:true}).decode(bytes);}catch{source=new TextDecoder("windows-1252").decode(bytes);}
    const options=[";",",","\t"].flatMap(delimiter=>{try{return [{delimiter,rows:spreadsheetCsv(source,delimiter)}];}catch{return [];}});
    if(!options.length)throw Error("CSV illisible.");
    options.sort((a,b)=>b.rows[0].length-a.rows[0].length);
    const {delimiter,rows}=options[0];
    return {type,delimiter,sheets:[{name:"CSV",rows}],active:0,rowPage:0,colPage:0,dirty:false};
  }
  // Inspect central directory before inflation to bound memory and reject unsupported archives.
  const v=new DataView(bytes); let end=-1;
  for(let i=v.byteLength-22;i>=Math.max(0,v.byteLength-65557);i--)if(v.getUint32(i,true)===0x06054b50 && i+22+v.getUint16(i+20,true)===v.byteLength){end=i;break;}
  if(end<0)throw Error("Archive XLSX invalide.");
  const count=v.getUint16(end+10,true);let offset=v.getUint32(end+16,true),size=0;
  if(count>2000)throw Error("Classeur trop complexe.");
  for(let i=0;i<count;i++){
    if(v.getUint32(offset,true)!==0x02014b50)throw Error("Archive XLSX invalide.");
    const flags=v.getUint16(offset+8,true),method=v.getUint16(offset+10,true);
    size+=v.getUint32(offset+24,true);
    if(flags&1 || ![0,8].includes(method) || size>64*1024*1024)throw Error("Archive protégée ou trop volumineuse.");
    offset+=46+v.getUint16(offset+28,true)+v.getUint16(offset+30,true)+v.getUint16(offset+32,true);
  }
  const entries=await readZipEntries(bytes), map=new Map(entries.map(e=>[e.name,e]));
  const workbook=spreadsheetXml(map.get("xl/workbook.xml")?.data);
  const rels=spreadsheetXml(map.get("xl/_rels/workbook.xml.rels")?.data);
  const links=new Map(spreadsheetNodes(rels,"Relationship").map(r=>[r.getAttribute("Id"),r.getAttribute("Target")]));
  const shared=map.has("xl/sharedStrings.xml")?spreadsheetNodes(spreadsheetXml(map.get("xl/sharedStrings.xml").data),"si").map(si=>spreadsheetNodes(si,"t").map(t=>t.textContent).join("")):[];
  const sheets=[];
  for(const sheet of spreadsheetNodes(workbook,"sheet")){
    const id=sheet.getAttributeNS("http://schemas.openxmlformats.org/officeDocument/2006/relationships","id");
    const target=links.get(id);
    if(!target)throw Error("Feuille non prise en charge.");
    const path=target.startsWith("/")?target.slice(1):"xl/"+target;
    const xml=spreadsheetXml(map.get(path)?.data), rows=[], edits=new Map(), types=new Map();
    if(!spreadsheetNodes(xml,"sheetData").length)throw Error("Type de feuille non pris en charge.");
    for(const cell of spreadsheetNodes(xml,"c")){
      const m=/^([A-Z]+)(\d+)$/.exec(cell.getAttribute("r")||"");if(!m)continue;
      const r=Number(m[2])-1,c=spreadsheetIndex(m[1]);
      if(r>=1048576||c>=16384||r<0||c<0)throw Error("Adresse de cellule invalide.");
      const t=cell.getAttribute("t"),f=spreadsheetChild(cell,"f"),v=spreadsheetChild(cell,"v")?.textContent??"";
      const val=f?"="+f.textContent:t==="s"?shared[Number(v)]??"":t==="inlineStr"?spreadsheetNodes(cell,"t").map(x=>x.textContent).join(""):t==="b"?(v==="1"?"TRUE":"FALSE"):v;
      (rows[r]??=[])[c]=val;
      types.set(r+":"+c,t||"n");
    }
    sheets.push({name:sheet.getAttribute("name"),rows,path,xml,edits,types});
  }
  if(!sheets.length)throw Error("Aucune feuille exploitable.");
  return {type,entries,map,workbook,sheets,active:0,rowPage:0,colPage:0,dirty:false};
}
function spreadsheetSet(draft,r,c,value){
  const sheet=draft.sheets[draft.active], row=sheet.rows[r]??(sheet.rows[r]=[]);
  if((row[c]??"")===value)return;
  row[c]=value;sheet.edits?.set(r+":"+c,value);draft.dirty=true;
}
function spreadsheetWriteSheet(sheet){
  if(!sheet.edits.size)return;
  const xml=sheet.xml,ns=xml.documentElement.namespaceURI,data=spreadsheetNodes(xml,"sheetData")[0];
  const make=(name,value)=>{const el=xml.createElementNS(ns,name);if(value!==undefined)el.textContent=value;return el;};
  const rows=new Map(Array.from(data.children).filter(x=>x.localName==="row").map(x=>[Number(x.getAttribute("r")),x]));
  for(const [key,value] of sheet.edits){
    const [r,c]=key.split(":").map(Number), ref=spreadsheetColumn(c)+(r+1);
    let row=rows.get(r+1);
    if(!row){row=make("row");row.setAttribute("r",r+1);data.insertBefore(row,Array.from(data.children).find(x=>Number(x.getAttribute("r"))>r+1)||null);rows.set(r+1,row);}
    let cell=Array.from(row.children).find(x=>x.getAttribute("r")===ref);
    if(!cell){cell=make("c");cell.setAttribute("r",ref);row.insertBefore(cell,Array.from(row.children).find(x=>{const m=/^[A-Z]+/.exec(x.getAttribute("r")||"");return m&&spreadsheetIndex(m[0])>c;})||null);}
    for(const child of Array.from(cell.children))if(["f","v","is"].includes(child.localName))child.remove();
    cell.removeAttribute("t");
    if(value.startsWith("=")){cell.append(make("f",value.slice(1)));}
    else if(value==="TRUE"||value==="FALSE"){cell.setAttribute("t","b");cell.append(make("v",value==="TRUE"?"1":"0"));}
    else if(/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/.test(value) && sheet.types.get(key)!=="s" && sheet.types.get(key)!=="inlineStr"){cell.append(make("v",value));}
    else if(value!==""){cell.setAttribute("t","inlineStr");const is=make("is"),t=make("t",value);t.setAttributeNS("http://www.w3.org/XML/1998/namespace","xml:space","preserve");is.append(t);cell.append(is);}
  }
  // Dimensions are optional; remove stale bounds so Excel recomputes them.
  spreadsheetChild(xml.documentElement,"dimension")?.remove();
}
async function spreadsheetSerialize(draft,file){
  let blob;
  if(draft.type==="csv")blob=new Blob([spreadsheetCsvEncode(draft.sheets[0].rows.map(row=>row||[]),draft.delimiter)],{type:spreadsheetMime.csv});
  else {
    const encoder=new TextEncoder(),serializer=new XMLSerializer();
    for(const sheet of draft.sheets){if(!sheet.edits.size)continue;spreadsheetWriteSheet(sheet);draft.map.get(sheet.path).data=encoder.encode(serializer.serializeToString(sheet.xml));}
    const root=draft.workbook.documentElement;
    let calc=spreadsheetChild(root,"calcPr");
    if(calc){calc.setAttribute("fullCalcOnLoad","1");calc.setAttribute("forceFullCalc","1");}
    draft.map.get("xl/workbook.xml").data=encoder.encode(serializer.serializeToString(draft.workbook));
    blob=new Blob([writeZipEntries(draft.entries)],{type:spreadsheetMime.xlsx});
  }
  if(blob.size>8*1024*1024)throw Error("Le fichier modifié dépasse 8 Mo.");
  return fileToStoredFile(new File([blob],file.fileName,{type:spreadsheetMime[draft.type]}));
}
async function createSpreadsheetDocument(form,data,input){
  if(!canModerate()||!adminApiLoaded||adminStateSaveCount)throw Error("Base non disponible ou sauvegarde en cours.");
  if(!/\.(xlsx|csv)$/i.test(input.name))throw Error("Format XLSX ou CSV requis.");
  if(input.size>8*1024*1024)throw Error("Tableur limité à 8 Mo.");
  const file=await fileToStoredFile(input);
  file.mimeType=spreadsheetMime[spreadsheetType(file)];
  await spreadsheetRead(file);
  const now=new Date().toISOString(),title=String(data.get("title")||"").trim()||input.name.replace(/\.[^.]+$/,"");
  const doc={id:crypto.randomUUID(),title,folderId:data.get("folderId")||"",description:data.get("description")||"",spreadsheetFile:file,version:"1.0",createdBy:currentUserId||"",createdAt:now,updatedAt:now};
  const previous={...adminState,documents:[...documentList()]};
  adminState.documents=[doc,...documentList()];selectedDocumentId=doc.id;adminFilters.documentCreateOpen=false;adminFilters.documentImportOpen=false;
  await saveAdminStateToDatabaseOnly("creation","document",title,previous);
}
function renderSpreadsheetPreview(doc){
  return '<section class="document-preview-card spreadsheet-card"><header><div class="document-preview-title"><span class="document-file-badge word">'+spreadsheetType(doc.spreadsheetFile).toUpperCase()+'</span><div><h3>'+text(doc.title)+'</h3><p>'+text(doc.spreadsheetFile.fileName)+'</p></div></div></header>'+(adminFilters.documentEdit===doc.id?renderDocumentEditForm(doc):"")+'<div data-sheet-editor="'+attr(doc.id)+'">Chargement du tableur…</div></section>';
}
function renderSpreadsheetInfo(doc){
  return '<section class="document-info-card"><h3>Informations du tableur</h3><dl><div><dt>Fichier</dt><dd>'+text(doc.spreadsheetFile.fileName)+'</dd></div><div><dt>Dossier</dt><dd>'+text(documentFolderName(doc.folderId))+'</dd></div><div><dt>Taille</dt><dd>'+text(formatFileSize(doc.spreadsheetFile.size))+'</dd></div><div><dt>Version</dt><dd>'+text(doc.version)+'</dd></div><div><dt>Dernière modification</dt><dd>'+text(formatDate(doc.updatedAt.slice(0,10)))+'</dd></div></dl><div class="document-side-actions"><button type="button" data-sheet-download="'+attr(doc.id)+'">Télécharger le fichier enregistré</button><button type="button" data-document-edit-toggle="'+attr(doc.id)+'">Modifier les informations</button>'+(isAdmin()?'<button type="button" class="danger" data-document-delete="'+attr(doc.id)+'">Supprimer le document</button>':"")+'</div></section>';
}
async function mountSpreadsheetEditor(){
  const host=document.querySelector("[data-sheet-editor]");if(!host||!canModerate())return;
  const doc=documentList().find(x=>x.id===host.dataset.sheetEditor);if(!doc?.spreadsheetFile)return;
  try{
    let draft=spreadsheetDrafts.get(doc.id);
    if(!draft || (!draft.dirty && draft.version!==doc.version)){
      draft=await spreadsheetRead(doc.spreadsheetFile);draft.version=doc.version;
      if(!host.isConnected)return;
      spreadsheetDrafts.set(doc.id,draft);
    }
    spreadsheetRenderGrid(host,draft,doc.id);
  }catch(error){if(host.isConnected)host.textContent=error.message||"Impossible de lire ce tableur.";}
}
function spreadsheetRenderGrid(host,draft,id){
  const sheet=draft.sheets[draft.active],startR=draft.rowPage*40,startC=draft.colPage*12;
  const rows=sheet.rows, maxRow=Math.max(40,rows.length+1),maxCol=Math.max(12,rows.reduce((n,row)=>Math.max(n,row?.length||0),0)+1);
  host.innerHTML='<div class="sheet-toolbar"><button type="button" data-sheet-save>Enregistrer</button><button type="button" data-sheet-discard>Annuler les modifications</button><span data-sheet-status></span></div><p class="sheet-note">Modifiez les cellules ou collez un bloc depuis Excel. Les formules XLSX sont affichées sans calcul en ligne. Enregistrez avant de quitter.</p><div class="sheet-tabs"></div><div class="sheet-toolbar"><button type="button" data-sheet-nav="r-">↑</button><button type="button" data-sheet-nav="r+">↓</button><button type="button" data-sheet-nav="c-">←</button><button type="button" data-sheet-nav="c+">→</button><button type="button" data-sheet-add="r">+ Lignes</button><button type="button" data-sheet-add="c">+ Colonnes</button><span>Pages de 40 lignes × 12 colonnes</span></div><div class="sheet-scroll"><table class="sheet-grid"></table></div>';
  const tabs=host.querySelector(".sheet-tabs");
  draft.sheets.forEach((s,i)=>{const b=document.createElement("button");b.type="button";b.textContent=s.name;b.classList.toggle("is-active",i===draft.active);b.onclick=()=>{draft.active=i;draft.rowPage=0;draft.colPage=0;spreadsheetRenderGrid(host,draft,id);};tabs.append(b);});
  const table=host.querySelector("table"),head=table.createTHead().insertRow();head.append(document.createElement("th"));
  for(let c=startC;c<Math.min(startC+12,16384);c++){const th=document.createElement("th");th.textContent=spreadsheetColumn(c);head.append(th);}
  const body=table.createTBody();
  for(let r=startR;r<Math.min(startR+40,1048576);r++){
    const tr=body.insertRow(),th=document.createElement("th");th.textContent=r+1;tr.append(th);
    for(let c=startC;c<Math.min(startC+12,16384);c++){
      const input=document.createElement("input");input.type="text";input.value=rows[r]?.[c]??"";input.setAttribute("aria-label",spreadsheetColumn(c)+(r+1));
      input.oninput=()=>{spreadsheetSet(draft,r,c,input.value);status();};
      input.onpaste=e=>{const value=e.clipboardData?.getData("text/plain");if(!value||!value.includes("\t")&&!/[\r\n]/.test(value))return;e.preventDefault();const lines=value.replace(/\r\n/g,"\n").replace(/\n$/,"").split("\n");if(lines.length>5000||lines.some(l=>l.split("\t").length>500))return showToast("Bloc trop volumineux.");lines.forEach((line,dr)=>line.split("\t").forEach((v,dc)=>{if(r+dr<1048576&&c+dc<16384)spreadsheetSet(draft,r+dr,c+dc,v);}));spreadsheetRenderGrid(host,draft,id);};
      input.onkeydown=e=>{if(e.key==="Enter"){e.preventDefault();const next=body.rows[r-startR+1]?.cells[c-startC+1]?.firstChild;next?.focus();}};
      tr.insertCell().append(input);
    }
  }
  const status=()=>{host.querySelector("[data-sheet-status]").textContent=draft.dirty?"Modifications non enregistrées":"Enregistré";host.querySelector("[data-sheet-save]").disabled=!draft.dirty||!!draft.saving;};
  status();
  host.querySelectorAll("[data-sheet-nav],[data-sheet-add]").forEach(b=>b.onclick=()=>{
    const k=b.dataset.sheetNav||b.dataset.sheetAdd+"+";
    if(k==="r-")draft.rowPage=Math.max(0,draft.rowPage-1);
    if(k==="r+")draft.rowPage=Math.min(26213,b.dataset.sheetAdd?draft.rowPage+1:Math.min(draft.rowPage+1,Math.floor((maxRow-1)/40)));
    if(k==="c-")draft.colPage=Math.max(0,draft.colPage-1);
    if(k==="c+")draft.colPage=Math.min(1364,b.dataset.sheetAdd?draft.colPage+1:Math.min(draft.colPage+1,Math.floor((maxCol-1)/12)));
    spreadsheetRenderGrid(host,draft,id);
  });
  host.querySelector("[data-sheet-discard]").onclick=()=>{if(!draft.saving&&(!draft.dirty||confirm("Abandonner les modifications non enregistrées ?"))){spreadsheetDrafts.delete(id);mountSpreadsheetEditor();}};
  host.querySelector("[data-sheet-save]").onclick=async()=>{
    if(!draft.dirty||draft.saving||!canModerate()||!adminApiLoaded||adminStateSaveCount)return;
    const current=documentList().find(x=>x.id===id);
    if(!current||current.version!==draft.version)return showToast("Le document a changé. Téléchargez la version actuelle et rechargez avant de modifier.");
    draft.saving=true;status();host.querySelectorAll("input,button").forEach(el=>el.disabled=true);
    try{
      const stored=await spreadsheetSerialize(draft,current.spreadsheetFile);
      if(documentList().find(d=>d.id===id)?.version!==draft.version)throw Error("Version modifiée entre-temps.");
      const previous={...adminState,documents:[...documentList()]};
      adminState.documents=documentList().map(d=>d.id===id?{...d,spreadsheetFile:stored,version:incrementVersion(d.version),updatedAt:stored.updatedAt}:d);
      const ok=await saveAdminStateToDatabaseOnly("modification tableur","document",current.title,previous);
      if(ok){spreadsheetDrafts.delete(id);showToast("Tableur enregistré.");}
    }catch(error){showToast(error.message||"Sauvegarde impossible.");}
    finally{draft.saving=false;mountSpreadsheetEditor();}
  };
  if(draft.saving)host.querySelectorAll("input,button").forEach(el=>el.disabled=true);
}
document.addEventListener("click",event=>{
  const button=event.target.closest("[data-sheet-download]");if(!button||!canModerate())return;
  const file=documentList().find(d=>d.id===button.dataset.sheetDownload)?.spreadsheetFile;
  if(file?.fileData)downloadDataUrl(file.fileName,file.fileData,file.mimeType);
});
window.addEventListener("beforeunload",event=>{if(Array.from(spreadsheetDrafts.values()).some(d=>d.dirty)){event.preventDefault();event.returnValue="";}});
