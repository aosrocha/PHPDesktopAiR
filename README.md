# PHPDesktopAiR

A marca PHPDesktopAiR é exibida no desktop e nos aplicativos. Instalações existentes podem manter a pasta e as URLs de configuração originais.

## Instalação ou mudança de servidor

Aponte a raiz pública do site para a pasta **public/** do PHPDesktopAiR e configure HTTPS no Apache, Nginx ou painel da hospedagem. O instalador roda via PHP CLI, prepara os arquivos locais e mostra as URLs de retorno. DNS, certificado TLS e configuração do virtual host ficam no servidor ou no painel de hospedagem.

### Instalação nova

Para SQLite, execute na raiz do projeto:

```sh
php scripts/install.php --url=https://www.meusarquivos.tk --driver=sqlite --admin=gestor --apache
```

Para MySQL, crie primeiro um banco e um usuário com acesso a ele. Informe os dados do banco e o instalador aplicará o esquema existente:

```sh
php scripts/install.php --url=https://www.meusarquivos.tk --driver=mysql --mysql-host=127.0.0.1 --mysql-db=phpfileman --mysql-user=phpfileman --admin=gestor --apache
```

No Windows, os parâmetros equivalentes do PowerShell solicitam as senhas de modo protegido. Se o PHP do LampRabit estiver fora do PATH, indique seu executável com a opção -Php.

```powershell
.\scripts\instalar.ps1 -Url https://www.meusarquivos.tk -Driver sqlite -Admin gestor -Apache
```

Em execução automatizada, defina PHPFILEMAN_SETUP_ADMIN_PASSWORD e, para MySQL, PHPFILEMAN_SETUP_MYSQL_PASSWORD no ambiente do processo. A conta inicial troca sua senha no primeiro login. Deixe a instalação indisponível ao público enquanto configura uma base vazia.

A opção --apache cria arquivos .htaccess ausentes. No Apache 2.4, o diretório public/ precisa permitir AllowOverride AuthConfig para aplicar CGIPassAuth. Se a hospedagem não permite overrides, coloque a diretiva no bloco Directory do virtual host e omita --apache. Em Linux, confirme que o usuário do PHP web consegue ler os arquivos de configuração e gravar nas pastas config/ e data/ conforme os recursos utilizados.

### Mudar domínio ou hospedagem

1. Faça a cópia com o sistema de origem parado para evitar gravações durante o backup. Preserve data/, as configurações locais, as chaves em config/ e os módulos instalados em public/vendor/. Com SQLite, leve o banco configurado. Com MySQL, exporte e importe o banco completo, inclusive as tabelas dos aplicativos.
2. Aponte o novo site para public/, ajuste permissões do PHP e revise caminhos absolutos, como locais montados, pastas compartilhadas, certificados CA e arquivos SQLite externos.
3. Para trocar apenas o endereço, execute o comando abaixo. Para mudar também a conexão ao banco, execute uma instalação normal sobre o banco já migrado. A opção --replace-database autoriza substituir a configuração, e as contas do banco de destino são preservadas.

```sh
php scripts/install.php --url=https://www.meusarquivos.tk --address-only --apache
```

4. Cadastre exatamente as URLs de retorno mostradas pelo instalador nos painéis do Google e do Microsoft Entra. O arquivo config/installation.local.php fornece o novo endereço aos módulos OAuth, preservando os demais dados de cada integração. Para testar o retorno da Microsoft em HTTP local, use localhost.
5. Atualize os clientes WebDAV, links públicos já distribuídos e o agendamento de e-mail no destino. Sessões do navegador exigem novo login no domínio novo.


## Instalar como aplicativo (PWA)

Abra o PHPDesktopAiR por HTTPS ou pelo endereço local `http://localhost`.
No Chrome ou Edge, use o ícone de instalação na barra de endereços ou a
opção de instalar aplicativo no menu. No iPhone ou iPad, abra no Safari
e use **Compartilhar → Adicionar à Tela de Início**.

O aplicativo solicita tela cheia ao abrir. Em navegadores que oferecem
apenas o modo independente, ele abre em uma janela própria. O acesso ao desktop, aos arquivos
e à mídia depende da conexão com o servidor. Se a conexão cair, a tela
de indisponibilidade oferece uma opção para tentar novamente.

## Teste local no Windows

Use PHP 8.0 ou mais recente. No PowerShell, execute `php --ini` para localizar
o arquivo `php.ini` carregado. Habilite as extensões `pdo_sqlite`, `fileinfo`
e `zip` e confirme a configuração com `php -m`.

Na pasta do projeto, execute:

```powershell
php -S 127.0.0.1:8000 -t public
```

Abra [http://127.0.0.1:8000](http://127.0.0.1:8000). O comando também funciona
no Linux e no FreeBSD. Em instalações com um SQLite vazio, a versão atual
cria o acesso inicial local `admin` / `admin123`.

## Domínio local

Se você usa um domínio como `phpfileman.test`, configure a raiz do site
(`DocumentRoot` no Apache) para a pasta `public/` e habilite o PHP no servidor.
A API fica disponível em `/api/index.php`. Para conferir a rota, abra
`/api/index.php?action=me` no domínio local. A resposta será um JSON com
`"ok": true`; antes do login, o campo `user` aparece como `null`.

## Caminhos por sistema operacional

Edite `config/locations.json`. Este exemplo aponta a pasta virtual
`/docs` para diretórios diferentes em cada sistema:

```json
{
    "locations": [
        {
            "id": "docs",
            "name": "Documentos",
            "type": "local",
            "access": "RW",
            "pathWindows": "C:/PHPFileMan/dados/documentos",
            "pathUnix": "/srv/phpfileman/documentos",
            "path": "../data/docs"
        }
    ]
}
```

O PHP escolhe `pathWindows` no Windows e `pathUnix` no Linux e no FreeBSD.
Quando o campo do sistema está ausente ou vazio, usa `path`. Caminhos
relativos são resolvidos a partir de `config/`. No Windows, é possível
usar barras normais ou barras invertidas duplicadas no JSON, por exemplo
`"C:\\PHPFileMan\\dados\\documentos"`. Crie a pasta correspondente antes
do teste e conceda ao usuário que executa o PHP acesso de leitura e, para
locais `RW`, de escrita.

## Migrar locais privados do JSON

Para transferir os locais privados de uma instalação existente ao SQLite,
execute na pasta do projeto:

```powershell
php scripts/migrate-private-locations.php
```

O comando preserva IDs, cotas, caminhos por sistema operacional e
destinatários antigos de `sharedWith`. O SQLite é atualizado antes da
substituição de `locations.json`. Se o mesmo ID existir nas duas fontes,
a definição do JSON prevalece, conforme a regra anterior. Os arquivos
das pastas continuam em seus caminhos originais.

Depois da migração, mantenha no JSON os locais disponíveis para todos.
Use **Locais** para cadastrar novos locais privados no banco e
**Compartilhar** para definir os destinatários pela interface.

## Pastas pessoais e contas de teste

Ao cadastrar uma conta, o sistema registra **Minha pasta** na raiz virtual
e cria `data/user/<id>/` com Documentos, Fotos, Músicas e Vídeos. A pasta
pessoal é privada. Contas existentes recebem a pasta ao abrir o sistema
com uma sessão autenticada. O PHP precisa de acesso de escrita a `data/`.

Para criar quatro contas comuns no seu banco de testes, execute:

```powershell
php scripts/create-test-users.php
```

O comando imprime uma senha aleatória para cada conta nova. Contas com os
mesmos nomes são preservadas em execuções posteriores.

## Banco de dados no LampRabit ou Wamp

1. Copie `config/database.example.php` para `config/database.local.php`
   e preencha as credenciais do banco. O arquivo local é ignorado pelo Git.
2. No PHP, habilite `pdo_sqlite` e, para usar MySQL ou MariaDB, `pdo_mysql`.
   Mantenha `public/` como raiz do site no servidor.
3. Para usar MySQL, crie o banco `phpfileman` no phpMyAdmin e importe
   `database/mysql.sql` na aba **Importar**. Se o esquema preliminar já
   estiver instalado, acrescente a coluna `options_json JSON NULL` em
   `locations`, caso ela ainda não exista.

| `driver` | Comportamento |
| --- | --- |
| `auto` | Usa o MySQL quando o banco configurado existe. Usa o SQLite se o MySQL retornar banco inexistente. |
| `sqlite` | Usa o caminho em `sqlite_file` sem tentar conectar ao MySQL. |
| `mysql` | Exige que o banco MySQL configurado exista. |

Em modo automático, falhas de senha, permissão ou conexão aparecem
como erro para evitar gravações no banco errado. Sem o arquivo local,
instalações com as variáveis `PHPFILEMAN_MYSQL_*` continuam compatíveis.
Instalações sem configuração continuam usando o SQLite. Ao alternar o
banco é preciso entrar novamente.

### Transferir dados do SQLite pelo navegador

1. Importe `database/mysql.sql` no phpMyAdmin para preparar um banco vazio.
   Mantenha o PHPDesktopAiR no modo `sqlite` até concluir a importação, para que
   a aplicação ainda não crie uma conta padrão no destino.
2. No próprio computador do servidor, abra
   `/import-sqlite-to-mysql.php` no mesmo endereço do PHPDesktopAiR.
   Informe as credenciais de um administrador do SQLite e clique em
   **Importar**. A página exibe o total copiado por tabela.
3. Altere `driver` para `auto` ou `mysql` em `config/database.local.php`
   e entre novamente.

O importador preserva contas e hashes de senha, locais, cotas, permissões,
ícones e links de mídia. Os arquivos físicos continuam no mesmo lugar.
Se o destino já contém dados, o importador pede outro banco vazio.
Também é possível usar `php scripts/import-sqlite-to-mysql.php` pelo
terminal, com um caminho SQLite alternativo como argumento opcional.

## Compartilhar pela interface

Em uma pasta da qual você é dono, clique em **Compartilhar**, marque as
contas desejadas e salve. Os destinatários verão a pasta na raiz virtual
como **(compartilhada)** e poderão abrir ou baixar seus arquivos. A seleção
é salva no SQLite. Para revogar um acesso, desmarque a conta e salve
novamente. Revogue todos os destinatários antes de renomear, mover ou
excluir uma pasta compartilhada pelo gerenciador.

## Ícones de pasta

Ao criar uma pasta, selecione um ícone no formulário **Nova pasta**.
Para uma subpasta existente em um local gravável, use **Alterar ícone**.
A opção **Automático pelo nome** restaura os símbolos padrão de Documentos,
Fotos, Músicas e Vídeos. Os ícones escolhidos ficam no SQLite e acompanham
as pastas movidas ou renomeadas pelo gerenciador.

## Cota de armazenamento do usuário

Como administrador, abra **Usuários** e clique na cota da conta desejada.
Informe o limite de **Minha pasta** em KiB ou deixe em branco para
armazenamento ilimitado. Por exemplo, 1024 KiB correspondem a 1 MiB.

O limite inclui as subpastas pessoais. Ele é conferido ao enviar, gravar ou
mover arquivos para a pasta. Reduzir a cota abaixo do espaço já usado
preserva os arquivos e bloqueia novas gravações que aumentem o uso.
Locais públicos e compartilhamentos recebidos ficam fora dessa cota.

## Visualização de arquivos

Clique no nome do arquivo ou em **Visualizar**. Imagens, PDFs, áudios e
vídeos em formatos compatíveis abrem em uma janela do gerenciador.
O áudio e o vídeo usam os controles do navegador. O suporte a codecs e
ao visualizador de PDF depende do navegador. A janela oferece o link
**Baixar arquivo**, e a edição de texto continua disponível.

## Reproduzir uma pasta

Abra uma pasta com áudios ou vídeos e clique em **Reproduzir pasta**.
A lista inclui os arquivos de mídia diretamente na pasta e os ordena
pelo nome, em ordem numérica quando houver números. Use **Anterior**,
**Próximo** ou a caixa **Faixa** para navegar. Ao terminar uma faixa,
a próxima começa automaticamente se o navegador permitir.

## Links públicos de mídia

Selecione imagens, áudios ou vídeos em um local que lhe pertence e
clique em **Publicar mídias**. Qualquer pessoa que receber o link poderá
abrir a seleção sem uma conta. A página permite passar pelas imagens
e reproduzir áudio e vídeo na ordem da lista. O código de incorporação
usa um iframe com essa mesma página.

Para abrir novamente o link ou revogá-lo, use **Links de mídia**.
Arquivos movidos, excluídos ou alterados podem ficar indisponíveis no link
original. Para acesso externo, use o endereço público do seu servidor na
hora de gerar o link.

## Patrocínios na página pública

Crie `public/anuncios/` e coloque ali as artes e os vídeos da campanha.
Copie `config/media-ads.json.example` para `config/media-ads.json` e
preencha apenas os blocos desejados:

| Bloco | Uso |
| --- | --- |
| `banner` | Imagem PNG, JPG ou WebP. O campo `link` é opcional e aceita HTTPS. |
| `beforeVideo` | Vídeo MP4 ou WebM, exibido antes do primeiro vídeo da sessão de visualização. |
| `duringVideo` | Vídeo MP4 ou WebM, exibido uma vez por faixa de vídeo ao atingir `atSeconds`. |

O anúncio pode ser pulado, e o player retoma o conteúdo do ponto em que
parou. A configuração vale para os links públicos, inclusive em iframe.
Sem `config/media-ads.json`, os links são exibidos sem anúncios.
A funcionalidade serve campanhas próprias com arquivos locais.

## Grupos de acesso e cadastro de usuários

Em **Grupos**, crie um grupo e escolha seus **Locais**. Em **Usuários → Editar
cadastro**, informe nome completo, e-mail, celular e WhatsApp e selecione
os grupos da conta. O perfil administrativo continua separado dos grupos.

Para cadastrar um local restrito desde o início, marque **Restringir a
grupos** em **Locais**, deixe o dono individual em branco e atribua o local
aos grupos desejados. Os membros recebem o acesso RO ou RW definido no
local. Se o último grupo for removido, o local continua restrito e fica
indisponível até receber outra atribuição. Locais do JSON e pastas pessoais
continuam com suas próprias permissões.

Em uma instalação MySQL ou MariaDB existente, importe novamente
`database/mysql.sql` pelo phpMyAdmin para acrescentar as tabelas de grupos
e cadastro. O script usa `CREATE TABLE IF NOT EXISTS`. No SQLite as novas
tabelas são criadas no primeiro acesso.

## Autenticação em dois fatores

Abra **Segurança**, confirme a senha atual e leia o QR Code com Google
Authenticator ou outro aplicativo TOTP. O QR Code é gerado no navegador.
Também é possível cadastrar a chave manual em um aplicativo compatível.
Digite o código de seis dígitos para ativar e guarde os códigos de
recuperação exibidos depois da confirmação. Cada código de recuperação
pode ser usado uma vez para entrar ou desativar o segundo fator.

O PHP precisa da extensão `openssl` e de permissão para gravar a chave
`config/totp.key`. Inclua essa chave no backup privado junto com o banco.
Ao migrar para outro servidor, mantenha a mesma chave para preservar os
autenticadores já cadastrados. O importador web pede o código do
autenticador quando o administrador de origem ativou o segundo fator.

## Remover locais e compartilhar com grupos

Em **Locais**, apenas administradores podem criar e editar montagens locais.
Um local pode ser liberado para todos, para usuários selecionados ou para
grupos. A permissão RO ou RW é definida no cadastro do local. **Remover
local** marca a montagem como removida no banco. Para voltar a exibi-la,
use **Editar e reativar**. Diretórios montados, inclusive os já removidos
da visualização, e as pastas pessoais são protegidos contra exclusão,
renomeação ou movimentação por outro caminho do gerenciador.

Em uma pasta própria, **Compartilhar** permite selecionar usuários e
grupos. Os membros do grupo recebem leitura e perdem o acesso ao sair
do grupo, salvo se também tiverem uma concessão individual ou de outro
grupo.

No MySQL ou MariaDB, execute novamente `database/mysql.sql` no phpMyAdmin
para criar a tabela de compartilhamentos de pastas para grupos.

## Contas excluídas e pastas recebidas

Em **Usuários**, um administrador pode **Marcar como excluído** ou
**Reativar** outra conta. A marcação bloqueia novos logins, invalida as
sessões existentes e suspende os compartilhamentos da conta. Seus
arquivos continuam na pasta pessoal até uma limpeza explícita.

Para uma conta marcada como excluída, **Apagar pasta pessoal** exige o
nome da conta e a senha atual do administrador. O comando só age sobre
`data/user/<id>/` e é bloqueado se houver outra montagem ou um link
simbólico no caminho. Se a conta for reativada depois da limpeza, sua
pasta será recriada vazia, com as subpastas padrão.

Pastas recebidas de outros usuários aparecem em azul na raiz virtual
e na barra lateral. No MySQL ou MariaDB, importe novamente
`database/mysql.sql` para acrescentar a tabela de situação das contas.

## Abrir Minha pasta por WebDAV

Em **Menu da conta → Senhas de aplicativo WebDAV**, informe um nome para o dispositivo e
confirme sua senha atual. Copie a senha de aplicativo exibida e conecte
um cliente WebDAV ao endereço mostrado, por exemplo
`https://phpfileman.test/webdav.php/`. Use seu nome de usuário do
PHPDesktopAiR e a senha de aplicativo. Cada senha pode ser revogada nessa
mesma tela.

O serviço permite listar e baixar arquivos de **Minha pasta**. O PHP
precisa da extensão DOM para ler pedidos XML de clientes WebDAV.
Use HTTPS com um certificado aceito pelo Windows para mapear o endereço
no Explorador. O HTTP é aceito apenas em conexões locais de loopback.
[Documentação do redirecionador WebDAV do Windows](https://learn.microsoft.com/pt-br/iis/publish/using-webdav/using-the-webdav-redirector)

Se a instalação usa MySQL ou MariaDB, importe novamente
`database/mysql.sql` para acrescentar a tabela `dav_tokens`.

### Diagnosticar HTTP 401 no AirLiveDrive

Abra **Menu da conta → Senhas de aplicativo WebDAV → Testar autenticação WebDAV**, ou
acesse `/webdav-check.html` no mesmo domínio. Use seu nome de usuário
do PHPDesktopAiR e uma senha gerada em **Acesso WebDAV**. O testador
distingue credenciais rejeitadas de um cabeçalho Basic que não chegou
ao PHP, sem abrir a janela de autenticação do navegador.

Se o PHPDesktopAiR informar que não recebeu autenticação Basic mesmo depois
de você digitá-la, acrescente o bloco abaixo à configuração do Apache do
LampRabit, ajustando o caminho da pasta `public` se necessário. Reinicie o
Apache após a alteração.

```apache
<Directory "C:/lampRabit/www/PHPFileMan/public">
    CGIPassAuth On
</Directory>
```

O Apache usa essa diretiva para encaminhar o cabeçalho de autenticação
a scripts CGI e FastCGI. [Documentação do Apache](https://httpd.apache.org/docs/2.4/mod/core.html#cgipassauth)

## Montar um WebDAV externo na raiz virtual

O administrador copia `config/webdav-servers.example.php` para
`config/webdav-servers.local.php` e cadastra os endereços autorizados.
Use a URL HTTPS da pasta WebDAV. Para teste no próprio servidor,
também é permitido HTTP em `127.0.0.1` ou `[::1]`.

Em **Menu da conta → Minhas conexões WebDAV**, cada usuário escolhe um desses servidores,
indica um nome para a montagem e informa as suas credenciais. O local
aparece na raiz virtual e permite navegar e baixar arquivos. A opção RW
permite gravar quando a conta remota tem essa permissão. Remover a
conexão retira o cadastro do PHPDesktopAiR.

Habilite `curl`, `openssl` e `dom` no PHP. Use um certificado que o
cURL reconheça para servidores HTTPS. Em MySQL ou MariaDB, importe
novamente `database/mysql.sql` para criar a tabela de conexões.
Guarde `config/webdav.key` junto ao backup privado para preservar
as conexões ao migrar a instalação.

Para o Koofr, use `https://app.koofr.net/dav/Koofr` como endereço,
o e-mail cadastrado no serviço e uma senha de aplicativo gerada no Koofr.
Se alterar a URL de um servidor autorizado, remova a montagem antiga e
cadastre-a novamente para associar as credenciais ao novo endereço.
[Configuração WebDAV do Koofr](https://koofr.eu/help/koofr_with_webdav/how-do-i-connect-a-service-to-koofr-through-webdav/)

### Certificados HTTPS para WebDAV externo

Se o PHP/cURL mostrar erro 60 ou 77, baixe o
[pacote de autoridades certificadoras do cURL](https://curl.se/ca/cacert.pem)
e salve-o como `config/webdav-ca.pem`. Abra novamente a montagem. Quando
o arquivo existir, o conector WebDAV o usará na validação HTTPS. Caso
contrário, usará os certificados já configurados no PHP/cURL.

Para um servidor interno com autoridade certificadora própria, use
um pacote PEM que contenha a autoridade aceita pela sua organização.
O nome na URL deve corresponder ao certificado do servidor.


## Menus da barra superior

- **Ações** reúne os comandos da pasta atual, da seleção e dos links de mídia.
- **Gerenciamento** aparece para administradores. O editor de anúncios grava
  `config/media-ads.json`. As mídias referenciadas devem estar em
  `public/anuncios/`. O editor de servidores WebDAV grava
  `config/webdav-servers.json` e começa com os dados de
  `config/webdav-servers.local.php`, quando presentes. Depois do primeiro
  salvamento, o JSON tem prioridade. O PHP precisa de acesso de escrita à
  pasta `config` para esses dois editores.
- **Menu da conta** permite editar os próprios dados, escolher uma imagem de
  avatar em PNG, JPEG ou WebP, administrar conexões externas, gerar senhas de
  aplicativo WebDAV e ajustar a autenticação em dois fatores. As iniciais
  aparecem quando nenhuma imagem está selecionada.

## Login com Google

1. No Google Cloud, configure a tela de consentimento e crie um cliente OAuth
   do tipo **Aplicativo da Web**. Se estiver em modo de teste, adicione a
   conta Google que usará no teste como usuária de teste.
2. No LampRabit, abra o PHPDesktopAiR pelo endereço que usará durante todo o
   vínculo, por exemplo `http://localhost/PHPFileMan/public/`. Cadastre
   `http://localhost/PHPFileMan/public/api/index.php?action=googleCallback`
   como URI de redirecionamento autorizada. Ajuste a porta ou o caminho se sua
   instalação for diferente. O endereço deve coincidir com o cadastrado no
   Google. O domínio local `phpfileman.test` não é aceito pelo Google como
   substituto de `localhost`.
3. Copie `config/google.example.php` para `config/google.local.php` e
   preencha o identificador, o segredo e a URI cadastrada. Habilite cURL no
   PHP. Em uma instalação MySQL com permissões restritas, execute a criação
   de `google_identities` a partir de `database/mysql.sql` com uma conta
   que possa criar tabelas.
4. Entre com seu usuário local, abra **Menu da conta → Conta Google** e
   confirme sua senha do PHPDesktopAiR para iniciar o vínculo. Depois, teste
   **Entrar com Google** na tela de login. Contas com autenticação em dois
   fatores continuam pedindo o código do autenticador. A foto fica em
   **Menu da conta → Meu avatar**.

O vínculo usa o identificador da conta Google, sem associação por e-mail.
O Google Drive exigirá uma autorização própria. Os tokens usados para
consultar a identidade não são armazenados.

Se a tela indicar cURL 60 ou 77, confira se `curl.cainfo` no PHP do
LampRabit aponta para um pacote CA válido. Para aplicar o pacote somente à
integração com Google, configure `ca_file` em `config/google.local.php`
com o caminho absoluto do PEM. O PHP precisa conseguir ler o arquivo.

[Documentação do Google sobre OpenID Connect](https://developers.google.com/identity/openid-connect/openid-connect)

## Pasta Google Drive

1. No projeto do cliente OAuth já configurado, habilite a **Google Drive API**
   e inclua o escopo `https://www.googleapis.com/auth/drive.readonly` na
   configuração de acesso a dados da tela de consentimento.
2. No PHPDesktopAiR, com a conta Google vinculada, abra **Menu da conta →
   Google Drive → Autorizar leitura**. Escolha a mesma conta Google.
3. Abra **Google** na raiz virtual. A pasta mostra o Meu Drive em modo de
   leitura. É possível navegar, baixar arquivos comuns de até 256 MiB e
   exportar Documentos, Planilhas e Apresentações Google para PDF, dentro
   dos limites da API do Google.

A autorização do Drive é salva por usuário e renovada quando preciso.
**Desconectar** remove a conexão salva no PHPDesktopAiR. A tela de login
continua solicitando apenas a identidade do Google.


### Gravação no WebDAV externo e no Google Drive

- **WebDAV externo**. Em **Gerenciamento → Servidores WebDAV permitidos**,
  acrescente `"access": "RW"` à entrada do servidor. Preserve o identificador
  e o endereço para que as conexões existentes herdem a configuração. Se o
  campo estiver ausente, a conexão permanece em RO. O PHPDesktopAiR envia
  criação de pasta, upload de arquivo novo, renomeação e exclusão ao
  servidor remoto. A remoção de uma pasta WebDAV pode excluir seu conteúdo.
- **Google Drive**. Inclua `https://www.googleapis.com/auth/drive` no acesso
  a dados do cliente OAuth. Em **Menu da conta → Google Drive**, escolha
  **Leitura e gravação (RW)** e autorize novamente. A pasta Google aceita
  criação de pastas, uploads de até 5 MiB, renomeação e envio à lixeira.
  A autorização RW continua limitada à sessão e a conta Google pode
  restringir ações de alguns itens.


### Copiar, mover e editar imagens

No menu de contexto de um item, ou em **Ações** após marcar itens,
use **Copiar** ou **Recortar** e abra uma pasta gravável para **Colar**.
Os comandos aceitam destinos locais, WebDAV, Google Drive e OneDrive com gravação
habilitada. A origem precisa ser legível e, para mover, também deve permitir
a remoção. Na transferência entre provedores, o arquivo é copiado primeiro
para uma pasta temporária dentro do destino. No recorte, o PHPDesktopAiR
confere a origem novamente antes de removê-la.

Transferências entre locais aceitam até 200 itens, 20 níveis de pastas e
256 MiB por operação. Um arquivo destinado ao Drive continua limitado a
5 MiB e um arquivo destinado ao OneDrive, a 32 MiB. A cópia dentro do
OneDrive usa os mesmos limites de transferência. Documentos nativos do Google podem ser copiados dentro do Drive;
para levá-los a outro local, use a exportação disponível no download.
A área de transferência do PHPDesktopAiR vale até recarregar a página.
No menu de contexto, **Copiar para…** e **Mover para…** abrem submenus
com os locais graváveis da raiz virtual. Escolha as subpastas e clique em
**Copiar aqui** ou **Mover aqui**. Arquivos com o mesmo nome bloqueiam a
operação, e os limites de armazenamento do destino continuam valendo.

Em um arquivo PNG, JPEG ou WebP de uma pasta local gravável, abra **Editar
imagem** pelo menu de contexto ou pela prévia. Ajuste o tamanho, gire a
imagem ou escolha um filtro. A gravação cria uma cópia PNG na própria
pasta, com até 4096 pixels por lado. O tamanho máximo do upload do PHP
também se aplica.


Clique com o botão direito na área livre, inclusive em uma pasta vazia,
para acessar os comandos da pasta atual. **Propriedades** mostra o caminho
virtual, o acesso e outros dados disponíveis. Na pasta atual, também mostra
a contagem de itens visíveis na listagem.

Os locais e as subpastas da árvore lateral também abrem o menu de contexto
com as ações da pasta clicada.

## Conta Microsoft e OneDrive

1. No **Microsoft Entra → Registros de aplicativo**, crie um aplicativo
   que aceite **contas pessoais da Microsoft** (Outlook.com ou Hotmail).
   Se for usar também contas corporativas ou escolares, escolha o tipo que
   aceita contas pessoais e organizacionais.
2. Em **Autenticação**, adicione a plataforma **Web** e cadastre a URI
   `http://localhost/PHPFileMan/public/api/microsoft-callback.php`.
   Ajuste a porta e o caminho à instalação e abra o PHPDesktopAiR por esse
   mesmo endereço de origem. Use a URI de retorno sem parâmetros.
3. Em **Permissões de API → Microsoft Graph → Permissões delegadas**,
   adicione `User.Read` para o login e `Files.Read` para o OneDrive. Em
   **Certificados e segredos**, crie um segredo do cliente e use o **valor**
   do segredo.
4. Copie `config/microsoft.example.php` para `config/microsoft.local.php`
   e preencha `client_id`, `client_secret` e `redirect_uri`. Deixe
   `authority` como `consumers` para contas pessoais ou use `common` se
   registrou o aplicativo para contas pessoais e organizacionais. Se o PHP
   do LampRabit precisar de um pacote CA, informe o caminho PEM em `ca_file`.
5. Entre com a conta local e faça o vínculo em **Menu da conta → Conta
   Microsoft**, confirmando a senha local. Depois, teste **Entrar com
   Microsoft**. O segundo fator do PHPDesktopAiR continua valendo quando ativo.
6. Em **Menu da conta → OneDrive → Autorizar leitura**, escolha a mesma
   conta Microsoft. A pasta **OneDrive** aparece na raiz virtual e permite
   navegar e baixar arquivos. A autorização é separada do login, salva
   por usuário e renovada quando necessário. Para habilitar gravação, adicione a permissão
   delegada `Files.ReadWrite` no Microsoft Graph e escolha **Leitura e
   gravação (RW)** ao autorizar novamente o OneDrive. Em RW, você pode
   criar pastas, enviar arquivos de até 32 MiB (respeitando o limite do PHP),
   renomear e mover itens para a lixeira.

Se a conta MySQL do PHP não tiver permissão de criar tabelas, crie
`microsoft_identities` a partir de `database/mysql.sql` antes do vínculo.

[Documentação de URIs de retorno no Microsoft Entra](https://learn.microsoft.com/entra/identity-platform/reply-url)


### Domínios de download do OneDrive

O arquivo `config/onedrive-download-hosts.json` lista os domínios aceitos
para baixar arquivos e copiá-los para outros locais. Para autorizar um
novo host retornado pelo Microsoft Graph, crie ou edite o arquivo local
`config/onedrive-download-hosts.local.json`. Ele acrescenta entradas à
lista padrão e fica fora do Git.

```json
{
    "exact": ["downloads.exemplo.com"],
    "suffixes": []
}
```

Use `exact` para autorizar somente o nome indicado. Use `suffixes` para
autorizar também todos os seus subdomínios. Informe apenas domínios que
você confirmou como pertencentes ao serviço, sem `https://`, caminhos,
portas ou curingas. O PHPDesktopAiR continua exigindo HTTPS e aplica a
mesma lista a cada redirecionamento das cópias.


### Conexões de nuvem entre sessões

Após atualizar, autorize novamente **Google Drive** e **OneDrive** uma vez
no menu da conta para conceder acesso renovável. Depois, as pastas voltam a
aparecer ao entrar no mesmo usuário do PHPDesktopAiR. A escolha RO ou RW é
mantida. As conexões WebDAV já eram armazenadas por usuário.

O PHP precisa ter OpenSSL habilitado e permissão de escrita em `config`
para criar `cloud-oauth.key` e os arquivos de bloqueio locais. As credenciais
são criptografadas na tabela `cloud_connections`. Preserve a chave junto
dos backups do banco e mantenha ambos fora da pasta pública. Se a conta
MySQL não puder criar tabelas, crie `cloud_connections` com o trecho
correspondente de `database/mysql.sql`.

**Desconectar** remove a credencial salva neste PHPDesktopAiR. Desvincular a
conta também remove a conexão de arquivos desse provedor. Se o provedor
expirar ou revogar o acesso, autorize novamente. No modo **Em teste** do
Google, a autorização de renovação para o Drive pode expirar em sete dias.


## Conexões FTP, FTPS e SFTP

1. Em **Gerenciamento → Servidores FTP/SFTP permitidos**, adicione um
   servidor seguindo `config/ftp-servers.json.example`. O formulário grava
   `config/ftp-servers.json`. Ajuste o endereço e a pasta que aparecerá
   como raiz da conexão. A URL FTP é relativa ao diretório inicial da
   conta. A URL SFTP usa um caminho absoluto no servidor.
2. Para FTPS explícito, use `ftp://` com `"tls": true`. Para FTPS implícito,
   use `ftps://`. Se necessário, configure a CA em `curl.cainfo` ou
   `config/ftp-ca.pem`. Se o cURL indicar erro 60, use o nome DNS presente
   no certificado do servidor e confira se o PHP confia na CA emissora.
   O arquivo `config/ftp-ca.pem` tem prioridade sobre `curl.cainfo` para
   conexões FTPS do PHPDesktopAiR. FTP sem TLS envia credenciais e arquivos
   sem criptografia de transporte.
3. Para SFTP, use `sftp://` e informe `hostKeySha256` no formato
   `SHA256:...`. Confirme essa impressão digital com o administrador
   do servidor. O LampRabit precisa de PHP 8.2 ou superior e libcurl
   7.80 ou superior com suporte SFTP e verificação SHA256.
4. Em **Menu da conta → Minhas conexões FTP/SFTP**, selecione o servidor,
   escolha um nome na raiz virtual e preencha usuário e senha. O PHP
   precisa de OpenSSL e de permissão de escrita em `config` para criar
   `ftp.key`. A chave fica fora do Git. Em MySQL, aplique a criação de
   `remote_ftp_mounts` em `database/mysql.sql` antes de cadastrar.

As conexões persistem por usuário com credenciais criptografadas. Esta
etapa permite navegar, baixar e copiar arquivos e pastas do FTP/SFTP
para os demais locais graváveis. Os downloads diretos aceitam até 256 MiB.
Para FTP, o conector prefere MLSD e aceita listagens convencionais Unix
e IIS quando o servidor não implementa MLSD. SFTP aceita listagens Unix
e autenticação por senha.


### Visualizar imagens e PDFs remotos

Abra **Visualizar** no menu de contexto ou clique no nome de uma imagem
PNG, JPEG, GIF, WebP, AVIF ou BMP, ou de um PDF no Google Drive, OneDrive,
WebDAV ou FTP/SFTP. O visualizador remoto aceita até 25 MiB por arquivo e
confere o tipo do conteúdo antes de exibi-lo. No Google Drive, documentos
nativos compatíveis também podem abrir como prévia em PDF. A opção
**Baixar** continua disponível.

### Editor de código

O PHPDesktopAiR usa o Monaco Editor 0.55.1. No Windows, dê dois cliques em `scripts/instalar-monaco.cmd` na pasta do PHPDesktopAiR. O instalador baixa a versão indicada, confere o SHA-256 e instala os arquivos em `public/vendor/monaco-0.55.1/`. Após a instalação, o navegador carrega o editor e seus workers do próprio PHPDesktopAiR.

Para instalar manualmente, baixe o [pacote oficial Monaco 0.55.1](https://registry.npmjs.org/monaco-editor/-/monaco-editor-0.55.1.tgz), extraia `package/min/vs/` para `public/vendor/monaco-0.55.1/vs/` e copie também `LICENSE` e `ThirdPartyNotices.txt`. O SHA-256 esperado está no instalador.

Clique no arquivo de código ou selecione **Abrir código** no menu de contexto. O Monaco oferece realce por extensão, números de linha, recolhimento de blocos, busca (Ctrl+F ou ⌘F), navegação por linha e validação de JSON. Em arquivos locais graváveis, use **Revisar alterações** para abrir a comparação e **Salvar**, Ctrl+S ou ⌘S para gravar. Se o arquivo mudou desde a abertura, reabra a versão atual antes de salvar.

Arquivos de código do Google Drive, OneDrive, WebDAV, FTP, FTPS e SFTP abrem em leitura. O editor aceita texto UTF-8 de até 2 MiB. O salvamento preserva BOM e finais de linha uniformes. Arquivos com finais de linha misturados abrem em leitura.

O editor de código e texto também participa da barra de tarefas e do limite compartilhado de oito janelas. Minimizar mantém o conteúdo, o cursor e a posição de rolagem. Ao fechar com alterações, **Salvar cópia** cria um arquivo ao lado do original com o sufixo `- cópia`, inclusive se a gravação do original foi recusada por conflito de versão.

### PHPDesktopAiR Paint

Extraia o pacote local até obter `public/vendor/minipaint/index.html`. O pacote contém o miniPaint v4.15.0 e seus recursos estáticos. A interface inicia com o dicionário português do miniPaint. Para compilá-lo a partir da distribuição do projeto original, execute `node scripts/empacotar-minipaint.mjs <pasta-do-minipaint> public/vendor/minipaint`.

Use **Editar imagem** em um PNG, JPEG ou WebP, ou **Aplicativos → Nova imagem (PHPDesktopAiR Paint)**. O editor participa da barra de tarefas e permite minimizar, restaurar e fechar com a confirmação de alterações pendentes. **Salvar** ou Ctrl+S grava no original local gravável após conferir sua versão. **Salvar como…** cria um arquivo em uma pasta gravável da árvore. É possível editar uma imagem disponível apenas para leitura e gravar o resultado em outro destino. A gravação no PHPDesktopAiR reúne as camadas em uma imagem raster e mantém o formato de origem (PNG para imagens novas). O miniPaint também oferece exportação nativa de projetos com camadas.

### Arquivos CSV e outros textos

Clique em um CSV ou TSV para ver a tabela. O separador é detectado na abertura e pode ser alterado. Para ver ou editar o conteúdo original, escolha **Abrir como texto** na tabela ou no menu de contexto. **Abrir no PHPDesktopAiR Office** mostra os dados na interface de planilha em leitura. O CSV/TSV original continua disponível para edição no modo texto. Essa opção também aparece para os formatos de texto e código reconhecidos. CSV e TSV em UTF-16 com BOM ou Windows-1252 são exibidos em leitura quando o PHP tem a extensão iconv.

### Editor integrado de documentos

Depois de ativar a integração, clique em um documento para abrir o ZIZIYI em tela cheia no PHPDesktopAiR. **Salvar** no editor ou **Ctrl+S** grava no arquivo local original com a permissão do usuário. A gravação preserva o formato e é recusada se o arquivo já tiver mudado no servidor.

A integração anterior cobre DOCX, XLSX, PPTX, ODT, ODS e ODP locais com escrita habilitada. Os formatos antigos DOC, XLS e PPT, os arquivos remotos e os documentos sem permissão de escrita abrem em leitura. A gravação aceita até 24 MiB e exige a extensão ZIP do PHP. Configure `upload_max_filesize` e `post_max_size` para comportar esse tamanho (por exemplo, 25M e 26M).

#### Pacote portátil

Extraia o pacote para que a página inicial fique em `public/vendor/office/phpfileman-office.html`. O PHPDesktopAiR detecta o pacote automaticamente. Os arquivos desse editor são servidos como conteúdo estático, inclusive o conversor WebAssembly, sem regras próprias de reescrita, sem cabeçalhos Brotli e sem instalação de Node.js no servidor. A interface do motor ainda carrega componentes do CDN do ZIZIYI.

Na barra do documento, use os controles para salvar, minimizar, entrar em tela cheia ou fechar. Clique no nome do documento na barra inferior para restaurá-lo. O botão direito em uma tarefa abre **Restaurar**, **Tela cheia** e **Fechar**. Ao fechar com alterações pendentes, é possível salvar o original, salvar uma cópia na pasta atual, descartar as alterações ou cancelar. A janela só fecha após o servidor confirmar a gravação. **Salvar cópia** requer a versão atual do pacote portátil.

Use **Aplicativos** para criar um documento DOCX, uma planilha XLSX ou uma apresentação PPTX. Em um arquivo novo, **Salvar** abre o seletor de pastas. **Salvar como…** também está disponível na barra de um documento já aberto para edição. Escolha uma pasta gravável e informe o nome. A extensão do formato é mantida e arquivos existentes são preservados.

Após salvar em uma pasta local, as próximas gravações usam o novo arquivo. Google Drive, OneDrive e WebDAV com escrita autorizada recebem um novo arquivo pelo fluxo de envio. Para novas alterações destinadas a esses serviços, escolha **Salvar como…** e indique o destino novamente.

A barra inferior também restaura prévias de imagem, PDF, áudio e vídeo. O limite de oito janelas é compartilhado. Minimizar preserva as alterações em edição e pausa áudio e vídeo.

Nesta etapa, o pacote portátil habilita edição direta para DOCX, ODT, XLSX, ODS, PPTX e ODP locais. A configuração do editor anterior serve como opção quando o pacote portátil não está instalado.

Para compilar o pacote, use uma cópia limpa da revisão do ZIZIYI indicada em `scripts/instalar-ziziyi.cmd`. Aplique `node scripts/ziziyi-integracao.mjs <pasta-ziziyi>` e depois `node scripts/empacotar-office.mjs <pasta-ziziyi>`. Na pasta do ZIZIYI, execute `pnpm install --frozen-lockfile` e `pnpm exec vite build --config vite.phpfileman.config.ts`. O resultado fica em `dist/phpfileman-office`.

#### Instalação anterior com rotas do Apache

1. Com Git e Node.js 22.12+ instalados, execute `scripts/instalar-ziziyi.cmd`. O instalador baixa uma revisão fixa do [ZIZIYI Office](https://github.com/baotlake/office-website), aplica `scripts/ziziyi-integracao.mjs` e compila a interface em `public/vendor/ziziyi/`. A compilação usa as dependências da revisão fixada. O editor pode carregar recursos de edição e fontes dos endereços definidos pelo ZIZIYI.
2. No VirtualHost que serve a pasta `public` do PHPDesktopAiR, habilite os módulos indicados e acrescente as regras de `config/ziziyi-apache.conf.example`. Reinicie o Apache. As regras servem a página `/editor` na mesma origem e aplicam os cabeçalhos dos componentes WebAssembly.
3. Copie `config/office.example.json` para `config/office.local.json`, mantendo `"editor_path": "/editor"`, e atualize o PHPDesktopAiR.

O código do ZIZIYI é publicado sob AGPL-3.0. A personalização da integração e a revisão utilizada estão nos scripts de instalação deste repositório.

## Calendário

Abra **Aplicativos → Calendário**. A agenda **Minha agenda** é privada e salva no banco já configurado do PHPDesktopAiR (SQLite ou MySQL). A tabela é criada no primeiro acesso.

No painel **Agendas**, use **Conectar conta Google Agenda** ou **Conectar conta Outlook** e escolha a conta no provedor. Repita o processo para cada conta adicional. As agendas aparecem sob o nome da conta, com filtros independentes. Agendas somente leitura ficam disponíveis para consulta. Os destinos de um novo evento incluem as agendas que aceitam gravação.

As autorizações do calendário são separadas do login, do Drive e do OneDrive. Os retornos OAuth continuam usando as URLs existentes em `config/google.local.php` e `config/microsoft.local.php`. As conexões anteriores são reconhecidas. Para listar calendários secundários de uma conexão Google antiga, reconecte a mesma conta pelo painel **Agendas**.

- Ative a **Google Calendar API** no mesmo projeto do login Google e inclua `https://www.googleapis.com/auth/calendar.events` e `https://www.googleapis.com/auth/calendar.calendarlist.readonly` no consentimento OAuth. Se o projeto estiver em modo de teste, inclua cada conta que será conectada na lista de usuários de teste.
- Nas permissões do aplicativo Microsoft Entra, acrescente a permissão **delegada** `Calendars.ReadWrite` do Microsoft Graph. Conceda o acesso conforme a política da sua conta.

Use **Copiar para outra agenda** para criar um evento independente no destino. Alterações futuras na origem e na cópia são independentes. Convites com participantes e eventos especiais podem ser consultados, e suas alterações são feitas na agenda de origem.

Para repetir um evento na **Minha agenda**, no Google Agenda ou no Outlook, escolha a frequência diária, semanal ou mensal ao criá-lo. A série pode terminar em uma data, após um total de ocorrências ou seguir sem data final. Na agenda local e nas séries criadas pelo PHPDesktopAiR no Google, a frequência mensal usa o último dia do mês quando o dia escolhido não existe. No Outlook, o provedor aplica a regra mensal. Eventos com horário seguem o fuso do navegador em que a série foi criada. Ao editar ou excluir uma ocorrência, escolha **Só este evento**, **Este e os próximos** ou **Toda a série**.

Em séries externas sem convidados, é possível alterar uma ocorrência ou a série. A edição de **Este e os próximos** divide as séries com regras compatíveis. Alterações individuais futuras podem ser perdidas nessa divisão. Regras complexas e mudanças de dia para toda a série devem ser tratadas no serviço de origem.

Use **Lembrete** no formulário para avisar no horário do evento ou com antecedência. Os avisos da **Minha agenda** aparecem dentro do PHPDesktopAiR enquanto a página estiver aberta. Nas agendas externas, a opção é salva no próprio Google Agenda ou Outlook.

Em **Buscar eventos**, escolha o período e informe um trecho do título, local ou descrição. A busca inclui agendas conectadas que estejam ocultas na grade e aceita períodos de até 49 dias.

## E-mail

Abra **Aplicativos → E-mail** e use **Conectar conta**. Os perfis preenchem os servidores IMAP e SMTP do Gmail, Outlook.com, Microsoft 365, Locaweb, UOL Host E-mail Profissional e BOL Completo. Para criar um perfil adicional, copie `config/mail.example.php` para `config/mail.local.php` e configure os servidores. A pasta `config/` precisa permitir ao PHP criar `mail.key.php`. Preserve essa chave nos backups protegidos.

- Gmail pode usar OAuth ou uma senha de aplicativo quando ela estiver disponível para a conta. Para OAuth, habilite o escopo `https://mail.google.com/` no projeto já configurado em `config/google.local.php`.
- Outlook.com e Microsoft 365 usam o aplicativo já configurado em `config/microsoft.local.php`. Autorize os escopos delegados de Exchange `IMAP.AccessAsUser.All` e `SMTP.Send`. A conta precisa ter IMAP ativo e permitir SMTP autenticado. As URLs de retorno do login Google e Microsoft continuam sendo usadas.
- Para um LampRabit com certificados próprios, use `ca_file` em `config/mail.local.php`. O cliente também aceita o CA configurado em `curl.cainfo`.

A composição permite formatação, assinaturas por conta e modelos. Para mala direta, escolha um CSV com coluna `email` e variáveis como `{{nome}}`. Use vírgula ou ponto e vírgula, com até 500 destinatários únicos por arquivo. A fila emite uma mensagem por destinatário e aplica o limite configurado por minuto.

Com a página aberta e autenticada, o PHPDesktopAiR consulta mensagens novas e processa a fila. Para enviar no horário mesmo com o navegador fechado, execute `php scripts/process-mail-queue.php` periodicamente no Agendador de Tarefas do Windows ou no cron. Use o PHP e a configuração de banco do mesmo ambiente. A opção `--loop` mantém um processo contínuo. Se o SMTP não confirmar um envio, a fila mostra a pendência para conferência e evita reenviar automaticamente.

Os lembretes de leitura aparecem dentro do PHPDesktopAiR enquanto a página está aberta. Imagens embutidas JPEG, PNG, GIF e WebP aparecem no corpo da mensagem. Imagens externas via HTTPS podem ser carregadas com **Mostrar imagens externas**. Anexos recebidos podem ser baixados. A composição em texto e HTML também aceita anexos.

O perfil **Servidor IMAP genérico** tenta localizar IMAP e SMTP pelo domínio do e-mail. Ele usa os registros SRV e os nomes comuns `imap`, `smtp` e `mail`, verificando a porta e a negociação TLS. Se algum servidor não for encontrado, preencha manualmente o nome DNS, a porta e o modo **SSL/TLS direto** ou **STARTTLS**. O usuário do servidor é opcional quando coincide com o endereço de e-mail. Para servidores privados, um administrador pode cadastrar um perfil em `config/mail.local.php`.

Dê dois cliques em uma mensagem na lista para ampliar a leitura ou use **Ampliar leitura** na própria mensagem. **Restaurar painel** volta à visualização anterior. O leitor preserva tabelas, estilos de texto e regras responsivas simples dos e-mails recebidos.

Use a barra do editor para ajustar fontes, cores e alinhamento, criar listas e inserir tabelas, links e imagens. As mesmas ferramentas estão disponíveis na composição, nos modelos e nas assinaturas. Diagramas e logotipos em JPEG, PNG, GIF ou WebP são enviados embutidos na mensagem, com até 1 MB por imagem e 2 MB no total.

## Calculadora científica e Karaokê

Na Calculadora, **Gráfico de função** usa `x` e aceita limites de X. Escreva
`2*x` para multiplicar. Equações de segundo grau também mostram a parábola, e
a ferramenta de estatística desenha um histograma quando os valores variam.
Use `gcd(12;18)`, `lcm(12;18)`, `ncr(5;2)` ou `npr(5;2)` no visor.
**Cálculo de datas** conta dias corridos ou soma e subtrai dias. **Programador**
aceita inteiros sem sinal de 8, 16, 32 ou 64 bits em bases 2, 8, 10 e 16
e oferece AND, OR, XOR, NOT e deslocamentos lógicos.

Em **Gerenciamento de pastas**, selecione a
pasta virtual local de músicas e, opcionalmente, outra para as imagens. Os
arquivos ficam diretamente nas pastas selecionadas. Na classificação do
local, permita o aplicativo Karaokê e as extensões `kar, mid, midi, mk1, st3, mp4` usadas.
Se o banco usar grupos, a conta que abre o aplicativo também precisa pertencer
a um grupo que permita o Karaokê e o local.
Os usuários precisam de permissão tanto para o aplicativo quanto para o local.

Abra **Karaokê** na área de trabalho, selecione a música e clique em
**Tocar**. Para KAR, MID e MIDI, o navegador sintetiza os instrumentos e
destaca a letra sincronizada. As imagens JPG, PNG, WebP, GIF e AVIF
alternam a cada 10 segundos. MP4 usa a imagem, a letra e o áudio
embutidos no vídeo. O botão **Tela cheia** do player amplia o palco
com controles translúcidos no rodapé. Eles recolhem para uma linha que
mostra o progresso da faixa após
o tempo configurado nas **Opções do Karaokê**. Mova o mouse ou use um
atalho para mostrar a barra novamente. Um tempo de 0 mantém a barra visível.

MK1 e ST3 podem ser tocados quando são MIDI padrão ou um ZIP sem
criptografia contendo uma faixa KAR, MID ou MIDI. A leitura de ZIP
usa a extensão PHP `zip`. Contêineres que não forneçam uma faixa MIDI
compatível são contabilizados na mensagem da biblioteca.

### Teclado e controle remoto MCE no Karaokê

Use os comandos com a janela do Karaokê ativa. O navegador precisa receber o
botão correspondente do MCE. O Windows pode tratar alguns botões de volume
diretamente, e o player embutido do YouTube pode usar seus próprios comandos
quando o foco estiver dentro dele.

| Função | Teclado | Controle MCE |
| --- | --- | --- |
| Mostrar e focar os controles a partir do palco | Enter ou Tab | OK |
| Navegar pela lista de músicas, fila e controles | Setas ou Tab / Shift+Tab | Setas |
| Acionar o controle em foco | Enter | OK |
| Adicionar uma música pelo código | Seis dígitos e Enter, Backspace apaga o último dígito | Seis dígitos e OK quando o controle envia números |
| Focar o campo de código | Alt+K | Setas até o campo |
| Abrir ou fechar a lista de músicas e a fila | M e F | Setas e OK em **Músicas** ou **Fila** |
| Reproduzir ou pausar | Espaço no palco ou Enter em **Tocar** | Reproduzir / Pausar |
| Parar ou pular a faixa | S ou N | Parar ou Próxima |
| Voltar ao início da faixa atual | Controle de posição | Anterior |
| Voltar ou avançar 5 segundos | ← / → no palco | Retroceder / Avançar |
| Alterar volume | ↑ / ↓ no palco | Volume + / − ou Mudo |
| Alterar dificuldade | , / . ou < / > | — |
| Alterar velocidade ou tom | + / − e [ / ] | Setas nos seletores |
| Alternar tela cheia | T | Setas e OK em **Tela cheia** |
| Fechar lista, sair da tela cheia ou minimizar | Esc | Voltar |

### Permissões e pastas do Karaokê

Em **Painel de Controle → Grupos**, edite as permissões do grupo. Em
**Usuários → Ações → Permissões**, configure exceções individuais para
aplicativos e locais administrados. **Bloquear** prevalece sobre
**Permitir**, mesmo quando as regras vêm de usuários e grupos diferentes.
Com as duas caixas vazias, o acesso é herdado. Sem regras efetivas, os
aplicativos continuam disponíveis, os locais gerais conservam seu acesso
padrão e os locais restritos exigem permissão. A configuração RO/RW segue
o modo definido no cadastro do local.

Para disponibilizar um local em **Opções do Karaokê**, marque **Permitir**
para o aplicativo e para o local no mesmo grupo. O administrador pode
navegar nas subpastas dos locais liberados. A biblioteca usa as duas
pastas configuradas e verifica, ao listar e reproduzir, se o usuário
pertence a um grupo que habilita o Karaokê e o local, aplicando bloqueios
individuais e herdados.

### Páginas do Karaokê no Painel de Controle

Em **Configuração de aplicativos → Opções do Karaokê**, as páginas
**Gerenciamento de pastas**, **Opções do player** e **Gerenciamento de
músicas** têm navegação de volta. A biblioteca administrativa permite
enviar arquivos, consultar links do YouTube e excluir faixas. A exclusão
pede primeiro que você prossiga e depois que digite o código da faixa.
Para mídia local, o arquivo é removido da pasta. Para uma faixa do
YouTube, é removido o vínculo da biblioteca. Os dados reutilizáveis do
catálogo são preservados.

No gerenciamento, a origem aparece com ícone e texto. **Baixar** oferece
o arquivo local ou abre o site configurado para uma faixa do YouTube.
**Substituir** conserva o código e o cadastro. Para trocar um arquivo
local, marque a confirmação no formulário. Um vínculo com o YouTube
pode ser convertido diretamente em arquivo local. A lista do player
mantém a origem e a ação de adicionar à fila.

Os botões **Exportar CSV** e **Exportar PDF** no gerenciamento baixam a
biblioteca inteira em ordem de artista, com código, artista e faixa. O
CSV usa UTF-8 e ponto e vírgula. Para manter os zeros à esquerda em uma
planilha, importe a coluna Número como texto. O PDF traz uma capa
PHP karaoke com microfone e páginas de catálogo numeradas.

### Importação e catálogo musical

Abra **Painel de Controle → Configuração de aplicativos → Opções do Karaokê → Gerenciamento de músicas → Importar arquivo**, selecione um arquivo compatível e
informe artista ou banda e nome da música. O cadastro capitaliza cada
palavra do artista e do título nas novas importações. Álbum, ano e gênero
são opcionais.
A pasta de músicas configurada precisa ter permissão RW para o importador,
e a aplicação precisa estar usando MySQL. O upload respeita as extensões da
classificação, a cota e os limites do PHP.

O arquivo recebe o nome `000001-Artista-Nome da música.extensão`. O ID é
auto-incremental, com seis algarismos de 000001 a 999999. Caracteres incompatíveis com nomes de arquivos são
substituídos sem alterar o cadastro. As tabelas `music_tracks` (metadados)
e `music_assets` (arquivos vinculados) são criadas na primeira importação,
e estão no esquema para instalações novas. O Karaokê exibe artista e título
do catálogo quando há um registro associado ao arquivo.

O formulário contém atalhos de pesquisa para o IMMuB e Discogs. Para
ativar a consulta integrada de lançamentos no Discogs, copie
`config/music.example.php` para `config/music.local.php` e preencha
`discogs_token` com o token pessoal da API. Se necessário, informe o
arquivo de certificados em `ca_file`. Os resultados incluem a fonte e
ficam disponíveis para conferência durante o cadastro. O catálogo guarda
os dados preenchidos no formulário.

### Vídeos do YouTube

Em **Gerenciamento de músicas → YouTube**, cole o link de um vídeo ou de uma playlist
pública, consulte o link e marque os vídeos desejados. Confirme o
artista e o título de cada música antes de adicionar à coletânea.
Álbum, ano e gênero são opcionais. A consulta oferece atalhos para o
Discogs e o IMMuB. Para consultar playlists e preencher a sugestão
de título de vídeos, configure `youtube_api_key` em `config/music.local.php`
com uma chave habilitada para a YouTube Data API v3. A consulta lista
até 150 itens por playlist. Um link de vídeo avulso também pode ser
cadastrado manualmente sem a chave.

O formulário oferece três opções. **Usar o player do YouTube** grava o
link e reproduz pelo player incorporado. **Enviar um MP4 do dispositivo**
salva um arquivo autorizado que você já possui. **Baixar para a biblioteca
com yt-dlp** salva um MP4 autorizado no servidor, um vídeo por vez.
As duas opções locais preservam os metadados e usam o ícone de pasta.

Para habilitar a terceira opção, instale o executável oficial do yt-dlp
no servidor, habilite `proc_open` no PHP e informe o caminho do executável
em `yt_dlp_path`, no arquivo `config/music.local.php`. No Windows, use
um caminho como `C:/ferramentas/yt-dlp.exe`. O download ocorre somente
depois de confirmar a autorização e respeita as permissões da pasta.
O servidor procura um MP4 com áudio e vídeo próximo de 480p, limitado a
720p, e usa apenas os formatos disponíveis na origem. O limite por vídeo
é de 128 MiB e 180 segundos de transferência. Playlists podem ser
consultadas em lote, e o download local é feito uma faixa por vez.

Em **Painel de Controle → Configuração de aplicativos → Opções do
Karaokê**, informe o **Site de download** com o marcador `{%video%}` onde
o endereço do vídeo deve entrar. A lista de músicas abre esse site em
nova aba. Use o botão de substituição para enviar um arquivo autorizado
e converter a faixa vinculada em local. O código, os metadados e a posição
na fila são preservados.

Para compartilhar uma configuração de yt-dlp entre plataformas, use
`yt_dlp_path_windows` (por exemplo, `C:/ferramentas/yt-dlp.exe`) e
`yt_dlp_path_unix` (por exemplo, `/usr/local/bin/yt-dlp`). O
`yt_dlp_path` continua sendo o padrão comum. O processo PHP precisa
executar esses arquivos. Se o YouTube exigir o runtime JavaScript,
instale o Deno e informe `deno_path`, com a opção das variantes
`deno_path_windows` e `deno_path_unix`.

Se o yt-dlp relatar que não encontrou um runtime JavaScript, atualize
o yt-dlp e instale Deno 2.3 ou mais recente. O PHPDesktopAiR procura o Deno
ao lado do yt-dlp quando o caminho não é informado. Também é possível
usar o Deno no PATH do serviço do PHP ou informar o caminho absoluto em
`deno_path_windows` / `deno_path_unix`. O caminho explícito prevalece.
No Windows com LampRabit, por exemplo, configure os campos abaixo em
`config/music.local.php`, mantendo os demais valores existentes.

```php
'yt_dlp_path_windows' => 'C:/ferramentas/yt-dlp.exe',
'deno_path_windows' => 'C:/ferramentas/deno.exe',
```

Confira as versões com `yt-dlp.exe --version` e `deno.exe --version` ou
com os nomes sem `.exe` no Linux. Se você instalou o yt-dlp via pip,
atualize o pacote completo com `python -m pip install -U "yt-dlp[default]"`
para incluir os componentes EJS. Um servidor Apache pode usar um PATH
diferente do terminal. Reinicie o serviço se alterar seu ambiente.

### Fila, pontuação e controle da reprodução

Digite os seis algarismos para verificar o artista e a música. Pressione **Enter** em qualquer ponto
da janela do Karaokê. A biblioteca mostra apenas arquivos no padrão
`000001-Artista-Nome da música.extensão`. Use **M** ou o botão **Músicas**
para abrir a lista ordenada pelo ID. Use **F** ou o botão **Fila** para
abrir a fila completa. Pressione a mesma tecla novamente para fechar a
janela correspondente. Os próximos quatro códigos aparecem em amarelo
no canto superior direito do palco, inclusive em tela cheia.

Em **Painel de Controle → Configuração de aplicativos → Opções do Karaokê**, configure
a espera da fila vazia, a dificuldade inicial e a pontuação aleatória.
A sessão pode ajustar a dificuldade com **,** ou **<** para diminuir e
**.** ou **>** para aumentar. A fila dura enquanto a janela do Karaokê
estiver aberta. O fim da espera mantém o palco pronto para a próxima faixa.

**T** alterna tela cheia, **Espaço** toca ou pausa, **S** para, **N** pula,
**+** e **−** ajustam a velocidade, **[** e **]** ajustam o tom, e as
setas ajustam posição e volume. A velocidade funciona em MIDI e MP4,
e o ajuste de tom funciona em MIDI.

A Calculadora mostra as etapas no painel **Passo a passo**. As ferramentas
de equações de 1º, 2º e 3º graus e biquadradas também exibem gráficos.
O solver cúbico aproxima as raízes reais. O botão **Fatorar** abre a
decomposição em números primos.

## Música

Em **Painel de Controle → Grupos**, permita o aplicativo **Música** e o
local da biblioteca no mesmo grupo. Se o local tiver uma classificação,
inclua Música entre os aplicativos aceitos e libere as extensões `mp3, ogg`.
Em **Painel de Controle → Configuração de aplicativos → Opções de Música**,
selecione um local ou uma subpasta, clique em **Adicionar à biblioteca**
e salve. Você pode adicionar até 20 pastas iniciais, configuradas
separadamente da biblioteca do Karaokê.

#### Teclado e controle remoto MCE no Música

Os controles funcionam com foco na janela de Música ou no miniplayer. O MCE
precisa entregar os comandos de mídia ao navegador. Se o Windows interceptar
um botão, use o controle equivalente na interface.

| Função | Teclado | Controle MCE |
| --- | --- | --- |
| Navegar pelas playlists, faixas e controles | Setas ou Tab / Shift+Tab | Setas |
| Abrir a playlist, tocar a faixa ou acionar o botão em foco | Enter | OK |
| Reproduzir ou pausar | K | Reproduzir / Pausar |
| Parar e voltar ao início | S | Parar |
| Faixa anterior ou próxima | [ / ] | Anterior / Próxima |
| Voltar ou avançar 10 segundos | J / L | Retroceder / Avançar |
| Alterar volume | + / − | Volume + / − ou Mudo |
| Alternar aleatório ou repetição | A / R | Setas e OK nos botões |
| Abrir a fila ou a letra | Q / C | Setas e OK em **Fila** ou **Letra** |
| Ampliar o visualizador ou alternar a tela cheia da janela | V / T | Setas e OK no controle correspondente |
| Fechar painel, sair do visualizador ou minimizar | Esc | Voltar |
| Restaurar Música quando o miniplayer tem foco | Esc | Voltar |

Abra **Música** na área de trabalho. Cada pasta inicial aparece como uma
playlist com suas faixas e as de toda a sua árvore. Cada subpasta é também uma
playlist que inclui suas próprias descendentes. Use **Atualizar biblioteca**
depois de adicionar ou mover arquivos no Gerenciador de Arquivos. O ícone
▶ ao lado do título inicia a playlist. Clique duas vezes no visualizador
para alternar entre VU digital, espectro em barras, VU analógico,
osciloscópio, espectro circular e vectorscópio, todos estéreo. Pelo teclado,
use Enter ou Espaço. O botão no canto do visualizador amplia a imagem e
deixa os controles de música sobrepostos. Use o mesmo botão ou Esc para
voltar à biblioteca.
Use o botão de repetição para alternar entre desativada, playlist e faixa,
e o botão de reprodução aleatória para embaralhar a fila. Para exibir uma
capa, salve um arquivo `cover.png` na própria pasta da playlist.

A lista numera as faixas pela ordem de exibição. Para MP3, o aplicativo
lê título, artista, álbum e ano das tags ID3. Sem título na tag, aparece
o nome do arquivo.

Ao minimizar Música, a reprodução continua e o miniplayer ocupa o lugar
do botão da janela na barra de tarefas, com reprodução, pausa e troca de faixa. Fechar
Música encerra a reprodução. O aplicativo lê arquivos dos locais do servidor
autorizados em Grupos.

Em **Minha pasta de música**, cada usuário pode escolher uma única subpasta
do seu espaço pessoal. Ela fica disponível apenas para essa conta e é
listada junto das pastas autorizadas pelo administrador.

Use **Tocar a seguir** nas ações da faixa para inseri-la depois da atual.
Em **Fila**, reordene as próximas faixas com as setas ou remova itens.
Os favoritos e as playlists pessoais ficam salvos por usuário. Em **Letra**,
o player prioriza um arquivo UTF-8 `.lrc` ao lado da faixa, com o mesmo nome
base (por exemplo, `Faixa.mp3` e `Faixa.lrc`). A linha ativa acompanha a
reprodução. Sem esse arquivo, o app usa a letra embutida no MP3, quando houver.

## Central de Vídeos

Em **Painel de Controle → Grupos**, permita o app **Central de Vídeos** e
os locais no mesmo grupo. Se o local usar uma classificação, inclua
**Central de Vídeos** e permita as extensões dos vídeos. Em **Configuração
de aplicativos → Opções da Central de Vídeos**, escolha uma pasta distinta
para cada biblioteca. A tela inicial exibe somente bibliotecas configuradas e autorizadas na conta.

| Biblioteca | Organização de exemplo |
| --- | --- |
| Filmes | `Filmes/Filme (2024).mp4` ou `Filmes/Filme (2024)/Filme.mp4` |
| Séries | `Séries/Nome da Série/Temporada 01/Episódio 01.mp4` |
| Animes | `Animes/Nome do Anime/Temporada 01/Episódio 01.mp4` |
| Clipes | `Clipes/Artista/Nome do Clipe.mp4` |
| XXX | `XXX/Coleção/Vídeo.mp4` |
| Vídeos Caseiros | `Vídeos Caseiros/Ano/Evento.mp4` |

O catálogo relê a pasta ao abrir, navegar ou clicar em **Atualizar biblioteca**.
Use `cover.png`, `cover.jpg`, `cover.webp` ou `poster.jpg` dentro de cada
biblioteca, filme, série ou temporada; um vídeo avulso pode usar imagem
com o mesmo nome base, como `Filme.mp4` e `Filme.jpg`. As capas locais têm
prioridade sobre as importadas. **Editar informações** salva metadados no
banco, preservando os arquivos originais. Clipes têm avanço automático,
anterior, próximo e reprodução aleatória.

Para importar, copie `config/video-library.example.php` para
`config/video-library.local.php`. Em `omdb_key`, informe sua chave do OMDb
e pesquise por título ou ID IMDb. Para AniDB, cadastre um cliente próprio,
informe o nome e a versão no arquivo e pesquise pelo número AniDB.
A consulta AniDB usa o endpoint HTTP na porta 9001 com cache de sete dias.
A configuração de certificados CA do cURL pode ser indicada em `ca_file`.
O servidor entrega os vídeos com suporte a intervalos. Use MP4 com H.264/AAC
ou WebM para maior compatibilidade; a reprodução depende dos codecs do navegador.

### VOD e TV na Central de Vídeos

Em **Painel de Controle → Configuração de aplicativos → Lista VOD e TV**, importe
um arquivo M3U/M3U8 local ou a URL HTTP ou HTTPS pública da lista. O arquivo deve ser
UTF-8, ter até 128 MiB e conter entradas `#EXTINF`. O envio local usa blocos
de 512 KiB. A lista online pode ser atualizada pelo mesmo painel. O catálogo
é indexado em lotes no banco e exibido em páginas de 100 entradas. Uma
importação válida substitui os catálogos anteriores de VOD e TV.

Após o envio local, a indexação roda em segundo plano. O painel consulta o
resultado até a conclusão. O servidor deve ter `proc_open` habilitado e o
executável PHP de linha de comando na instalação do PHP. No Windows, o
servidor usa o PowerShell para iniciar o processo em segundo plano.

Na mesma página, o administrador pode configurar **Servidores Xtream Codes**,
um por linha. Informe `https://endereco:porta` para usar o domínio como nome
ou `Nome | https://endereco:porta` para dar um nome ao servidor. Em **Importar Xtream Codes**,
selecione o servidor, informe o usuário e a senha do provedor e inicie a
importação. Ela consulta os canais, filmes, séries e episódios em segundo plano
pela API do provedor e substitui a
lista compartilhada da Central de Vídeos após indexação bem-sucedida.

O motor HLS padrão da TV é **hls.js**. Em **Lista VOD e TV**, o administrador pode
selecionar **Video.js** em **Motor HLS padrão da TV** e salvar a preferência.

Use **F** para alternar a tela cheia da TV. **↑** ou **↓** abre a lista lateral.
Use **↑/↓** para navegar e **OK/Enter** para selecionar. **Voltar** vai dos
canais aos grupos, fecha a lista de grupos e sai da tela cheia.
Com a lista fechada, **←/→** ajustam o volume, **M** alterna o mudo e **OK/Enter**
pausa ou retoma. Se o navegador bloquear o início automático com áudio,
pressione **OK/Enter** ou o botão de reprodução.

Em **Painel de Controle → Configuração de aplicativos → Guia de TV (EPG)**,
informe uma URL HTTP ou HTTPS pública ou envie um arquivo XMLTV. A importação
usa as extensões PHP XMLReader e SimpleXML. Tanto o upload quanto a URL aceitam
XMLTV simples, GZ (extensão PHP zlib) e ZIP (extensão PHP zip). O ZIP deve
conter um único arquivo `.xml` ou `.xmltv`. O XML descompactado tem limite de
128 MiB. Ao salvar uma nova URL, o PHPDesktopAiR
baixa o guia na hora. É possível solicitar uma atualização manual ou deixar a
URL em branco para desativar a atualização dessa fonte.
O guia exibe o programa atual, a descrição e o próximo horário. O horário aparece
no fuso do navegador. A associação usa `tvg-id` e, quando necessário, o nome do
canal, desde que corresponda a um único canal do guia. Reimporte uma lista M3U
já cadastrada para registrar seus identificadores `tvg-id`.

Abaixo do player, o painel mostra o formato em uso, a resolução detectada, os
segundos disponíveis no buffer e as informações de áudio fornecidas pelo player.
A barra de buffer usa 20 segundos como referência visual.

Para atualizar as fontes com o navegador fechado, agende
`php scripts/refresh-tv-guide.php` a cada hora pelo Agendador de Tarefas do
Windows ou pelo cron. No Windows, use o caminho completo do PHP CLI e do script.
O comando só baixa quando vence o intervalo de cada fonte. O padrão é de **7
dias para o EPG** e **20 dias para a lista M3U/M3U8**, com ajuste de 1 a 365 dias
nos respectivos painéis. Se o download ou a importação falhar, os dados
anteriores continuam disponíveis. Os downloads são gravados em arquivo
temporário e têm limite de 128 MiB após a descompressão HTTP.

Para contas comuns, permita **VOD da Central de Vídeos** e/ou **TV da Central
de Vídeos** no usuário ou em um grupo, junto do acesso à Central de Vídeos. O VOD exibe entradas
identificadas como filmes ou séries pelos grupos, pelo tipo, pelo título de
episódio ou por caminhos de catálogo como `/movie/` e `/series/`.
Canais ao vivo identificados são separados na entrada **TV**. Entradas não
identificadas, de rádio e sem URL HTTP/HTTPS válida são ignoradas. Um manifesto HLS
de um único vídeo não é um catálogo de importação. Reimporte a lista que
já estava configurada para incluir os canais anteriormente ignorados.
Após atualizar esta versão, reimporte a lista para criar as categorias
a partir de `group-title`. Na TV, os grupos ficam no menu lateral e os canais do grupo selecionado aparecem ao lado do player. O VOD exibe
Filmes e Séries, seguidos pelas categorias de cada seção. Itens sem grupo
ficam em **Sem categoria**. O app usa o atributo `tvg-logo` como capa VOD
ou logo de TV quando a lista inclui a imagem. Na falta dela, exibe a arte
padrão. Séries e temporadas podem aproveitar a imagem de um de seus episódios.

Em **TV**, o player tenta primeiro o endereço original da lista quando o
protocolo é compatível com a página e o provedor permite o acesso direto.
Caso a conexão falhe, usa a retransmissão autenticada do PHPDesktopAiR. Isso
também permite usar fontes HTTP quando a página está em HTTPS. O player
indica qual das duas conexões está em uso. O player usa mpegts.js para canais MPEG-TS contínuos e HLS nativo
ou hls.js para manifestos HLS. O servidor precisa de cURL, acesso ao provedor
e largura de banda para as sessões de TV ativas. Para URLs de canal com o formato
`/live/…/id.ts`, o player tenta primeiro a variante HLS `id.m3u8` e volta
ao MPEG-TS original se o provedor não a entregar. O player informa quando
o fluxo demora ou falha, verifica uma amostra recebida do provedor pelo servidor
e oferece **Tentar novamente**. O diagnóstico mostra o tipo de dados e o
status HTTP, preservando o endereço do canal. Para HLS ao vivo, o
**Motor HLS** alterna entre Video.js e hls.js; o VOD mantém o player atual. Se o relógio estiver fora do
trecho ao vivo já recebido, o player pula para um ponto reproduzível
perto da posição recomendada pelo HLS.

A reprodução do VOD acontece diretamente da origem no navegador. Quando o PHPDesktopAiR
está em HTTPS e o vídeo usa HTTP, o player oferece **Abrir endereço original**
em outra aba. Para reprodução integrada nesse caso, use uma fonte HTTPS. Se o navegador
não oferecer HLS nativo, o aplicativo carrega hls.js sob demanda. Para esse
modo, a origem precisa habilitar CORS para o manifesto e os segmentos.
Os links de reprodução ficam disponíveis ao navegador de quem tem acesso ao
VOD. Use uma lista autorizada para esse compartilhamento. A integração
direta com Xtream Codes fica para uma etapa futura.

## Temas de cores

Abra **Painel de Controle → Aparência → Temas de cores**, escolha um tema
e clique em **Salvar tema**. A galeria tem 60 opções, incluindo o tema PHPDesktopAiR,
12 clubes brasileiros, quatro internacionais e 24 paletas inspiradas nas combinações
de cores do Figma. WhatsApp,
Spotify e YouTube têm versões claras e escuras. A configuração é individual e vale para a área de
trabalho, o Painel de Controle, o Gerenciador de Arquivos, o Calendário,
o E-mail, os Contatos, a Calculadora e o Karaokê. O pano de fundo e o
tamanho dos atalhos continuam configuráveis na mesma página.

## Próximos passos

### E-mail e Contatos

1. Validar com contas reais os rascunhos automáticos, o envio com anexos, **Responder a todos** e **Encaminhar**.
2. Conferir as pastas Enviados, Arquivo e Lixeira e a movimentação de mensagens com contas reais.
3. **Contatos → Importar contatos** aceita CSV, VCF (vCard) e LDAP. Para VCF, selecione um arquivo de até 500 KB com até 1.000 cartões. O cadastro guarda apelido, foto por URL ou arquivo (JPEG, PNG, GIF ou WebP de até 500 KB), até três e-mails, até 30 telefones, endereços pessoal e profissional, site, empresa, cargo, aniversário, observações e revisão. E-mails e telefones podem ter rótulos. O VCF preenche esses campos quando estão presentes. O cadastro aceita contatos sem e-mail, mas o envio de mensagens e o compartilhamento da agenda precisam de um endereço. A revisão mostra a data importada do cartão, quando válida, e é atualizada ao salvar uma edição. Os e-mails ficam disponíveis na composição de mensagens e na identificação de usuários para compartilhar a agenda.

   **Banco de dados de Contatos.** Ative MySQL em `config/database.local.php`. Os registros, as fotos incorporadas e os compartilhamentos são gravados no MySQL. Quem tiver contatos em SQLite pode migrá-los com o importador do projeto para um banco MySQL vazio.
4. Validar no LampRabit com contas reais do Gmail, Outlook e IMAP genérico, incluindo anexos, envio agendado com o navegador fechado e recuperação após falhas de conexão.

### Área de trabalho

Nos aplicativos **Música**, **Karaokê** e **Central de Vídeos**, pressione
**Home** no teclado ou **Início** no controle MCE para minimizar a janela e
voltar aos grupos da área de trabalho. O atalho depende do evento de teclado
que o navegador recebe. Em **Multimídia**, os atalhos da Central de Vídeos
aparecem conforme as categorias disponíveis para a conta e abrem diretamente a
biblioteca correspondente.

Depois do login, a área de trabalho abre com atalhos para Gerenciador de Arquivos, E-mail, Calendário, Contatos, Painel de Controle e criação de arquivos. O Gerenciador de Arquivos abre a raiz virtual em uma janela e mantém a pasta atual quando você volta à área de trabalho. A barra inferior alterna entre as janelas abertas. O Painel de Controle agrupa perfil, segurança, conexões e, para administradores, as opções de administração.

No E-mail, **Buscar mensagens** pesquisa por remetente, assunto, corpo e período na pasta atual ou nas caixas de entrada de todas as contas. A seleção em lote permite aplicar ações às mensagens da página. Use uma conta individual para mover mensagens para uma pasta. Arquivo e Lixeira dependem dos recursos e pastas anunciados pelo servidor IMAP.

### Locais e classificações

Em **Painel de Controle → Locais**, use **Novo tipo** para cadastrar um ícone, os aplicativos permitidos e extensões como mp3, flac, ogg. Use **Classificar** para aplicar o tipo a um ou mais locais, selecionando cada local na lista. A classificação pode ser aplicada a locais do banco e do arquivo locations.json sem reescrever esse arquivo.

**Geral** mantém o comportamento anterior. Em um tipo personalizado, uma lista de extensões vazia aceita qualquer formato. Subpastas continuam navegáveis e arquivos com extensões fora da seleção ficam ocultos, inclusive no ZIP. Arquivos ocultos permanecem no disco. O servidor também valida envio, gravação, renomeação e transferência. Os aplicativos selecionados precisam das permissões de acesso do usuário e do local. Por exemplo, numa biblioteca de músicas, habilite **Gerenciador de Arquivos** para navegar e **Visualizador de imagens, PDF e mídia** para reproduzir.

Música, Vídeos, Séries e Jogos aparecem como permissões reservadas para aplicativos futuros. As classificações se aplicam aos locais administrativos da raiz virtual.

### Personalização e acesso a aplicativos

Em **Personalizar**, cada usuário pode escolher um fundo pronto ou enviar uma imagem PNG, JPEG ou WebP de até 1 MiB, ajustar o tamanho dos atalhos e ocultar a seção de criação. As preferências ficam no banco da instalação.

Em **Painel de Controle → Usuários → Aplicativos**, o administrador pode liberar ou bloquear aplicativos por usuário. Usuários existentes recebem acesso inicialmente. A API aplica os bloqueios a cada solicitação e a área de trabalho atualiza os atalhos ao recarregar. Quem tem acesso ao Gerenciador de Arquivos continua podendo baixar os arquivos dos aplicativos bloqueados, conforme as permissões do local. O Visualizador controla a abertura de imagens, PDF, áudio e vídeo, e o Paint controla a edição de imagens. Para usar arquivos da raiz virtual em outros aplicativos, mantenha o Gerenciador de Arquivos liberado.

### Recursos adicionados ao E-mail e Contatos

- **Rascunhos** salva automaticamente a composição e permite retomá-la em outro acesso à mesma conta do PHPDesktopAiR. Ao digitar em **Para**, **Cc** ou **Cco**, escolha um endereço das sugestões de Contatos. Na ficha do contato, **Enviar e-mail** abre uma composição com o endereço selecionado. **Enviar agora** tenta o envio imediatamente. Ao preencher uma data futura, o botão muda para **Agendar envio**. A fila mostra confirmações, falhas e mensagens ainda pendentes. Em **Anexos**, selecione arquivos do computador ou use **Escolher no PHPDesktopAiR** para navegar na raiz virtual. O limite atual é de 10 arquivos e 2 MB no total. **Responder a todos** inclui remetente, destinatários e cópias, excluindo a própria conta. **Encaminhar** inclui os anexos recebidos dentro do limite.
- Use as caixas de seleção para aplicar ações em lote. **Arquivar** e **Enviar à lixeira** usam as pastas anunciadas pelo servidor e requerem suporte a IMAP MOVE. Quando necessário, escolha a pasta explicitamente em **Mover para pasta**. A opção **Todas as contas** reúne as caixas de entrada e permite buscar em todas elas. A busca na conta individual usa a pasta selecionada.
- Abra **Aplicativos → Contatos** para cadastrar, editar, pesquisar ou importar. O CSV aceita vírgula ou ponto e vírgula e os campos `email`, `nome`, `telefone` e `empresa`. O e-mail é obrigatório. O administrador pode habilitar diretórios LDAPS copiando `config/contacts.example.php` para `config/contacts.local.php` e configurando a base de pesquisa e a conta de leitura. Importe apenas os contatos autorizados para uso no aplicativo.
- No Calendário, **Compartilhar minha agenda** concede leitura da agenda local a um usuário ativo do PHPDesktopAiR identificado por um contato e confirmado pelo nome de usuário. O acesso pode ser removido no mesmo painel.

### Senhas temporárias

Contas novas precisam trocar a senha fornecida pelo administrador no primeiro acesso. Em **Painel de Controle → Usuários → Redefinir senha**, o administrador pode definir a senha temporária `123456!` e exigir a troca novamente. O reset encerra as sessões antigas e revoga as senhas de aplicativo WebDAV da conta. A autenticação em dois fatores, se configurada, continua obrigatória.

O banco guarda um hash de senha unidirecional com salt aleatório renovado a cada gravação, além da data de alteração em UTC. Por ser uma senha temporária fixa, combine a troca imediatamente com o usuário.

### Fundos do login e da área de trabalho

Crie a pasta `data/wallpapers` e coloque nela imagens PNG, JPEG ou WebP de até
8 MiB. Em **Painel de Controle → Aparência → Fundos rotativos**, o administrador
pode selecionar uma subpasta desse diretório, escolher o intervalo e ativar o
slideshow no login e no desktop separadamente. Deixe a subpasta em branco para
usar a pasta principal. Nomes de pastas aceitam letras sem acento, números,
hífen e sublinhado. Use apenas imagens que possam ser exibidas antes do login.
A imagem pessoal do desktop tem prioridade sobre o slideshow compartilhado.


### Monitor do Sistema

Abra **Sistemas → Monitor do Sistema**. A aba **Servidor** exibe o estado da
consulta, CPU, memória e carga quando disponíveis. A atualização ocorre a cada
15 segundos enquanto a janela está visível. A aba **Minhas cotas** mede a
pasta pessoal e os locais próprios com limite de armazenamento.

Com o teclado ou o controle MCE, **← / →** muda de aba e **↑ / ↓**
rola o conteúdo. **OK / Enter** confirma o controle em foco. **Voltar / Esc**
retorna para **Servidor** e minimiza o monitor quando essa aba já está ativa.
**Início / Home** minimiza e volta diretamente à área de trabalho. Em **Cotas
por usuário**, **Page Up / Page Down** passa de página quando disponível.

Administradores podem pesquisar e paginar **Cotas por usuário** e consultar
**Discos e mapeamentos**. Os valores de disco mostram a capacidade do volume
que contém o caminho, e mapeamentos do mesmo volume podem mostrar os mesmos
valores. Cotas são medidas ao abrir a aba ou solicitar atualização. Capacidades
de serviços remotos que o sistema de arquivos não pode consultar aparecem
como indisponíveis. No Windows, o monitor usa COM/WMI ou uma sonda PowerShell
com comandos fixos e limite de execução de seis segundos. Mesmo quando os
coletores estão bloqueados, o monitor consulta as unidades referenciadas
pelos caminhos locais, pelo diretório da instalação e pelas configurações.

Em **Painel de Controle → Administração → Monitoramento de discos**, inclua
caminhos absolutos no formato `Nome | Caminho`, um por linha. Exemplos para
Windows são `Acervo | E:/` e `Rede | //servidor/compartilhamento`. Para
informar um alias manualmente, use `Unidade virtual | W:/ | E:`. Quando o
Windows informa o alias criado por SUBST, ele é identificado automaticamente.
Unidades de rede da sessão do usuário podem estar invisíveis para o Apache.
Nesse caso, cadastre o caminho UNC e conceda acesso à conta que executa o
serviço. O monitor inclui dados selecionados do ambiente PHP para
administradores, além do histórico recente de CPU na janela.


### Visualizações, arquivos ZIP e Bloco de Notas

**Gerenciador de Arquivos → Exibição** alterna entre **Detalhes**, **Ícones** e
**Miniaturas**. A escolha fica salva no navegador. Miniaturas são exibidas
para imagens locais compatíveis de até 8 MiB. Os outros arquivos usam seu
ícone de tipo em tamanho maior.

Em **Ações → Criar ZIP da seleção**, escolha o destino e o nome do arquivo.
Abra um ZIP local para listar seu conteúdo ou extraí-lo em uma pasta nova.
A extração respeita a cota e as extensões do destino, recusa sobrescrita,
arquivos criptografados, links e caminhos que saiam da pasta. Limites de
extração: 5.000 entradas e 512 MiB descompactados. As ações usam a extensão
PHP zip.

Use **Acessórios → Bloco de Notas** para criar notas TXT. Arquivos de texto
simples abrem no Bloco de Notas e arquivos de código continuam no editor com
realce. Use **Ctrl+S** para salvar. Notas novas podem ser salvas em locais
graváveis que aceitem TXT.

No Gerenciador de Arquivos, use as **setas** para mover o foco, **OK/Enter**
para abrir ou acionar, **Voltar/Esc** para subir uma pasta e **Início/Home**
para minimizar e voltar aos grupos do desktop. No teclado, **Espaço** marca o
item focado e **Shift+F10** abre seu menu. No MCE, **Info** abre o menu quando
o navegador recebe a tecla, e o controle pode marcar itens pelo checkbox.


### Terminal local e SSH

Abra **Sistemas → Terminal** com uma conta administradora. O aplicativo usa
xterm.js e abre uma janela nativa que ocupa a área disponível do desktop.
O serviço vem desativado. Cada nova conexão exige a senha atual do
administrador. A senha padrão não libera o terminal.

Prepare os arquivos na raiz do projeto com Node.js 22 ou superior:

```sh
npm --prefix terminal ci
npm --prefix terminal run setup
```

A preparação gera o cliente do xterm.js e um par de chaves. O PHP precisa
ler a chave privada, que deve ficar **fora do DocumentRoot**. Restrinja a
permissão de leitura dessa chave à conta que roda o PHP. O processo do
terminal precisa ler apenas a chave pública e deve rodar com uma conta
dedicada do sistema, sem privilégios administrativos. A sessão local tem
as permissões dessa conta. O serviço não usa a conta do usuário PHPDesktopAiR
como conta do Windows ou Linux.

Em `config/terminal.local.json`, informe a origem exata do navegador em
`origin`, inclusive a porta quando houver, e habilite `enabled`. Use HTTPS.
Para teste local, HTTP só é aceito com `localhost` ou `127.0.0.1`.
`enableLocal` controla a opção **Terminal local**. Configure o proxy WebSocket
no mesmo virtual host do aplicativo. Exemplo para Apache/LampRabit com
`mod_proxy` e suporte a WebSocket:

```apache
ProxyPass "/terminal/" "ws://127.0.0.1:8771/terminal/" retry=0
```

Se usar outro caminho público, ajuste `webSocketPath` e o primeiro argumento
de `ProxyPass`. O destino interno continua terminando em `/terminal/`.
A porta do serviço deve ficar no loopback do servidor. Inicie-o com a conta
dedicada após configurar:

```sh
npm --prefix terminal start
```

O Windows precisa do suporte a ConPTY para a sessão local. Em instalações
em que o node-pty não tem binário pronto, o npm pode precisar das ferramentas
de compilação do sistema.

Para oferecer SSH, instale o cliente OpenSSH no servidor e declare os
destinos acessíveis no aplicativo em `sshTargets`. Exemplo de configuração:

```json
{
  "manutencao": {
    "label": "Servidor de manutenção",
    "host": "servidor.example.com",
    "user": "operador",
    "port": 22
  }
}
```

O OpenSSH verifica a chave do host com `StrictHostKeyChecking=yes`.
Prepare o `known_hosts` da conta do serviço com as chaves verificadas dos
destinos. Use as chaves dessa conta ou digite a senha SSH no terminal quando
o OpenSSH solicitar. O aplicativo não armazena senhas SSH.

A autorização é renovada durante a conexão. A sessão encerra ao fechar o
app, ao perder autorização, após 15 minutos sem entrada ou ao atingir
uma hora. O serviço registra início e fim da sessão com o ID da conta e o
destino, sem registrar comandos ou conteúdo do terminal.


### Aplicativos WEB e temas

Em **Painel de Controle → Aparência → Temas de cores**, dê dois cliques em
uma opção para selecionar, salvar e aplicar o tema. Um clique permite
visualizar a combinação, que também pode ser aplicada em **Salvar tema**.

Administradores podem cadastrar endereços HTTP ou HTTPS em **Painel de
Controle → Configuração de aplicativos → Aplicativos WEB**. Informe o
endereço e use **Buscar dados do site** para recuperar nome, descrição e
ícone do manifesto PWA, quando disponível. O formulário também permite
preencher os dados manualmente, informar a URL do ícone ou enviar um PNG,
JPEG ou WebP de até 256 KiB e 512 × 512 pixels. O favicon é usado como
alternativa.

Os atalhos aparecem no grupo **Aplicativos WEB** para quem tem acesso à
aplicação. Ao abrir um atalho, o endereço ocupa uma janela do desktop com
iframe isolado. Alguns serviços recusam iframes ou exigem permissões de
sessão indisponíveis dentro dele. Use **Abrir no navegador** nesses casos.
Em **Modo de abertura**, escolha **No navegador** para sites que recusam a incorporação.
O modo **Automático** abre WhatsApp Web e Netflix diretamente no navegador.
A descoberta automática consulta apenas origens públicas nas portas HTTP
e HTTPS padrão. Um endereço interno pode ser preenchido manualmente.

## Jogos e Emuladores

Na tela inicial, abra o grupo **Jogos e Emuladores** e selecione **Emuladores**. O atalho **Aventura do Lhasa no Nepal** abre o jogo HTML diretamente. Na biblioteca, escolha um console na faixa superior e um jogo na lista. A busca filtra o console selecionado. O painel lateral mostra os detalhes e a capa, quando disponível. Durante a partida, o menu do EmulatorJS oferece controles, tela cheia e opções de gravação de estado conforme o núcleo.

1. Baixe o [EmulatorJS 4.2.3](https://cdn.emulatorjs.org/releases/4.2.3.7z) e descompacte com 7-Zip ou ferramenta equivalente. Copie a pasta `data` da distribuição completa para `public/vendor/emulatorjs/data/` na instalação. Confira se `loader.js`, `version.json` e `cores/` estão diretamente nessa pasta. O motor também é detectado se os arquivos estiverem diretamente em `public/vendor/emulatorjs/`. Para instalações existentes, o nome `emulatorj` também é reconhecido, com ou sem a subpasta `data/`. O motor e os núcleos são servidos pelo próprio PHPDesktopAiR.
2. Cadastre um local no servidor apontando para a biblioteca de ROMs. Se o local tiver uma classificação, permita **Emuladores** nessa classificação. Se houver um filtro de extensões, inclua todos os formatos que pretende usar, inclusive os arquivos de BIOS necessários.
3. Em **Painel de Controle → Grupos**, permita **Emuladores** e o local no mesmo grupo. Em **Configuração de aplicativos → Opções de Emuladores**, selecione a pasta que contém as subpastas abaixo.
4. Coloque os jogos diretamente na subpasta de cada sistema. Uma subpasta só aparece no catálogo quando contém pelo menos um arquivo de jogo legível com extensão compatível. A lista é relida em **Atualizar**.

| Subpasta | Sistema | Extensões além de ZIP e 7Z |
| --- | --- | --- |
| `nes` | NES / Famicom | nes, fds, unf, unif |
| `snes` | Super Nintendo | sfc, smc |
| `gb` | Game Boy / Game Boy Color | gb, gbc |
| `gba` | Game Boy Advance | gba |
| `n64` | Nintendo 64 | z64, n64, v64 |
| `nds` | Nintendo DS | nds |
| `megadrive` | Mega Drive / Genesis | md, gen, smd, bin |
| `mastersystem` | Master System | sms |
| `gamegear` | Game Gear | gg |
| `atari2600` | Atari 2600 | a26, bin |
| `atari5200` | Atari 5200 | a52, bin |
| `atari7800` | Atari 7800 | a78, bin |
| `jaguar` | Atari Jaguar | j64, jag, rom, abs, cof |
| `lynx` | Atari Lynx | lnx |
| `arcade` | Arcade / FinalBurn Neo | — |
| `mame` | Arcade / MAME | — |
| `coleco` | ColecoVision | col, cv, bin, rom |
| `virtualboy` | Virtual Boy | vb, vboy, bin |
| `segacd` | Sega CD | chd, iso |
| `sega32x` | Sega 32X | 32x, bin, md |
| `saturn` | Sega Saturn | chd, iso |
| `ngp` | Neo Geo Pocket / Color | ngp, ngc |
| `pce` | PC Engine / TurboGrafx-16 | pce, chd |
| `pcfx` | PC-FX | chd |
| `psx` | PlayStation | chd, pbp, img |
| `psp` | PlayStation Portable | iso, cso, pbp, elf, prx |
| `3do` | 3DO | chd, iso |
| `wonderswan` | WonderSwan / Color | ws, wsc, pc2 |
| `amiga` | Commodore Amiga | adf, adz, hdf, ipf, lha, slave, chd |
| `c64` | Commodore 64 | d64, d71, d81, g64, t64, tap, crt, prg, p00 |
| `c128` | Commodore 128 | d64, d71, d81, g64, t64, tap, crt, prg, p00 |
| `pet` | Commodore PET | d64, d80, d82, tap, prg, p00 |
| `plus4` | Commodore Plus/4 | d64, d81, tap, prg, p00, crt, bin |
| `vic20` | Commodore VIC-20 | d64, d81, tap, prg, p00, crt, bin |
| `dos` | MS-DOS | conf |
| `cdi` | Philips CD-i | chd, iso |
| `doom` | Doom / PrBoom | wad, iwad, pwad |
| `cpc` | Amstrad CPC | dsk, cdt, sna, voc, cpr |
| `zx81` | Sinclair ZX81 | p, tzx, t81 |
| `zxspectrum` | ZX Spectrum | tap, tzx, z80, rzx, scl, trd |

- **Capas**. Para `snes/Meu Jogo.sfc`, use `snes/covers/Meu Jogo.png` de até 4 MiB. Ao usar outro formato da mesma ROM na mesma pasta, as duas entradas compartilham a capa.
- **BIOS**. Se o núcleo exigir firmware, coloque o arquivo com seu nome original em `<console>/bios/`. Essa pasta pode conter um único firmware ou um ZIP com os arquivos exigidos pelo núcleo. Para discos com várias faixas, mantenha o arquivo CUE e suas faixas juntos em um único ZIP ou 7Z e consulte os formatos aceitos pelo núcleo.
- **PSP e MS-DOS**. Esses núcleos abrem em uma aba própria. Em rede, use HTTPS para habilitar a memória compartilhada do navegador. O player PHP fornece os cabeçalhos de isolamento nessa aba.
- **Teclado e controle MCE**. Esquerda e Direita trocam de console na faixa ou na lista. Para baixo entra na lista. Cima e Baixo percorrem os jogos e Enter abre a ROM e inicia o emulador. Esc, Backspace ou Voltar do controle retornam à biblioteca durante a partida. Em tela cheia, o primeiro toque sai da tela cheia. Home/Início volta ao desktop quando a janela está integrada. Os controles do jogo são configurados no menu do EmulatorJS.
- **Gravações**. As funções de gravação do emulador usam o armazenamento do navegador ou os arquivos exportados pelo jogador.
