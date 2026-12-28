#Requires -Version 5.1
param(
    [ValidateRange(1024, 65515)]
    [int]$Port = 8000,
    [switch]$NoBrowser,
    [switch]$InstallOnly,
    [switch]$PortablePhp,
    [switch]$Ocr
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$runtimeDir = Join-Path $PSScriptRoot '.runtime'
$portableDir = Join-Path $runtimeDir 'php'
$phpIni = Join-Path $runtimeDir 'php.ini'

function Get-Download([string]$Url, [string]$Destination) {
    Write-Host "Descargando: $Url"
    try {
        Invoke-WebRequest -Uri $Url -OutFile $Destination -UseBasicParsing -TimeoutSec 180
    } catch {
        throw "No se pudo descargar $Url. Revisa la conexion a internet. $($_.Exception.Message)"
    }
}

function Assert-Hash([string]$Path, [string]$Expected) {
    if ($Expected -notmatch '^[a-fA-F0-9]{64}$' -or
        (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash -ne $Expected) {
        throw "La descarga no paso la comprobacion SHA-256: $Path. Vuelve a intentarlo."
    }
}

function Get-PhpOptions([string]$Executable) {
    $extDir = (Join-Path (Split-Path -Parent $Executable) 'ext').Replace('\', '/')
    # Un INI evita que PowerShell quite comillas de rutas con espacios o &.
    $probeIni = Join-Path $runtimeDir 'php-probe.ini'
    $settings = @(
        ('extension_dir="' + $extDir + '"'),
        'extension=gd', 'extension=openssl', 'extension=zip',
        'extension=mbstring', 'extension=curl'
    ) -join "`r`n"
    [IO.File]::WriteAllText($probeIni, $settings, (New-Object Text.UTF8Encoding($false)))
    @('-c', $probeIni)
}

function Test-Php([string]$Executable) {
    if (-not (Test-Path -LiteralPath $Executable -PathType Leaf)) { return $false }
    $ErrorActionPreference = 'Continue'
    try {
        $options = @(Get-PhpOptions $Executable)
        # FPDI admite actualmente PHP 8.0 hasta 8.6.
        $null = & $Executable @options -r 'exit(PHP_VERSION_ID >= 80000 && PHP_VERSION_ID < 80700 ? 0 : 1);' 2>&1
        if ($LASTEXITCODE -ne 0) { return $false }
        $modules = @(& $Executable @options -m 2>&1)
        if ($LASTEXITCODE -ne 0) { return $false }
        foreach ($module in @('gd', 'openssl', 'zip', 'mbstring', 'curl', 'zlib', 'Phar', 'filter', 'iconv')) {
            if ($modules -notcontains $module) { return $false }
        }
        return $true
    } catch { return $false }
}

function Install-VisualCpp([string]$Architecture) {
    Write-Host 'Preparando Microsoft Visual C++. Windows puede pedir permiso de administrador.'
    $installer = Join-Path $runtimeDir "vc_redist.$Architecture.exe"
    Get-Download "https://aka.ms/vc14/vc_redist.$Architecture.exe" $installer
    $signature = Get-AuthenticodeSignature -LiteralPath $installer
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Subject -notmatch 'O=Microsoft Corporation,') {
        throw 'No se pudo verificar la firma de Microsoft del instalador Visual C++.'
    }
    $process = Start-Process -FilePath $installer -ArgumentList '/install', '/quiet', '/norestart' `
        -Verb RunAs -WindowStyle Hidden -Wait -PassThru
    if ($process.ExitCode -in @(3010, 1641)) {
        throw 'Visual C++ se instalo. Reinicia Windows y vuelve a abrir iniciar.bat.'
    }
    if ($process.ExitCode -notin @(0, 1638)) {
        throw "Visual C++ no pudo instalarse (codigo $($process.ExitCode))."
    }
}

function Install-PortablePhp {
    $architecture = if ([Environment]::Is64BitOperatingSystem) { 'x64' } else { 'x86' }
    $baseUrl = 'https://downloads.php.net/~windows/releases'
    $metadataPath = Join-Path $runtimeDir 'php-releases.json'
    Get-Download "$baseUrl/releases.json" $metadataPath
    $releases = Get-Content -LiteralPath $metadataPath -Raw | ConvertFrom-Json
    $build = $releases.'8.4'.PSObject.Properties |
        Where-Object { $_.Name -match "^nts-vs\d+-$architecture`$" } |
        Select-Object -First 1
    if (-not $build -or $build.Value.zip.path -notmatch '^php-8\.4\.[\d-]+-nts-Win32-vs\d+-(x64|x86)\.zip$') {
        throw 'No se encontro una descarga compatible de PHP 8.4 en el sitio oficial.'
    }
    $package = $build.Value.zip
    $archive = Join-Path $runtimeDir 'php.zip'
    Get-Download "$baseUrl/$($package.path)" $archive
    Assert-Hash $archive $package.sha256
    Write-Host 'Extrayendo PHP portable...'
    Expand-Archive -LiteralPath $archive -DestinationPath $portableDir -Force

    $vc = Get-ItemProperty -LiteralPath "HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\$architecture" -ErrorAction SilentlyContinue
    $installedRuntime = $false
    if (-not $vc -or $vc.Installed -ne 1) {
        Install-VisualCpp $architecture
        $installedRuntime = $true
    }
    $executable = Join-Path $portableDir 'php.exe'
    if (-not (Test-Php $executable)) {
        # Solo repara Visual C++ cuando el ejecutable falla incluso sin extensiones.
        $null = & $executable -n -v
        if ($LASTEXITCODE -ne 0 -and -not $installedRuntime) { Install-VisualCpp $architecture }
        if (-not (Test-Php $executable)) {
            throw 'PHP no pudo ejecutarse con sus extensiones. Revisa los requisitos de Windows indicados en el README.'
        }
    }
    return $executable
}

function Get-Composer {
    $localComposer = Join-Path $runtimeDir 'composer.phar'
    $localHash = Join-Path $runtimeDir 'composer.phar.sha256'
    if ((Test-Path -LiteralPath $localComposer) -and (Test-Path -LiteralPath $localHash)) {
        try {
            Assert-Hash $localComposer (Get-Content -LiteralPath $localHash -Raw).Trim()
            return $localComposer
        } catch {
            Write-Host 'La copia local de Composer esta incompleta. Se descargara de nuevo.'
        }
    }

    $candidates = @()
    if (-not $PortablePhp) {
        $command = Get-Command composer -ErrorAction SilentlyContinue
        if ($command) { $candidates += Join-Path (Split-Path -Parent $command.Source) 'composer.phar' }
        if ($env:LOCALAPPDATA) { $candidates += Join-Path $env:LOCALAPPDATA 'ComposerSetup\bin\composer.phar' }
        if ($env:ProgramData) { $candidates += Join-Path $env:ProgramData 'ComposerSetup\bin\composer.phar' }
    }
    foreach ($candidate in ($candidates | Select-Object -Unique)) {
        if (Test-Path -LiteralPath $candidate -PathType Leaf) {
            return $candidate
        }
    }

    Get-Download 'https://getcomposer.org/download/latest-stable/composer.phar' $localComposer
    Get-Download 'https://getcomposer.org/download/latest-stable/composer.phar.sha256' $localHash
    Assert-Hash $localComposer (Get-Content -LiteralPath $localHash -Raw).Trim()
    return $localComposer
}

function Install-Qpdf {
    $qpdfDir = Join-Path $runtimeDir 'qpdf'
    $savedPath = Join-Path $runtimeDir 'qpdf-path.txt'
    $candidates = @()
    if (Test-Path -LiteralPath $savedPath) {
        $candidates += (Get-Content -LiteralPath $savedPath -Raw -Encoding UTF8).Trim()
    }
    if ($env:QPDF_BINARY) { $candidates += $env:QPDF_BINARY }
    $command = Get-Command qpdf.exe -ErrorAction SilentlyContinue
    if ($command) { $candidates += $command.Source }
    if (Test-Path -LiteralPath $qpdfDir) {
        $candidates += @(Get-ChildItem -LiteralPath $qpdfDir -Filter qpdf.exe -File -Recurse | ForEach-Object { $_.FullName })
    }
    foreach ($candidate in ($candidates | Select-Object -Unique)) {
        if (Test-Path -LiteralPath $candidate -PathType Leaf) {
            $null = & $candidate --version
            if ($LASTEXITCODE -eq 0) {
                [IO.File]::WriteAllText($savedPath, $candidate, (New-Object Text.UTF8Encoding($false)))
                return $candidate
            }
        }
    }

    # Version y hashes oficiales: https://github.com/qpdf/qpdf/releases/tag/v12.4.2
    $version = '12.4.2'
    if ([Environment]::Is64BitOperatingSystem) {
        $build = 'mingw64'
        $sha256 = '773d2fa0c7d161e2271430734338e560a07b25d0edf11ceee8e53de435012766'
    } else {
        $build = 'mingw32'
        $sha256 = '6af53218eec293debb21e8036a95dfda0d690eef09f2f9023a22db0e3ad061fa'
    }
    $archive = Join-Path $runtimeDir "qpdf-$version-$build.zip"
    if (-not (Test-Path -LiteralPath $archive) -or (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ne $sha256) {
        Get-Download "https://github.com/qpdf/qpdf/releases/download/v$version/qpdf-$version-$build.zip" $archive
    }
    Assert-Hash $archive $sha256
    Write-Host 'Extrayendo el componente de compatibilidad PDF...'
    Expand-Archive -LiteralPath $archive -DestinationPath $qpdfDir -Force
    $executable = Get-ChildItem -LiteralPath $qpdfDir -Filter qpdf.exe -File -Recurse | Select-Object -First 1
    if (-not $executable) { throw 'La descarga de qpdf no contiene el ejecutable esperado.' }
    & $executable.FullName --version | Out-Host
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo iniciar el componente de compatibilidad PDF.' }
    [IO.File]::WriteAllText($savedPath, $executable.FullName, (New-Object Text.UTF8Encoding($false)))
    return $executable.FullName
}

try {
    Push-Location -LiteralPath $PSScriptRoot
    foreach ($file in @('index.php', 'src\PdfMerger.php', 'src\PdfOcr.php', 'src\UploadJobs.php', 'assets\app.js', 'router.php', 'composer.json', 'composer.lock', 'iniciar.ps1', 'scripts\ocr-worker.py')) {
        if (-not (Test-Path -LiteralPath (Join-Path $PSScriptRoot $file))) {
            throw "Falta $file. Extrae la carpeta completa del proyecto antes de abrir iniciar.bat."
        }
    }
    $tempDir = Join-Path $runtimeDir 'tmp'
    New-Item -ItemType Directory -Force -Path $tempDir | Out-Null
    $env:PHP_INI_SCAN_DIR = ''

    Write-Host '[1/4] Comprobando PHP y extensiones...'
    $candidates = @(Join-Path $portableDir 'php.exe')
    if (-not $PortablePhp) {
        $command = Get-Command php.exe -ErrorAction SilentlyContinue
        if ($command) { $candidates += $command.Source }
        $candidates += 'C:\xampp\php\php.exe'
    }
    $phpPath = $null
    foreach ($candidate in ($candidates | Select-Object -Unique)) {
        if (Test-Php $candidate) { $phpPath = $candidate; break }
    }
    if (-not $phpPath) { $phpPath = Install-PortablePhp }
    Write-Host "PHP: $phpPath"

    $extDir = (Join-Path (Split-Path -Parent $phpPath) 'ext').Replace('\', '/')
    $iniTemp = $tempDir.Replace('\', '/')
    $iniContent = @"
; Generado por preparar.ps1. No modifica el PHP del sistema.
extension_dir="$extDir"
extension=gd
extension=openssl
extension=zip
extension=mbstring
extension=curl
upload_tmp_dir="$iniTemp"
sys_temp_dir="$iniTemp"
upload_max_filesize=64M
post_max_size=512M
max_file_uploads=200
memory_limit=1024M
max_execution_time=600
max_input_time=300
date.timezone=UTC
"@
    # Sin BOM: php.ini tambien admite rutas con caracteres no ASCII.
    [IO.File]::WriteAllText($phpIni, $iniContent, (New-Object Text.UTF8Encoding($false)))
    [IO.File]::WriteAllText((Join-Path $runtimeDir 'php-path.txt'), $phpPath, (New-Object Text.UTF8Encoding($false)))

    Write-Host '[2/4] Comprobando e instalando las bibliotecas PDF...'
    $env:COMPOSER_HOME = Join-Path $runtimeDir 'composer-home'
    $env:COMPOSER_CACHE_DIR = Join-Path $runtimeDir 'composer-cache'
    $env:PHP_INI_SCAN_DIR = ''
    $env:PATH = (Split-Path -Parent $phpPath) + ';' + $env:PATH
    $statePath = Join-Path $runtimeDir 'dependencies.sha256'
    $fingerprint = (Get-FileHash -LiteralPath 'composer.json' -Algorithm SHA256).Hash +
        (Get-FileHash -LiteralPath 'composer.lock' -Algorithm SHA256).Hash
    $ready = $false
    if ((Test-Path -LiteralPath $statePath) -and (Test-Path -LiteralPath 'vendor\autoload.php') -and
        (Get-Content -LiteralPath $statePath -Raw).Trim() -eq $fingerprint) {
        & $phpPath -c $phpIni -r "require 'vendor/autoload.php'; exit(class_exists('FPDF') && class_exists('setasign\Fpdi\Fpdi') ? 0 : 1);"
        $ready = $LASTEXITCODE -eq 0
    }
    if ($ready) {
        Write-Host 'Las bibliotecas ya estan listas; no se necesitan descargas.'
    } else {
        $composer = Get-Composer
        & $phpPath -c $phpIni $composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
        if ($LASTEXITCODE -ne 0) { throw 'Composer no pudo instalar las bibliotecas. Revisa el mensaje anterior.' }
        & $phpPath -c $phpIni $composer check-platform-reqs --no-dev
        if ($LASTEXITCODE -ne 0) { throw 'PHP no cumple los requisitos de las bibliotecas instaladas.' }
        Set-Content -LiteralPath $statePath -Value $fingerprint -Encoding ASCII
    }
    Write-Host '[3/4] Comprobando compatibilidad con PDF comprimidos...'
    $qpdfPath = Install-Qpdf
    Write-Host "qpdf: $qpdfPath"
    if ($Ocr) {
        & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'preparar-ocr.ps1')
        if ($LASTEXITCODE -ne 0) { throw 'No se pudo preparar OCR. Revisa los requisitos de preparar-ocr.ps1.' }
    }
    if ($InstallOnly) {
        Write-Host 'Instalacion terminada. Abre iniciar.bat para usar la aplicacion.'
        exit 0
    }

    Write-Host '[4/4] Iniciando la aplicacion...'
    # Evita interferir con otros servidores; prueba hasta 20 puertos siguientes.
    $selectedPort = $null
    $usedPorts = @([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners() |
        ForEach-Object { $_.Port })
    foreach ($candidatePort in $Port..($Port + 20)) {
        if ($usedPorts -contains $candidatePort) { continue }
        $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $candidatePort)
        try { $listener.Start(); $selectedPort = $candidatePort; break }
        catch [Net.Sockets.SocketException] { continue }
        finally { $listener.Stop() }
    }
    if (-not $selectedPort) { throw 'No se encontro un puerto disponible. Cierra otra instancia o usa -Port 9000.' }
    & (Join-Path $PSScriptRoot 'iniciar.ps1') -Port $selectedPort -PhpPath $phpPath -PhpIni $phpIni -OpenBrowser:(-not $NoBrowser)
    exit $LASTEXITCODE
} catch {
    Write-Host "`nERROR: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
} finally {
    Pop-Location
}
