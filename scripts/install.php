<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root.'/src/FileManager.php';
require_once $root.'/src/Auth.php';
require_once $root.'/src/Deployment.php';
require_once $root.'/src/MySqlSchema.php';

function ask(string $label, string $default = ''): string
{
    fwrite(STDOUT, $label . ($default !== '' ? " [$default]" : '') . ': ');
    $value = fgets(STDIN);
    if ($value === false) throw new RuntimeException('Entrada incompleta. Use --help para ver os parâmetros.');
    return trim($value) === '' ? $default : trim($value);
}

function secret(string $label, string $variable): string
{
    $value = getenv($variable);
    if ($value !== false) return $value;
    if (!stream_isatty(STDIN) || PHP_OS_FAMILY === 'Windows') {
        throw new RuntimeException("Forneça $variable no ambiente do processo. No Windows, use scripts/instalar.ps1.");
    }
    fwrite(STDOUT,$label.': ');
    $status = 1;
    exec('stty -echo < /dev/tty 2>/dev/null',result_code:$status);
    if ($status !== 0) throw new RuntimeException("Não foi possível ocultar a entrada. Forneça $variable no ambiente.");
    try {
        $line = fgets(STDIN);
        if ($line === false) throw new RuntimeException('Entrada de senha incompleta.');
        return rtrim($line,"\r\n");
    } finally {
        exec('stty echo < /dev/tty 2>/dev/null');
        fwrite(STDOUT,PHP_EOL);
    }
}

