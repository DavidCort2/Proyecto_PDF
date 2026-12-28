# Unir PDF y convertir escaneos con OCR

Aplicación PHP para unir PDF y convertir escaneos en documentos con texto buscable y seleccionable, sin bases de datos ni frameworks. La unión produce un único PDF; el modo OCR procesa una cola y conserva un PDF independiente por archivo. El procesamiento se hace en el equipo que ejecuta el servidor; no se envían documentos a servicios OCR externos.

## Convertir a PDF con OCR

1. Abre `iniciar.bat` y elige **Convertir a PDF con OCR**.
2. Selecciona **Español**, **Inglés** o **Español e inglés** según el documento.
3. Agrega los PDF escaneados que quieras convertir y ordena la lista si lo necesitas.
4. Pulsa **Procesar cola OCR** y mantén abierta la pestaña. Se carga un archivo, se procesa, se guarda su resultado y se elimina su entrada temporal antes de cargar el siguiente.
5. Abre la carpeta indicada en pantalla, dentro de `resultados-ocr/OCR_fecha_hora_identificador/`. Por ejemplo, `Factura enero.pdf` se guarda como `Factura enero_OCR.pdf`. También puedes usar **Descargar carpeta en ZIP** cuando hay resultados (requiere la extensión PHP `zip`).

Los nombres conservan espacios y tildes. Si hay nombres repetidos, se añade un contador antes de `_OCR`, por ejemplo `Factura enero (2)_OCR.pdf`, para no sobrescribir resultados. Solo se sustituyen caracteres incompatibles con nombres de archivo en Windows. Cada ejecución crea una carpeta diferente; los originales del usuario no se modifican.

Los PDF terminados **se guardan permanentemente** en el equipo que ejecuta el servidor, incluso si cierras la pestaña, vacías la lista, descargas el ZIP o caduca la carga. Puedes mover o borrar las carpetas desde el explorador cuando ya no las necesites. Si usas el programa desde otro equipo, descarga el ZIP para obtener una copia local. El enlace ZIP permanece disponible durante una hora de inactividad; la carpeta en disco se conserva.

La pantalla muestra el documento actual y el resultado de cada archivo. Un PDF inválido, cifrado o demasiado grande se marca con error y la cola continúa. Si se interrumpe la conexión o falla el servidor, usa **Reanudar cola OCR** sin cerrar la pestaña: consulta el estado del servidor para no repetir los documentos ya procesados. **Vaciar lista** descarta la cola pendiente y permite comenzar otra, conservando los resultados. Cerrar la pestaña detiene el envío de los archivos restantes; no hay procesamiento autónomo de toda la cola en segundo plano.

