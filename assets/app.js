(() => {
  'use strict';
  const byId = id => document.getElementById(id);
  const form = byId('merge-form');
  const picker = byId('picker');
  const pick = byId('pick-btn');
  const clear = byId('clear-btn');
  const list = byId('file-list');
  const submit = byId('merge-btn');
  const zone = byId('dropzone');
  const status = byId('operation-status');
  const statusText = byId('status-text');
  const progress = byId('operation-progress');
  const operation = byId('operation');
  const language = byId('ocr-language');
  let ocrAvailable = false;
  let ocrLanguages = [];
  let checkingOcr = false;
  const isOcr = () => operation.value === 'ocr';
  const buttonLabel = () => isOcr() ? (activeJob ? 'Reanudar cola OCR' : 'Procesar cola OCR') : 'Unir y descargar PDF';
  const limits = Object.fromEntries(Object.entries(form.dataset).map(([key, value]) => [key, Number(value)]));
  const files = [];
  const pageSize = 100;
  let page = 0;
  let sending = false;
  let activeJob = null;
  let activeRequest = null;
  let outcomes = [];
  const formatSize = bytes => (bytes / (bytes < 1048576 ? 1024 : 1048576)).toLocaleString('es-CO', { maximumFractionDigits: 1 }) + (bytes < 1048576 ? ' KB' : ' MB');

  function message(text, error = false, percent = null) {
    status.hidden = false;
    status.classList.toggle('error', error);
    status.setAttribute('role', error ? 'alert' : 'status');
    statusText.textContent = text;
    progress.hidden = percent === null;
    if (percent === undefined) progress.removeAttribute('value');
    else if (percent !== null) progress.value = percent;
  }

  function refresh() {
    const totalSize = files.reduce((total, file) => total + file.size, 0);
    byId('stats').textContent = `${files.length} ${files.length === 1 ? 'archivo' : 'archivos'} · ${formatSize(totalSize)}`;
    byId('empty').hidden = files.length !== 0;
    const maximumFiles = isOcr() ? limits.ocrFiles : limits.maxFiles;
    const maximumBytes = isOcr() ? Infinity : limits.maxBytes;
    const locked = sending || (isOcr() && activeJob !== null);
    const languageReady = language.value.split('+').every(value => ocrLanguages.includes(value));
    submit.disabled = files.length < (isOcr() ? 1 : 2) || files.length > maximumFiles || totalSize > maximumBytes || sending ||
      (isOcr() && (!ocrAvailable || !languageReady || checkingOcr));
    operation.disabled = locked;
    language.disabled = locked;
    byId('check-ocr').disabled = sending || checkingOcr;
    byId('ocr-options').hidden = !isOcr();
    byId('drop-title').textContent = isOcr() ? 'Agrega los PDF para reconocer su texto' : 'Agrega los PDF que quieras unir';
    byId('empty').textContent = isOcr() ? 'Agrega al menos un PDF escaneado para convertirlo.' : 'Aún no has agregado archivos. Necesitas al menos dos.';
    if (!sending) submit.textContent = buttonLabel();
    pick.disabled = locked;
    picker.disabled = locked;
    clear.disabled = sending || files.length === 0;
    form.setAttribute('aria-busy', String(sending));
    page = Math.min(page, Math.max(0, Math.ceil(files.length / pageSize) - 1));
    const start = page * pageSize;
    const end = Math.min(start + pageSize, files.length);
    const fragment = document.createDocumentFragment();
    for (let index = start; index < end; index++) {
      const file = files[index];
      const row = document.createElement('li');
      const icon = document.createElement('span');
      icon.className = 'pdf-icon';
      icon.textContent = 'PDF';
      const meta = document.createElement('span');
      meta.className = 'file-meta';
      const name = document.createElement('span');
      name.className = 'file-name';
      name.textContent = `${index + 1}. ${file.name}`;
      name.title = file.name;
      const size = document.createElement('span');
      size.className = 'file-size';
      const outcome = isOcr() ? outcomes[index] : null;
      size.textContent = formatSize(file.size) + (outcome ? ` · ${outcome.label}` : (isOcr() ? ' · En cola' : ''));
      size.classList.toggle('failed', outcome?.status === 'failed');
      meta.append(name, size);
      const actions = document.createElement('span');
      actions.className = 'actions';
      for (const [label, title, action, disabled] of [
        ['↑', 'Subir', 'up', index === 0],
        ['↓', 'Bajar', 'down', index === files.length - 1],
        ['×', 'Quitar', 'delete', false],
      ]) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'mini' + (action === 'delete' ? ' delete' : '');
        button.textContent = label;
        button.title = title;
        button.setAttribute('aria-label', `${title} ${file.name}`);
        button.dataset.action = action;
        button.dataset.index = String(index);
        button.disabled = locked || disabled;
        actions.append(button);
      }
      row.append(icon, meta, actions);
      fragment.append(row);
    }
    list.replaceChildren(fragment);
    byId('pagination').hidden = files.length <= pageSize;
    byId('page-info').textContent = `${start + 1}–${end} de ${files.length}`;
    byId('previous-page').disabled = page === 0;
    byId('next-page').disabled = end === files.length;
  }

  function addFiles(incoming) {
    if (sending || activeJob) return;
    const selected = Array.from(incoming).filter(file => file.name.toLowerCase().endsWith('.pdf'));
    const maximumFiles = isOcr() ? limits.ocrFiles : limits.maxFiles;
    const maximumBytes = isOcr() ? Infinity : limits.maxBytes;
    if (selected.length + files.length > maximumFiles) {
      message(`Puedes procesar hasta ${maximumFiles.toLocaleString('es-CO')} archivos en este modo.`, true);
      return;
    }
    const tooLarge = selected.find(file => limits.fileBytes > 0 && file.size > limits.fileBytes);
    if (tooLarge && !isOcr()) {
      message(`"${tooLarge.name}" supera el máximo de ${formatSize(limits.fileBytes)} por archivo.`, true);
      return;
    }
    if ([...files, ...selected].reduce((total, file) => total + file.size, 0) > maximumBytes) {
      message(`La selección supera ${formatSize(maximumBytes)}. Divide los documentos en varios grupos.`, true);
      return;
    }
    files.push(...selected);
    outcomes = [];
    status.hidden = true;
    if (selected.length !== incoming.length) message('Se omitieron archivos que no tienen extensión PDF.', true);
    refresh();
  }

  function endpoint(action) {
    const url = new URL('index.php', window.location.href);
    url.searchParams.set('action', action);
    return url;
  }

  async function request(action, data, timeout = 120000) {
    const controller = new AbortController();
    activeRequest = controller;
    const timer = setTimeout(() => controller.abort(), timeout);
    try {
      const response = await fetch(endpoint(action), { method: 'POST', body: data, signal: controller.signal });
      const body = await response.json().catch(() => null);
      if (!response.ok || !body || body.error) {
        const error = new Error(body?.error || `El servidor no pudo completar la operación (${response.status}). Vuelve a intentarlo.`);
        error.status = response.status;
        throw error;
      }
      return body;
    } catch (error) {
      if (error.name === 'AbortError') throw new Error('La operación tardó demasiado. Puedes intentarlo de nuevo con un grupo más pequeño.');
      if (error instanceof TypeError) throw new Error('Se perdió la conexión. Comprueba que la ventana del servidor siga abierta e inténtalo de nuevo.');
      throw error;
    } finally {
      clearTimeout(timer);
      activeRequest = null;
    }
  }

  function fields(values) {
    const data = new FormData();
    for (const [key, value] of Object.entries(values)) data.append(key, String(value));
    return data;
  }

  function deleteJob(job) {
    if (job) fetch(endpoint('delete'), { method: 'POST', body: fields({ job }), keepalive: true }).catch(() => {});
  }

  async function checkOcr() {
    if (checkingOcr) return;
    checkingOcr = true;
    byId('ocr-availability').textContent = 'Comprobando OCR…';
    refresh();
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 25000);
    try {
      const response = await fetch(endpoint('capabilities'), { signal: controller.signal });
      const body = await response.json();
      if (!response.ok || !body.ocr) throw new Error();
      ocrAvailable = body.ocr.available;
      ocrLanguages = body.ocr.languages;
      byId('ocr-availability').textContent = body.ocr.message;
      for (const option of language.options) {
        option.disabled = !option.value.split('+').every(value => ocrLanguages.includes(value));
      }
      if (ocrAvailable && language.selectedOptions[0]?.disabled) {
        language.value = [...language.options].find(option => !option.disabled)?.value || 'spa';
      }
    } catch {
      ocrAvailable = false;
      byId('ocr-availability').textContent = 'No se pudo comprobar OCR. Revisa el servidor y vuelve a comprobar.';
    } finally {
      clearTimeout(timer);
      checkingOcr = false;
      refresh();
    }
  }

  operation.addEventListener('change', () => {
    status.hidden = true;
    refresh();
    if (isOcr()) {
      if (files.length > limits.ocrFiles) {
        message(`OCR admite hasta ${limits.ocrFiles.toLocaleString('es-CO')} archivos por cola. Quita archivos para continuar.`, true);
      }
      checkOcr();
    }
  });
  language.addEventListener('change', refresh);
  byId('check-ocr').addEventListener('click', checkOcr);

  pick.addEventListener('click', () => picker.click());
  picker.addEventListener('change', () => { addFiles(picker.files); picker.value = ''; });
  clear.addEventListener('click', () => {
    if (!sending) {
      deleteJob(activeJob);
      activeJob = null;
      files.length = 0;
      outcomes = [];
      page = 0;
      status.hidden = true;
      refresh();
    }
  });
  byId('previous-page').addEventListener('click', () => { page--; refresh(); });
  byId('next-page').addEventListener('click', () => { page++; refresh(); });
  list.addEventListener('click', event => {
    const button = event.target.closest('button[data-action]');
    if (!button || sending || activeJob) return;
    const index = Number(button.dataset.index);
    if (button.dataset.action === 'delete') files.splice(index, 1);
    if (button.dataset.action === 'up') [files[index - 1], files[index]] = [files[index], files[index - 1]];
    if (button.dataset.action === 'down') [files[index], files[index + 1]] = [files[index + 1], files[index]];
    outcomes = [];
    status.hidden = true;
    refresh();
  });
  zone.addEventListener('dragover', event => { event.preventDefault(); if (!sending) zone.classList.add('dragover'); });
  zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));
  zone.addEventListener('drop', event => {
    event.preventDefault();
    zone.classList.remove('dragover');
    if (event.dataTransfer?.files) addFiles(event.dataTransfer.files);
  });

  function showOcrResults(result) {
    byId('ocr-results').hidden = false;
    byId('ocr-folder').textContent = result.folder_path;
    byId('ocr-summary').textContent = `${result.succeeded} guardados · ${result.failed} con error · ${result.completed} de ${result.total} revisados`;
    const download = byId('ocr-download');
    const url = endpoint('ocr-download');
    url.searchParams.set('job', activeJob);
    download.href = url;
    download.download = `${result.folder}.zip`;
    download.hidden = !result.zip_available || result.succeeded === 0;
  }

  function showOutcome(index, file) {
    outcomes[index] = { status: file.status, label: file.status === 'done' ? `Guardado: ${file.output}` : file.error };
    refresh();
  }

  async function runOcrQueue() {
    let state;
    if (activeJob) {
      state = await request('ocr-status', fields({ job: activeJob }));
    } else {
      outcomes = [];
      state = await request('create', fields({ expected_files: files.length, operation: 'ocr', language: language.value }));
      activeJob = state.job;
    }
    showOcrResults(state);
    state.items.forEach((file, index) => {
      if (file.status !== 'pending') showOutcome(index, file);
    });
    for (let index = state.completed; index < files.length; index++) {
      const file = files[index];
      if (index >= state.uploaded) {
        outcomes[index] = { status: 'uploading', label: 'Cargando…' };
        refresh();
        submit.textContent = `Cargando ${index + 1} de ${files.length}…`;
        message(`Cargando ${index + 1} de ${files.length}: ${file.name}`, false, index / files.length * 100);
        try {
          const maximum = Math.min(limits.fileBytes || Infinity, limits.ocrBytes);
          if (file.size > maximum) {
            const error = new Error(`Supera el máximo de ${formatSize(maximum)} por archivo.`);
            error.status = 413;
            throw error;
          }
          const data = fields({ job: activeJob, offset: index, expected_files: 1 });
          data.append('pdfs[]', file, file.name);
          const uploaded = await request('upload', data);
          if (uploaded.uploaded !== index + 1) throw new Error('La carga quedó incompleta. Reanuda la cola.');
        } catch (error) {
          if (![413, 422].includes(error.status)) throw error;
          const skipped = await request('ocr-skip', fields({ job: activeJob, index, name: file.name, error: error.message }));
          showOutcome(index, skipped.file);
          showOcrResults(skipped);
          state = { ...skipped, uploaded: index + 1 };
          continue;
        }
      }
      outcomes[index] = { status: 'processing', label: 'Aplicando OCR…' };
      refresh();
      submit.textContent = `Procesando ${index + 1} de ${files.length}…`;
      const started = Date.now();
      const update = () => message(`Aplicando OCR ${index + 1} de ${files.length}: ${file.name} · ${Math.floor((Date.now() - started) / 1000)} s`, false, index / files.length * 100);
      update();
      const timer = setInterval(update, 1000);
      let result;
      try {
        do {
          result = await request('ocr-next', fields({ job: activeJob, index }), 600000);
          if (result.waiting) {
            outcomes[index] = { status: 'waiting', label: 'Esperando a que termine el OCR de otra cola…' };
            refresh();
            await new Promise(resolve => setTimeout(resolve, 2000));
          }
        } while (result.waiting);
      } finally { clearInterval(timer); }
      showOutcome(index, result.file);
      showOcrResults(result);
      state = { ...result, uploaded: index + 1 };
    }
    activeJob = null;
    message(`Cola OCR terminada: ${state.succeeded} ${state.succeeded === 1 ? 'archivo guardado' : 'archivos guardados'} y ${state.failed} con error. La carpeta de resultados está indicada abajo.`, state.failed > 0);
  }

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (sending || submit.disabled) return;
    sending = true;
    submit.textContent = 'Preparando carga...';
    refresh();
    let elapsedTimer;
    try {
      message(`Preparando ${files.length} archivos...`, false, 0);
      if (isOcr()) {
        await runOcrQueue();
        return;
      }
      const created = await request('create', fields({ expected_files: files.length, operation: operation.value, language: language.value }));
      activeJob = created.job;
      let uploaded = 0;
      while (uploaded < files.length) {
        const batch = [];
        let bytes = 0;
        while (uploaded + batch.length < files.length && batch.length < limits.batchFiles) {
          const file = files[uploaded + batch.length];
          if (batch.length && bytes + file.size > limits.batchBytes) break;
          batch.push(file);
          bytes += file.size;
        }
        submit.textContent = 'Cargando archivos...';
        message(`Cargando archivos ${uploaded + 1}–${uploaded + batch.length} de ${files.length}...`, false, uploaded / files.length * 100);
        const data = fields({ job: activeJob, offset: uploaded, expected_files: batch.length });
        for (const file of batch) data.append('pdfs[]', file, file.name);
        const result = await request('upload', data);
        if (result.uploaded !== uploaded + batch.length) throw new Error('La carga está incompleta. Vuelve a iniciar la unión.');
        uploaded = result.uploaded;
      }
      submit.textContent = 'Uniendo PDF...';
      const started = Date.now();
      const updateElapsed = () => {
        message(`Uniendo ${files.length} archivos · ${Math.floor((Date.now() - started) / 1000)} s`, false, -1);
        progress.removeAttribute('value');
      };
      updateElapsed();
      elapsedTimer = setInterval(updateElapsed, 1000);
      await request('merge', fields({ job: activeJob }), 600000);
      clearInterval(elapsedTimer);
      const url = endpoint('download');
      url.searchParams.set('job', activeJob);
      const link = document.createElement('a');
      link.href = url;
      link.download = 'PDF_Unido.pdf';
      document.body.append(link);
      link.click();
      link.remove();
      activeJob = null; // La descarga elimina su carpeta al terminar de transmitir.
      message('PDF listo. La descarga se ha iniciado. Puedes volver a unir archivos.');
    } catch (error) {
      if (!isOcr() || [404, 410].includes(error.status)) {
        deleteJob(activeJob);
        activeJob = null;
      }
      message((error.message || 'No se pudo completar la operación.') + (isOcr() && activeJob ? ' Puedes reanudar la cola. Los resultados ya guardados se conservan; usa Vaciar lista para empezar otra.' : ''), true);
    } finally {
      clearInterval(elapsedTimer);
      sending = false;
      submit.textContent = buttonLabel();
      progress.hidden = true;
      refresh();
    }
  });
  window.addEventListener('pagehide', () => { activeRequest?.abort(); deleteJob(activeJob); });
  refresh();
})();
