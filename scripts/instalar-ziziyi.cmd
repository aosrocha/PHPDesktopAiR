@echo off
setlocal
set "ROOT=%~dp0.."
set "PIN=e0f145e1efa2d522667d9f55f821bfa99a973c7c"
set "WORK=%TEMP%\phpfileman-ziziyi-%RANDOM%-%RANDOM%"
set "TARGET=%ROOT%\public\vendor\ziziyi"
if exist "%TARGET%" (
  echo A pasta de destino ja existe. Antes de reinstalar, mova-a para fora do diretorio public.
  goto fail
)
where git >nul 2>nul || goto prereq
where node >nul 2>nul || goto prereq
where npx >nul 2>nul || goto prereq
git init "%WORK%" || goto fail
git -C "%WORK%" fetch --depth 1 https://github.com/baotlake/office-website.git "%PIN%" || goto fail
git -C "%WORK%" checkout --detach FETCH_HEAD || goto fail
node "%ROOT%\scripts\ziziyi-integracao.mjs" "%WORK%" || goto fail
pushd "%WORK%" || goto fail
call npx --yes pnpm@10.29.3 install --frozen-lockfile
if errorlevel 1 goto buildFail
call npx --yes pnpm@10.29.3 build
if errorlevel 1 goto buildFail
popd
if not exist "%WORK%\dist\client\editor\index.html" goto fail
robocopy "%WORK%\dist\client" "%TARGET%" /E /NFL /NDL /NJH /NJS
if errorlevel 8 goto fail
copy "%WORK%\LICENSE.txt" "%TARGET%\LICENSE.txt" >nul || goto fail
rmdir /s /q "%WORK%"
echo ZIZIYI compilado. Ative as rotas do Apache e a configuracao indicadas no README.
pause
exit /b 0
:buildFail
popd
goto fail
:prereq
echo Instale Git e Node.js 22.12 ou mais recente.
:fail
echo Falha na instalacao. Se criado, o diretorio de trabalho ficou em "%WORK%".
pause
exit /b 1
