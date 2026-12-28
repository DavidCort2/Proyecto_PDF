<?php
declare(strict_types=1);
require_once __DIR__ . '/PdfOcr.php';
require_once __DIR__ . '/OcrResults.php';

/** Cargas temporales de unión y colas OCR; no mantiene sesiones bloqueadas entre peticiones. */
final class UploadJobs
{
    public const MAX_FILES = 5000;
    public const MAX_BYTES = 2147483648;
    public const LIFETIME = 3600;
    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? sys_get_temp_dir() . '/unir_pdf_jobs';
        if (!is_dir($this->root) && !@mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new RuntimeException('No se pudo crear la carpeta temporal. Comprueba el espacio disponible.', 500);
        }
        $this->root = (string) realpath($this->root);
        if (!is_file($this->root . '/.htaccess')) {
            file_put_contents($this->root . '/.htaccess', "Require all denied\n");
        }
    }

    public function create(int $expected, string $operation = 'merge', string $language = 'spa'): string
    {
        if (!in_array($operation, ['merge', 'ocr'], true)) {
            throw new RuntimeException('Operación no válida.', 422);
        }
        $minimum = $operation === 'ocr' ? 1 : 2;
        $maximum = $operation === 'ocr' ? PdfOcr::MAX_FILES : self::MAX_FILES;
        if ($expected < $minimum || $expected > $maximum) {
            throw new RuntimeException('Selecciona entre ' . $minimum . ' y ' . $maximum . ' PDF para esta operación.', 422);
        }
        if ($operation === 'ocr') {
            PdfOcr::validateLanguage($language);
            $ocr = (new PdfOcr())->availability();
            if (!$ocr['available']) { throw new RuntimeException($ocr['message'], 503); }
            if (array_diff(explode('+', $language), $ocr['languages']) !== []) {
                throw new RuntimeException('Falta el idioma seleccionado. Ejecuta preparar-ocr.ps1.', 503);
            }
        }
        $this->collectExpired();
        $token = bin2hex(random_bytes(24));
        $directory = $this->root . '/' . $token;
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('No se pudo reservar espacio temporal.', 500);
        }
        $state = ['expected' => $expected, 'files' => [], 'bytes' => 0, 'state' => 'uploading',
            'operation' => $operation, 'language' => $language];
        if ($operation === 'ocr') {
            $state['folder'] = OcrResults::create($token);
            $state['completed'] = 0;
        }
        $this->save($directory, $state);
        return $token;
    }

    /** @param array<array{path: string, name: string, size: int}> $files */
    public function upload(string $token, int $offset, array $files): array
    {
        return $this->locked($token, function (string $directory) use ($offset, $files): array {
            $state = $this->read($directory);
            if ($state['state'] !== 'uploading' || $offset !== count($state['files'])) {
                throw new RuntimeException('La carga quedó fuera de orden. Consulta el estado o vuelve a iniciar la operación.', 409);
            }
            $bytes = array_sum(array_column($files, 'size'));
            if ($files === [] || count($files) + $offset > $state['expected']) {
                throw new RuntimeException('La cantidad de archivos recibidos no coincide con la selección.', 422);
            }
            $ocr = ($state['operation'] ?? 'merge') === 'ocr';
            if ($ocr && (count($files) !== 1 || $offset !== $state['completed'])) {
                throw new RuntimeException('La cola OCR recibe un archivo a la vez. Procesa el pendiente antes de cargar el siguiente.', 409);
            }
            if (($ocr && $bytes > PdfOcr::MAX_BYTES) || (!$ocr && $state['bytes'] + $bytes > self::MAX_BYTES)) {
                throw new RuntimeException('La selección supera el límite de tamaño para esta operación.', 413);
            }
            $free = disk_free_space($directory);
            if ($free !== false && $free < $bytes * 2 + 16777216) {
                throw new RuntimeException('No queda suficiente espacio en el disco temporal.', 507);
            }
            $moved = [];
            try {
                foreach ($files as $index => $file) {
                    $name = sprintf('%06d.pdf', $offset + $index);
                    $destination = $directory . '/' . $name;
                    if (!move_uploaded_file($file['path'], $destination)) {
                        throw new RuntimeException('No se pudo guardar la carga temporal. Revisa el espacio en disco.', 500);
                    }
                    $moved[] = $destination;
                    $state['files'][] = ['path' => $name, 'name' => $file['name'], 'status' => 'pending'];
                }
                $state['bytes'] += $bytes;
                $this->save($directory, $state);
            } catch (Throwable $e) {
                foreach ($moved as $path) { @unlink($path); }
                throw $e;
            }
            return ['uploaded' => count($state['files']), 'bytes' => $state['bytes']];
        });
    }

    public function merge(string $token): array
    {
        return $this->locked($token, function (string $directory): array {
            $state = $this->read($directory);
            if (($state['operation'] ?? 'merge') === 'ocr') {
                throw new RuntimeException('Usa la cola OCR para procesar cada archivo por separado.', 409);
            }
            if ($state['state'] === 'ready') {
                return ['files' => $state['expected'], 'bytes' => filesize($directory . '/resultado.pdf')];
            }
            if (count($state['files']) !== $state['expected']) {
                throw new RuntimeException('La carga está incompleta. No se unirá un lote con archivos faltantes.', 422);
            }
            $files = array_map(static fn(array $file): array => [
                'path' => $directory . '/' . $file['path'], 'name' => $file['name'],
            ], $state['files']);
            $output = $directory . '/resultado.pdf';
            try {
                (new PdfMerger(null, $directory))->merge($files, $output);
                clearstatcache(true, $output);
                if (!is_file($output) || filesize($output) === 0) {
                    throw new PdfMergeException('El archivo unido quedó vacío.');
                }
                $state['state'] = 'ready';
                $this->save($directory, $state);
                foreach ($files as $file) { @unlink($file['path']); }
                return ['files' => count($files), 'bytes' => filesize($output)];
            } catch (Throwable $e) {
                @unlink($output);
                throw $e;
            } finally {
                $this->removeOcrScratch($directory);
            }
        });
    }

    /** Una petición equivale a un documento. El bloqueo global evita OCR paralelo entre pestañas. */
    public function processOcr(string $token, int $index): array
    {
        return $this->locked($token, function (string $directory) use ($index): array {
            $state = $this->ocrState($directory);
            if ($index < 0 || $index > $state['completed'] || !isset($state['files'][$index])) {
                throw new RuntimeException('Carga el siguiente archivo de la cola antes de procesarlo.', 409);
            }
            if ($index < $state['completed']) {
                $this->save($directory, $state);
                return $this->ocrSummary($state) + ['file' => $state['files'][$index]];
            }
            $global = fopen($this->root . '/ocr-processing.lock', 'c');
            if ($global === false) { throw new RuntimeException('No se pudo acceder a la cola OCR.', 500); }
            $acquired = flock($global, LOCK_EX | LOCK_NB);
            try {
                if (!$acquired) {
                    $this->save($directory, $state);
                    return ['waiting' => true];
                }
                $destination = OcrResults::directory($state['folder']);
                $file = &$state['files'][$index];
                if (!isset($file['output'])) {
                    $file['output'] = OcrResults::filename($destination, $file['name']);
                    $this->save($directory, $state);
                }
                $output = $destination . '/' . $file['output'];
                $temporary = $directory . '/salida-ocr.pdf';
                try {
                    // Si se perdió la respuesta después de guardar, no repetir el OCR.
                    if (!is_file($output)) {
                        (new PdfOcr())->convert($directory . '/' . $file['path'], $temporary, $state['language']);
                        if (!@rename($temporary, $output)) {
                            throw new RuntimeException('No se pudo guardar el PDF en la carpeta de resultados.', 507);
                        }
                    }
                    $file['status'] = 'done';
                    $file['bytes'] = filesize($output);
                } catch (RuntimeException $e) {
                    // Un documento inválido no bloquea el resto. Fallos de infraestructura sí se pueden reintentar.
                    if ($e->getCode() !== 422) { throw $e; }
                    $file['status'] = 'failed';
                    $file['error'] = $e->getMessage();
                    unset($file['output']);
                } finally {
                    @unlink($temporary);
                    $this->removeOcrScratch($directory);
                }
                $state['completed']++;
                if ($state['completed'] === $state['expected']) { $state['state'] = 'ready'; }
                $this->save($directory, $state);
                @unlink($directory . '/' . $file['path']);
                return $this->ocrSummary($state) + ['file' => $file];
            } finally {
                if ($acquired) { flock($global, LOCK_UN); }
                fclose($global);
            }
        });
    }

    /** Registra una carga rechazada y avanza sin dejar huecos en la cola. */
    public function skipOcr(string $token, int $index, string $name, string $error): array
    {
        return $this->locked($token, function (string $directory) use ($index, $name, $error): array {
            $state = $this->ocrState($directory);
            if ($index < 0 || $index >= $state['expected'] || $index > $state['completed']) {
                throw new RuntimeException('Posición OCR no válida.', 409);
            }
            if ($index < $state['completed']) { return $this->ocrSummary($state) + ['file' => $state['files'][$index]]; }
            if (isset($state['files'][$index])) { throw new RuntimeException('El archivo ya se cargó; debes procesarlo.', 409); }
            $file = ['name' => basename(str_replace('\\', '/', $name)), 'status' => 'failed',
                'error' => preg_replace('/\A(.{0,1000}).*\z/us', '$1', $error) ?? 'No se pudo cargar el archivo.'];
            $state['files'][] = $file;
            $state['completed']++;
            if ($state['completed'] === $state['expected']) { $state['state'] = 'ready'; }
            $this->save($directory, $state);
            return $this->ocrSummary($state) + ['file' => $file];
        });
    }

    public function ocrStatus(string $token): array
    {
        return $this->locked($token, function (string $directory): array {
            $state = $this->ocrState($directory);
            $this->save($directory, $state);
            return $this->ocrSummary($state) + ['items' => $state['files'], 'uploaded' => count($state['files'])];
        });
    }

    public function downloadOcr(string $token): void
    {
        $this->locked($token, function (string $directory): void {
            $state = $this->ocrState($directory);
            $this->save($directory, $state);
            OcrResults::download($state, $directory);
        });
    }

    private function ocrState(string $directory): array
    {
        $state = $this->read($directory);
        if (($state['operation'] ?? '') !== 'ocr' || !isset($state['folder'], $state['completed'])) {
            throw new RuntimeException('Esta solicitud no corresponde a una cola OCR. Vuelve a iniciar la operación.', 409);
        }
        return $state;
    }

    private function ocrSummary(array $state): array
    {
        $succeeded = count(array_filter($state['files'], static fn(array $file): bool => $file['status'] === 'done'));
        return ['completed' => $state['completed'], 'total' => $state['expected'], 'succeeded' => $succeeded,
            'failed' => $state['completed'] - $succeeded, 'folder' => $state['folder'],
            'folder_path' => str_replace('/', DIRECTORY_SEPARATOR, OcrResults::root() . '/' . $state['folder']),
            'zip_available' => class_exists('ZipArchive')];
    }

    public function download(string $token): void
    {
        $this->locked($token, function (string $directory): void {
            $state = $this->read($directory);
            if ($state['state'] !== 'ready' || !is_file($directory . '/resultado.pdf')) {
                throw new RuntimeException('La descarga todavía no está disponible.', 409);
            }
            $path = $directory . '/resultado.pdf';
            $handle = fopen($path, 'rb');
            if ($handle === false) { throw new RuntimeException('No se pudo abrir la descarga.', 500); }
            // No cargar el PDF entero en memoria de PHP ni en un Blob del navegador.
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="PDF_Unido_' . date('Ymd_His') . '.pdf"');
            header('Content-Length: ' . filesize($path));
            header('Cache-Control: no-store, private');
            header('X-Content-Type-Options: nosniff');
            while (ob_get_level() > 0) { ob_end_clean(); }
            try {
                fpassthru($handle);
            } finally {
                fclose($handle);
                $this->removeFiles($directory);
            }
        });
        $this->removeDirectory($token);
    }

    public function delete(string $token): void
    {
        $directory = $this->directory($token);
        if (!is_dir($directory)) { return; }
        $this->locked($token, function (string $directory): void { $this->removeFiles($directory); });
        $this->removeDirectory($token);
    }

    private function directory(string $token): string
    {
        if (!preg_match('/\A[a-f0-9]{48}\z/', $token)) {
            throw new RuntimeException('La solicitud temporal no es válida.', 400);
        }
        return $this->root . '/' . $token;
    }

    private function locked(string $token, callable $action): mixed
    {
        $directory = $this->directory($token);
        if (!is_dir($directory)) {
            throw new RuntimeException('La carga temporal ya no está disponible. Vuelve a seleccionar los archivos.', 404);
        }
        $lock = fopen($directory . '/lock', 'c');
        if ($lock === false) { throw new RuntimeException('No se pudo acceder a la carga temporal.', 500); }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) { throw new RuntimeException('El documento sigue en proceso. Espera a que termine.', 409); }
            return $action($directory);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function read(string $directory): array
    {
        $path = $directory . '/estado.json';
        if (!is_file($path) || filemtime($path) < time() - self::LIFETIME) {
            throw new RuntimeException('La carga temporal caducó. Vuelve a iniciar la operación; los resultados OCR guardados se conservan.', 410);
        }
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function save(string $directory, array $state): void
    {
        if (file_put_contents($directory . '/estado.json', json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) === false) {
            throw new RuntimeException('No se pudo guardar el estado de la carga.', 500);
        }
    }

    private function removeFiles(string $directory): void
    {
        $resolved = realpath($directory);
        if ($resolved === false || dirname($resolved) !== $this->root) {
            throw new RuntimeException('Ruta temporal no válida.', 500);
        }
        foreach (glob($directory . '/*') as $path) {
            if (is_file($path) && basename($path) !== 'lock') { @unlink($path); }
        }
        $this->removeOcrScratch($directory);
    }

    private function removeOcrScratch(string $directory): void
    {
        $base = realpath($directory);
        if ($base === false || dirname($base) !== $this->root) {
            throw new RuntimeException('Ruta temporal no válida.', 500);
        }
        foreach (glob($directory . '/ocr_work_*', GLOB_ONLYDIR) as $scratch) {
            if (is_link($scratch)) { @unlink($scratch); continue; }
            $resolved = realpath($scratch);
            if ($resolved === false || dirname($resolved) !== $base) { continue; }
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                if ($entry->isLink() || !$entry->isDir()) { @unlink($entry->getPathname()); }
                else { @rmdir($entry->getPathname()); }
            }
            @rmdir($scratch);
        }
    }

    private function removeDirectory(string $token): void
    {
        $directory = $this->directory($token);
        @unlink($directory . '/lock');
        @rmdir($directory);
    }

    private function collectExpired(): void
    {
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) as $directory) {
            $token = basename($directory);
            if (!preg_match('/\A[a-f0-9]{48}\z/', $token)) { continue; }
            $mtime = @filemtime($directory . '/estado.json') ?: filemtime($directory);
            if ($mtime >= time() - self::LIFETIME) { continue; }
            $lock = @fopen($directory . '/lock', 'c');
            if ($lock === false) { continue; }
            $acquired = flock($lock, LOCK_EX | LOCK_NB);
            $expired = false;
            try {
                if ($acquired) {
                    clearstatcache(true, $directory . '/estado.json');
                    $latest = @filemtime($directory . '/estado.json') ?: filemtime($directory);
                    $expired = $latest < time() - self::LIFETIME;
                    if ($expired) { $this->removeFiles($directory); }
                }
            } finally {
                if ($acquired) { flock($lock, LOCK_UN); }
                fclose($lock);
            }
            if ($expired) { $this->removeDirectory($token); }
        }
    }
}
