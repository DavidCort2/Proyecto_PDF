<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/PdfMerger.php';
require dirname(__DIR__) . '/src/UploadJobs.php';

function ensure(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

$runtime = realpath(dirname(__DIR__) . '/.runtime');
$previous = getenv('OCR_PYTHON');
try {
    putenv('OCR_PYTHON=' . $runtime . '/inexistente-python.exe');
    ensure(!(new PdfOcr())->availability()['available'], 'Debe detectar que Python no existe.');
    try {
        (new PdfOcr())->convert('inexistente.pdf', $runtime . '/no-debe-existir.pdf', 'spa');
        throw new LogicException('Debía informar que falta OCR.');
    } catch (RuntimeException $e) {
        ensure($e->getCode() === 503, 'Falta OCR debe devolver 503.');
    }
    try {
        PdfOcr::validateLanguage('spa --force-ocr');
        throw new LogicException('Debía rechazar el idioma.');
    } catch (RuntimeException $e) {
        ensure($e->getCode() === 422, 'Idioma inválido debe devolver 422.');
    }
} finally {
    putenv($previous === false ? 'OCR_PYTHON' : 'OCR_PYTHON=' . $previous);
}
echo "OK: ausencia de OCR y validacion de idiomas.\n";

$work = $runtime . '/ocr-errors-' . bin2hex(random_bytes(4));
$jobs = new UploadJobs($work);
$token = $jobs->create(2);
$directory = $work . '/' . $token;
$input = $directory . '/entrada.pdf';
$output = $directory . '/resultado.pdf';
try {
    $source = $runtime . '/ocr-fixtures/escaneado-es.pdf';
    ensure(is_file($source), 'Primero genera las muestras con tests/ocr.py --fixtures-only.');
    (new PdfMerger(null, $directory))->merge(array_fill(0, 30, ['path' => $source, 'name' => 'escaneo.pdf']), $input);
    $started = microtime(true);
    try {
        (new PdfOcr())->convert($input, $output, 'spa', 2);
        throw new LogicException('El OCR debía superar el límite de dos segundos.');
    } catch (RuntimeException $e) {
        ensure($e->getCode() === 422 && str_contains($e->getMessage(), 'tiempo'), 'Debe informar del timeout: ' . $e->getMessage());
    }
    ensure(microtime(true) - $started < 15, 'El timeout no detuvo el proceso a tiempo.');
    ensure(!is_file($output), 'No debe conservar un PDF parcial.');
    $jobs->delete($token);
    ensure(!is_dir($directory), 'La limpieza dejó temporales del OCR interrumpido.');
    echo "OK: timeout real, salida parcial eliminada y limpieza de temporales anidados.\n";
} finally {
    $jobs->delete($token);
    ensure(dirname((string) realpath($work)) === $runtime, 'Limpieza fuera de .runtime.');
    @unlink($work . '/.htaccess');
    @rmdir($work);
}
