<?php
declare(strict_types=1);

/** OCR local: PHP administra la carga y Python ejecuta OCRmyPDF/Tesseract. */
final class PdfOcr
{
    public const LANGUAGES = ['spa', 'eng', 'spa+eng'];
    public const MAX_FILES = 5000;
    // Límite por documento, no por cola.
    public const MAX_BYTES = 268435456;

    private static function python(): ?string
    {
        $configured = getenv('OCR_PYTHON');
        $local = dirname(__DIR__) . '/.runtime/ocr-venv/' . (PHP_OS_FAMILY === 'Windows' ? 'Scripts/python.exe' : 'bin/python');
        $path = is_string($configured) && $configured !== '' ? $configured : $local;
        return is_file($path) && is_executable($path) ? $path : null;
    }

    public static function validateLanguage(string $language): void
    {
        if (!in_array($language, self::LANGUAGES, true)) {
            throw new RuntimeException('Selecciona español, inglés o español e inglés para el OCR.', 422);
        }
    }

    public function availability(): array
    {
        if (!self::python() || !function_exists('proc_open')) {
            return ['available' => false, 'languages' => [], 'message' => 'OCR pendiente de instalación. Ejecuta preparar-ocr.ps1 y vuelve a comprobar.'];
        }
        try {
            $result = $this->run(['--check'], sys_get_temp_dir(), 20);
            return ['available' => true, 'languages' => $result['languages'], 'message' => 'OCR local disponible.'];
        } catch (RuntimeException $e) {
            return ['available' => false, 'languages' => [], 'message' => $e->getMessage()];
        }
    }

    public function convert(string $input, string $output, string $language, int $timeout = 480): array
    {
        self::validateLanguage($language);
        try {
            $result = $this->run([$input, $output, $language], dirname($output), $timeout);
            clearstatcache(true, $output);
            if (!is_file($output) || filesize($output) === 0) {
                throw new RuntimeException('El motor OCR no generó un PDF válido.', 422);
            }
            return $result;
        } catch (Throwable $e) {
            @unlink($output);
            throw $e;
        }
    }

    private function run(array $arguments, string $directory, int $timeout): array
    {
        $python = self::python();
        if (!$python || !function_exists('proc_open')) {
            throw new RuntimeException('OCR no está instalado o PHP no permite ejecutarlo. Ejecuta preparar-ocr.ps1 y habilita proc_open.', 503);
        }
        $log = tempnam($directory, 'ocr_log_');
        $resultFile = tempnam($directory, 'ocr_result_');
        if ($log === false || $resultFile === false) {
            if ($log !== false) { @unlink($log); }
            if ($resultFile !== false) { @unlink($resultFile); }
            throw new RuntimeException('No se pudo reservar espacio para OCR.', 507);
        }
        $process = null;
        try {
            $command = array_merge([$python, dirname(__DIR__) . '/scripts/ocr-worker.py', '--result', $resultFile], $arguments);
            $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes,
                null, null, ['bypass_shell' => true, 'create_no_window' => true]);
            if (!is_resource($process)) { throw new RuntimeException('No se pudo iniciar OCR. Ejecuta preparar-ocr.ps1.', 503); }
            fclose($pipes[0]);
            $deadline = microtime(true) + max(1, $timeout);
            do {
                $status = proc_get_status($process);
                if (!$status['running']) { break; }
                if (microtime(true) >= $deadline) {
                    // OCRmyPDF crea procesos hijos: detener el árbol evita tareas huérfanas.
                    if (PHP_OS_FAMILY === 'Windows') {
                        $killer = @proc_open([(getenv('SystemRoot') ?: 'C:/Windows') . '/System32/taskkill.exe', '/PID', (string) $status['pid'], '/T', '/F'],
                            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $unused, null, null,
                            ['bypass_shell' => true, 'create_no_window' => true]);
                        if (is_resource($killer)) { proc_close($killer); }
                    } elseif (function_exists('posix_kill')) {
                        // El worker crea su propio grupo en POSIX.
                        @posix_kill(-$status['pid'], 9);
                    }
                    proc_terminate($process);
                    throw new RuntimeException('El OCR superó el tiempo disponible. Divide el PDF en documentos más pequeños.', 422);
                }
                usleep(100000);
            } while (true);
            $result = json_decode((string) file_get_contents($resultFile), true);
            if ($status['exitcode'] !== 0 || !is_array($result) || isset($result['error'])) {
                error_log('OCR: ' . (string) file_get_contents($log, false, null, 0, 16384));
                throw new RuntimeException($result['error'] ?? 'No se pudo ejecutar OCR. Comprueba la instalación con preparar-ocr.ps1.', (int) ($result['status'] ?? 503));
            }
            return $result;
        } finally {
            if (is_resource($process)) { proc_close($process); }
            @unlink($log);
            @unlink($resultFile);
        }
    }
}
