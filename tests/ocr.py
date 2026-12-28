"""Regresión OCR real por HTTP. Usa el Python de .runtime/ocr-venv.

Genera muestras propias, verifica el texto, aspecto, orden y limpieza.
Las muestras y salidas se conservan en .runtime/ocr-fixtures para revisión.
"""
import argparse
import hashlib
import json
import io
import os
import shutil
import subprocess
import time
import uuid
import zipfile
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, ProxyHandler, build_opener

from PIL import Image, ImageDraw, ImageFont, ImageChops
import img2pdf
import pikepdf
import pypdfium2 as pdfium
from pdfminer.high_level import extract_text

ROOT = Path(__file__).resolve().parent.parent
WORK = ROOT / '.runtime' / 'ocr-fixtures'
WORK.mkdir(exist_ok=True)
parser = argparse.ArgumentParser()
parser.add_argument('--url', default='http://127.0.0.1:8012/')
parser.add_argument('--fixtures-only', action='store_true')
parser.add_argument('--large-queue', type=int, default=0, help='Cantidad adicional de PDF reales para probar una cola grande')
args = parser.parse_args()
opener = build_opener(ProxyHandler({}))
tokens = []
result_folders = []
php = (ROOT / '.runtime/php-path.txt').read_text(encoding='utf-8').strip()
qpdf = (ROOT / '.runtime/qpdf-path.txt').read_text(encoding='utf-8').strip()


def request(action, fields=None, files=(), method='POST', query=None):
    url = args.url + 'index.php?' + urlencode({'action': action, **(query or {})})
    headers, data = {}, None
    if method == 'POST':
        if files:
            boundary = uuid.uuid4().hex
            parts = []
            for key, value in fields.items():
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
            for path in files:
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="pdfs[]"; filename="{path.name}"\r\nContent-Type: application/pdf\r\n\r\n'.encode())
                parts.extend([path.read_bytes(), b'\r\n'])
            parts.append(f'--{boundary}--\r\n'.encode())
            data = b''.join(parts)
            headers['Content-Type'] = 'multipart/form-data; boundary=' + boundary
        else:
            data = urlencode(fields or {}).encode()
            headers['Content-Type'] = 'application/x-www-form-urlencoded'
    try:
        response = opener.open(Request(url, data=data, headers=headers, method=method), timeout=600)
    except HTTPError as error:
        response = error
    with response:
        body = response.read()
        if 'application/json' in response.headers.get('Content-Type', ''):
            body = json.loads(body)
        return response.status, body, response.headers


def fixture(name, lines, landscape=False):
    image = Image.new('RGB', (1754, 1240) if landscape else (1240, 1754), 'white')
    font_path = Path('C:/Windows/Fonts/arial.ttf')
    font = ImageFont.truetype(str(font_path) if font_path.exists() else 'DejaVuSans.ttf', 42)
    draw = ImageDraw.Draw(image)
    for row, line in enumerate(lines):
        draw.text((90, 130 + row * 85), line, fill='black', font=font)
    png = WORK / (name + '.png')
    image.save(png, dpi=(150, 150))
    path = WORK / (name + '.pdf')
    path.write_bytes(img2pdf.convert(str(png)))
    assert not extract_text(path).strip(), 'La muestra ya tenía texto'
    return path


def create(files, language='spa'):
    status, body, _ = request('create', {'expected_files': len(files), 'operation': 'ocr', 'language': language})
    assert status == 200, (status, body)
    token = body['job']
    tokens.append(token)
    folder = Path(body['folder_path'])
    assert folder.resolve().parent == (ROOT / 'resultados-ocr').resolve()
    result_folders.append(folder)
    return token


def convert(files, name, language='spa'):
    token = create(files, language)
    job_directory = ROOT / '.runtime/tmp/unir_pdf_jobs' / token
    outputs = []
    for index, source in enumerate(files):
        assert request('upload', {'job': token, 'offset': index, 'expected_files': 1}, [source])[0] == 200
        assert len(list(job_directory.glob('*.pdf'))) == 1, 'Se acumularon documentos de entrada'
        if index + 1 < len(files):
            assert request('upload', {'job': token, 'offset': index + 1, 'expected_files': 1}, [files[index + 1]])[0] == 409
        status, body, _ = request('ocr-next', {'job': token, 'index': index})
        assert status == 200 and body['file']['status'] == 'done', (status, body)
        assert request('ocr-next', {'job': token, 'index': index})[:2] == (status, body), 'No es idempotente'
        output = Path(body['folder_path']) / body['file']['output']
        assert output.is_file() and output.stat().st_size == body['file']['bytes']
        assert not list(job_directory.glob('*.pdf')), 'No se libero la entrada'
        assert not list(job_directory.glob('ocr_work_*')), 'Quedaron temporales OCR'
        outputs.append(output)
    status, result, headers = request('ocr-download', method='GET', query={'job': token})
    assert status == 200 and result.startswith(b'PK'), (status, result)
    assert '.zip' in headers['Content-Disposition']
    with zipfile.ZipFile(io.BytesIO(result)) as archive:
        assert archive.namelist() == [body['folder'] + '/' + output.name for output in outputs]
        for output in outputs:
            assert archive.read(body['folder'] + '/' + output.name) == output.read_bytes()
    assert request('ocr-download', method='GET', query={'job': token})[0] == 200, 'Descarga no repetible'
    assert request('delete', {'job': token})[0] == 200
    assert not job_directory.exists()
    copied = []
    for index, output in enumerate(outputs):
        assert output.is_file(), 'La limpieza borro resultados permanentes'
        path = WORK / (name if len(outputs) == 1 else f'{index}-{name}')
        path.write_bytes(output.read_bytes())
        subprocess.run([qpdf, '--check', str(path)], check=True, capture_output=True)
        copied.append(path)
    return copied[0] if len(copied) == 1 else copied


