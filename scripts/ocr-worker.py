"""Adaptador local OCRmyPDF. La salida publica nunca incluye rutas ni trazas."""
import argparse
import json
import logging
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
MAX_PAGES = 300


class OcrUserError(Exception):
    def __init__(self, message, status=422):
        super().__init__(message)
        self.status = status


def environment():
    local = ROOT / '.runtime' / 'tesseract'
    binary = os.environ.get('TESSERACT_BINARY')
    if binary:
        os.environ['PATH'] = str(Path(binary).parent) + os.pathsep + os.environ.get('PATH', '')
    elif (local / 'tesseract.exe').is_file():
        os.environ['PATH'] = str(local) + os.pathsep + os.environ.get('PATH', '')
        os.environ.setdefault('TESSDATA_PREFIX', str(local / 'tessdata'))
    elif os.name == 'nt':
        installed = Path(os.environ.get('ProgramFiles', 'C:/Program Files')) / 'Tesseract-OCR'
        os.environ['PATH'] = str(installed) + os.pathsep + os.environ.get('PATH', '')
    os.environ['OMP_THREAD_LIMIT'] = '1'


def languages():
    binary = shutil.which('tesseract')
    if not binary:
        raise OcrUserError('Falta Tesseract. Ejecuta preparar-ocr.ps1 para instalar OCR.', 503)
    process = subprocess.run([binary, '--list-langs'], capture_output=True, text=True,
                             encoding='utf-8', errors='replace', timeout=10,
                             creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
    if process.returncode:
        raise OcrUserError('Tesseract no puede leer los idiomas. Revisa TESSDATA_PREFIX o ejecuta preparar-ocr.ps1.', 503)
    return sorted(set(process.stdout.splitlines()) & {'spa', 'eng'})


def process(args):
    environment()
    import ocrmypdf
    import pikepdf
    import pypdfium2  # Garantiza rasterizacion sin Ghostscript.

    available = languages()
    if not available:
        raise OcrUserError('Faltan modelos de español e inglés. Ejecuta preparar-ocr.ps1.', 503)
    if args.check:
        return {'languages': available, 'version': ocrmypdf.__version__}
    if args.language not in ('spa', 'eng', 'spa+eng'):
        raise OcrUserError('Idioma OCR no válido.')
    if not set(args.language.split('+')).issubset(available):
        raise OcrUserError('Falta el idioma elegido en Tesseract. Ejecuta preparar-ocr.ps1 para instalar español e inglés.', 503)
    source, target = Path(args.input).resolve(), Path(args.output).resolve()
    with pikepdf.open(source) as pdf:
        pages = len(pdf.pages)
        if pages < 1 or pages > MAX_PAGES:
            raise OcrUserError(f'OCR admite entre 1 y {MAX_PAGES} páginas por archivo. Divide el documento.')
    free = shutil.disk_usage(target.parent).free
    if free < max(268435456, source.stat().st_size * 4):
        raise OcrUserError('No hay suficiente espacio temporal para OCR. Libera espacio o procesa un documento menor.', 507)

    # Cada trabajo conserva todos sus temporales debajo de su propia carpeta.
    with tempfile.TemporaryDirectory(prefix='ocr_work_', dir=target.parent) as scratch:
        os.environ['TEMP'] = os.environ['TMP'] = os.environ['TMPDIR'] = scratch
        tempfile.tempdir = scratch
        sidecar = Path(scratch) / 'texto.txt'
        ocrmypdf.ocr(source, target, language=args.language.split('+'), skip_text=True,
                     output_type='pdf', optimize=0, jobs=1, use_threads=True,
                     progress_bar=False, rasterizer='pypdfium', sidecar=sidecar,
                     tesseract_timeout=120)
        # OCRmyPDF puede terminar con exito aunque una pagina agote su tiempo.
        text = sidecar.read_text(encoding='utf-8') if sidecar.exists() else ''
        if '[skipped page]' in text:
            raise OcrUserError('Una página no pudo recibir OCR dentro del tiempo disponible. Procesa un documento menor.')
        with pikepdf.open(target) as pdf:
            if len(pdf.pages) != pages:
                raise OcrUserError('El resultado OCR no conserva todas las páginas.')
    return {'pages': pages}


def main():
    if os.name != 'nt':
        os.setsid()
    parser = argparse.ArgumentParser()
    parser.add_argument('--result', required=True)
    parser.add_argument('--check', action='store_true')
    parser.add_argument('input', nargs='?')
    parser.add_argument('output', nargs='?')
    parser.add_argument('language', nargs='?', default='spa')
    args = parser.parse_args()
    logging.basicConfig(level=logging.WARNING)
    code = 0
    try:
        result = process(args)
    except Exception as error:
        logging.exception('Fallo OCR')
        name = type(error).__name__
        status = 422
        if isinstance(error, OcrUserError):
            message = str(error)
            status = error.status
        elif isinstance(error, ImportError) or name == 'MissingDependencyError':
            message, status = 'Faltan componentes OCR. Ejecuta preparar-ocr.ps1.', 503
        elif name in ('PasswordError', 'EncryptedPdfError'):
            message = 'El PDF está cifrado. Guarda una copia sin contraseña antes de aplicar OCR.'
        elif name == 'DigitalSignatureError':
            message = 'El PDF tiene una firma digital. Exporta una copia sin firma antes de aplicar OCR.'
        else:
            message = 'No se pudo leer o convertir el PDF. Comprueba que esté completo y se abra correctamente.'
        result, code = {'error': message, 'status': status}, 1
    Path(args.result).write_text(json.dumps(result, ensure_ascii=False), encoding='utf-8')
    return code


if __name__ == '__main__':
    sys.exit(main())
