<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/PdfMerger.php';
$directory = $argv[1];
foreach (['portrait' => 'P', 'landscape' => 'L'] as $name => $orientation) {
    $pdf = new FPDF($orientation, 'mm', 'A4');
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 14);
    $pdf->Cell(0, 12, 'Prueba ' . $name);
    $pdf->Output('F', $directory . '/' . $name . '.pdf');
}
$process = proc_open([PdfMerger::findQpdf(), '--object-streams=generate', $directory . '/portrait.pdf', $directory . '/compressed.pdf'], [
    1 => ['file', $directory . '/qpdf.log', 'w'], 2 => ['file', $directory . '/qpdf.log', 'a'],
], $pipes, null, null, ['bypass_shell' => true]);
if (!is_resource($process) || proc_close($process) !== 0) { throw new RuntimeException('No se pudieron generar las muestras.'); }
file_put_contents($directory . '/invalido.pdf', "%PDF-1.5\nArchivo incompleto\n");
