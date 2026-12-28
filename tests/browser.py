"""Pruebas de navegador real. Requiere Python, Playwright y Chrome instalados."""
import argparse
import json
import shutil
import subprocess
import time
import uuid
import zipfile
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from playwright.sync_api import expect, sync_playwright

parser = argparse.ArgumentParser()
parser.add_argument('--url', default='http://127.0.0.1:8000/')
parser.add_argument('--count', type=int, default=1000)
args = parser.parse_args()
root = Path(__file__).resolve().parent.parent
runtime = root / '.runtime'
work = runtime / ('prueba navegador & ' + uuid.uuid4().hex)
work.mkdir()
php = (runtime / 'php-path.txt').read_text(encoding='utf-8').strip()
qpdf = (runtime / 'qpdf-path.txt').read_text(encoding='utf-8').strip()
results = []
ocr_folders = []
ocr_tokens = []

def command(arguments):
    return subprocess.run(arguments, check=True, capture_output=True, text=True,
                          creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0)).stdout.strip()

def verify_download(download, name, pages):
    path = work / name
    download.save_as(path)
    assert download.failure() is None
    assert int(command([qpdf, '--show-npages', str(path)])) == pages
    command([qpdf, '--check', str(path)])

try:
    command([php, '-c', str(runtime / 'php.ini'), str(root / 'tests/create-fixtures.php'), str(work)])
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel='chrome', headless=True)
        try:
            context = browser.new_context(accept_downloads=True)
            page = context.new_page()
            errors = []
            page.on('pageerror', lambda error: errors.append(str(error)))
            def track_ocr(response):
                if 'action=create' in response.url and response.status == 200:
                    body = response.json()
                    if 'folder_path' in body:
                        ocr_folders.append(Path(body['folder_path']))
                        ocr_tokens.append(body['job'])
            page.on('response', track_ocr)
            page.goto(args.url)
            button = page.locator('#merge-btn')
            picker = page.locator('#picker')
            status = page.locator('#status-text')
            picker.set_input_files([work / 'compressed.pdf', work / 'landscape.pdf'])
            for attempt in range(2):
                with page.expect_download(timeout=60000) as event:
                    button.click()
                verify_download(event.value, f'repetida-{attempt}.pdf', 2)
                expect(button).to_be_enabled()
                expect(button).to_have_text('Unir y descargar PDF')
                expect(status).to_contain_text('PDF listo')
                expect(page.locator('#file-list li')).to_have_count(2)
            results.append('Dos descargas consecutivas conservan la seleccion y desbloquean el boton.')

            page.locator('#clear-btn').click()
            picker.set_input_files([work / 'compressed.pdf', work / 'invalido.pdf'])
            button.click()
            expect(page.locator('#operation-status.error')).to_be_visible(timeout=30000)
            expect(status).to_contain_text('invalido.pdf')
            expect(button).to_be_enabled()
            expect(page.locator('#pick-btn')).to_be_enabled()
            expect(page.locator('#file-list li')).to_have_count(2)
            page.locator('button[data-action="delete"][data-index="1"]').click()
            picker.set_input_files(work / 'landscape.pdf')

            pattern = '**/index.php?action=merge'
            page.route(pattern, lambda route: route.fulfill(status=503, content_type='application/json', body='{"error":"Fallo temporal de prueba"}'))
            button.click()
            expect(status).to_have_text('Fallo temporal de prueba', timeout=30000)
            expect(button).to_be_enabled()
            page.unroute(pattern)
            with page.expect_download(timeout=60000) as event:
                button.click()
            verify_download(event.value, 'recuperada.pdf', 2)
            expect(button).to_be_enabled()
            results.append('PDF invalido y error HTTP permiten corregir y reintentar sin recargar.')

            # OCR real: cambio de modo, salida persistente y ZIP.
            page.locator('#clear-btn').click()
            page.locator('#operation').select_option('ocr')
            expect(page.locator('#ocr-availability')).to_contain_text('disponible', timeout=30000)
            picker.set_input_files(runtime / 'ocr-fixtures/escaneado-es.pdf')
            expect(button).to_be_enabled()
            page.locator('#operation').select_option('merge')
            expect(button).to_be_disabled()
            page.locator('#operation').select_option('ocr')
            expect(button).to_be_enabled(timeout=30000)
            button.click()
            expect(page.locator('#operation')).to_be_disabled()
            expect(status).to_contain_text('Cola OCR terminada: 1 archivo guardado', timeout=120000)
            folder = Path(page.locator('#ocr-folder').inner_text())
            token = parse_qs(urlparse(page.locator('#ocr-download').get_attribute('href')).query)['job'][0]
            assert token in ocr_tokens
            assert (folder / 'escaneado-es_OCR.pdf').is_file()
            page.screenshot(path=runtime / 'ocr-queue-desktop.png', full_page=True)
            page.set_viewport_size({'width': 390, 'height': 844})
            assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth'), 'Desborde horizontal en movil'
            page.screenshot(path=runtime / 'ocr-queue-mobile.png', full_page=True)
            page.set_viewport_size({'width': 1280, 'height': 720})
            with page.expect_download(timeout=30000) as event:
                page.locator('#ocr-download').click()
            archive = work / 'ocr.zip'
            event.value.save_as(archive)
            with zipfile.ZipFile(archive) as zipped:
                assert zipped.namelist() == [folder.name + '/escaneado-es_OCR.pdf']
                extracted = work / 'ocr.pdf'
                extracted.write_bytes(zipped.read(zipped.namelist()[0]))
                assert int(command([qpdf, '--show-npages', str(extracted)])) == 1
            expect(button).to_be_enabled()
            results.append('OCR individual: carpeta permanente, nombre original con _OCR, ZIP y controles recuperados.')

            # Una respuesta perdida al guardar: reanudar sin repetir ni sobrescribir.
            page.locator('#clear-btn').click()
            (work / 'falso.pdf').write_text('No es un PDF', encoding='utf-8')
            picker.set_input_files([work / 'compressed.pdf', work / 'invalido.pdf', work / 'falso.pdf', work / 'landscape.pdf'])
            pattern = '**/index.php?action=ocr-next'
            interrupted_requests = [0]
            def lose_response(route):
                interrupted_requests[0] += 1
                if interrupted_requests[0] == 2:
                    response = route.fetch(timeout=120000)
                    assert response.status == 200, response.text()
                route.fulfill(status=503, content_type='application/json', body='{"error":"Respuesta perdida de prueba"}')
            page.route(pattern, lose_response, times=2)
            button.click()
            expect(status).to_contain_text('Respuesta perdida de prueba', timeout=120000)
            expect(button).to_have_text('Reanudar cola OCR')
            folder = Path(page.locator('#ocr-folder').inner_text())
            assert not list(folder.glob('*.pdf')), 'Todavia no debia haberse procesado'
            button.click()
            expect(status).to_contain_text('Respuesta perdida de prueba', timeout=120000)
            expect(button).to_have_text('Reanudar cola OCR')
            assert (folder / 'compressed_OCR.pdf').is_file()
            expect(page.locator('#operation')).to_be_disabled()
            button.click()
            expect(status).to_contain_text('Cola OCR terminada: 2 archivos guardados y 2 con error', timeout=120000)
            token = parse_qs(urlparse(page.locator('#ocr-download').get_attribute('href')).query)['job'][0]
            assert token in ocr_tokens
            assert sorted(path.name for path in folder.glob('*.pdf')) == ['compressed_OCR.pdf', 'landscape_OCR.pdf']
            expect(page.locator('#file-list li').nth(1)).to_contain_text('No se pudo leer')
            expect(page.locator('#file-list li').nth(2)).to_contain_text('no es un PDF válido')
            expect(page.locator('#operation')).to_be_enabled()
            results.append('Cola real: recupera una respuesta perdida, conserva salidas y continua tras un PDF dañado.')

            # Instalacion ausente: la union sigue disponible y OCR se puede revalidar.
            capabilities = '**/index.php?action=capabilities'
            page.route(capabilities, lambda route: route.fulfill(status=200, content_type='application/json', body='{"ocr":{"available":false,"languages":[],"message":"Falta OCR de prueba"}}'))
            page.locator('#check-ocr').click()
            expect(page.locator('#ocr-availability')).to_have_text('Falta OCR de prueba')
            expect(button).to_be_disabled()
            page.unroute(capabilities)
            page.locator('#check-ocr').click()
            expect(button).to_be_enabled(timeout=30000)
            page.locator('#clear-btn').click()
            content = (work / 'compressed.pdf').read_bytes()
            picker.set_input_files([{'name': f'OCR {i:04d}.pdf', 'mimeType': 'application/pdf', 'buffer': content}
                                    for i in range(105)])
            expect(button).to_be_enabled()
            expect(page.locator('#stats')).to_contain_text('105 archivos')
            expect(page.locator('#file-list li')).to_have_count(100)
            page.locator('#next-page').click()
            expect(page.locator('#file-list li')).to_have_count(5)
            results.append('OCR permite seleccionar mas de 100 archivos y paginar la cola completa.')
            page.locator('#operation').select_option('merge')

            page.locator('#clear-btn').click()
            content = (work / 'compressed.pdf').read_bytes()
            picker.set_input_files([{'name': f'Documento {i:04d}.pdf', 'mimeType': 'application/pdf', 'buffer': content}
                                    for i in range(args.count)])
            expect(page.locator('#file-list li')).to_have_count(min(100, args.count))
            if args.count > 100:
                page.locator('#next-page').click()
                expect(page.locator('#page-info')).to_contain_text('101')
                page.locator('#previous-page').click()
            started = time.perf_counter()
            with page.expect_download(timeout=180000) as event:
                button.click()
            verify_download(event.value, 'lote-grande.pdf', args.count)
            duration = round(time.perf_counter() - started, 3)
            expect(button).to_be_enabled()
            expect(page.locator('#merge-form')).to_have_attribute('aria-busy', 'false')
            expect(page.locator('#stats')).to_contain_text(f'{args.count} archivos')
            results.append(f'{args.count} PDF / {args.count} paginas: {duration} s, contando carga y descarga.')
            assert errors == [], errors

            for folder, token in zip(ocr_folders, ocr_tokens):
                assert context.request.get(args.url + 'resultados-ocr/' + folder.name + '/compressed_OCR.pdf').status == 404
                assert context.request.post(args.url + 'index.php?action=delete', form={'job': token}).status == 200
                assert folder.is_dir(), 'La limpieza borro la carpeta OCR'
            for relative in ['.runtime/php.ini', 'src/UploadJobs.php', 'tests/browser.py', 'scripts/ocr-worker.py', 'requirements-ocr.txt']:
                assert context.request.get(args.url + relative).status == 404
            job_root = runtime / 'tmp' / 'unir_pdf_jobs'
            remaining = [path.name for path in job_root.iterdir() if path.is_dir()]
            assert remaining == [], f'Cargas temporales pendientes: {remaining}'
            results.append('Sin errores JavaScript ni documentos temporales tras las descargas.')
        finally:
            for token in ocr_tokens:
                context.request.post(args.url + 'index.php?action=delete', form={'job': token})
            browser.close()
    print(json.dumps(results, ensure_ascii=True, indent=2))
finally:
    # Eliminar exclusivamente la carpeta que esta prueba acaba de crear.
    assert work.resolve().parent == runtime.resolve()
    shutil.rmtree(work)
    for folder in ocr_folders:
        assert folder.resolve().parent == (root / 'resultados-ocr').resolve()
        shutil.rmtree(folder)