def compare_visual(before, after):
    with pdfium.PdfDocument(before) as a, pdfium.PdfDocument(after) as b:
        assert len(a) == len(b)
        for i in range(len(a)):
            pa, pb = a[i], b[i]
            assert pa.get_size() == pb.get_size(), 'Cambió el tamaño de página'
            ia = pa.render(scale=1).to_pil().convert('RGB')
            ib = pb.render(scale=1).to_pil().convert('RGB')
            assert ImageChops.difference(ia, ib).getbbox() is None, 'Cambió el aspecto del PDF'


scanned = fixture('escaneado-es', ['Documento de prueba OCR', 'Factura número 12345', 'Información y tecnología', 'Total: 150000 pesos'])
english = fixture('scanned-en', ['Searchable document example', 'Invoice number 98765', 'Software quality verification'], True)
subprocess.run([php, '-c', str(ROOT / '.runtime/php.ini'), str(ROOT / 'tests/create-fixtures.php'), str(WORK)], check=True)
with pikepdf.open(scanned) as pdf:
    pdf.save(WORK / 'protegido.pdf', encryption=pikepdf.Encryption(owner='owner', user='secret', R=6))
with pikepdf.Pdf.new() as pdf:
    for _ in range(301):
        pdf.add_blank_page()
    pdf.save(WORK / 'demasiadas-paginas.pdf')
with pikepdf.Pdf.new() as pdf:
    pdf.add_blank_page()
    pdf.save(WORK / 'blanco.pdf')
if args.fixtures_only:
    print(f'Muestras: {WORK}')
    raise SystemExit(0)

