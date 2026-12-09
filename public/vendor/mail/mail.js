'use strict';

const MailAppUI = (() => {
  let monitor = null;
  const getMail = async (operation, parameters = {}) => {
    const query = new URLSearchParams({action:'mail', operation, ...parameters});
    const response = await fetch(`${API}?${query}`, {credentials:'same-origin'});
    const data = await response.json();
    if (!data.ok) throw new Error(data.error || 'O servidor de e-mail não respondeu.');
    return data;
  };
  const post = (operation, data = {}) => api('mail', {method:'POST',data:{operation,...data}});
  const dateFormat = new Intl.DateTimeFormat('pt-BR',{dateStyle:'short',timeStyle:'short'});
  const when = value => value ? dateFormat.format(new Date(Number(value)*1000)) : '';
  const timestamp = value => value ? Math.floor(new Date(value).getTime()/1000) : null;

  function stop() {
    if (monitor) clearInterval(monitor.timer);
    monitor = null;
  }

  function setAccounts(accounts) {
    if (!monitor) return;
    monitor.accounts = accounts;
    monitor.check?.();
  }

  async function start() {
    stop();
    const session = monitor = {accounts:[],seen:new Map(),checking:false,sending:false};
    async function check() {
      if (monitor !== session || !session.accounts.length) return;
      if (!session.sending) {
        session.sending = true;
        post('work').catch(() => {}).finally(() => { session.sending = false; });
      }
      if (session.checking) return;
      session.checking = true;
      try {
        const unread = [];
        const accounts = [...session.accounts];
        let next = 0;
        const getUnread = async () => {
          while (next < accounts.length && monitor === session) {
            const account = accounts[next++];
            try {
              const {uid} = await getMail('unread',{account:account.id});
              const previous = session.seen.get(account.id);
              session.seen.set(account.id,Math.max(previous ?? 0,uid));
              if (previous !== undefined && uid > previous) unread.push(account.address);
            } catch {}
          }
        };
        const [reminders] = await Promise.all([
          post('notifications').then(result => result.reminders).catch(() => []),
          ...Array.from({length:Math.min(3,accounts.length)},getUnread)
        ]);
        if (monitor !== session) return;
        if (reminders.length) toast(`Lembretes de e-mail — ${reminders.map(item=>item.label).slice(0,3).join(' · ')}`);
        else if (unread.length) toast(`Novo e-mail — ${unread.join(', ')}`);
      } finally { session.checking = false; }
    }
    session.check = check;
    try {
      const {accounts} = await getMail('status');
      if (monitor !== session) return;
      session.accounts = accounts;
      check();
    } catch {}
    if (monitor === session) session.timer = setInterval(check,30000);
  }

  function button(label, handler, className='btn') {
    const item=document.createElement('button');
    item.type='button';
    item.className=className;
    item.textContent=label;
    item.onclick=handler;
    return item;
  }

  function richEditor(editor) {
    const toolbar = document.createElement('div');
    toolbar.className = 'mail-format';
    toolbar.setAttribute('role', 'group');
    toolbar.setAttribute('aria-label', 'Formatação');
    let position = null;

    function remember() {
      const selection = document.getSelection();
      if (selection.rangeCount && editor.contains(selection.anchorNode) && editor.contains(selection.focusNode)) {
        position = selection.getRangeAt(0).cloneRange();
      }
    }

    function focusEditor(range = position) {
      editor.focus();
      if (range && editor.contains(range.startContainer) && editor.contains(range.endContainer)) {
        const selection = document.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
      }
    }

    function command(name, value) {
      focusEditor();
      document.execCommand(name, false, value);
      remember();
    }

    function tools() {
      const group = document.createElement('div');
      group.className = 'mail-format-group';
      toolbar.append(group);
      return group;
    }

    function control(group, label, symbol, action) {
      const item = button(symbol, action);
      item.title = label;
      item.setAttribute('aria-label', label);
      item.onmousedown = event => { remember(); event.preventDefault(); };
      group.append(item);
      return item;
    }

    function select(group, label, name, options) {
      const item = document.createElement('select');
      item.setAttribute('aria-label', label);
      item.title = label;
      item.append(new Option(label, ''), ...options.map(([value, text])=>new Option(text, value)));
      item.onpointerdown = remember;
      item.onchange = () => {
        if (item.value) command(name, item.value);
        item.value = '';
      };
      group.append(item);
    }

    const type = tools();
    select(type, 'Estilo', 'formatBlock', [['p','Parágrafo'],['h1','Título'],['h2','Subtítulo'],['blockquote','Citação']]);
    select(type, 'Fonte', 'fontName', [['Arial','Arial'],['Georgia','Georgia'],['Verdana','Verdana'],['Courier New','Courier New']]);
    select(type, 'Tamanho', 'fontSize', [['2','Pequeno'],['3','Normal'],['4','Médio'],['5','Grande'],['6','Muito grande']]);

    const formatting = tools();
    for (const [name, symbol, label] of [['bold','N','Negrito'], ['italic','I','Itálico'], ['underline','S','Sublinhado'],
      ['strikeThrough','T̶','Tachado'], ['removeFormat','Tx','Limpar formatação']]) {
      control(formatting,label,symbol,()=>command(name));
    }
    for (const [name,label,value] of [['foreColor','Cor do texto','#26334a'],['hiliteColor','Realce','#fff4a8']]) {
      const color = document.createElement('input');
      color.type='color';
      color.value=value;
      color.title=label;
      color.setAttribute('aria-label',label);
      color.onpointerdown=remember;
      color.onchange=()=>command(name,color.value);
      formatting.append(color);
    }

    const layout = tools();
    const alignment = document.createElement('select');
    alignment.setAttribute('aria-label','Alinhamento');
    alignment.title='Alinhamento';
    alignment.append(new Option('Alinhar',''),new Option('À esquerda','justifyLeft'),
      new Option('Centralizado','justifyCenter'),new Option('À direita','justifyRight'),new Option('Justificado','justifyFull'));
    alignment.onpointerdown=remember;
    alignment.onchange=()=>{if(alignment.value)command(alignment.value);alignment.value='';};
    layout.append(alignment);
    control(layout,'Lista com marcadores','• Lista',()=>command('insertUnorderedList'));
    control(layout,'Lista numerada','1. Lista',()=>command('insertOrderedList'));

    const insert = tools();
    control(insert,'Inserir link','Link',()=>{
      const url=prompt('Endereço do link');
      if (!url || !/^(https?:\/\/|mailto:)/i.test(url)) return;
      if (position && !position.collapsed) command('createLink',url);
      else {
        const link=document.createElement('a');
        link.href=url;
        link.textContent=url;
        command('insertHTML',link.outerHTML);
      }
    });
    control(insert,'Inserir tabela','Tabela',()=>{
      const dimensions=prompt('Colunas × linhas','3 × 3');
      if (!dimensions) return;
      const match=dimensions.match(/^\s*([1-8])\s*[x×]\s*(10|[1-9])\s*$/i);
      if (!match) { toast('Informe até 8 colunas e 10 linhas, por exemplo 3 × 3.',true); return; }
      const table=document.createElement('table');
      table.setAttribute('style','border-collapse:collapse;width:100%');
      const body=table.createTBody();
      for (let row=0; row<Number(match[2]); row++) {
        const line=body.insertRow();
        for (let col=0; col<Number(match[1]); col++) {
          const cell=line.insertCell();
          cell.style.cssText='padding:6px;border:1px solid #aab7cb';
          cell.append(document.createElement('br'));
        }
      }
      command('insertHTML',table.outerHTML+'<p><br></p>');
    });
    control(insert,'Inserir linha horizontal','Linha',()=>command('insertHorizontalRule'));
    const file = document.createElement('input');
    file.type='file';
    file.accept='image/jpeg,image/png,image/gif,image/webp';
    file.hidden=true;
    toolbar.append(file);
    control(insert,'Inserir imagem embutida','Imagem',()=>file.click());

    async function insertImage(imageFile) {
      if (!imageFile || !/^image\/(jpeg|png|gif|webp)$/.test(imageFile.type) || imageFile.size>1024*1024) {
        toast('Escolha uma imagem JPEG, PNG, GIF ou WebP de até 1 MB.',true);
        return;
      }
      const range=position?.cloneRange();
      const data = await new Promise((resolve,reject)=>{
        const reader=new FileReader();
        reader.onload=()=>resolve(reader.result);
        reader.onerror=()=>reject(reader.error);
        reader.readAsDataURL(imageFile);
      });
      const img=document.createElement('img');
      img.src=data;
      img.alt=imageFile.name || 'Imagem';
      img.style.maxWidth='100%';
      focusEditor(range);
      document.execCommand('insertHTML',false,img.outerHTML);
      remember();
    }
    file.onchange=()=>{
      const image=file.files?.[0];
      file.value='';
      if (image) insertImage(image).catch(()=>toast('Não foi possível inserir a imagem.',true));
    };
    for (const event of ['mouseup','keyup','input']) editor.addEventListener(event,remember);
    editor.before(toolbar);
    editor.onpaste=event=>{
      event.preventDefault();
      remember();
      const image=[...(event.clipboardData?.files || [])].find(item=>item.type.startsWith('image/'));
      if (image) insertImage(image).catch(()=>toast('Não foi possível colar a imagem.',true));
      else command('insertText',event.clipboardData?.getData('text/plain') || '');
    };
    editor.ondrop=event=>event.preventDefault();
  }

  function open() {
    const key='app:mail';
    if(fileWindows.has(key)){
      showFileWindow(fileWindows.get(key));
      return;
    }
    const panel=document.createElement('section');
    panel.className='office-document pf-mail';
    panel.hidden=true;
    panel.setAttribute('role','dialog');
    panel.setAttribute('aria-label','E-mail');
    panel.innerHTML=`
      <header class="office-titlebar">
        <span class="office-brand"><span aria-hidden="true">✉</span><strong>E-mail</strong></span>
        <span class="office-filename">PHPFileMan</span>
        <button class="btn office-window-button" type="button" data-window-minimize aria-label="Minimizar">−</button>
        <button class="btn office-window-button office-expand" type="button" data-window-fullscreen aria-label="Tela cheia"><span aria-hidden="true"></span></button>
        <button class="btn office-window-button office-close" type="button" data-window-close aria-label="Fechar e-mail">×</button>
      </header>
      <div class="mail-layout">
        <aside class="mail-sidebar">
          <button class="btn primary" type="button" data-compose>Escrever</button>
          <details open class="mail-sources">
            <summary>Contas e pastas</summary>
            <label>Conta <select data-accounts></select></label>
            <button class="btn" type="button" data-connect>Conectar conta</button>
            <button class="btn" type="button" data-disconnect>Desconectar</button>
            <nav data-folders aria-label="Pastas de e-mail"></nav>
          </details>
          <div class="mail-tools">
            <button class="btn" type="button" data-snippets>Assinaturas e modelos</button>
            <button class="btn" type="button" data-queue>Fila de envio</button>
          </div>
        </aside>
        <section class="mail-messages" aria-label="Mensagens">
          <header class="mail-list-heading">
            <h2 data-folder-title>Caixa de entrada</h2>
            <button class="btn" type="button" data-refresh aria-label="Atualizar mensagens">↻</button>
          </header>
          <p data-list-status role="status"></p>
          <div class="mail-list" data-list></div>
          <footer class="mail-pager">
            <button class="btn" type="button" data-prev>Anterior</button>
            <button class="btn" type="button" data-next>Próxima</button>
          </footer>
        </section>
        <section class="mail-reader" aria-label="Leitura">
          <button class="btn mail-back" type="button" data-back>Voltar à lista</button>
          <div data-reader></div>
        </section>
      </div>
      <dialog class="mail-dialog" data-connect-dialog aria-label="Conectar conta">
        <form>
          <h2>Conectar conta</h2>
          <label>E-mail <input type="email" name="email" required autocomplete="email"></label>
          <label>Serviço <select name="profile" aria-label="Serviço" required></select></label>
          <label>Autenticação <select name="auth" aria-label="Autenticação"></select></label>
          <label data-password>Senha de aplicativo ou do serviço <input type="password" name="password" autocomplete="new-password"></label>
          <div class="mail-generic" data-generic hidden>
            <button class="btn" type="button" data-discover>Detectar servidores</button>
            <p role="status" data-discovery-status></p>
            <label>Usuário do servidor (opcional) <input name="serverUser" autocomplete="username" placeholder="Usar o endereço de e-mail"></label>
            ${[['imap','IMAP · recebimento',993,'tls'],['smtp','SMTP · envio',587,'starttls']].map(([key,label,port,mode])=>`
              <fieldset>
                <legend>${label}</legend>
                <label>Servidor <input name="${key}Host" placeholder="${key}.exemplo.com.br"></label>
                <div class="mail-pair">
                  <label>Porta <input type="number" name="${key}Port" min="1" max="65535" value="${port}"></label>
                  <label>Segurança
                    <select name="${key}Security">
                      <option value="tls" ${mode==='tls'?'selected':''}>SSL/TLS direto</option>
                      <option value="starttls" ${mode==='starttls'?'selected':''}>STARTTLS</option>
                    </select>
                  </label>
                </div>
              </fieldset>`).join('')}
          </div>
          <p data-service-info></p>
          <p role="status" data-feedback></p>
          <div class="mail-dialog-actions">
            <button class="btn" type="button" data-close>Fechar</button>
            <button class="btn primary" type="submit">Conectar</button>
          </div>
        </form>
      </dialog>
      <dialog class="mail-dialog mail-compose" data-compose-dialog aria-label="Escrever e-mail">
        <form>
          <h2>Escrever e-mail</h2>
          <div class="mail-pair">
            <label>De <select name="account" required></select></label>
            <label>Modelo <select name="template" aria-label="Modelo"></select></label>
          </div>
          <label data-recipient>Para <input name="to" placeholder="destinatario@exemplo.com" required></label>
          <label>Assunto <input name="subject" maxlength="180" required></label>
          <div class="mail-editor" contenteditable="true" role="textbox" aria-label="Corpo do e-mail" aria-multiline="true" data-editor></div>
          <div class="mail-pair">
            <label>Assinatura <select name="signature" aria-label="Assinatura"></select></label>
            <label>Agendar envio <input type="datetime-local" name="schedule"></label>
          </div>
          <details class="mail-merge">
            <summary>Mala direta com CSV</summary>
            <p>Inclua a coluna <code>email</code> e use campos como <code>{{nome}}</code> no assunto e no corpo. Cada destinatário recebe uma mensagem própria.</p>
            <div class="mail-pair">
              <label>Arquivo CSV <input type="file" accept=".csv,text/csv" name="csv"></label>
              <label>Limite por minuto <input type="number" name="rate" min="1" max="60" value="10" required></label>
            </div>
            <button class="btn" type="button" data-remove-csv hidden>Remover CSV</button>
          </details>
          <p data-feedback role="status"></p>
          <div class="mail-dialog-actions">
            <button class="btn" type="button" data-close>Fechar</button>
            <button class="btn primary" type="submit">Colocar na fila</button>
          </div>
        </form>
      </dialog>
      <dialog class="mail-dialog" data-snippet-dialog aria-label="Assinaturas e modelos">
        <form>
          <h2>Assinaturas e modelos</h2>
          <label>Conteúdo salvo <select name="saved"></select></label>
          <div class="mail-pair">
            <label>Tipo <select name="kind"><option value="signature">Assinatura</option><option value="template">Modelo</option></select></label>
            <label data-snippet-account>Conta <select name="account"></select></label>
          </div>
          <label>Nome <input name="label" maxlength="100" required></label>
          <label data-snippet-subject hidden>Assunto do modelo <input name="subject" maxlength="180"></label>
          <div class="mail-editor mail-editor-small" contenteditable="true" role="textbox" aria-label="Conteúdo" aria-multiline="true" data-editor></div>
          <p data-feedback role="status"></p>
          <div class="mail-dialog-actions">
            <button class="btn" type="button" data-delete-snippet>Excluir</button>
            <button class="btn" type="button" data-close>Fechar</button>
            <button class="btn primary" type="submit">Salvar</button>
          </div>
        </form>
      </dialog>
      <dialog class="mail-dialog" data-queue-dialog aria-label="Fila de envio">
        <h2>Fila de envio</h2>
        <p data-feedback role="status"></p>
        <ul data-jobs></ul>
        <div class="mail-dialog-actions">
          <button class="btn" type="button" data-refresh-queue>Atualizar</button>
          <button class="btn" type="button" data-close>Fechar</button>
        </div>
      </dialog>
      <dialog class="mail-dialog" data-remind-dialog aria-label="Lembrete de e-mail">
        <form>
          <h2>Lembrete de e-mail</h2>
          <label>Avisar em <input type="datetime-local" name="at" required></label>
          <p data-feedback role="status"></p>
          <div class="mail-dialog-actions">
            <button class="btn" type="button" data-close>Fechar</button>
            <button class="btn primary" type="submit">Salvar lembrete</button>
          </div>
        </form>
      </dialog>`;
    registerFileWindow(key,{name:'E-mail'},panel);
    const get=selector=>panel.querySelector(selector);
    if (matchMedia('(max-width: 560px)').matches) get('.mail-sources').open=false;
    const accountSelect=get('[data-accounts]');
    const folders=get('[data-folders]');
    const list=get('[data-list]');
    const reader=get('[data-reader]');
    const listStatus=get('[data-list-status]');
    let profiles={},accounts=[],snippets=[],folder='INBOX',folderLabel='Caixa de entrada',page=0,revision=0;
    let message=null;
    let csv='';
    const compose=get('[data-compose-dialog]');
    const connect=get('[data-connect-dialog]');
    const snippet=get('[data-snippet-dialog]');
    const queue=get('[data-queue-dialog]');
    const remind=get('[data-remind-dialog]');
    const composeForm=compose.querySelector('form');
    const snippetForm=snippet.querySelector('form');
    const form=connect.querySelector('form');
    const editor=compose.querySelector('[data-editor]');
    const snippetEditor=snippet.querySelector('[data-editor]');
    richEditor(editor);
    richEditor(snippetEditor);
    for(const dialog of panel.querySelectorAll('dialog')){
      dialog.querySelector('[data-close]').onclick=()=>dialog.close();
      dialog.addEventListener('cancel',event=>{if(dialog.dataset.busy)event.preventDefault();});
    }
    const say=(dialog,text)=>{ dialog.querySelector('[data-feedback]').textContent=text; };
    async function submit(dialog,callback) {
      if(dialog.dataset.busy) return;
      dialog.dataset.busy='true';
      const controls=[...dialog.querySelectorAll('button')].filter(item=>!item.disabled);
      controls.forEach(item=>{item.disabled=true;});
      try { say(dialog,''); await callback(); }
      catch(error){ say(dialog,error.message); }
      finally { delete dialog.dataset.busy;controls.forEach(item=>{item.disabled=false;}); }
    }
    const accountOptions=()=>accounts.map(account=>new Option(account.address,account.id));

    function renderMessage(entry, uid, row) {
      message={...entry,uid,account:accountSelect.value,folder};
      const header=document.createElement('header');
      const title=document.createElement('h2');
      title.textContent=entry.subject;
      const byline=document.createElement('p');
      byline.textContent=[entry.from,when(entry.timestamp)].filter(Boolean).join(' · ');
      const tools=document.createElement('div');
      tools.className='mail-reader-tools';
      tools.append(button('Responder',()=>{
        const address=(entry.from.match(/<([^<>]+)>/) || [null,entry.from])[1];
        openCompose({to:address,subject:/^Re:/i.test(entry.subject)?entry.subject:'Re: '+entry.subject});
      }),button('Marcar como não lido',async()=>{
        try {
          await post('seen',{account:message.account,folder:message.folder,uid,seen:false});
          row?.classList.add('mail-unread');
          toast('Mensagem marcada como não lida.');
        } catch(error){toast(error.message,true);}
      }),button('Criar lembrete',()=>{
        remind.querySelector('form').reset();
        say(remind,'');
        remind.showModal();
      }));
      const expand = button(panel.classList.contains('mail-expanded') ? 'Restaurar painel' : 'Ampliar leitura', () => {
        const expanded = panel.classList.toggle('mail-expanded');
        expand.textContent = expanded ? 'Restaurar painel' : 'Ampliar leitura';
      });
      expand.dataset.expandReading = '';
      tools.append(expand);
      header.append(title,byline,tools);
      const content=document.createElement(entry.html ? 'iframe' : 'pre');
      content.className='mail-body';
      if(entry.html){
        content.title='Conteúdo do e-mail';
        content.setAttribute('sandbox','allow-popups allow-popups-to-escape-sandbox');
        const preview = external => {
          const imagePolicy = external ? 'data: https:' : 'data:';
          content.srcdoc=`<!doctype html><html lang="pt-BR"><meta charset="utf-8">
            <meta name="referrer" content="no-referrer">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src ${imagePolicy}">
            <style>html{max-width:100%}body{font:15px/1.55 Arial,sans-serif;padding:12px;color:#27354b;overflow-wrap:break-word}img{max-width:100%!important;height:auto!important}table{max-width:100%;mso-table-lspace:0;mso-table-rspace:0}pre{white-space:pre-wrap}</style>${entry.html}`;
        };
        preview(false);
        if (entry.externalImages) {
          const toggle = button('Mostrar imagens externas', () => {
            preview(true);
            toggle.remove();
          });
          tools.append(toggle);
        }
      } else content.textContent=entry.text || 'Mensagem sem conteúdo textual.';
      reader.replaceChildren(header,content);
      if(entry.attachments.length){
        const attachments=document.createElement('ul');
        attachments.className='mail-attachments';
        entry.attachments.forEach((attachment,index)=>{
          const li=document.createElement('li');
          const link=document.createElement('a');
          link.className='btn';
          link.href=`${API}?${new URLSearchParams({action:'mail',operation:'attachment',account:message.account,folder:message.folder,uid,index})}`;
          link.textContent=`${attachment.name} · ${fmtSize(attachment.bytes)}`;
          li.append(link); attachments.append(li);
        });
        reader.append(attachments);
      }
      panel.classList.add('mail-reading');
    }

    async function openMessage(uid,row) {
      const request=++revision;
      try {
        const account=accountSelect.value;
        const {message:entry}=await getMail('read',{account,folder,uid});
        if(request!==revision) return;
        renderMessage(entry,uid,row);
        if(row?.classList.contains('mail-unread')) {
          post('seen',{account,folder,uid,seen:true}).then(()=>row.classList.remove('mail-unread')).catch(()=>{});
        }
      } catch(error){
        if(request===revision) {
          panel.classList.remove('mail-expanded');
          toast(error.message,true);
        }
      }
    }

    async function loadMessages() {
      const request=++revision;
      panel.classList.remove('mail-reading','mail-expanded');
      reader.replaceChildren();
      message=null;
      list.replaceChildren();
      get('[data-folder-title]').textContent=folderLabel;
      get('[data-prev]').disabled=page===0;
      get('[data-next]').disabled=true;
      const account=accountSelect.value;
      if(!account){listStatus.textContent='Conecte uma conta para ler suas mensagens.';return;}
      listStatus.textContent='Carregando mensagens…';
      try {
        const result=await getMail('messages',{account,folder,page});
        if(request!==revision) return;
        for(const entry of result.messages){
          const row=button('',event=>{
            if(event.detail<=1) {
              panel.classList.remove('mail-expanded');
              openMessage(entry.uid,row);
            }
          },'mail-message');
          row.ondblclick=()=>{
            panel.classList.add('mail-expanded');
            const expand=get('[data-expand-reading]');
            if (expand) expand.textContent='Restaurar painel';
          };
          row.classList.toggle('mail-unread',entry.unread);
          const subject=document.createElement('strong');
          subject.textContent=entry.subject;
          const from=document.createElement('span');
          from.textContent=entry.from;
          const date=document.createElement('small');
          date.textContent=when(entry.timestamp);
          row.append(subject,from,date);
          list.append(row);
        }
        get('[data-next]').disabled=!result.more;
        listStatus.textContent=result.messages.length?'':'Esta pasta está vazia.';
      } catch(error){if(request===revision)listStatus.textContent=error.message;}
    }

    async function loadFolders() {
      folder='INBOX';folderLabel='Caixa de entrada';page=0;
      const account=accountSelect.value;
      folders.replaceChildren();
      loadMessages();
      if(!account)return;
      try {
        const {folders:items}=await getMail('folders',{account});
        if(account!==accountSelect.value)return;
        for(const [id,label] of Object.entries(items)){
          const control=button(label,()=>{
            folder=id;folderLabel=label;page=0;
            for(const sibling of folders.children) sibling.removeAttribute('aria-current');
            control.setAttribute('aria-current','page');
            loadMessages();
          });
          if(id===folder)control.setAttribute('aria-current','page');
          folders.append(control);
        }
      } catch(error){if(account===accountSelect.value)toast(error.message,true);}
    }

    async function initialize() {
      try {
        const previous=accountSelect.value;
        ({profiles,accounts}=await getMail('status'));
        setAccounts(accounts);
        accountSelect.replaceChildren(...accountOptions());
        if(accounts.some(account=>account.id===previous)) accountSelect.value=previous;
        get('[data-compose]').disabled=!accounts.length;
        get('[data-disconnect]').disabled=!accounts.length;
        await loadFolders();
      } catch(error){listStatus.textContent=error.message;}
    }

    const discoveryStatus=get('[data-discovery-status]');
    const discoveryButton=get('[data-discover]');
    const generic=get('[data-generic]');
    let lookup=0;
    let searchedEmail='';
    async function discoverServers() {
      const email=form.elements.email.value.trim();
      if (!email || !form.elements.email.checkValidity()) {
        discoveryStatus.textContent='Informe o endereço de e-mail para detectar os servidores.';
        form.elements.email.focus();
        return;
      }
      const request=++lookup;
      searchedEmail=email;
      discoveryButton.disabled=true;
      discoveryStatus.textContent='Verificando os servidores e a segurança TLS…';
      const fields=form.elements;
      const before=Object.fromEntries(['imap','smtp'].flatMap(protocol=>['Host','Port','Security']
        .map(key=>[protocol+key,fields[protocol+key].value])));
      try {
        const {servers}=await post('discover',{email});
        if (request!==lookup || !connect.open || fields.profile.value!=='generic' || fields.email.value.trim()!==email) return;
        for (const [protocol,server] of Object.entries(servers)) {
          for (const [label,key] of [['Host','host'],['Port','port'],['Security','security']]) {
            const name=protocol+label;
            if (fields[name].value===before[name]) fields[name].value=server[key];
          }
        }
        const count=Object.keys(servers).length;
        discoveryStatus.textContent=count===2?'IMAP e SMTP encontrados. Confira os dados e informe a senha.'
          : count===1?'Um servidor foi encontrado. Preencha o outro manualmente.'
          :'Preencha os dados IMAP e SMTP fornecidos pelo seu serviço.';
      } catch(error) {
        if(request===lookup) discoveryStatus.textContent=error.message;
      } finally {
        if(request===lookup) discoveryButton.disabled=false;
      }
    }
    discoveryButton.onclick=discoverServers;

    function configuredAuth() {
      const preset=profiles[form.elements.profile.value];
      const useGeneric=form.elements.profile.value==='generic';
      generic.hidden=!useGeneric;
      for (const field of generic.querySelectorAll('input,select')) {
        field.disabled=!useGeneric;
        if (field.name!=='serverUser') field.required=useGeneric;
      }
      if(!preset)return;
      const options=[];
      if(preset.oauth && ['both','oauth'].includes(preset.auth)) options.push(new Option('Autorizar no provedor','oauth'));
      if(preset.auth!=='oauth') options.push(new Option(form.elements.profile.value==='google'?'Senha de aplicativo Google':'Senha do serviço','password'));
      form.elements.auth.replaceChildren(...options);
      updatePassword();
      get('[data-service-info]').textContent=useGeneric?'':options.length ? 'Os servidores IMAP e SMTP são preenchidos pelo perfil.' :
        'Configure primeiro o OAuth deste serviço no PHPFileMan.';
      if (useGeneric && form.elements.email.value && form.elements.email.checkValidity()
        && searchedEmail!==form.elements.email.value.trim()) discoverServers();
    }

    function updatePassword(){
      const password=form.elements.auth.value==='password';
      get('[data-password]').hidden=!password;
      form.elements.password.required=password;
      form.elements.password.disabled=!password;
      form.querySelector('[type=submit]').disabled=!form.elements.auth.value;
    }

    get('[data-connect]').onclick=()=>{
      form.reset();
      lookup++;
      searchedEmail='';
      discoveryButton.disabled=false;
      discoveryStatus.textContent='';
      generic.hidden=true;
      for (const field of generic.querySelectorAll('input,select')) field.disabled=true;
      form.elements.profile.replaceChildren(new Option('Selecione o serviço',''),...Object.entries(profiles).map(([id,p])=>new Option(p.name,id)));
      form.elements.auth.replaceChildren();
      updatePassword();
      say(connect,'');
      get('[data-service-info]').textContent='';
      connect.showModal();
    };
    form.elements.email.oninput=()=>{
      const domain=form.elements.email.value.split('@')[1]?.toLowerCase() || '';
      const preset=/^(gmail|googlemail)\.com$/.test(domain)?'google':
        /^(outlook|hotmail|live|msn)\.com(?:\.br)?$/.test(domain)?'microsoft':
        domain==='bol.com.br'?'bol':'';
      if(preset && !form.elements.profile.value){form.elements.profile.value=preset;configuredAuth();}
    };
    form.elements.email.onchange=()=>{
      if (form.elements.profile.value==='generic' && form.elements.email.checkValidity()
        && searchedEmail!==form.elements.email.value.trim()) discoverServers();
    };
    form.elements.profile.onchange=configuredAuth;
    form.elements.auth.onchange=updatePassword;
    form.onsubmit=event=>{
      event.preventDefault();
      submit(connect,async()=>{
        const fields=form.elements;
        const data={profile:fields.profile.value,email:fields.email.value,auth:fields.auth.value,password:fields.password.value};
        if (data.profile==='generic') {
          data.connection=Object.fromEntries(['imap','smtp'].map(protocol=>[protocol,{
            host:fields[protocol+'Host'].value,port:fields[protocol+'Port'].valueAsNumber,security:fields[protocol+'Security'].value,
          }]));
          data.serverUser=fields.serverUser.value;
        }
        const result=await post('connect',data);
        if(result.url){location.assign(result.url);return;}
        connect.close();
        await initialize();
      });
    };
    get('[data-disconnect]').onclick=async()=>{
      if(!confirm('Desconectar esta conta e cancelar os envios pendentes dela?'))return;
      try{ await post('disconnect',{account:accountSelect.value});await initialize(); }
      catch(error){toast(error.message,true);}
    };
    accountSelect.onchange=loadFolders;
    get('[data-refresh]').onclick=loadMessages;
    get('[data-prev]').onclick=()=>{if(page>0){page--;loadMessages();}};
    get('[data-next]').onclick=()=>{page++;loadMessages();};
    get('[data-back]').onclick=()=>panel.classList.remove('mail-reading','mail-expanded');

    async function readSnippets(){({snippets}=await getMail('snippets'));}
    function signatures(){
      const account=composeForm.elements.account.value;
      composeForm.elements.signature.replaceChildren(new Option('Sem assinatura',''),
        ...snippets.filter(item=>item.kind==='signature'&&item.account_id===account).map(item=>new Option(item.label,item.id)));
    }
    function csvMode(){
      const hasCsv=!!csv;
      get('[data-recipient]').hidden=hasCsv;
      composeForm.elements.to.required=!hasCsv;
      composeForm.elements.rate.disabled=!hasCsv;
      get('[data-remove-csv]').hidden=!hasCsv;
    }
    async function openCompose(reply={}){
      if(!accounts.length)return;
      try{await readSnippets();}catch(error){toast(error.message,true);return;}
      composeForm.reset();
      csv='';
      csvMode();
      compose.querySelector('.mail-merge').open=false;
      editor.replaceChildren();
      composeForm.elements.account.replaceChildren(...accountOptions());
      composeForm.elements.account.value=accountSelect.value;
      composeForm.elements.template.replaceChildren(new Option('Sem modelo',''),
        ...snippets.filter(item=>item.kind==='template').map(item=>new Option(item.label,item.id)));
      composeForm.elements.to.value=reply.to || '';
      composeForm.elements.subject.value=reply.subject || '';
      signatures();
      say(compose,'');
      compose.showModal();
      (reply.to?editor:composeForm.elements.to).focus();
    }
    get('[data-compose]').onclick=()=>openCompose();
    composeForm.elements.account.onchange=signatures;
    composeForm.elements.template.onchange=()=>{
      const model=snippets.find(item=>item.id===composeForm.elements.template.value);
      if(!model)return;
      composeForm.elements.subject.value=model.subject;
      editor.innerHTML=model.html;
    };
    composeForm.elements.csv.onchange=async()=>{
      const file=composeForm.elements.csv.files[0];
      if(file?.size>250000){say(compose,'O CSV ultrapassa 250 KB.');composeForm.elements.csv.value='';csv='';csvMode();return;}
      if(file){
        const buffer=await file.arrayBuffer();
        try { csv=new TextDecoder('utf-8',{fatal:true}).decode(buffer); }
        catch { csv=new TextDecoder('windows-1252').decode(buffer); }
      } else csv='';
      say(compose,'');
      csvMode();
    };
    get('[data-remove-csv]').onclick=()=>{composeForm.elements.csv.value='';csv='';csvMode();};
    composeForm.onsubmit=event=>{
      event.preventDefault();
      submit(compose,async()=>{
        const fields=composeForm.elements;
        const signature=snippets.find(item=>item.id===fields.signature.value);
        const {queued}=await post('enqueue',{account:fields.account.value,to:fields.to.value,subject:fields.subject.value,
          html:editor.innerHTML+(signature?'<br>'+signature.html:''),csv,rate:fields.rate.valueAsNumber,sendAt:timestamp(fields.schedule.value)});
        compose.close();
        toast(queued===1?'Mensagem colocada na fila.':`${queued} mensagens colocadas na fila.`);
        monitor?.check();
      });
    };

    function chooseSnippet(){
      const fields=snippetForm.elements;
      const item=snippets.find(entry=>entry.id===fields.saved.value);
      if(item){
        fields.kind.value=item.kind;
        fields.account.value=item.account_id;
        fields.label.value=item.label;
        fields.subject.value=item.subject;
      } else {
        fields.account.value=accountSelect.value;
        fields.label.value='';
        fields.subject.value='';
      }
      snippetEditor.innerHTML=item?.html || '';
      updateSnippetKind();
      get('[data-delete-snippet]').hidden=!item;
    }
    function updateSnippetKind(){
      const signature=snippetForm.elements.kind.value==='signature';
      get('[data-snippet-account]').hidden=!signature;
      get('[data-snippet-subject]').hidden=signature;
      snippetForm.elements.account.required=signature;
    }
    function renderSnippetList(id=''){
      const fields=snippetForm.elements;
      fields.saved.replaceChildren(new Option('Novo conteúdo',''),...snippets.map(item=>new Option(
        `${item.kind==='signature'?'Assinatura':'Modelo'} · ${item.label}`,item.id)));
      fields.account.replaceChildren(...accountOptions());
      fields.saved.value=id;
      chooseSnippet();
    }
    get('[data-snippets]').onclick=async()=>{
      try{
        await readSnippets();
        snippetForm.reset();
        renderSnippetList();
        say(snippet,'');
        snippet.showModal();
      }catch(error){toast(error.message,true);}
    };
    snippetForm.elements.saved.onchange=chooseSnippet;
    snippetForm.elements.kind.onchange=updateSnippetKind;
    snippetForm.onsubmit=event=>{
      event.preventDefault();
      submit(snippet,async()=>{
        const fields=snippetForm.elements;
        await post('saveSnippet',{id:fields.saved.value,kind:fields.kind.value,account:fields.account.value,
          label:fields.label.value,subject:fields.subject.value,html:snippetEditor.innerHTML});
        await readSnippets();renderSnippetList();say(snippet,'Conteúdo salvo.');
      });
    };
    get('[data-delete-snippet]').onclick=()=>{
      if(!confirm('Excluir o conteúdo selecionado?'))return;
      submit(snippet,async()=>{
        await post('deleteSnippet',{id:snippetForm.elements.saved.value});
        await readSnippets();renderSnippetList();say(snippet,'Conteúdo excluído.');
      });
    };

    async function loadQueue(){
      const jobs=get('[data-jobs]');
      const labels={pending:'Pendente',sending:'Em processamento',sent:'Enviado',failed:'Envio não confirmado',canceled:'Cancelado'};
      await submit(queue,async()=>{
        const result=await getMail('queue');
        jobs.replaceChildren(...result.jobs.map(job=>{
          const row=document.createElement('li');
          const label=document.createElement('strong');
          label.textContent=job.subject;
          const state=document.createElement('small');
          state.textContent=[labels[job.state] || job.state,when(job.send_after),job.error].filter(Boolean).join(' · ');
          row.append(label,state);
          if(job.state==='pending')row.append(button('Cancelar envio',async()=>{
            try{await post('cancel',{id:job.id});await loadQueue();}catch(error){say(queue,error.message);}
          }));
          return row;
        }));
        if(!result.jobs.length)say(queue,'Nenhuma mensagem na fila.');
      });
    }
    get('[data-queue]').onclick=()=>{queue.showModal();loadQueue();};
    get('[data-refresh-queue]').onclick=loadQueue;
    remind.querySelector('form').onsubmit=event=>{
      event.preventDefault();
      submit(remind,async()=>{
        await post('remind',{account:message.account,folder:message.folder,uid:message.uid,
          label:message.subject.slice(0,75),at:timestamp(remind.querySelector('[name=at]').value)});
        remind.close();
        toast('Lembrete salvo.');
      });
    };
    initialize();
  }

  return {open,start,stop};
})();

document.querySelector('[data-open-mail]').addEventListener('click',()=>{
  document.querySelector('#appsMenu').open=false;
  try{MailAppUI.open();}catch(error){toast(error.message,true);}
});
