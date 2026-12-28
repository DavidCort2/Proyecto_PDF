<?php
declare(strict_types=1);

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;

/** Un error que puede mostrarse al usuario sin exponer detalles del servidor. */
final class PdfMergeException extends RuntimeException
{
}

final class PdfMerger
{
    private ?string $qpdf;
    private string $temporaryDirectory;
    private array $temporaryFiles = [];

    public function __construct(?string $qpdf = null, ?string $temporaryDirectory = null)
    {
        $this->qpdf = $qpdf ?? self::findQpdf();
        $this->temporaryDirectory = $temporaryDirectory ?? sys_get_temp_dir();
    }

    public static function findQpdf(): ?string
    {
        $candidates = [];
        $configured = getenv('QPDF_BINARY');
        if (is_string($configured) && $configured !== '') {
            $candidates[] = $configured;
        }
        $savedPath = dirname(__DIR__) . '/.runtime/qpdf-path.txt';
        if (is_file($savedPath)) {
            $candidates[] = trim((string) file_get_contents($savedPath));
        }
        $name = PHP_OS_FAMILY === 'Windows' ? 'qpdf.exe' : 'qpdf';
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '') {
                $candidates[] = rtrim(trim($directory, '"'), '/\\') . DIRECTORY_SEPARATOR . $name;
            }
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** @param array<array{path: string, name: string}> $files */
    public function merge(array $files, string $outputPath): void
    {
        if ($files === []) {
            throw new PdfMergeException('No se recibieron documentos para unir.');
        }
        if ($this->qpdf && is_file($this->qpdf) && function_exists('proc_open')) {
            try {
                $this->mergeWithQpdf($files, $outputPath);
            } finally {
                $this->cleanTemporaryFiles();
            }
            return;
        }
        $pdf = new Fpdi();
        $pdf->SetAutoPageBreak(false);
        try {
            foreach ($files as $file) {
                try {
                    $pages = $this->openDocument($pdf, $file['path']);
                    for ($page = 1; $page <= $pages; $page++) {
                        $template = $pdf->importPage($page);
                        $size = $pdf->getTemplateSize($template);
                        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                        $pdf->useTemplate($template);
                    }
                } catch (Throwable $e) {
                    error_log('Unir PDF - fallo procesando ' . json_encode($file['name']) . ': ' . $e->getMessage());
                    $reason = $e instanceof PdfMergeException
                        ? $e->getMessage()
                        : 'No se pudo leer su estructura PDF. Comprueba que el documento se abra correctamente y vuelve a intentarlo.';
                    throw new PdfMergeException('Archivo "' . $file['name'] . '": ' . $reason, 0, $e);
                }
            }
            $pdf->Output('F', $outputPath);
        } finally {
            // En Windows hay que cerrar los lectores antes de borrar sus archivos.
            $pdf->cleanUp(true);
            $this->cleanTemporaryFiles();
        }
    }

    private function cleanTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }
        $this->temporaryFiles = [];
    }

    private function mergeWithQpdf(array $files, string $outputPath): void
    {
        $job = $this->temporaryFile('unir_trabajo_');
        // JSON evita el limite de longitud de comandos de Windows con miles de PDF.
        $settings = [
            'empty' => '',
            'outputFile' => $outputPath,
            'pages' => array_map(static fn(array $file): array => ['file' => $file['path'], 'range' => '1-z'], $files),
            'keepFilesOpen' => 'n',
            'objectStreams' => 'disable',
            'streamData' => 'preserve',
        ];
        if (file_put_contents($job, json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) === false) {
            throw new PdfMergeException('No se pudo preparar la unión en el disco temporal.');
        }
        [$exitCode, $details] = $this->runQpdf([$this->qpdf, '--job-json-file=' . $job]);
        clearstatcache(true, $outputPath);
        if (!in_array($exitCode, [0, 3], true) || !is_file($outputPath) || filesize($outputPath) === 0) {
            error_log('Unir PDF - qpdf (' . $exitCode . '): ' . trim($details));
            $prefix = '';
            foreach ($files as $file) {
                if (str_contains(str_replace('\\', '/', $details), str_replace('\\', '/', $file['path']))) {
                    $prefix = 'Archivo "' . $file['name'] . '": ';
                    break;
                }
            }
            $reason = stripos($details, 'invalid password') !== false
                ? 'Este PDF requiere una contraseña para abrirse. Guarda una copia sin contraseña antes de unirlo.'
                : 'No se pudo leer el PDF. Comprueba que esté completo y se abra correctamente.';
            throw new PdfMergeException($prefix . $reason);
        }
        if ($exitCode === 3) {
            error_log('Unir PDF - advertencia qpdf: ' . trim($details));
        }
    }

    private function openDocument(Fpdi $pdf, string $path): int
    {
        try {
            return $pdf->setSourceFile($path);
        } catch (CrossReferenceException $e) {
            if (!in_array($e->getCode(), [CrossReferenceException::COMPRESSED_XREF, CrossReferenceException::ENCRYPTED], true)) {
                throw $e;
            }
            if (!$this->qpdf || !is_file($this->qpdf)) {
                throw new PdfMergeException('Este PDF necesita el componente de compatibilidad qpdf. Cierra la aplicación y abre iniciar.bat para instalarlo.');
            }
            throw new PdfMergeException('El servidor no permite ejecutar el componente de compatibilidad PDF. Usa iniciar.bat o habilita proc_open en el servidor.');
        }
    }

    private function temporaryFile(string $prefix): string
    {
        $path = tempnam($this->temporaryDirectory, $prefix);
        if ($path === false) {
            throw new PdfMergeException('No se pudo crear un archivo temporal para procesar el PDF.');
        }
        $this->temporaryFiles[] = $path;
        return $path;
    }

    private function runQpdf(array $command): array
    {
        $diagnostics = $this->temporaryFile('unir_diagnostico_');
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $diagnostics, 'a'],
            2 => ['file', $diagnostics, 'a'],
        ];
        $process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true, 'create_no_window' => true]);
        if (!is_resource($process)) {
            throw new PdfMergeException('No se pudo iniciar qpdf. Vuelve a ejecutar iniciar.bat para comprobar la instalación.');
        }
        fclose($pipes[0]);
        $exitCode = -1;
        $deadline = microtime(true) + 540;
        try {
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }
                if (microtime(true) >= $deadline) {
                    proc_terminate($process);
                    throw new PdfMergeException('El PDF tardó demasiado en prepararse. Intenta procesar un grupo más pequeño.');
                }
                usleep(50000);
            } while (true);
        } finally {
            proc_close($process);
        }
        $details = (string) file_get_contents($diagnostics, false, null, 0, 16384);
        return [$exitCode, $details];
    }
}