try:
    status, body, _ = request('capabilities', method='GET')
    assert status == 200 and body['ocr']['available'], body
    assert set(body['ocr']['languages']) == {'spa', 'eng'}
    for fields in [
        {'expected_files': 1},
        {'expected_files': 1, 'operation': 'invalid'},
        {'expected_files': 5001, 'operation': 'ocr'},
        {'expected_files': 1, 'operation': 'ocr', 'language': 'spa;whoami'},
    ]:
        assert request('create', fields)[0] == 422, fields
    original_hash = hashlib.sha256(scanned.read_bytes()).hexdigest()
    result = convert([scanned], 'resultado-es.pdf')
    text = extract_text(result)
    for expected in ['12345', 'Información', 'tecnología', '150000']:
        assert expected in text, repr(text)
    compare_visual(scanned, result)
    assert hashlib.sha256(scanned.read_bytes()).hexdigest() == original_hash
    print('OK: escaneo español -> texto extraíble con acentos; aspecto y original intactos.')

    result_en = convert([english], 'resultado-en.pdf', 'eng')
    assert '98765' in extract_text(result_en)
    compare_visual(english, result_en)
    print('OK: inglés y orientación horizontal.')

    mixed = convert([WORK / 'compressed.pdf', scanned, english], 'resultado-mixto.pdf', 'spa+eng')
    for path, expected in zip(mixed, ['Prueba portrait', '12345', '98765']):
        assert expected in extract_text(path)
        with pikepdf.open(path) as pdf:
            assert len(pdf.pages) == 1, 'La cola unio documentos'
    existing = convert([result], 'resultado-ya-ocr.pdf')
    assert extract_text(existing) == extract_text(result)
    compare_visual(result, existing)
    convert([WORK / 'blanco.pdf'], 'resultado-blanco.pdf')
    print('OK: cola bilingüe con salidas separadas, orden, texto preexistente y páginas vacías.')

    for filename, expected in [('invalido.pdf', 'leer'), ('protegido.pdf', 'cifrado'), ('demasiadas-paginas.pdf', '300')]:
        token = create([WORK / filename])
        assert request('upload', {'job': token, 'offset': 0, 'expected_files': 1}, [WORK / filename])[0] == 200
        status, body, _ = request('ocr-next', {'job': token, 'index': 0})
        assert status == 200 and body['file']['status'] == 'failed' and expected in body['file']['error'], (filename, status, body)
        assert request('ocr-download', method='GET', query={'job': token})[0] == 409
        assert request('delete', {'job': token})[0] == 200
        assert not (ROOT / '.runtime/tmp/unir_pdf_jobs' / token).exists()
    print('OK: PDF dañado, cifrado y exceso de páginas se rechazan; limpieza tras fallos.')

    named = WORK / 'Información 2026 & factura.PDF'
    shutil.copyfile(WORK / 'compressed.pdf', named)
    convert([named, named], 'nombres.pdf')
    assert sorted(path.name for path in result_folders[-1].glob('*.pdf')) == [
        'Información 2026 & factura (2)_OCR.pdf', 'Información 2026 & factura_OCR.pdf']
    print('OK: nombres originales con tildes y espacios; duplicados sin sobrescribir.')

    token = create([WORK / 'protegido.pdf', named])
    assert request('merge', {'job': token})[0] == 409
    assert request('upload', {'job': token, 'offset': 0, 'expected_files': 2}, [named, named])[0] == 409
    assert request('upload', {'job': token, 'offset': 0, 'expected_files': 1}, [WORK / 'protegido.pdf'])[0] == 200
    assert request('ocr-next', {'job': token, 'index': 0})[1]['failed'] == 1
    assert request('upload', {'job': token, 'offset': 1, 'expected_files': 1}, [named])[0] == 200
    status, body, _ = request('ocr-status', {'job': token})
    assert body['completed'] == 1 and body['uploaded'] == 2, 'No se puede reanudar una carga pendiente'
    assert request('ocr-next', {'job': token, 'index': 1})[1]['succeeded'] == 1
    saved = Path(body['folder_path']) / 'Información 2026 & factura_OCR.pdf'
    state_file = ROOT / '.runtime/tmp/unir_pdf_jobs' / token / 'estado.json'
    expiry = time.time() - 3700
    os.utime(state_file, (expiry, expiry))
    create([named])
    assert not state_file.exists() and saved.is_file(), 'La caducidad borro resultados'
    print('OK: continuar tras fallo, reanudar pendiente y conservar resultados tras caducidad.')

    token = create([named] * 105)
    state_file = ROOT / '.runtime/tmp/unir_pdf_jobs' / token / 'estado.json'
    state = json.loads(state_file.read_text(encoding='utf-8'))
    state['bytes'] = 300 * 1024 * 1024  # El acumulado ya no limita una cola.
    state_file.write_text(json.dumps(state), encoding='utf-8')
    for index in range(104):
        status, body, _ = request('ocr-skip', {'job': token, 'index': index, 'name': named.name, 'error': 'Carga rechazada de prueba'})
        assert status == 200 and body['completed'] == index + 1
    assert request('upload', {'job': token, 'offset': 104, 'expected_files': 1}, [named])[0] == 200
    assert request('ocr-next', {'job': token, 'index': 104})[1]['completed'] == 105
    assert request('ocr-skip', {'job': token, 'index': 105})[0] == 409
    print('OK: cola de mas de 100 archivos, acumulado mayor de 256 MB y omisiones ordenadas.')

    token = create([named])
    assert request('upload', {'job': token, 'offset': 0, 'expected_files': 1}, [named])[0] == 200
    lock_path = ROOT / '.runtime/tmp/unir_pdf_jobs/ocr-processing.lock'
    code = '$lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); echo "locked\\n"; flush(); sleep(15);'
    process = subprocess.Popen([php, '-r', code, str(lock_path)], stdout=subprocess.PIPE, creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
    try:
        assert process.stdout.readline().strip() == b'locked'
        assert request('ocr-next', {'job': token, 'index': 0})[1] == {'waiting': True}, 'Se ejecuto OCR simultaneo'
    finally:
        process.terminate()
        process.wait()
    assert request('ocr-next', {'job': token, 'index': 0})[1]['succeeded'] == 1
    print('OK: bloqueo global entre colas y avance despues de liberar el motor.')
    if args.large_queue:
        started = time.perf_counter()
        outputs = convert([WORK / 'compressed.pdf'] * args.large_queue, 'lote-grande-ocr.pdf')
        assert len(outputs) == args.large_queue
        print(f'OK: {args.large_queue} PDF reales procesados secuencialmente en {time.perf_counter() - started:.1f} s, sin acumular entradas.')
finally:
    for token in tokens:
        request('delete', {'job': token})
    for folder in result_folders:
        assert folder.resolve().parent == (ROOT / 'resultados-ocr').resolve()
        shutil.rmtree(folder)
