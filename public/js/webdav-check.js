'use strict';

const form = document.getElementById('webdavCheck');
const inputUser = document.getElementById('davCheckUser');
const inputToken = document.getElementById('davCheckToken');
const submit = document.getElementById('davCheckSubmit');
const result = document.getElementById('davCheckResult');

const descriptions = {
  missing: 'O PHP não recebeu a autenticação Basic. Confira o encaminhamento de Authorization no Apache.',
  invalid: 'O PHP recebeu as credenciais, mas rejeitou o usuário ou a senha de aplicativo. Confira o usuário e gere outra senha em Segurança → Acesso WebDAV.',
  accepted: 'Autenticação WebDAV confirmada. Use este mesmo domínio, usuário e senha de aplicativo no AirLiveDrive.',
};

form.addEventListener('submit', async event => {
  event.preventDefault();
  const username = inputUser.value.trim();
  const token = inputToken.value.trim();
  if (!/^[a-f0-9]{64}$/.test(token) || username.includes(':')) {
    result.textContent = 'Informe seu usuário e copie a senha de aplicativo completa, com 64 caracteres.';
    return;
  }

  const encoded = new TextEncoder().encode(username + ':' + token);
  const authorization = 'Basic ' + btoa(String.fromCharCode(...encoded));
  inputToken.value = '';
  submit.disabled = true;
  result.textContent = 'Testando…';
  try {
    const response = await fetch('webdav.php/?diagnostico=1', {
      method: 'POST',
      credentials: 'omit',
      redirect: 'error',
      headers: { Authorization: authorization, 'X-PHPFileMan-Diagnostic': '1' },
    });
    if (!response.ok) {
      result.textContent = `O servidor respondeu com HTTP ${response.status}. Confira se o PHPDesktopAiR está atualizado e se o WebDAV está acessível neste endereço.`;
      return;
    }
    const data = await response.json();
    result.textContent = descriptions[data.result] ?? 'O servidor retornou uma resposta inesperada.';
  } catch {
    result.textContent = 'Não foi possível concluir o teste neste endereço.';
  } finally {
    submit.disabled = false;
  }
});
