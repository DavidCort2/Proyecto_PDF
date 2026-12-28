<?php
/**
 * Unir PDF - aplicacion PHP de una pagina.
 * Requiere: composer install (setasign/fpdf y setasign/fpdi).
 * Los resultados OCR se conservan en resultados-ocr; las cargas son temporales.
 */
declare(strict_types=1);

$error = '';
$autoload = __DIR__ . '/vendor/autoload.php';
$dependenciesReady = is_file($autoload);
require_once __DIR__ . '/src/UploadJobs.php';

/** Devuelve bytes para valores como 8M o 1G usados en php.ini. */
function phpSizeInBytes(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }

    $number = (float) $value;
    $unit = strtolower(substr($value, -1));
    $factor = match ($unit) {
        'g' => 1024 ** 3,
        'm' => 1024 ** 2,
        'k' => 1024,
        default => 1,
    };

    return (int) ($number * $factor);
}

/** Comprueba el encabezado del fichero, no solo el nombre proporcionado. */
function isPdfFile(string $path): bool
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }

    try {
        $header = fread($handle, 1024);
        return is_string($header) && strpos($header, '%PDF-') !== false;
    } finally {
        fclose($handle);
    }
}

function uploadErrorMessage(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Un archivo supera el tamaño máximo permitido por el servidor.',
        UPLOAD_ERR_PARTIAL => 'Un archivo se cargó de forma incompleta.',
        UPLOAD_ERR_NO_FILE => 'No se ha recibido uno de los archivos.',
        UPLOAD_ERR_NO_TMP_DIR => 'El servidor no dispone de carpeta temporal.',
        UPLOAD_ERR_CANT_WRITE => 'No fue posible guardar temporalmente uno de los archivos.',
        UPLOAD_ERR_EXTENSION => 'Una extensión de PHP bloqueó la carga.',
        default => 'Se produjo un error al recibir uno de los archivos.',
    };
}

