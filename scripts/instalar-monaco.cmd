@echo off
setlocal
set "PFM_ROOT=%~dp0.."
powershell.exe -NoProfile -Command ^
  "$ErrorActionPreference='Stop';" ^
  "$version='0.55.1';" ^
  "$vendor=Join-Path $env:PFM_ROOT 'public\vendor';" ^
  "$target=Join-Path $vendor ('monaco-'+$version);" ^
  "if (Test-Path (Join-Path $target 'vs\loader.js')) { Write-Host 'Monaco ja instalado.'; exit 0 };" ^
  "$work=Join-Path $vendor ('.monaco-'+[guid]::NewGuid());" ^
  "New-Item -ItemType Directory -Path $work -Force | Out-Null;" ^
  "try {" ^
  "  $archive=Join-Path $work 'monaco.tgz';" ^
  "  [Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12;" ^
  "  Invoke-WebRequest -UseBasicParsing ('https://registry.npmjs.org/monaco-editor/-/monaco-editor-'+$version+'.tgz') -OutFile $archive;" ^
  "  if ((Get-FileHash $archive -Algorithm SHA256).Hash -ne 'EEC3721FB6B1DC5A0BD1A73E38A5EB5D0C3791AF684F7D2571EFB90AD8634871') { throw 'Checksum do Monaco invalido.' };" ^
  "  tar.exe -xzf $archive -C $work package/min/vs package/LICENSE package/ThirdPartyNotices.txt;" ^
  "  if ($LASTEXITCODE -ne 0) { throw 'Falha na extracao do Monaco.' };" ^
  "  Copy-Item (Join-Path $work 'package\LICENSE') (Join-Path $work 'package\min');" ^
  "  Copy-Item (Join-Path $work 'package\ThirdPartyNotices.txt') (Join-Path $work 'package\min');" ^
  "  if (Test-Path $target) { throw ('Pasta de destino incompleta: '+$target) };" ^
  "  Move-Item (Join-Path $work 'package\min') $target;" ^
  "  Write-Host 'Monaco instalado. Atualize a pagina do PHPDesktopAiR.';" ^
  "} finally { Remove-Item $work -Recurse -Force }"
set "PFM_RESULT=%ERRORLEVEL%"
if not "%PFM_RESULT%"=="0" echo Falha ao instalar o Monaco.
pause
exit /b %PFM_RESULT%
