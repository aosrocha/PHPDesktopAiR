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

  const types={HOME:'Pessoal',WORK:'Profissional',CELL:'Celular',VOICE:'Voz',FAX:'Fax',PAGER:'Pager',OTHER:'Outro'};
  const typeLabel=value=>value?.split(',').map(part=>types[part.trim().toUpperCase()] || part.trim()).join(' · ') || 'Sem tipo';
  function avatar(contact,photo=''){
    const frame=document.createElement('span');
    frame.className='contacts-avatar';
    const initials=accountInitials(contact.name,contact.nickname);
    frame.textContent=initials;
    if(/^(https?:\/\/|data:image\/(jpeg|png|gif|webp);base64,)/i.test(photo)){
      const image=document.createElement('img');
      image.alt='';
      image.referrerPolicy='no-referrer';
      image.onerror=()=>{frame.textContent=initials;};
      image.src=photo;
      frame.replaceChildren(image);
    }
    return frame;
  }

  function open(){
    if (!appAvailable('contacts')) return;
    const key='app:contacts';
    if(fileWindows.has(key)){showFileWindow(fileWindows.get(key));return;}
    const panel=document.createElement('section');
    panel.className='office-document pf-contacts native-app';
    panel.hidden=true;
    panel.setAttribute('role','dialog');
    panel.setAttribute('aria-label','Contatos');
    panel.innerHTML=`
      <header class="office-titlebar">
        <span class="office-brand"><svg class="app-glyph" width="20" height="20" aria-hidden="true" focusable="false"><use href="icons/native-apps.svg#contacts"></use></svg><strong>Contatos</strong></span><span class="office-filename">PHPDesktopAiR</span>
        <button class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
        <button class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
        <button class="btn office-window-button office-close" data-window-close aria-label="Fechar contatos">×</button>
      </header>
      <div class="contacts-layout">
        <section class="contacts-index">
          <div class="contacts-actions">
            <button type="button" class="btn primary" data-new><span aria-hidden="true">＋</span> Novo contato</button>
            <button type="button" class="btn" data-import><img class="ui-icon" src="icones/ui-colar.png" alt=""> Importar</button>
          </div>
          <label>Buscar contatos<input type="search" data-filter></label><div data-results></div>
        </section>
        <section class="contacts-detail" data-detail aria-label="Ficha do contato"></section>
      </div>
      <dialog class="contacts-dialog" data-editor aria-labelledby="contacts-editor-title">
        <header><h2 id="contacts-editor-title" data-heading>Novo contato</h2><button class="btn" type="button" data-close aria-label="Fechar">×</button></header>
        <div class="contacts-editor">
          <form>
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
              <button class="btn primary" type="submit">Salvar</button>
              <button class="btn" type="button" data-close>Cancelar</button>
            </div>
            <p role="status" data-editor-status></p>
          </form>
        </div>
      </dialog>
      <dialog class="contacts-dialog" data-import-dialog aria-labelledby="contacts-import-title">
        <header><h2 id="contacts-import-title">Importar contatos</h2><button class="btn" type="button" data-close aria-label="Fechar">×</button></header>
        <div class="contacts-editor contacts-import">
          <section>
            <label>Arquivo CSV<input type="file" data-csv accept=".csv,text/csv"></label>
            <button class="btn" type="button" data-import-csv>Importar CSV</button>
          </section><section>
            <label>Arquivo vCard<input type="file" data-vcf accept=".vcf,text/vcard,text/x-vcard"></label>
            <button class="btn" type="button" data-import-vcf>Importar VCF</button>
          </section><section data-ldap-fields hidden>
            <label>Diretório LDAP<select data-ldap></select></label>
            <button class="btn" type="button" data-import-ldap hidden>Importar do LDAP</button>
          </section>
          <p role="status" data-import-status></p>
        </div>
      </dialog>
      <p class="contacts-status" role="status" data-status></p>`;
    registerFileWindow(key,{name:'Contatos'},panel);
    const get=selector=>panel.querySelector(selector), form=get('form'), status=get('[data-status]');
    const editor=get('[data-editor]'), importer=get('[data-import-dialog]');
    const editorStatus=get('[data-editor-status]'), importStatus=get('[data-import-status]');
    for(const trigger of panel.querySelectorAll('[data-close]')){
      trigger.onclick=()=>trigger.closest('dialog').close();
    }
    editor.addEventListener('cancel',event=>{if(form.dataset.saving)event.preventDefault();});
    let contacts=[], active=null, id='', photo='', selection=0, photoRequest=0;
    const fields=['name','nickname','url','company','title','birthday','note'];
    const addressFields={postal:'CEP',street:'Rua',extra:'Complemento',neighborhood:'Bairro',
      city:'Cidade',state:'Estado',box:'Caixa postal',country:'País'};
    for(const [kind,title] of Object.entries({HOME:'Pessoal',WORK:'Profissional'})){
      const group=document.createElement('fieldset');
      group.innerHTML='<legend>'+title+'</legend>';
      for(const [key,label] of Object.entries(addressFields)){
        group.insertAdjacentHTML('beforeend','<label>'+label+'<input data-address="'+kind+'" data-key="'+key+'" maxlength="240"></label>');
      }
      const field=key=>group.querySelector('[data-key="'+key+'"]');
      const postal=field('postal');
      postal.inputMode='numeric';
      const feedback=document.createElement('small');
      feedback.setAttribute('role','status');
      let pending;
      const lookup=button('Consultar CEP',async()=>{
        const raw=postal.value.trim();
        if(!/^\d{5}-?\d{3}$/.test(raw)){
          feedback.textContent='Informe um CEP de 8 dígitos.';
          return;
        }
        const controller=new AbortController();
        const cep=raw.replace('-','');
        pending=controller;
        const mapping={street:'logradouro',neighborhood:'bairro',city:'localidade',state:'uf'};
        const initial=Object.keys(mapping).map(key=>[key,field(key).value]);
        lookup.disabled=true;
        feedback.textContent='Consultando CEP…';
        const timeout=setTimeout(()=>controller.abort(),8000);
        try{
          const response=await fetch('https://viacep.com.br/ws/'+cep+'/json/',{
            signal:controller.signal,referrerPolicy:'no-referrer',credentials:'omit'
          });
          if(!response.ok)throw new Error();
          const address=await response.json();
          if(pending!==controller || !editor.open || postal.value.trim()!==raw)return;
          if(address.erro===true || address.erro==='true'){
            feedback.textContent='CEP não encontrado.';
            return;
          }
          for(const [key,value] of initial){
            const found=address[mapping[key]];
            if(field(key).value===value && typeof found==='string' && found.trim())field(key).value=found;
          }
          postal.value=cep.slice(0,5)+'-'+cep.slice(5);
          feedback.textContent='CEP encontrado. Você pode ajustar os campos antes de salvar.';
        }catch(error){
          if(pending===controller)feedback.textContent='Não foi possível consultar o ViaCEP. Você pode preencher o endereço manualmente.';
        }finally{
          clearTimeout(timeout);
          if(pending===controller){pending=null;lookup.disabled=false;}
        }
      });
      const controls=document.createElement('div');
      controls.className='contacts-cep';
      postal.closest('label').after(controls);
      controls.append(lookup,feedback);
      const reset=()=>{
        const request=pending;
        pending=null;
        request?.abort();
        lookup.disabled=false;
        feedback.textContent='';
      };
      postal.addEventListener('input',reset);
      editor.addEventListener('close',reset);
      get('[data-addresses]').append(group);
    }
    const channelGroups={email:get('[data-emails]'),tel:get('[data-phones]')};
    function channel(kind,item={}){
      const group=channelGroups[kind];
      if(group.children.length >= (kind==='email'?3:30))return;
      const row=document.createElement('div');
      row.className='contacts-channel';
      row.innerHTML='<label>Tipo<select data-type></select></label>'+
        '<label>'+ (kind==='email'?'E-mail':'Número') +'<input data-value type="'+kind+'"></label>';
      const selector=row.querySelector('[data-type]');
      const keys=kind==='email'?['HOME','WORK','OTHER']:Object.keys(types);
      selector.append(new Option('Sem tipo',''),...keys.map(key=>new Option(types[key],key)));
      if(item.type && !keys.includes(item.type))selector.append(new Option(typeLabel(item.type),item.type));
      selector.value=item.type || '';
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
      photoRequest++;
      editorStatus.textContent='';
      id=contact.id || '';
      get('[data-heading]').textContent=id?'Editar contato':'Novo contato';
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
      editor.showModal();
    }
    function renderDetail(contact){
      active=contact;
      const detail=get('[data-detail]');
      if(!contact){
        const empty=document.createElement('p');
        empty.className='contacts-empty';
        empty.textContent='Selecione um contato para ver os detalhes.';
        detail.replaceChildren(empty);
        return;
      }
      const heading=document.createElement('header');
      heading.className='contacts-profile';
      const identity=document.createElement('div');
      const name=document.createElement('h2');
      name.textContent=contact.name;
      identity.append(name);
      if(contact.registered_user){
        const badge=document.createElement('span');
        badge.className='contacts-registered';
        badge.textContent='Usuário registrado';
        identity.append(badge);
      }
      for(const text of [contact.nickname,[contact.title,contact.company].filter(Boolean).join(' · ')]){
        if(!text)continue;
        const line=document.createElement('p');
        line.textContent=text;
        identity.append(line);
      }
      const actions=document.createElement('div');
      actions.className='contacts-actions';
      const edit=button('Editar',()=>select(contact));
      edit.insertAdjacentHTML('afterbegin',uiIcon('ui-alterar-icone.png'));
      const addressesToSend=contact.emails || (contact.email?[{value:contact.email}]:[]);
      actions.append(edit);
      if(appAvailable('mail') && addressesToSend.length){
        const send=button('Enviar e-mail',async()=>{
          try{await MailAppUI.open({to:addressesToSend[0].value});}
          catch(error){status.textContent=error.message;}
        });
        if(addressesToSend.length===1)actions.append(send);
        else{
          const label=document.createElement('label');
          label.textContent='Endereço para envio';
          const select=document.createElement('select');
          select.append(...addressesToSend.map(({value})=>new Option(value,value)));
          label.append(select);
          send.onclick=async()=>{
            try{await MailAppUI.open({to:select.value});}
            catch(error){status.textContent=error.message;}
          };
          actions.append(label,send);
        }
      }
      actions.append(button('Excluir',async()=>{
        if(!confirm('Excluir este contato?'))return;
        await run(async()=>{
          await post('delete',{id:contact.id});
          if(active?.id===contact.id){selection++;renderDetail(null);}
          return 'Contato excluído.';
        },status);
      }));
      heading.append(avatar(contact,contact.photo),identity,actions);
      const content=document.createElement('div');
      content.className='contacts-cards';
      function card(label,rows,icon){
        if(!rows.length)return;
        const section=document.createElement('section');
        const title=document.createElement('h3');
        title.textContent=label;
        if(icon)title.insertAdjacentHTML('afterbegin',uiIcon(icon));
        const entries=document.createElement('dl');
        for(const [key,value,href] of rows){
          const term=document.createElement('dt'), definition=document.createElement('dd');
          term.textContent=key;
          if(href){
            const link=document.createElement('a');
            link.href=href;
            link.textContent=value;
            if(/^https?:/i.test(href)){link.target='_blank';link.rel='noopener noreferrer';}
            definition.append(link);
          }else definition.textContent=value;
          entries.append(term,definition);
        }
        section.append(title,entries);
        content.append(section);
      }
      const emails=contact.emails || (contact.email?[{value:contact.email}]:[]);
      const phones=contact.phones || (contact.phone?[{value:contact.phone}]:[]);
      card('E-mails',emails.map(({type,value})=>[typeLabel(type),value,'mailto:'+encodeURIComponent(value)]));
      card('Telefones',phones.map(({type,value})=>[typeLabel(type),value,'tel:'+encodeURIComponent(value)]));
      const addresses=[];
      for(const kind of ['HOME','WORK']){
        const address=contact.addresses?.[kind] || {};
        const lines=Object.entries(addressFields).filter(([key])=>address[key])
          .map(([key,label])=>label+': '+address[key]);
        if(lines.length)addresses.push([typeLabel(kind),lines.join('\n')]);
      }
      card('Endereços',addresses);
      card('Outras informações',[
        ['Site',contact.url,/^https?:\/\//i.test(contact.url || '')?contact.url:null],
        ['Aniversário',contact.birthday?.split('-').reverse().join('/')],
        ['Observações',contact.note],
        ['Última revisão',contact.revision?new Date(contact.revision).toLocaleString('pt-BR'):'']
      ].filter(row=>row[1]),'ui-propriedades.png');
      detail.replaceChildren(heading,content);
    }
    async function openContact(contact){
      const request=++selection;
      try{
        const data=await list('detail',{id:contact.id});
        if(request===selection){
          renderDetail(data.contact);
          for(const row of get('[data-results]').querySelectorAll('[data-contact-id]')){
            if(row.dataset.contactId===contact.id)row.setAttribute('aria-current','true');
            else row.removeAttribute('aria-current');
          }
        }
      }catch(error){if(request===selection)status.textContent=error.message;}
    }
    function paint(){
      const filter=get('[data-filter]').value.trim().toLocaleLowerCase('pt-BR');
      const matches=contacts.filter(contact=>[contact.name,contact.nickname,contact.phone,contact.company,...contact.emails.map(email=>email.value)].some(field=>field.toLocaleLowerCase('pt-BR').includes(filter)));
      const rows=matches.map(contact=>{
        const element=button(contact.name,()=>openContact(contact));
        const email=document.createElement('small');
        email.textContent=contact.email || contact.phone;
        const label=document.createElement('span');
        label.textContent=contact.name;
        label.append(email);
        element.dataset.contactId=contact.id;
        element.replaceChildren(avatar(contact),label);
        if(active?.id===contact.id)element.setAttribute('aria-current','true');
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
      feedback.textContent='';
      try{
        feedback.textContent=await action();
        await refresh();
      }catch(error){
        (editor.contains(feedback) && !editor.open?status:feedback).textContent=error.message;
      }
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
      const controls=[form.querySelector('[type="submit"]'),...editor.querySelectorAll('[data-close]')];
      controls.forEach(control=>{control.disabled=true;});
      run(async()=>{
        const result=await post('save',{id,...values,addresses,emails:channels('email'),phones:channels('tel'),
          photo:form.elements.photoUrl.value || photo});
        editor.close();
        status.textContent='Contato salvo.';
        if(result.id || id)await openContact({id:result.id || id});
        return '';
      },editorStatus).finally(()=>{
        delete form.dataset.saving;
        controls.forEach(control=>{control.disabled=false;});
      });
    };
    get('[data-add-email]').onclick=()=>channel('email');
    get('[data-add-phone]').onclick=()=>channel('tel');
    get('[data-remove-photo]').onclick=()=>showPhoto();
    get('[data-photo]').onchange=async event=>{
      const file=event.target.files[0];
      if(!file)return;
      if(file.size>500000){editorStatus.textContent='Selecione uma foto de até 500 KB.';return;}
      const current=++photoRequest;
      try{
        const value=await dataUrl(file);
        if(current===photoRequest && editor.open)showPhoto(value);
      }catch(error){editorStatus.textContent=error.message;}
    };
    renderDetail(null);
    get('[data-new]').onclick=()=>select();
    get('[data-import]').onclick=()=>{
      importStatus.textContent='';
      importer.showModal();
    };
    get('[data-filter]').oninput=paint;
    async function importContacts(kind){
      if(importer.dataset.busy)return;
      const input=get('[data-'+kind+']');
      const file=input.files?.[0];
      if(kind!=='ldap' && (!file || file.size>500000)){
        importStatus.textContent='Selecione um '+kind.toUpperCase()+' de até 500 KB.';
        return;
      }
      importer.dataset.busy='true';
      const buttons=[...importer.querySelectorAll('button:not([data-close])')];
      buttons.forEach(control=>{control.disabled=true;});
      try{
        await run(async()=>{
          const result=kind==='ldap'?await post('importLdap',{profile:input.value}):
            kind==='csv'?await post('importCsv',{csv:await file.text()}):
              await post('importVcf',{vcf:(await dataUrl(file)).split(',')[1]});
          if(kind!=='ldap')input.value='';
          return result.imported+' importado(s) · '+result.skipped+' ignorado(s).';
        },importStatus);
      }finally{
        delete importer.dataset.busy;
        buttons.forEach(control=>{control.disabled=false;});
      }
    }
    for(const type of ['csv','vcf','ldap'])get('[data-import-'+type+']').onclick=()=>importContacts(type);
    refresh().catch(error=>{status.textContent=error.message;});
  }

  return {open,list,post};
})();

document.querySelector('[data-open-contacts]').addEventListener('click',()=>{
  try{ContactsUI.open();}catch(error){toast(error.message,true);}
});
