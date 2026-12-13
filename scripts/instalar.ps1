param(
    [Parameter(Mandatory=$true)][string]$Url,
    [ValidateSet('sqlite','mysql')][string]$Driver,
    [string]$Php = 'php',
    [string]$Admin,
    [switch]$Apache,
    [switch]$AddressOnly,
    [switch]$ReplaceDatabase,
    [string]$SqliteFile,
    [string]$MySqlHost,
    [int]$MySqlPort,
    [string]$MySqlDatabase,
    [string]$MySqlUser,
    [switch]$MySqlNoPassword
)

$ErrorActionPreference = 'Stop'
$installerArgs = @("--url=$Url")
if ($AddressOnly) { $installerArgs += '--address-only' }
if ($Apache) { $installerArgs += '--apache' }
if ($ReplaceDatabase) { $installerArgs += '--replace-database' }
if ($Driver) { $installerArgs += "--driver=$Driver" }
if ($Admin) { $installerArgs += "--admin=$Admin" }
if ($SqliteFile) { $installerArgs += "--sqlite-file=$SqliteFile" }
if ($MySqlHost) { $installerArgs += "--mysql-host=$MySqlHost" }
if ($MySqlPort) { $installerArgs += "--mysql-port=$MySqlPort" }
if ($MySqlDatabase) { $installerArgs += "--mysql-db=$MySqlDatabase" }
if ($MySqlUser) { $installerArgs += "--mysql-user=$MySqlUser" }
if ($MySqlNoPassword) { $installerArgs += "--mysql-no-password" }

$previousAdmin = $env:PHPFILEMAN_SETUP_ADMIN_PASSWORD
$previousMySql = $env:PHPFILEMAN_SETUP_MYSQL_PASSWORD
try {
    if (!$AddressOnly -and $Admin -and !$previousAdmin) {
        $password = Read-Host 'Senha inicial do administrador' -AsSecureString
        $env:PHPFILEMAN_SETUP_ADMIN_PASSWORD = [Net.NetworkCredential]::new('', $password).Password
    }
    if (!$AddressOnly -and $Driver -eq 'mysql' -and !$MySqlNoPassword -and $null -eq $previousMySql) {
        $password = Read-Host 'Senha MySQL' -AsSecureString
        $env:PHPFILEMAN_SETUP_MYSQL_PASSWORD = [Net.NetworkCredential]::new('', $password).Password
    }
    & $Php (Join-Path $PSScriptRoot 'install.php') @installerArgs
    $result = $LASTEXITCODE
} finally {
    $env:PHPFILEMAN_SETUP_ADMIN_PASSWORD = $previousAdmin
    $env:PHPFILEMAN_SETUP_MYSQL_PASSWORD = $previousMySql
}
exit $result
