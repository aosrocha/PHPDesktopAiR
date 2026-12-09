'use strict';

const ContactsUI = (() => {
  async function list(operation='',parameters={}){
    const query=new URLSearchParams({action:'contacts',operation,...parameters});
    const response=await fetch(`${API}?${query}`,{credentials:'same-origin'});
    const result=await response.json();
    if(!result.ok)throw new Error(result.error || 'Falha ao consultar os contatos.');
    return result;
  }
  const post=(operation,data={})=>api('contacts',{method:'POST',data:{operation,...data}});
  function button(label,action){
    const element=document.createElement('button');
    element.type='button';element.className='btn';element.textContent=label;element.onclick=action;
    return element;
  }

  function dataUrl(file){
    return new Promise((resolve,reject)=>{
      const reader=new FileReader();
      reader.onload=()=>resolve(reader.result);
      reader.onerror=()=>reject(new Error('Não foi possível ler o arquivo.'));
      reader.readAsDataURL(file);
    });
  }

  function open(){
    const key='app:contacts';
    if(fileWindows.has(key)){showFileWindow(fileWindows.get(key));return;}
    const panel=document.createElement('section');
    panel.className='office-document pf-contacts';
    panel.hidden=true;
    panel.setAttribute('role','dialog');
    panel.setAttribute('aria-label','Contatos');
    panel.innerHTML=`
      <header class="office-titlebar">
        <span class="office-brand"><strong>Contatos</strong></span><span class="office-filename">PHPFileMan</span>
        <button class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
        <button class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
        <button class="btn office-window-button office-close" data-window-close aria-label="Fechar contatos">×</button>
      </header>
      <div class="contacts-layout">
        <section class="contacts-index">
          <label>Buscar contatos<input type="search" data-filter></label><div data-results></div>
        </section>
        <section class="contacts-editor">
          <form>
            <h2 data-heading>Novo contato</h2>
            <label>Nome<input name="name" maxlength="160"></label>
            <label>Apelido<input name="nickname" maxlength="160"></label>
            <fieldset><legend>E-mails</legend><div data-emails></div>
              <button type="button" class="btn" data-add-email>Adicionar e-mail</button>
            </fieldset>
            <fieldset><legend>Telefones</legend><div data-phones></div>
              <button type="button" class="btn" data-add-phone>Adicionar telefone</button>
            </fieldset>
            <details><summary>Endereços</summary>
              <div data-addresses></div>
            </details>
            <details><summary>Foto e outras informações</summary>
              <label>Foto por URL<input type="url" name="photoUrl"></label>
              <label>Arquivo da foto<input type="file" data-photo accept="image/jpeg,image/png,image/gif,image/webp"></label>
              <img data-photo-preview alt="Foto do contato" width="72" height="72" hidden>
              <span data-photo-status></span>
              <button class="btn" type="button" data-remove-photo>Remover foto</button>
              <label>Site<input type="url" name="url"></label>
              <label>Empresa ou departamento<input name="company" maxlength="160"></label>
              <label>Cargo<input name="title" maxlength="160"></label>
              <label>Aniversário<input name="birthday" type="date"></label>
              <label>Observações<textarea name="note" rows="4" maxlength="8000"></textarea></label>
              <label>Última revisão<output data-revision>—</output></label>
            </details>
            <div class="contacts-actions">
              <button class="btn primary" type="submit">Salvar</button><button class="btn" type="button" data-new>Novo</button>
              <button class="btn" type="button" data-delete hidden>Excluir</button>
            </div>
          </form>
          <details><summary>Importar contatos</summary>
            <label>Arquivo CSV<input type="file" data-csv accept=".csv,text/csv"></label>
            <button class="btn" type="button" data-import-csv>Importar CSV</button>
            <label>Arquivo vCard<input type="file" data-vcf accept=".vcf,text/vcard,text/x-vcard"></label>
            <button class="btn" type="button" data-import-vcf>Importar VCF</button>
            <label data-ldap-fields hidden>Diretório LDAP<select data-ldap></select></label>
            <button class="btn" type="button" data-import-ldap hidden>Importar do LDAP</button>
          </details>
          <p role="status" data-status></p>
        </section>
      </div>`;
    registerFileWindow(key,{name:'Contatos'},panel);
    const get=selector=>panel.querySelector(selector), form=get('form'), status=get('[data-status]');
    let contacts=[], id='', photo='', selection=0;
    const fields=['name','nickname','url','company','title','birthday','note'];
    const addressFields={box:'Caixa postal',extra:'Complemento',street:'Rua',city:'Cidade',
      state:'Estado',postal:'CEP',country:'País'};
    for(const [kind,title] of Object.entries({HOME:'Pessoal',WORK:'Profissional'})){
      const group=document.createElement('fieldset');
      group.innerHTML='<legend>'+title+'</legend>';
      for(const [key,label] of Object.entries(addressFields)){
        group.insertAdjacentHTML('beforeend','<label>'+label+'<input data-address="'+kind+'" data-key="'+key+'" maxlength="240"></label>');
      }
      get('[data-addresses]').append(group);
    }
    const channelGroups={email:get('[data-emails]'),tel:get('[data-phones]')};
    function channel(kind,item={}){
      const group=channelGroups[kind];
      if(group.children.length >= (kind==='email'?3:30))return;
      const row=document.createElement('div');
      row.className='contacts-channel';
      row.innerHTML='<label>Tipo<input data-type maxlength="48" placeholder="HOME, WORK ou CELL"></label>'+
        '<label>'+ (kind==='email'?'E-mail':'Número') +'<input data-value type="'+kind+'"></label>';
      row.querySelector('[data-type]').value=item.type || '';
      row.querySelector('[data-value]').value=item.value || '';
      row.append(button('Remover',()=>row.remove()));
      group.append(row);
    }
    function showPhoto(value=''){
      photo=value.startsWith('data:')?value:'';
      form.elements.photoUrl.value=photo?'':value;
      get('[data-photo]').value='';
      get('[data-photo-status]').textContent=photo?'Foto de arquivo selecionada.':'';
      const preview=get('[data-photo-preview]');
      preview.hidden=!photo;
      if(photo)preview.src=photo;
      else preview.removeAttribute('src');
    }
    function select(contact={}){
      selection++;
      id=contact.id || '';
      get('[data-heading]').textContent=id?'Editar contato':'Novo contato';
      get('[data-delete]').hidden=!id;
      for(const field of fields)form.elements[field].value=contact[field] || '';
      for(const input of form.querySelectorAll('[data-address]')){
        input.value=contact.addresses?.[input.dataset.address]?.[input.dataset.key] || '';
      }
      channelGroups.email.replaceChildren();
      channelGroups.tel.replaceChildren();
      for(const item of (contact.emails || [{value:contact.email}]))channel('email',item);
      for(const item of (contact.phones || [{value:contact.phone}]))channel('tel',item);
      get('[data-revision]').textContent=contact.revision?new Date(contact.revision).toLocaleString('pt-BR'):'—';
      showPhoto(contact.photo || '');
    }
    async function openContact(contact){
      const request=++selection;
      try{
        const data=await list('detail',{id:contact.id});
        if(request===selection)select(data.contact);
      }catch(error){if(request===selection)status.textContent=error.message;}
    }
    function paint(){
      const filter=get('[data-filter]').value.trim().toLocaleLowerCase('pt-BR');
      const matches=contacts.filter(contact=>[contact.name,contact.nickname,contact.phone,contact.company,...contact.emails.map(email=>email.value)].some(field=>field.toLocaleLowerCase('pt-BR').includes(filter)));
      const rows=matches.map(contact=>{
        const element=button(contact.name,()=>openContact(contact));
        const email=document.createElement('small');
        email.textContent=contact.email || contact.phone;
        element.append(email);
        return element;
      });
      if(!rows.length)rows.push(document.createTextNode('Nenhum contato encontrado.'));
      get('[data-results]').replaceChildren(...rows);
    }
    async function refresh(){
      const response=await list();
      contacts=response.contacts;
      const ldap=response.ldap || [];
      get('[data-ldap]').replaceChildren(...ldap.map(name=>new Option(name,name)));
      get('[data-ldap-fields]').hidden=get('[data-import-ldap]').hidden=!ldap.length;
      paint();
    }
    async function run(action,feedback){
      try{const result=await action();await refresh();status.textContent=feedback(result);}
      catch(error){status.textContent=error.message;}
    }
    form.onsubmit=event=>{
      event.preventDefault();
      if(form.dataset.saving)return;
      form.dataset.saving='true';
      const values=Object.fromEntries(fields.map(field=>[field,form.elements[field].value]));
      const channels=kind=>[...channelGroups[kind].children].map(row=>({
        value:row.querySelector('[data-value]').value,type:row.querySelector('[data-type]').value
      }));
      const addresses={HOME:{},WORK:{}};
      for(const input of form.querySelectorAll('[data-address]')){
        addresses[input.dataset.address][input.dataset.key]=input.value;
      }
      run(()=>post('save',{id,...values,addresses,emails:channels('email'),phones:channels('tel'),
        photo:form.elements.photoUrl.value || photo}),()=>{
        select();return 'Contato salvo.';
      }).finally(()=>{delete form.dataset.saving;});
    };
    get('[data-add-email]').onclick=()=>channel('email');
    get('[data-add-phone]').onclick=()=>channel('tel');
    get('[data-remove-photo]').onclick=()=>showPhoto();
    get('[data-photo]').onchange=async event=>{
      const file=event.target.files[0];
      if(!file)return;
      if(file.size>500000){status.textContent='Selecione uma foto de até 500 KB.';return;}
      const current=selection;
      try{
        const value=await dataUrl(file);
        if(current===selection)showPhoto(value);
      }catch(error){status.textContent=error.message;}
    };
    select();
    get('[data-new]').onclick=()=>select();
    get('[data-delete]').onclick=()=>{if(id&&confirm('Excluir este contato?'))run(()=>post('delete',{id}),()=>{select();return 'Contato excluído.';});};
    get('[data-filter]').oninput=paint;
    const imported=result=>`${result.imported} importado(s) · ${result.skipped} ignorado(s).`;
    get('[data-import-csv]').onclick=async()=>{
      const input=get('[data-csv]');
      const file=input.files[0];
      if(!file || file.size>500000){status.textContent='Selecione um CSV de até 500 KB.';return;}
      await run(async()=>post('importCsv',{csv:await file.text()}),imported);
      input.value='';
    };
    get('[data-import-vcf]').onclick=async()=>{
      const input=get('[data-vcf]'), trigger=get('[data-import-vcf]');
      const file=input.files[0];
      if(!file || file.size>500000){status.textContent='Selecione um VCF de até 500 KB.';return;}
      trigger.disabled=true;
      try{
        await run(async()=>{
          const encoded=(await dataUrl(file)).split(',')[1];
          const result=await post('importVcf',{vcf:encoded});
          input.value='';
          return result;
        },imported);
      }finally{trigger.disabled=false;}
    };
    get('[data-import-ldap]').onclick=()=>run(()=>post('importLdap',{profile:get('[data-ldap]').value}),imported);
    refresh().catch(error=>{status.textContent=error.message;});
  }

  return {open,list,post};
})();

document.querySelector('[data-open-contacts]').addEventListener('click',()=>{
  document.querySelector('#appsMenu').open=false;
  try{ContactsUI.open();}catch(error){toast(error.message,true);}
});