/** Valida la tanda completa antes de mover ningun archivo a su carpeta temporal. */
function uploadedPdfs(): array
{
    $postMax = phpSizeInBytes((string) ini_get('post_max_size'));
    if ($postMax > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postMax) {
        throw new RuntimeException('La tanda supera el tamaño permitido por el servidor.', 413);
    }
    $files = $_FILES['pdfs'] ?? null;
    if (!is_array($files) || !is_array($files['name'] ?? null)) {
        throw new RuntimeException('No se recibieron archivos. Comprueba los límites de carga del servidor.', 422);
    }
    $expected = filter_var($_POST['expected_files'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected < 1 || $expected !== count($files['name'])) {
        throw new RuntimeException('El servidor recibió menos archivos de los esperados. La unión se ha detenido para evitar documentos incompletos.', 422);
    }
    $paths = [];
    foreach ($files['name'] as $index => $name) {
        $name = basename((string) $name);
        $code = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($code !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Archivo "' . $name . '": ' . uploadErrorMessage($code), 422);
        }
        $path = (string) ($files['tmp_name'][$index] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf' || !is_uploaded_file($path) || !isPdfFile($path)) {
            throw new RuntimeException('Archivo "' . $name . '": no es un PDF válido.', 422);
        }
        $paths[] = ['path' => $path, 'name' => $name, 'size' => filesize($path)];
    }
    return $paths;
}

function jsonResponse(array $value, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$action = (string) ($_GET['action'] ?? '');
if ($action !== '') {
    ignore_user_abort(true);
    try {
        if (!$dependenciesReady) { throw new RuntimeException('Faltan las bibliotecas. Abre iniciar.bat para prepararlas.', 503); }
        require_once $autoload;
        require_once __DIR__ . '/src/PdfMerger.php';
        if ($action === 'capabilities' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            jsonResponse(['ocr' => (new PdfOcr())->availability()]);
        }
        $jobs = new UploadJobs();
        if (in_array($action, ['download', 'ocr-download'], true) && $_SERVER['REQUEST_METHOD'] === 'GET') {
            set_time_limit(600);
            if ($action === 'ocr-download') { $jobs->downloadOcr((string) ($_GET['job'] ?? '')); }
            else { $jobs->download((string) ($_GET['job'] ?? '')); }
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { throw new RuntimeException('Método no permitido.', 405); }
        $token = (string) ($_POST['job'] ?? '');
        switch ($action) {
            case 'create':
                $expected = filter_var($_POST['expected_files'] ?? null, FILTER_VALIDATE_INT);
                $operation = (string) ($_POST['operation'] ?? 'merge');
                $job = $jobs->create($expected === false ? 0 : $expected,
                    $operation, (string) ($_POST['language'] ?? 'spa'));
                jsonResponse(['job' => $job] + ($operation === 'ocr' ? $jobs->ocrStatus($job) : []));
                break;
            case 'upload':
                $offset = filter_var($_POST['offset'] ?? null, FILTER_VALIDATE_INT);
                if ($offset === false || $offset < 0) { throw new RuntimeException('Posición de carga no válida.', 422); }
                jsonResponse($jobs->upload($token, $offset, uploadedPdfs()));
                break;
            case 'merge':
                set_time_limit(600);
                jsonResponse($jobs->merge($token));
                break;
            case 'ocr-next':
            case 'ocr-skip':
                $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
                if ($index === false || $index < 0) { throw new RuntimeException('Posición OCR no válida.', 422); }
                set_time_limit(600);
                jsonResponse($action === 'ocr-next' ? $jobs->processOcr($token, $index) :
                    $jobs->skipOcr($token, $index, (string) ($_POST['name'] ?? ''), (string) ($_POST['error'] ?? 'No se pudo cargar el archivo.')));
                break;
            case 'ocr-status':
                jsonResponse($jobs->ocrStatus($token));
                break;
            case 'delete':
                $jobs->delete($token);
                jsonResponse(['deleted' => true]);
                break;
            default:
                throw new RuntimeException('Acción no encontrada.', 404);
        }
    } catch (Throwable $e) {
        $status = $e instanceof PdfMergeException ? 422 : (int) $e->getCode();
        if ($status < 400 || $status > 599) { $status = 500; }
        error_log('Unir PDF - ' . $action . ': ' . $e->getMessage());
        $message = $status === 500 ? 'No se pudo completar la operación. Comprueba el espacio en disco y vuelve a intentarlo.' : $e->getMessage();
        if (in_array($action, ['download', 'ocr-download'], true)) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=UTF-8');
            echo $message;
            exit;
        }
        jsonResponse(['error' => $message], $status);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['operation'] ?? 'merge') !== 'merge') {
            throw new RuntimeException('Activa JavaScript y usa el formulario para convertir a OCR.');
        }
        if (!$dependenciesReady) {
            throw new RuntimeException('Faltan las bibliotecas PHP. Ejecuta "composer install" en la carpeta del proyecto.');
        }

        $postMax = phpSizeInBytes((string) ini_get('post_max_size'));
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($postMax > 0 && $contentLength > $postMax) {
            throw new RuntimeException('La carga supera el límite total permitido (post_max_size). Ajusta la configuración de PHP.');
        }

        if (!isset($_FILES['pdfs']) || !is_array($_FILES['pdfs']['name'])) {
            throw new RuntimeException('No se recibieron archivos. Verifica los límites de carga de PHP.');
        }

        $files = $_FILES['pdfs'];
        $received = count($files['name']);
        $expected = filter_var($_POST['expected_files'] ?? null, FILTER_VALIDATE_INT);

        if ($expected !== false && $expected > $received) {
            throw new RuntimeException('El servidor recibió menos PDF de los seleccionados. Aumenta max_file_uploads en PHP.');
        }
        if ($received < 2) {
            throw new RuntimeException('Selecciona por lo menos dos archivos PDF.');
        }

        $paths = [];
        foreach ($files['name'] as $i => $name) {
            $name = (string) $name;
            $uploadError = (int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($uploadError !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Archivo "' . basename($name) . '": ' . uploadErrorMessage($uploadError));
            }

            $tmp = (string) ($files['tmp_name'][$i] ?? '');
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf'
                || !is_uploaded_file($tmp)
                || !isPdfFile($tmp)
            ) {
                throw new RuntimeException('Archivo "' . basename($name) . '": no es un PDF válido.');
            }
            $paths[] = ['path' => $tmp, 'name' => basename($name)];
        }

        require_once $autoload;
        require_once __DIR__ . '/src/PdfMerger.php';

        $outputPath = tempnam(sys_get_temp_dir(), 'unir_pdf_');
        if ($outputPath === false) {
            throw new RuntimeException('No fue posible preparar el archivo final.');
        }

        try {
            (new PdfMerger())->merge($paths, $outputPath);
            if (!is_file($outputPath) || filesize($outputPath) === 0) {
                throw new RuntimeException('El archivo unido quedó vacío.');
            }

            // La respuesta se transmite directamente, sin guardar el PDF permanentemente.
            $downloadName = 'PDF_Unido_' . date('Ymd_His') . '.pdf';
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $downloadName . '"');
            header('Content-Length: ' . (string) filesize($outputPath));
            header('Cache-Control: no-store, private');
            header('X-Content-Type-Options: nosniff');
            readfile($outputPath);
        } finally {
            @unlink($outputPath);
        }
        // exit dentro de try impediria ejecutar finally y dejaria el PDF temporal.
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Unir PDF y convertir a OCR</title>
  <style>
    :root { color-scheme: light; --green: #18864b; --green-dark: #0b6737; --ink: #163027; --muted: #617268; --line: #dce8e0; --bg: #f4f8f5; }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; font: 15px/1.5 system-ui, -apple-system, Segoe UI, sans-serif; background: var(--bg); color: var(--ink); }
    main { width: min(720px, calc(100% - 28px)); margin: 70px auto; }
    .card { background: white; border: 1px solid var(--line); border-radius: 20px; padding: clamp(22px, 4vw, 38px); box-shadow: 0 12px 40px rgba(21, 69, 39, .05); }
    .eyebrow { color: var(--green-dark); font-size: 12px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
    h1 { font-size: clamp(28px, 4vw, 38px); margin: 8px 0; letter-spacing: -.04em; line-height: 1.15; }
    p { color: var(--muted); margin: 6px 0 22px; }
    .dropzone { padding: 35px 20px; background: #f9fcfa; border: 2px dashed #a6c9b4; border-radius: 16px; text-align: center; transition: background .12s, border-color .12s; }
    .dropzone.dragover { background: #eaf6ee; border-color: var(--green); }
    .dropzone svg { width: 46px; height: 46px; fill: none; stroke: var(--green); stroke-width: 1.6; margin-bottom: 9px; }
    .dropzone strong { display: block; font-size: 17px; }
    .dropzone small { display: block; color: var(--muted); margin: 7px 0 17px; }
    button { cursor: pointer; font: inherit; }
    .btn-secondary, .btn-primary { border-radius: 10px; padding: 11px 18px; font-weight: 700; }
    .btn-secondary { color: var(--green-dark); background: white; border: 1px solid #a6c9b4; }
    .btn-secondary:hover { background: #eef7f1; }
    .btn-primary { border: 1px solid var(--green); background: var(--green); color: white; width: 100%; padding: 15px 18px; font-size: 16px; margin-top: 20px; }
    .btn-primary:hover { background: var(--green-dark); }
    .btn-primary:disabled { opacity: .5; cursor: not-allowed; }
    .file-heading { display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 8px; margin: 24px 0 10px; }
    .file-heading strong { font-size: 14px; }
    #stats { color: var(--muted); font-size: 13px; }
    #file-list { list-style: none; margin: 0; padding: 0; }
    #file-list li { border: 1px solid var(--line); margin: 8px 0; border-radius: 11px; padding: 10px 12px; display: flex; gap: 10px; align-items: center; min-width: 0; }
    .pdf-icon { background: #eaf5ee; color: var(--green-dark); font-size: 11px; padding: 7px; border-radius: 7px; font-weight: 800; flex: none; }
    .file-meta { flex: 1; min-width: 0; }
    .file-name { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; font-weight: 650; }
    .file-size { color: var(--muted); font-size: 12px; }
    .actions { display: flex; gap: 3px; }
    .mini { border: 0; background: #f0f5f1; border-radius: 6px; padding: 5px 9px; color: var(--ink); font-size: 14px; }
    .mini:hover { background: #dcece1; }
    .mini:disabled { opacity: .3; cursor: default; }
    .mini.delete { color: #aa3535; }
    .alert { background: #fff4f2; border: 1px solid #f2bdb7; border-radius: 10px; color: #86291d; padding: 12px 15px; margin: 16px 0; }
    .alert.setup { background: #fff9eb; color: #7b5716; border-color: #f0d59d; }
    .small-print { color: var(--muted); text-align: center; font-size: 12px; margin-top: 18px; }
    .empty { padding: 12px; background: #f7faf8; border-radius: 10px; color: var(--muted); font-size: 13px; }
    .options { display: grid; gap: 12px; margin-bottom: 20px; }
    .options label { display: grid; gap: 5px; font-weight: 650; }
    .options select { width: 100%; font: inherit; color: var(--ink); padding: 10px; border: 1px solid #a6c9b4; border-radius: 8px; background: white; }
    .help { font-size: 13px; color: var(--muted); margin: 8px 0; }
    [hidden] { display: none !important; }
    .status { margin-top: 16px; padding: 12px; background: #eaf5ee; border-radius: 10px; }
    .status.error { background: #fff4f2; color: #86291d; }
    .status progress { display: block; width: 100%; margin-top: 8px; accent-color: var(--green); }
    .file-size.failed { color: #86291d; }
    .results { margin-top: 18px; padding: 15px; border: 1px solid #a6c9b4; border-radius: 10px; }
    .results code { display: block; overflow-wrap: anywhere; font-size: 12px; margin: 8px 0; }
    .results a { color: var(--green-dark); font-weight: 700; }
    .pagination { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: 12px; font-size: 12px; }
    button:disabled { cursor: not-allowed; opacity: .5; }
    @media (max-width: 450px) { main { margin: 25px auto; } .card { padding: 18px; } .actions { gap: 2px; } .mini { padding: 5px 6px; } }
  </style>
</head>
<body>
<main>
  <section class="card">
    <span class="eyebrow">Herramienta PDF</span>
    <h1>Unir PDF y reconocer texto</h1>
    <p>Une tus documentos o convierte tus escaneos, uno por uno, en PDF con texto que puedas buscar y copiar.</p>
    <noscript><div class="alert">Activa JavaScript para cargar, ordenar y procesar tus documentos.</div></noscript>

    <?php if (!$dependenciesReady): ?>
      <div class="alert setup">Falta instalar las dependencias. Abre una terminal en esta carpeta y ejecuta <code>composer install</code>. Consulta el README.</div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
      <div class="alert" role="alert"><?= escape($error) ?></div>
    <?php endif; ?>

    <form id="merge-form" method="post" enctype="multipart/form-data"
          data-max-files="<?= UploadJobs::MAX_FILES ?>" data-max-bytes="<?= UploadJobs::MAX_BYTES ?>"
          data-ocr-files="<?= PdfOcr::MAX_FILES ?>" data-ocr-bytes="<?= PdfOcr::MAX_BYTES ?>"
          data-file-bytes="<?= min(array_filter([phpSizeInBytes((string) ini_get('upload_max_filesize')), phpSizeInBytes((string) ini_get('post_max_size')) > 0 ? max(1, phpSizeInBytes((string) ini_get('post_max_size')) - 1048576) : 0]) ?: [PHP_INT_MAX]) ?>"
          data-batch-files="<?= max(1, min(40, (int) ini_get('max_file_uploads'))) ?>"
          data-batch-bytes="<?= phpSizeInBytes((string) ini_get('post_max_size')) > 0 ? min(33554432, max(1, phpSizeInBytes((string) ini_get('post_max_size')) - 1048576)) : 33554432 ?>">
      <input type="file" id="picker" accept=".pdf,application/pdf" multiple hidden>
      <div class="options">
        <label for="operation">¿Qué quieres hacer?
          <select id="operation" name="operation">
            <option value="merge">Unir PDF</option>
            <option value="ocr">Convertir a PDF con OCR (cola de archivos)</option>
          </select>
        </label>
        <div id="ocr-options" hidden>
          <label for="ocr-language">Idioma del documento
            <select id="ocr-language" name="language">
              <option value="spa">Español</option>
              <option value="eng">Inglés</option>
              <option value="spa+eng">Español e inglés</option>
            </select>
          </label>
          <p class="help">Cada PDF se carga y procesa por separado, en el orden de la lista. Se guarda como <strong>nombre_original_OCR.pdf</strong> en una carpeta nueva dentro de <strong>resultados-ocr</strong>. Las páginas que ya tienen texto se conservan.</p>
          <p class="help">Mantén esta pestaña abierta hasta terminar la cola. Si un documento no se puede convertir, se indica el error y continúa el siguiente. Los resultados guardados se conservan aunque cierres la página.</p>
          <p id="ocr-availability" class="help" role="status">Comprobando OCR…</p>
          <button id="check-ocr" type="button" class="mini">Volver a comprobar</button>
        </div>
      </div>

      <div id="dropzone" class="dropzone">
        <svg viewBox="0 0 48 48" aria-hidden="true"><path d="M12 6h16l9 9v26H12z"/><path d="M28 6v10h9M24 35V19m-7 7 7-7 7 7"/></svg>
        <strong id="drop-title">Agrega los PDF que quieras unir</strong>
        <small>Arrastra archivos aquí o selecciónalos desde tu equipo.</small>
        <button type="button" id="pick-btn" class="btn-secondary">Seleccionar archivos</button>
      </div>

      <div class="file-heading">
        <strong>Archivos seleccionados</strong>
        <span id="stats">0 archivos</span>
        <button type="button" id="clear-btn" class="mini" disabled>Vaciar lista</button>
      </div>
      <div id="empty" class="empty">Aún no has agregado archivos. Necesitas al menos dos.</div>
      <ol id="file-list" aria-live="polite"></ol>
      <nav id="pagination" class="pagination" aria-label="Páginas de la lista" hidden>
        <button type="button" id="previous-page" class="mini">Anterior</button>
        <span id="page-info"></span>
        <button type="button" id="next-page" class="mini">Siguiente</button>
      </nav>
      <div id="operation-status" class="status" role="status" aria-live="polite" hidden>
        <span id="status-text"></span>
        <progress id="operation-progress" max="100" value="0" hidden></progress>
      </div>
      <button type="submit" id="merge-btn" class="btn-primary" disabled>Unir y descargar PDF</button>
    </form>
    <div id="ocr-results" class="results" role="region" aria-label="Resultados OCR" hidden>
      <strong id="ocr-summary">Carpeta de resultados OCR</strong>
      <p class="help">Carpeta guardada en el equipo donde se ejecuta el programa:</p>
      <code id="ocr-folder"></code>
      <a id="ocr-download" target="_blank" rel="noopener" hidden>Descargar carpeta en ZIP</a>
      <p class="help">Los PDF de esta carpeta no se borran al descargar ni al vaciar la lista.</p>
    </div>
  </section>
  <div class="small-print">Unión: hasta 5.000 archivos y 2 GB. OCR: hasta 5.000 archivos por cola, sin límite de tamaño acumulado; máximo 256 MB y 300 páginas por PDF, sujeto al límite de carga de PHP. Solo se procesa un documento a la vez. Los resultados OCR se conservan en su carpeta; se necesita espacio libre en disco.</div>
</main>
<script src="assets/app.js?v=4" defer></script>
</body>
</html>
