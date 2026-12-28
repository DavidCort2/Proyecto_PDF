#Requires -Version 5.1
param([string]$PythonPath, [string]$SevenZipPath)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$runtime = Join-Path $PSScriptRoot '.runtime'
$venvPython = Join-Path $runtime 'ocr-venv\Scripts\python.exe'
$tesseract = Join-Path $runtime 'tesseract'

function Get-VerifiedFile([string]$Url, [string]$Path, [string]$Hash) {
    if ((Test-Path -LiteralPath $Path) -and (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash -eq $Hash) { return }
    Write-Host "Descargando $Url"
    Invoke-WebRequest -UseBasicParsing -Uri $Url -OutFile $Path -TimeoutSec 180
    if ((Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash -ne $Hash) {
        throw "La descarga no supera la comprobacion SHA-256: $Path"
    }
}

try {
    if (-not [Environment]::Is64BitOperatingSystem) { throw 'OCR requiere Windows de 64 bits.' }
    New-Item -ItemType Directory -Force -Path $runtime | Out-Null
    if (-not $PythonPath) {
        $candidates = @()
        $command = Get-Command python.exe -ErrorAction SilentlyContinue
        if ($command -and $command.Source -notlike '*\WindowsApps\*') { $candidates += $command.Source }
        $candidates += @(Get-ChildItem -Path (Join-Path $env:LOCALAPPDATA 'Python\pythoncore-*\python.exe') -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName })
        $candidates += @(Get-ChildItem -Path (Join-Path $env:LOCALAPPDATA 'Programs\Python\Python*\python.exe') -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName })
        foreach ($candidate in $candidates) {
            & $candidate -c 'import sys; sys.exit(0 if sys.version_info >= (3,11) and sys.maxsize > 2**32 else 1)' 2>$null
            if ($LASTEXITCODE -eq 0) { $PythonPath = $candidate; break }
        }
    }
    if (-not $PythonPath) { throw 'Instala Python 3.11 o posterior de 64 bits desde python.org, o indica -PythonPath con su ruta.' }
    if (-not $SevenZipPath) {
        $command = Get-Command 7z.exe -ErrorAction SilentlyContinue
        $SevenZipPath = if ($command) { $command.Source } else { Join-Path $env:ProgramFiles '7-Zip\7z.exe' }
    }
    if (-not (Test-Path -LiteralPath $SevenZipPath)) { throw 'Instala 7-Zip o indica -SevenZipPath. Se usa para extraer Tesseract dentro del proyecto.' }
    Write-Host '[1/3] Preparando entorno Python aislado...'
    & $PythonPath -m venv (Join-Path $runtime 'ocr-venv')
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo preparar el entorno Python.' }
    & $venvPython -m pip install --disable-pip-version-check -r (Join-Path $PSScriptRoot 'requirements-ocr.txt')
    if ($LASTEXITCODE -ne 0) { throw 'No se pudieron instalar las dependencias OCR.' }

    Write-Host '[2/3] Preparando Tesseract y modelos de idioma...'
    $archive = Join-Path $runtime 'tesseract-setup.exe'
    # Hash del manifiesto oficial microsoft/winget-pkgs para Tesseract 5.5.3.
    Get-VerifiedFile 'https://github.com/tesseract-ocr/tesseract/releases/download/5.5.3/tesseract-ocr-w64-setup-5.5.3.20260724.exe' $archive 'BEE9E3434BD94FD65387D9BE28CD467A41F61B1275383B55B0F59A1331270AE4'
    if (-not (Test-Path -LiteralPath (Join-Path $tesseract 'tesseract.exe'))) {
        & $SevenZipPath x $archive ('-o' + $tesseract) -y | Out-Host
        if ($LASTEXITCODE -ne 0) { throw 'No se pudo extraer Tesseract.' }
    }
    $hashes = @{
        spa = '6F2E04D02774A18F01BED44B1111F2CD7F3BA7AC9DC4373CD3F898A40EA6B464'
        eng = '7D4322BD2A7749724879683FC3912CB542F19906C83BCC1A52132556427170B2'
    }
    foreach ($language in @('spa', 'eng')) {
        Get-VerifiedFile "https://raw.githubusercontent.com/tesseract-ocr/tessdata_fast/4.1.0/$language.traineddata" (Join-Path $tesseract "tessdata\$language.traineddata") $hashes[$language]
    }
    Write-Host '[3/3] Comprobando OCR...'
    $result = Join-Path $runtime 'ocr-check.json'
    & $venvPython (Join-Path $PSScriptRoot 'scripts\ocr-worker.py') --result $result --check
    if ($LASTEXITCODE -ne 0) { throw (Get-Content -LiteralPath $result -Raw -Encoding UTF8) }
    Write-Host 'OCR listo. Abre iniciar.bat y elige Convertir a PDF con OCR.'
} catch {
    Write-Host "ERROR: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
