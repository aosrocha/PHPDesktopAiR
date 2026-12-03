# PHPFileMan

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
