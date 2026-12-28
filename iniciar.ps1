param(
    [ValidateRange(1024, 65535)]
    [int]$Port = 8000,
    [switch]$Background,
    [switch]$OpenBrowser,
    [string]$PhpPath,
    [string]$PhpIni
)

$ErrorActionPreference = 'Stop'
$runtimeDir = Join-Path $PSScriptRoot '.runtime'
if (-not $PhpPath) {
    $savedPath = Join-Path $runtimeDir 'php-path.txt'
    if (Test-Path -LiteralPath $savedPath) {
        $PhpPath = (Get-Content -LiteralPath $savedPath -Raw -Encoding UTF8).Trim()
        if (-not $PhpIni) { $PhpIni = Join-Path $runtimeDir 'php.ini' }
    } else {
        $phpCommand = Get-Command php -ErrorAction SilentlyContinue
        $PhpPath = if ($phpCommand) { $phpCommand.Source } else { 'C:\xampp\php\php.exe' }
    }
}

if (-not (Test-Path -LiteralPath $phpPath)) {
    throw 'No se encontro PHP. Instala XAMPP o agrega PHP al PATH.'
}
if (-not (Test-Path -LiteralPath (Join-Path $PSScriptRoot 'vendor\autoload.php'))) {
    throw 'Faltan las bibliotecas PDF. Ejecuta composer install primero.'
}

$tempDir = Join-Path $runtimeDir 'tmp'
New-Item -ItemType Directory -Force -Path $tempDir | Out-Null

$phpArgs = @()
if ($PhpIni) {
    if (-not (Test-Path -LiteralPath $PhpIni)) { throw 'Falta la configuracion PHP. Abre iniciar.bat.' }
    $phpArgs += @('-c', $PhpIni)
    $env:PHP_INI_SCAN_DIR = ''
}
$modules = & $phpPath @phpArgs -m
if ($LASTEXITCODE -ne 0) { throw 'No fue posible iniciar PHP.' }
if ($modules -notcontains 'gd') { $phpArgs += @('-d', 'extension=gd') }
$phpArgs += @(
    '-d', 'upload_max_filesize=64M',
    '-d', 'post_max_size=512M',
    '-d', 'max_file_uploads=200',
    '-d', 'memory_limit=1024M',
    '-d', 'max_execution_time=600',
    '-d', 'max_input_time=300',
    '-S', "127.0.0.1:$Port",
    '-t', $PSScriptRoot,
    (Join-Path $PSScriptRoot 'router.php')
)

if ($Background) {
    # Start-Process une los argumentos: conserva las comillas de la ruta.
    $phpArgs[-2] = '"' + $PSScriptRoot + '"'
    $phpArgs[-1] = '"' + (Join-Path $PSScriptRoot 'router.php') + '"'
    if ($PhpIni) { $phpArgs[1] = '"' + $PhpIni + '"' }
    $server = Start-Process -FilePath $phpPath -ArgumentList $phpArgs `
        -WorkingDirectory $PSScriptRoot -WindowStyle Hidden -PassThru `
        -RedirectStandardOutput (Join-Path $runtimeDir "server-$Port.out.log") `
        -RedirectStandardError (Join-Path $runtimeDir "server-$Port.err.log")
    Start-Sleep -Milliseconds 500
    if ($server.HasExited) {
        throw "El servidor no pudo iniciar. Revisa .runtime\server-$Port.err.log."
    }
    Write-Output "Servidor: http://127.0.0.1:$Port (PID $($server.Id))"
    Write-Output "Para detenerlo: Stop-Process -Id $($server.Id)"
    if ($OpenBrowser) { Start-Process "http://127.0.0.1:$Port" }
} else {
    $url = "http://127.0.0.1:$Port"
    Write-Output "Abre $url. Manten esta ventana abierta. Para detenerlo, presiona Ctrl+C."
    $browserJob = $null
    if ($OpenBrowser) {
        # Espera a que PHP responda antes de abrir la pagina en el navegador.
        $browserJob = Start-Job -ArgumentList $url -ScriptBlock {
            param($address)
            for ($attempt = 0; $attempt -lt 40; $attempt++) {
                try {
                    $response = Invoke-WebRequest -Uri $address -UseBasicParsing -Proxy $null -TimeoutSec 1
                    if ($response.StatusCode -eq 200) {
                        Start-Process $address
                        return
                    }
                } catch { }
                Start-Sleep -Milliseconds 250
            }
        }
    }
    try {
        & $phpPath @phpArgs
        $serverExitCode = $LASTEXITCODE
    } finally {
        if ($browserJob) {
            Stop-Job -Job $browserJob
            Remove-Job -Job $browserJob -Force
        }
    }
    exit $serverExitCode
}
