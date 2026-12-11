<?php
declare(strict_types=1);

header('X-Frame-Options: SAMEORIGIN');
if (isset($_GET['isolated'])) {
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Embedder-Policy: require-corp');
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Emulador</title>
<link rel="stylesheet" href="games.css?v=1">
<script defer src="player.js?v=runtime-paths"></script>
</head>
<body class="games-player">
<div id="game"></div>
<button class="games-player-back" type="button" hidden>← Fechar jogo</button>
<p id="game-status" role="status">Carregando jogo…</p>
</body>
</html>
