<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/PdfMerger.php';

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function qpdf(array $arguments): string
{
    $process = proc_open(array_merge([PdfMerger::findQpdf()], $arguments), [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, null, null, ['bypass_shell' => true]);
    check(is_resource($process), 'No se pudo ejecutar qpdf en la prueba.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    check($code === 0, 'qpdf: ' . $stderr);
    return trim($stdout);
}

function inspectPages(string $path, array $orientations): void
{
    $pdf = new Fpdi();
    try {
        check($pdf->setSourceFile($path) === count($orientations), 'El numero de paginas no coincide.');
        foreach ($orientations as $index => $orientation) {
            $size = $pdf->getTemplateSize($pdf->importPage($index + 1));
            check($size['orientation'] === $orientation, 'Orden u orientacion incorrectos.');
            $dimensions = $orientation === 'P' ? [210.0, 297.0] : [279.4, 215.9];
            check(abs($size['width'] - $dimensions[0]) < 0.1 && abs($size['height'] - $dimensions[1]) < 0.1,
                'Las dimensiones de la pagina cambiaron.');
        }
    } finally {
        $pdf->cleanUp(true);
    }
}

check(PdfMerger::findQpdf() !== null, 'Primero ejecuta iniciar.bat -InstallOnly.');
$runtime = realpath(dirname(__DIR__) . '/.runtime');
check($runtime !== false, 'Falta .runtime.');
$workdir = $runtime . '/regresion PDF & espacios ' . bin2hex(random_bytes(4));
check(mkdir($workdir), 'No se pudo crear la carpeta de prueba.');
$scratch = $workdir . '/temporales';
mkdir($scratch);
$output = $workdir . '/resultado.pdf';

try {
    $portrait = $workdir . '/vertical.pdf';
    $landscape = $workdir . '/horizontal.pdf';
    $compressed = $workdir . '/comprimido.pdf';
    $pdf = new FPDF('P', 'mm', 'A4');
    foreach ([1, 2] as $page) {
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 14);
        $pdf->Cell(0, 12, 'Pagina vertical ' . $page);
    }
    $pdf->Output('F', $portrait);
    $pdf = new FPDF('L', 'mm', 'Letter');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 14);
    $pdf->Cell(0, 12, 'Pagina horizontal');
    $pdf->Output('F', $landscape);
    qpdf(['--object-streams=generate', $portrait, $compressed]);

    $legacy = new Fpdi();
    $reproduced = false;
    try {
        $legacy->setSourceFile($compressed);
    } catch (CrossReferenceException $e) {
        $reproduced = $e->getCode() === CrossReferenceException::COMPRESSED_XREF;
    } finally {
        $legacy->cleanUp(true);
    }
    check($reproduced, 'La muestra no reproduce el error de compresion de FPDI.');

    $item = static fn(string $path): array => ['path' => $path, 'name' => basename($path)];
    $merger = new PdfMerger(null, $scratch);
    $merger->merge([$item($compressed), $item($landscape)], $output);
    inspectPages($output, ['P', 'P', 'L']);
    qpdf(['--check', $output]);
    check(glob($scratch . '/*') === [], 'Quedaron temporales tras una union correcta.');

    $merger->merge([$item($landscape), $item($compressed), $item($compressed)], $output);
    inspectPages($output, ['L', 'P', 'P', 'P', 'P']);
    check(glob($scratch . '/*') === [], 'Quedaron temporales tras repetir un PDF.');
    echo "OK: compresion moderna, orden, documentos repetidos, tamanos y orientaciones.\n";

    (new PdfMerger('', $scratch))->merge([$item($portrait), $item($landscape)], $output);
    inspectPages($output, ['P', 'P', 'L']);
    try {
        (new PdfMerger('', $scratch))->merge([$item($compressed)], $output);
        throw new RuntimeException('Debia informar que falta qpdf.');
    } catch (PdfMergeException $e) {
        check(strpos($e->getMessage(), 'iniciar.bat') !== false, 'Falta una instruccion para instalar qpdf.');
    }
    echo "OK: PDF clasicos sin qpdf y mensaje claro si falta el componente.\n";

    $encrypted = $workdir . '/con-clave.pdf';
    qpdf([$portrait, '--encrypt', 'clave-prueba', 'propietario-prueba', '256', '--', $encrypted]);
    try {
        $merger->merge([$item($landscape), $item($encrypted)], $output);
        throw new RuntimeException('Debia rechazar el documento que requiere clave.');
    } catch (PdfMergeException $e) {
        check(strpos($e->getMessage(), 'requiere una contraseña') !== false, 'Mensaje incorrecto para PDF con clave.');
    }
    check(glob($scratch . '/*') === [], 'Quedaron temporales despues del error.');

    $openEncrypted = $workdir . '/cifrado-sin-clave-apertura.pdf';
    // La cadena vacia se envia directamente a proc_open, sin un shell intermedio.
    qpdf([$portrait, '--encrypt', '', 'propietario-prueba', '256', '--', $openEncrypted]);
    $merger->merge([$item($openEncrypted), $item($landscape)], $output);
    inspectPages($output, ['P', 'P', 'L']);
    echo "OK: cifrado sin clave de apertura, rechazo de contrasena y limpieza tras errores.\n";

    $broken = $workdir . '/invalido.pdf';
    file_put_contents($broken, "%PDF-1.5\nDocumento incompleto\n");
    try {
        $merger->merge([$item($compressed), $item($broken)], $output);
        throw new RuntimeException('Debia rechazar el PDF incompleto.');
    } catch (PdfMergeException $e) {
        check(strpos($e->getMessage(), 'invalido.pdf') !== false, 'El error debe identificar el archivo.');
    }
    check(glob($scratch . '/*') === [], 'Quedaron temporales al fallar el segundo PDF.');
    echo "OK: errores en documentos posteriores no dejan copias temporales.\n";

    if (isset($argv[1])) {
        $original = realpath($argv[1]);
        check($original !== false, 'No se encontro el PDF indicado.');
        $hash = hash_file('sha256', $original);
        $expectedPages = (int) qpdf(['--show-npages', $original]) + 1;
        $merger->merge([$item($original), $item($landscape)], $output);
        check((int) qpdf(['--show-npages', $output]) === $expectedPages, 'No se incluyeron todas las paginas del PDF real.');
        qpdf(['--check', $output]);
        check(hash_file('sha256', $original) === $hash, 'El original fue modificado.');
        check(glob($scratch . '/*') === [], 'Quedaron temporales con el PDF real.');
        echo "OK: documento real unido; $expectedPages paginas en la salida, original intacto.\n";
    }
} finally {
    // Solo se borran archivos generados dentro de esta carpeta aleatoria de pruebas.
    $resolved = realpath($workdir);
    check($resolved !== false && str_starts_with($resolved, $runtime . DIRECTORY_SEPARATOR), 'Ruta de limpieza fuera de .runtime.');
    foreach (glob($scratch . '/*') as $path) {
        if (is_file($path)) { unlink($path); }
    }
    rmdir($scratch);
    foreach (glob($workdir . '/*') as $path) {
        if (is_file($path)) { unlink($path); }
    }
    rmdir($workdir);
}
