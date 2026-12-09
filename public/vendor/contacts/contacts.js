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
            <label>Nome<input name="name" maxlength="100"></label>
            <label>E-mail<input name="email" type="email" required></label>
            <label>Telefone<input name="phone" type="tel" maxlength="60"></label>
            <label>Empresa<input name="company" maxlength="100"></label>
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
    let contacts=[], id='';
    function select(contact={}){
      id=contact.id || '';
      get('[data-heading]').textContent=id?'Editar contato':'Novo contato';
      get('[data-delete]').hidden=!id;
      for(const field of ['name','email','phone','company'])form.elements[field].value=contact[field] || '';
    }
    function paint(){
      const filter=get('[data-filter]').value.trim().toLocaleLowerCase('pt-BR');
      const matches=contacts.filter(contact=>[contact.name,contact.email,contact.phone,contact.company].some(field=>field.toLocaleLowerCase('pt-BR').includes(filter)));
      const rows=matches.map(contact=>{
        const element=button(contact.name,()=>select(contact));
        const email=document.createElement('small');
        email.textContent=contact.email;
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
      run(()=>post('save',{id,...Object.fromEntries(new FormData(form))}),()=>{
        select();return 'Contato salvo.';
      }).finally(()=>{delete form.dataset.saving;});
    };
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
          const encoded=await new Promise((resolve,reject)=>{
            const reader=new FileReader();
            reader.onload=()=>resolve(reader.result.split(',')[1]);
            reader.onerror=()=>reject(new Error('Não foi possível ler o arquivo VCF.'));
            reader.readAsDataURL(file);
          });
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
