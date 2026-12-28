<?php
declare(strict_types=1);

/** Resultados permanentes; la limpieza de cargas nunca borra esta carpeta. */
final class OcrResults
{
    public static function root(): string
    {
        return dirname(__DIR__) . '/resultados-ocr';
    }

    public static function create(string $token): string
    {
        $root = self::root();
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('No se pudo crear resultados-ocr. Comprueba los permisos de la carpeta del programa.', 507);
        }
        if (file_put_contents($root . '/.htaccess', "Require all denied\n") === false) {
            throw new RuntimeException('No se pudo proteger la carpeta de resultados OCR.', 500);
        }
        $folder = 'OCR_' . date('Ymd_His') . '_' . substr($token, 0, 12);
        if (!mkdir($root . '/' . $folder, 0700)) {
            throw new RuntimeException('No se pudo crear la carpeta para este lote OCR.', 507);
        }
        return $folder;
    }

    public static function directory(string $folder): string
    {
        if (!preg_match('/\AOCR_\d{8}_\d{6}_[a-f0-9]{12}\z/', $folder)) {
            throw new RuntimeException('Carpeta OCR no válida.', 400);
        }
        $path = self::root() . '/' . $folder;
        if (!is_dir($path) || is_link($path)) {
            throw new RuntimeException('La carpeta de resultados OCR ya no está disponible.', 404);
        }
        return $path;
    }

    public static function filename(string $directory, string $original): string
    {
        // Conserva espacios, tildes y signos válidos. Solo adapta caracteres
        // incompatibles con Windows; jamás interpreta el nombre como una ruta.
        $original = basename(str_replace('\\', '/', $original));
        $base = preg_replace('/[<>:"\/\\\\|?*\x00-\x1f]/u', '_', pathinfo($original, PATHINFO_FILENAME));
        $base = rtrim((string) $base, '. ');
        if ($base === '') { $base = 'Documento'; }
        $name = $base . '_OCR.pdf';
        for ($copy = 2; file_exists($directory . '/' . $name); $copy++) {
            $name = $base . ' (' . $copy . ')_OCR.pdf';
        }
        return $name;
    }

    public static function download(array $state, string $temporary): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('La carpeta está guardada. Para descargarla como ZIP, habilita la extensión zip de PHP.', 503);
        }
        $directory = self::directory($state['folder']);
        $files = array_filter($state['files'], static fn(array $file): bool => ($file['status'] ?? '') === 'done');
        if ($files === []) { throw new RuntimeException('Todavía no hay archivos OCR para descargar.', 409); }
        $archive = $temporary . '/resultados.zip';
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo preparar el ZIP. Los PDF siguen guardados en su carpeta.', 507);
        }
        $closed = false;
        try {
            foreach ($files as $file) {
                $path = $directory . '/' . $file['output'];
                $entry = $state['folder'] . '/' . $file['output'];
                if (!is_file($path) || !$zip->addFile($path, $entry) || !$zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                    throw new RuntimeException('No se pudo añadir un PDF al ZIP. Revisa la carpeta de resultados.', 507);
                }
            }
            $closed = $zip->close();
            if (!$closed) { throw new RuntimeException('No se pudo guardar el ZIP. Comprueba el espacio disponible.', 507); }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $state['folder'] . '.zip"');
            header('Content-Length: ' . filesize($archive));
            header('Cache-Control: no-store, private');
            header('X-Content-Type-Options: nosniff');
            while (ob_get_level() > 0) { ob_end_clean(); }
            $handle = fopen($archive, 'rb');
            if ($handle === false) { throw new RuntimeException('No se pudo abrir el ZIP.', 500); }
            try { fpassthru($handle); } finally { fclose($handle); }
        } finally {
            if (!$closed) { @$zip->close(); }
            @unlink($archive);
        }
    }
}
