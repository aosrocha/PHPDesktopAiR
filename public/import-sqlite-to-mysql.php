<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/SqliteImport.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');

$address = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($address, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) {
    http_response_code(403);
    exit('Abra esta página no computador onde o PHPDesktopAiR está instalado.');
}

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
$token = $_SESSION['sqliteImportToken'] ??= bin2hex(random_bytes(32));
$totals = null;
$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $submitted = $_POST['token'] ?? null;
    if (!is_string($submitted) || !hash_equals($token, $submitted)) {
        http_response_code(403);
        $error = 'Recarregue esta página e tente novamente.';
    } else {
        try {
            $username = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            if (!is_string($username) || !is_string($password)) {
                throw new RuntimeException('Credenciais inválidas.', 403);
            }
            $totals = SqliteImport::run(SqliteImport::source(), [
                'username' => $username,
                'password' => $password,
                'code' => is_string($_POST['code'] ?? null) ? $_POST['code'] : '',
            ]);
            unset($_SESSION['sqliteImportToken']);
        } catch (PDOException $exception) {
            http_response_code(500);
            $error = match ((int)($exception->errorInfo[1] ?? 0)) {
                1049 => 'Crie o banco de destino no phpMyAdmin e importe database/mysql.sql.',
                1044, 1045 => 'Confira o usuário, a senha e as permissões do MySQL em config/database.local.php.',
                1054, 1146 => 'O esquema do MySQL está incompleto. Importe database/mysql.sql e confira a coluna options_json da tabela locations.',
                2002, 2003 => 'Confira se o MySQL está em execução e se a porta está correta.',
                default => 'Não foi possível importar os dados. Confira as extensões PDO e o log do PHP.',
            };
            error_log('PHPDesktopAiR: falha na importação SQLite/MySQL. SQLSTATE ' . $exception->getCode());
        } catch (RuntimeException $exception) {
            $code = $exception->getCode();
            http_response_code(in_array($code, [403, 409], true) ? $code : 400);
            $error = $exception->getMessage();
        }
    }
}

$labels = [
    'users' => 'Usuários',
    'remote_dav_mounts' => 'Conexões WebDAV',
    'dav_tokens' => 'Senhas de aplicativo WebDAV',
    'user_status' => 'Situações de contas',
    'locations' => 'Locais',
    'folder_recipients' => 'Permissões de compartilhamento',
    'folder_icons' => 'Ícones de pasta',
    'user_totp' => 'Autenticadores',
    'user_profiles' => 'Cadastros complementares',
    'access_groups' => 'Grupos',
    'access_group_users' => 'Usuários por grupo',
    'group_locations' => 'Locais restritos a grupos',
    'access_group_locations' => 'Permissões de grupos anteriores',
    'access_rules' => 'Permissões de usuários e grupos',
    'folder_group_recipients' => 'Pastas compartilhadas com grupos',
    'media_shares' => 'Links públicos de mídia',
];
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Importar SQLite para MySQL</title>
  <link rel="stylesheet" href="css/style.css">
</head>
<body>
<main class="login-wrap">
  <section class="login-card">
    <h1>Importar SQLite para MySQL</h1>
    <?php if ($error !== null): ?>
      <p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <?php if ($totals !== null): ?>
      <p role="status">Importação concluída.</p>
      <ul>
        <?php foreach ($totals as $table => $count): ?>
          <li><?= htmlspecialchars($labels[$table] ?? $table, ENT_QUOTES, 'UTF-8') ?>: <?= $count ?></li>
        <?php endforeach; ?>
      </ul>
      <p>Use o modo <code>auto</code> ou <code>mysql</code> e entre novamente.</p>
      <a class="btn" href="./">Abrir PHPDesktopAiR</a>
    <?php else: ?>
      <p>Importe o esquema MySQL no phpMyAdmin antes de usar esta página. O destino precisa estar vazio.</p>
      <p>Informe o usuário e a senha de um administrador do banco SQLite.</p>
      <form method="post">
        <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
        <label>Usuário <input name="username" autocomplete="username" required></label>
        <label>Senha <input name="password" type="password" autocomplete="current-password" required></label>
        <label>Código do autenticador, se ativado <input name="code" inputmode="numeric" autocomplete="one-time-code"></label>
        <button class="btn primary" type="submit">Importar</button>
      </form>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