El motor es [OCRmyPDF](https://ocrmypdf.readthedocs.io/en/latest/installation.html) con [Tesseract](https://github.com/tesseract-ocr/tesseract), ejecutado desde PHP mediante argumentos separados, sin interpretar nombres de archivos en un shell. Se usa PDFium para rasterizar, salida PDF normal y `optimize=0` para evitar recomprimir las imágenes. Se usa una tarea OCR y un hilo por proceso Tesseract. Un bloqueo compartido impide ejecutar conversiones OCR simultáneas entre colas que usan la misma carpeta temporal.

Las páginas que **ya contienen texto** se conservan con `skip_text`: se omite toda esa página, incluso si incluye imágenes con texto. No se reemplaza OCR preexistente. No es conversión a Word ni corrección del texto reconocido. La calidad depende del escaneo y del idioma elegido. Los PDF firmados se rechazan en OCR; el modo de unión puede invalidar firmas.

OCR admite hasta **5.000 archivos por cola**, sin límite de tamaño acumulado. Cada PDF tiene un máximo de **256 MB y 300 páginas**; también se aplica el límite de carga PHP, que en la configuración del lanzador es **64 MB por archivo**. El reconocimiento tiene un máximo de **8 minutos por PDF**, no por cola completa. Si una página agota su tiempo OCR, ese documento se marca con error en vez de entregar un resultado incompleto. La memoria depende del documento en curso; el disco debe tener espacio suficiente para los resultados permanentes y los temporales del archivo actual. El ZIP se prepara en disco y se transmite sin cargarlo entero en memoria.

### Instalar OCR en Windows

Requiere **Windows de 64 bits, Python 3.11 o posterior de 64 bits y 7-Zip**. Después, en PowerShell desde esta carpeta:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\preparar-ocr.ps1
```

El script crea `.runtime/ocr-venv`, instala las versiones de `requirements-ocr.txt`, extrae Tesseract 5.5.3 dentro de `.runtime/tesseract` e instala modelos español/inglés de `tessdata_fast` 4.1.0. Verifica SHA-256 del binario y los modelos. No ejecuta el instalador de Tesseract ni modifica el PATH global. Las descargas iniciales requieren internet; el procesamiento posterior funciona sin conexión. No hace falta Ghostscript para esta configuración de OCRmyPDF 17.

Si no detecta las herramientas, indica rutas explícitas:

```powershell
.\preparar-ocr.ps1 -PythonPath 'C:\ruta\python.exe' -SevenZipPath 'C:\Program Files\7-Zip\7z.exe'
```

También puedes preparar todo con `iniciar.bat -Ocr`. La unión sigue funcionando aunque OCR no esté instalado. La interfaz comprueba las dependencias y ofrece **Volver a comprobar** después de instalarlas.

### Otros servidores

Instala Tesseract con los modelos `spa` y `eng`, crea un entorno Python e instala `requirements-ocr.txt`. Configura `OCR_PYTHON` con la ruta absoluta del Python de ese entorno. Opcionalmente, `TESSERACT_BINARY` indica la ruta del ejecutable Tesseract y `TESSDATA_PREFIX` la carpeta de idiomas. PHP debe permitir `proc_open`. En POSIX se necesita la extensión PHP `posix` para detener el grupo de procesos si hay un timeout. Los límites del proxy o servidor HTTP deben permitir solicitudes de hasta 600 segundos. El servidor PHP integrado procesa una petición a la vez; úsalo para trabajo local.

Incluye `scripts/`, toda la carpeta `src/`, `requirements-ocr.txt` y `.htaccess` al distribuir el proyecto. En Apache, `.htaccess` protege código, dependencias, `.runtime` y `resultados-ocr` (requiere AllowOverride, mod_alias y autorización). En otros servidores configura bloqueos equivalentes y una carpeta temporal fuera del directorio público. El proceso PHP debe poder crear y escribir `resultados-ocr` dentro del proyecto.

## Unión de muchos archivos

- La aplicación sube automáticamente los documentos en tandas de hasta 40 archivos y aproximadamente 32 MB. Adapta cada tanda a los límites de PHP; un archivo mayor que 32 MB se envía solo.
- qpdf une el lote completo en una sola operación. Conserva el contenido sin convertir las páginas a imágenes y evita tener todos los archivos abiertos simultáneamente. Si qpdf no está disponible, queda la alternativa PHP para los PDF clásicos.
- La lista muestra 100 documentos por página. Los botones de ordenación respetan la posición de cada archivo en la selección completa.
- Se muestra el avance de la carga y el tiempo transcurrido durante la unión. Cuando el archivo está listo, comienza la descarga y los controles vuelven a estar disponibles. La selección se conserva para volver a unir o corregir un error; **Vaciar lista** empieza una selección nueva.
- La descarga se transmite desde el disco: ni PHP ni el navegador necesitan cargar el resultado completo en memoria.

La configuración de Windows permite **64 MB por archivo**, **5.000 archivos** y
**2 GB de entrada por unión**. Estos son límites de admisión, no una garantía de
que cualquier lote de ese tamaño pueda procesarse en cualquier equipo. Se necesita
espacio para los originales temporales y el resultado, y qpdf consume memoria del
sistema. El tiempo máximo de procesamiento es aproximadamente 9 minutos.

Los originales cargados se eliminan al preparar el resultado y este se borra al
terminar de transmitir la descarga. Si una operación se abandona, su carga caduca
tras una hora de inactividad y se limpia al comenzar una nueva unión. Los errores
y el cierre normal de la pestaña solicitan la limpieza inmediata. Conserva siempre
tus originales en tu equipo.

## Usar en Windows con doble clic

1. Extrae **toda la carpeta** del proyecto en una ubicación donde puedas guardar archivos, por ejemplo Documentos. No ejecutes el programa dentro del ZIP.
2. Haz doble clic en **`iniciar.bat`**.
3. Espera a que termine la preparación. La aplicación se abrirá en tu navegador.
4. Mantén abierta la ventana del programa mientras lo usas. Para detener el servidor, presiona `Ctrl+C` en esa ventana.

El primer inicio requiere internet. El lanzador comprueba PHP y sus extensiones;
si no encuentra una instalación compatible, descarga PHP 8.4 portable dentro de
`.runtime/`. También prepara Composer cuando hace falta e instala las bibliotecas
según `composer.lock`, y descarga qpdf para unir los documentos eficientemente.
Los siguientes inicios reutilizan la instalación y pueden
funcionar sin internet mientras las dependencias no cambien.

Está preparado para **Windows 10/11 con PowerShell 5.1 o posterior**. No necesitas
instalar XAMPP ni configurar comandos. Si falta Microsoft Visual C++, el lanzador
descarga su instalador oficial y Windows puede pedir autorización de administrador;
si solicita reiniciar, vuelve a ejecutar el BAT después del reinicio.

El programa usa una configuración PHP propia, sin cambiar el PATH ni el `php.ini`
global. La dirección empieza en `http://127.0.0.1:8000`; si ese puerto está ocupado,
busca otro libre y muestra la dirección elegida. Solo acepta conexiones del propio equipo.
Si no se abre el navegador, copia esa dirección manualmente.

Para compartirlo, entrega la carpeta con `iniciar.bat`, `preparar.ps1`, `iniciar.ps1`,
`index.php`, `router.php`, `.htaccess`, `preparar-ocr.ps1`, `requirements-ocr.txt`, las carpetas `src/`, `scripts/` y `assets/`, `composer.json`, `composer.lock` y este README. Puedes excluir `vendor/`
y `.runtime/`: se preparan en el equipo de destino. Excluye también `resultados-ocr/` al compartir el programa, ya que contiene los documentos procesados. **El BAT necesita los demás archivos**.

Las descargas se verifican con los SHA-256 publicados por
[PHP](https://downloads.php.net/~windows/releases/releases.json) y
[Composer](https://getcomposer.org/download/) y
[qpdf](https://github.com/qpdf/qpdf/releases/tag/v12.4.2). Para Visual C++ se comprueba la firma
de Microsoft y se usa su [distribución oficial](https://learn.microsoft.com/en-us/cpp/windows/latest-supported-vc-redist).

Opciones para uso desde una terminal:

```powershell
.\iniciar.bat -Port 9000
.\iniciar.bat -NoBrowser
.\iniciar.bat -InstallOnly
.\iniciar.bat -PortablePhp
```

`-InstallOnly` prepara todo sin abrir el servidor. `-PortablePhp` prepara o reutiliza
el PHP local del proyecto aunque exista otro PHP en el sistema.

## Requisitos para instalación manual

- PHP 8.0 o superior, con `zlib` y `gd` (requerida por FPDF).
- Composer (solo para instalar las dos librerías gratuitas).
- Servidor web con PHP, o el servidor incorporado de PHP.
- qpdf y la función PHP `proc_open` para la unión eficiente de grandes lotes y los PDF comprimidos. El BAT prepara qpdf automáticamente en Windows; en otros sistemas, instala qpdf y déjalo en el PATH o configura `QPDF_BINARY` con su ruta completa.

## Instalación manual

1. Extrae este ZIP.
2. Abre una terminal dentro de la carpeta del proyecto.
3. Ejecuta:

   ```bash
   composer install --no-dev --optimize-autoloader
   ```

4. Inicia la aplicación:

   ```bash
   php -S localhost:8000 router.php
   ```

5. Visita **http://localhost:8000** en el navegador.

En Windows, instala Composer desde https://getcomposer.org/ si el comando `composer` aún no existe. También puedes usar XAMPP y ubicar la carpeta en `htdocs`; en ese caso, abre su URL `http://localhost/unir-pdf-php/`.

### Inicio desde PowerShell (opcional)

Con las dependencias instaladas, ejecuta desde PowerShell en esta carpeta:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\iniciar.ps1
```

Abre **http://127.0.0.1:8000**. Para detenerlo, presiona `Ctrl+C` en esa terminal.
El script usa el PHP preparado por el BAT, o busca PHP en el PATH y en `C:\xampp\php\php.exe`. Habilita `gd`
para este proceso y configura hasta 200 archivos por petición, 64 MB por archivo y 512 MB
por petición. El navegador divide selecciones mayores en tandas. Los archivos temporales
y registros locales usan `.runtime/`; `router.php` impide publicarlos mediante el servidor local.

También puedes iniciarlo en segundo plano:

```powershell
.\iniciar.ps1 -Background
```

El comando muestra el identificador del proceso y cómo detenerlo. Usa `-Port 8001`
si necesitas otro puerto. La configuración global de XAMPP no se modifica.

## Publicar en un hosting PHP

1. En tu computador, ejecuta primero `composer install --no-dev --optimize-autoloader`.
2. Sube al hosting `index.php`, `.htaccess`, `src/`, `scripts/`, `assets/` y la carpeta `vendor/` generada (y el resto de archivos del proyecto si lo deseas).
3. Abre la URL del proyecto.

No necesitas instalar Composer en el hosting si subes la carpeta `vendor/`.
Para documentos comprimidos, el hosting debe disponer de qpdf y permitir `proc_open`.
El ejecutable portable de Windows no sirve en un hosting Linux.
Configura la carpeta temporal de PHP fuera del directorio público. El servidor local
del BAT protege sus temporales mediante `router.php`; Apache también debe respetar
el archivo `.htaccess` que la aplicación crea en su carpeta de cargas temporales.

## Ajustar tamaño y cantidad de archivos

Los límites de unión (5.000 documentos y 2 GB) están en `src/UploadJobs.php`. Los de OCR están en `src/PdfOcr.php`: `MAX_FILES` limita la cola y `MAX_BYTES` limita cada documento, sin sumar el lote. El máximo de páginas por PDF está en `scripts/ocr-worker.py`.
Además, **PHP y el hosting tienen límites por petición**. Ajusta según tu entorno:

- `max_file_uploads`: número máximo de archivos en una sola carga (predeterminado habitualmente 20).
- `upload_max_filesize`: tamaño máximo de cada PDF.
- `post_max_size`: tamaño máximo de una tanda de carga; no necesita contener el lote completo.
- `memory_limit`: memoria que puede usar PHP. El proceso qpdf utiliza memoria adicional del sistema.
- `max_execution_time` y `max_input_time`: tiempos máximos.

Hay un archivo `.user.ini.example` como guía. Si el hosting lo permite, cópialo a `.user.ini`. **Si usas `php -S`, modifica el archivo `php.ini` activo o arranca el servidor con opciones `-d`**, por ejemplo:

```bash
php -d upload_max_filesize=64M -d post_max_size=512M -d max_file_uploads=200 -d memory_limit=1024M -d max_execution_time=600 -S localhost:8000 router.php
```

Estos valores son solo ejemplos. Si cargas cientos de PDF enormes, ajusta la infraestructura en consecuencia.

## Consideraciones

- Las entradas se cargan de forma temporal. Los resultados OCR se conservan en `resultados-ocr/`; el PDF del modo de unión se elimina tras su descarga.
- Se respeta la orientación y el tamaño de cada página.
- qpdf procesa directamente los PDF con referencias/objetos comprimidos y conserva el archivo original. El contenido no se convierte a imágenes.
- Si el PDF requiere una **contraseña para abrirse**, guarda primero una copia sin contraseña. Los documentos cifrados que se abren sin contraseña también se preparan mediante qpdf.
- La unión recrea el PDF: puede invalidar firmas digitales y no conserva necesariamente formularios interactivos o marcadores.
- Usa la aplicación en una red confiable o con un control de acceso adecuado si vas a manejar documentos sensibles.

## Bibliotecas

- [FPDI (Setasign)](https://github.com/Setasign/FPDI)
- [FPDF (Setasign)](https://github.com/Setasign/FPDF)
- [qpdf](https://github.com/qpdf/qpdf): motor de unión y compatibilidad con estructuras PDF modernas; el BAT descarga su distribución portable oficial y verifica su SHA-256.

FPDI y FPDF se instalan por Composer. No están incluidas en este ZIP para mantenerlo pequeño.

## Comprobar la unión de PDF

Después de preparar el proyecto, ejecuta con tu PHP:

```powershell
C:\xampp\php\php.exe -c .runtime\php.ini tests\pdf-merge.php
```

La prueba genera PDF con objetos comprimidos para reproducir el error original,
comprueba orden, tamaño, orientación, cifrado y limpieza temporal. Puedes pasar
la ruta de un PDF como argumento adicional para probarlo; el original no se modifica.

Con el servidor ejecutándose, las pruebas HTTP requieren Python. Las del navegador
requieren además Playwright y Chrome; son herramientas de desarrollo, no requisitos
para utilizar la aplicación:

```powershell
py tests\http-api.py --url http://127.0.0.1:8000/
.\.runtime\ocr-venv\Scripts\python.exe tests\ocr.py --url http://127.0.0.1:8000/
.\.runtime\ocr-venv\Scripts\python.exe tests\ocr.py --url http://127.0.0.1:8000/ --large-queue 105
py tests\browser.py --url http://127.0.0.1:8000/ --count 1000
```

Las pruebas verifican descargas consecutivas sin bloqueo, recuperación tras errores,
un lote de 1.000 archivos, límites de carga y eliminación de temporales.

Ejecuta `tests/ocr.py` antes del navegador: genera las muestras escaneadas propias en `.runtime/ocr-fixtures/`. Comprueba texto extraíble con acentos, aspecto visual, dimensiones, OCR preexistente, páginas vacías y rechazo de documentos cifrados, dañados o con demasiadas páginas. También comprueba carga y procesamiento de uno en uno, nombres con tildes, colisiones, ZIP repetible, conservación de resultados tras limpieza/caducidad, recuperación de pendientes, colas mayores de 100 archivos sin límite acumulado de 256 MB y exclusión entre conversiones. Conserva las muestras y copias de resultados en `.runtime/ocr-fixtures/`; elimina solo las carpetas de resultados creadas por la prueba. No utiliza documentos privados.

Para generar solo las muestras: `.\.runtime\ocr-venv\Scripts\python.exe tests\ocr.py --fixtures-only`. La prueba de navegador cubre también OCR individual, idiomas disponibles, componentes ausentes y cambio entre modos. `tests/ocr-errors.php` comprueba el timeout real y la ausencia de componentes.