function writeConfig(string $path, array $settings): void
{
    $tmp = tempnam(dirname($path),'pfm-');
    if ($tmp === false) throw new RuntimeException("Não foi possível preparar $path.");
    try {
        if (PHP_OS_FAMILY !== 'Windows') {
            $mode = is_file($path) ? (fileperms($path) & 0777) : 0640;
            if (!chmod($tmp,$mode)) throw new RuntimeException("Não foi possível proteger $path.");
        }
        $content = "<?php\n\nreturn " . var_export($settings,true) . ";\n";
        if (file_put_contents($tmp,$content) !== strlen($content) || !rename($tmp,$path)) {
            throw new RuntimeException("Não foi possível gravar $path.");
        }
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

function createApacheFile(string $path, string $content): void
{
    if (is_file($path)) {
        echo "Preservado: $path",PHP_EOL;
        return;
    }
    $file = @fopen($path,'x');
    if (!$file) throw new RuntimeException("Não foi possível criar $path.");
    try {
        if (fwrite($file,$content) !== strlen($content)) throw new RuntimeException("Não foi possível gravar $path.");
    } finally {
        fclose($file);
    }
}

try {
    $opts = getopt('', ['help','url:','address-only','driver:','replace-database','sqlite-file:',
        'mysql-host:','mysql-port:','mysql-db:','mysql-user:','mysql-no-password','admin:','apache']);
    if (isset($opts['help'])) {
        echo <<<'HELP'
PHPDesktopAiR — instalação ou mudança de servidor

php scripts/install.php [--url=URL] [--driver=sqlite|mysql] [--admin=NOME] [--apache]
  --address-only         Atualiza a URL sem acessar o banco.
  --replace-database     Autoriza trocar a configuração de banco existente.
  --sqlite-file=ARQUIVO  Caminho absoluto ou relativo à pasta config.
  --mysql-host=HOST      Host do banco existente (padrão 127.0.0.1).
  --mysql-port=PORTA     Porta MySQL (padrão 3306).
  --mysql-db=BANCO       Banco MySQL existente (padrão phpfileman).
  --mysql-user=USUÁRIO   Usuário MySQL (padrão phpfileman).
  --mysql-no-password   Usa senha vazia em uma instalação local quando necessário.
  --admin=NOME           Administrador inicial quando o banco está vazio.
  --apache               Prepara .htaccess para Apache 2.4, preservando os existentes.

Senhas via PHPFILEMAN_SETUP_ADMIN_PASSWORD e PHPFILEMAN_SETUP_MYSQL_PASSWORD
no ambiente do processo ou usando scripts/instalar.ps1 no Windows.

HELP;
        exit;
    }
    if (!is_writable($root.'/config')) throw new RuntimeException('A pasta config precisa estar gravável durante a instalação.');
    $file = $root.'/config/installation.local.php';
    $existing = is_file($file) ? require $file : [];
    $url = Deployment::publicUrl($opts['url'] ?? ask('URL pública',$existing['public_url'] ?? ''));
    if (!isset($opts['address-only'])) {
        $dbFile = $root.'/config/database.local.php';
        $replace = isset($opts['replace-database']);
        $reuse = is_file($dbFile) && !$replace;
        if ($reuse && array_intersect(['driver','sqlite-file','mysql-host','mysql-port','mysql-db','mysql-user','mysql-no-password'],array_keys($opts))) {
            throw new RuntimeException('O banco já está configurado. Retire os parâmetros do banco ou use --replace-database de propósito.');
        }
        $config = $reuse ? require $dbFile : [];
        $driver = $reuse ? ($config['driver'] ?? '') : ($opts['driver'] ?? ask('Banco (sqlite/mysql)','sqlite'));
        if ($driver === 'auto') $driver = 'mysql'; // The installer never falls back to an empty SQLite database.
        if (!in_array($driver,['sqlite','mysql'],true)) throw new RuntimeException('Escolha sqlite ou mysql.');
        if (!in_array($driver,PDO::getAvailableDrivers(),true)) throw new RuntimeException("Habilite o driver PDO $driver no PHP.");
        if (!$reuse && $driver === 'mysql') {
            $host = $opts['mysql-host'] ?? '127.0.0.1';
            $port = filter_var($opts['mysql-port'] ?? 3306,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
            $name = $opts['mysql-db'] ?? 'phpfileman';
            if (!preg_match('/^[a-zA-Z0-9.:-]+$/D',$host) || !$port || !preg_match('/^[a-zA-Z0-9_-]+$/D',$name)) {
                throw new RuntimeException('Confira o host, a porta e o nome do banco MySQL.');
            }
            $config = ['driver'=>$driver,'mysql_dsn'=>"mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
                'mysql_user'=>$opts['mysql-user'] ?? 'phpfileman',
                'mysql_password'=>isset($opts['mysql-no-password']) ? '' : secret('Senha MySQL','PHPFILEMAN_SETUP_MYSQL_PASSWORD')];
            $pdo = new PDO($config['mysql_dsn'],$config['mysql_user'],$config['mysql_password']);
        } elseif ($driver === 'mysql') {
            $pdo = Database::mysql();
        } else {
            $config = $reuse ? $config : ['driver'=>'sqlite','sqlite_file'=>$opts['sqlite-file'] ?? 'filemanager.sqlite'];
        }
        if ($driver === 'mysql') MySqlSchema::apply($pdo);
        if (!$reuse) writeConfig($dbFile,$config);

        $sqlite = $root.'/config/filemanager.sqlite';
        $auth = new Auth($sqlite,false);
        $users = $auth->listUsers(true);
        if (!$users) {
            $username = $opts['admin'] ?? ask('Usuário administrador','admin');
            if (!preg_match('/^[\p{L}\p{N}_.@-]{1,64}$/uD',$username)) throw new RuntimeException('Nome de administrador inválido.');
            $password = secret('Senha inicial do administrador','PHPFILEMAN_SETUP_ADMIN_PASSWORD');
            if (strlen($password)<8 || strlen($password)>72 || str_contains($password,"\0") || $password==='admin123') {
                throw new RuntimeException('Escolha uma senha inicial de 8 a 72 bytes diferente da padrão.');
            }
            $fm = new FileManager();
            $auth->createUser($username,$password,true,[$fm,'ensureUserHome']);
            echo 'Administrador criado. A troca de senha será solicitada no primeiro acesso.',PHP_EOL;
        } else {
            echo 'Banco existente. Contas e senhas preservadas.',PHP_EOL;
            if (!array_filter($users,static fn(array $user): bool => $user['isAdmin'] && !$user['deleted'])) {
                echo 'Atenção: neste banco não há administrador ativo.',PHP_EOL;
            }
        }
    }
    if (isset($opts['apache'])) {
        createApacheFile($root.'/public/.htaccess',"CGIPassAuth On\n");
        foreach (['config','data','src','database','scripts'] as $directory) {
            $path = $root.'/'.$directory;
            if (!is_dir($path) && !mkdir($path,0775,true)) throw new RuntimeException("Não foi possível criar $path.");
            createApacheFile($path.'/.htaccess',"Require all denied\n");
        }
    }
    writeConfig($file,['public_url'=>$url]);
    echo "DocumentRoot: $root/public",PHP_EOL;
    echo "Endereço: $url",PHP_EOL;
    echo 'Google OAuth: ',Deployment::callback('google'),PHP_EOL;
    echo 'Microsoft Entra: ',Deployment::callback('microsoft'),PHP_EOL;
    echo "WebDAV: $url/webdav.php/",PHP_EOL;
} catch (Throwable $error) {
    $message = $error instanceof PDOException ? 'Falha no banco. Confira o banco existente, as permissões e os dados de acesso.' : $error->getMessage();
    fwrite(STDERR,$message.PHP_EOL);
    exit(1);
}
