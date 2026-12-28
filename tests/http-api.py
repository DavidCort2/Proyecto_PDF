"""Valida tandas, orden, limites y limpieza a traves de HTTP. Solo usa la biblioteca estandar."""
import argparse
import json
import os
import shutil
import subprocess
import time
import uuid
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, ProxyHandler, build_opener

parser = argparse.ArgumentParser()
parser.add_argument('--url', default='http://127.0.0.1:8000/')
args = parser.parse_args()
root = Path(__file__).resolve().parent.parent
runtime = root / '.runtime'
work = runtime / ('prueba API ' + uuid.uuid4().hex)
work.mkdir()
php = (runtime / 'php-path.txt').read_text(encoding='utf-8').strip()
opener = build_opener(ProxyHandler({}))
tokens = []

def request(action, fields=None, files=(), method='POST', query=None):
    url = args.url + 'index.php?' + urlencode({'action': action, **(query or {})})
    headers = {}
    data = None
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
        response = opener.open(Request(url, data=data, headers=headers, method=method), timeout=60)
    except HTTPError as error:
        response = error
    with response:
        body = response.read()
        if 'application/json' in response.headers.get('Content-Type', ''):
            body = json.loads(body)
        return response.status, body

def create():
    status, body = request('create', {'expected_files': 2})
    assert status == 200, body
    tokens.append(body['job'])
    return body['job']

try:
    subprocess.run([php, '-c', str(runtime / 'php.ini'), str(root / 'tests/create-fixtures.php'), str(work)], check=True)
    first, second = work / 'compressed.pdf', work / 'landscape.pdf'
    assert request('create', {'expected_files': 5001})[0] == 422
    assert request('download', method='GET', query={'job': '../../index.php'})[0] == 400
    token = create()
    assert request('merge', {'job': token})[0] == 422
    assert request('upload', {'job': token, 'offset': 1, 'expected_files': 1}, [first])[0] == 409
    assert request('upload', {'job': token, 'offset': 0, 'expected_files': 2}, [first])[0] == 422
    status, body = request('upload', {'job': token, 'offset': 0, 'expected_files': 1}, [first])
    assert status == 200 and body['uploaded'] == 1, body
    assert request('upload', {'job': token, 'offset': 0, 'expected_files': 1}, [second])[0] == 409
    assert request('merge', {'job': token})[0] == 422
    assert request('upload', {'job': token, 'offset': 1, 'expected_files': 1}, [second])[0] == 200
    status, merged = request('merge', {'job': token})
    assert status == 200 and merged['files'] == 2, merged
    assert request('merge', {'job': token}) == (200, merged)
    status, body = request('download', method='GET', query={'job': token})
    assert status == 200 and body.startswith(b'%PDF-') and len(body) == merged['bytes']
    assert request('download', method='GET', query={'job': token})[0] == 404
    job_root = runtime / 'tmp/unir_pdf_jobs'
    assert not (job_root / token).exists()

    over_limit = create()
    state_file = job_root / over_limit / 'estado.json'
    state = json.loads(state_file.read_text(encoding='utf-8'))
    state['bytes'] = 2147483648
    state_file.write_text(json.dumps(state), encoding='utf-8')
    assert request('upload', {'job': over_limit, 'offset': 0, 'expected_files': 1}, [first])[0] == 413
    assert request('delete', {'job': over_limit})[0] == 200

    expired = create()
    expiry = time.time() - 3700
    os.utime(job_root / expired / 'estado.json', (expiry, expiry))
    assert request('merge', {'job': expired})[0] == 410
    fresh = create()
    assert not (job_root / expired).exists()
    assert (job_root / fresh).exists()
    print('OK: tandas incompletas, orden, duplicados, limites, descarga unica, caducidad y limpieza.')
finally:
    for token in tokens:
        request('delete', {'job': token})
    assert work.resolve().parent == runtime.resolve()
    shutil.rmtree(work)
