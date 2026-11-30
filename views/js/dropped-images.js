/**
 * Drop zone of the Photos tab.
 *
 * Photos come one by one or as whole folders (drop or folder picker). Each one is
 * shrunk by the browser before it leaves (longest side = the largest product image
 * of the theme), then sent alone: a batch of phone photos never reaches
 * the server at full size, nor all at once.
 *
 * The upload and delete URLs carry the back-office _token (PrestaShop router); each
 * request also sends the CSRF token of the page.
 */
(() => {
  const root = document.getElementById('mintymcpserver-dropped-images');
  if (!root) {
    return;
  }

  const uploadUrl = root.dataset.uploadUrl;
  const csrfToken = root.dataset.csrfToken;
  const maxSide = Number(root.dataset.maxSide);
  const maxBytes = Number(root.dataset.maxBytes);
  const messages = JSON.parse(root.dataset.messages);
  const JPEG_QUALITY = 0.95;
  const ACCEPTED = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

  const input = root.querySelector('#mintymcpserver-dropped-images-input');
  const folderInput = root.querySelector('#mintymcpserver-dropped-images-folder');
  const dropzone = root.querySelector('.mintymcpserver-dropzone');
  const progress = root.querySelector('.mintymcpserver-dropped-images__progress');
  const grid = root.querySelector('.mintymcpserver-dropped-images__grid');
  const empty = root.querySelector('.mintymcpserver-dropped-images__empty');
  const count = root.querySelector('.mintymcpserver-dropped-images__count');
  const template = root.querySelector('#mintymcpserver-dropped-image-template');

  // Without the right to edit products, the page only lists the photos.
  if (!input || !folderInput || !dropzone) {
    return;
  }

  const setCount = (delta) => {
    const total = Number(count.textContent) + delta;
    count.textContent = String(total);
    empty.classList.toggle('d-none', total > 0);
  };

  const format = (text, values) => Object.entries(values)
    .reduce((result, [key, value]) => result.replace(`%${key}%`, String(value)), text);

  // A JPEG of the photo, upright, no larger than maxSide; the file itself when the
  // browser cannot decode it (the server then does the work).
  const shrink = async (file) => {
    if (!('createImageBitmap' in window)) {
      return file;
    }
    let bitmap;
    try {
      bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
      return file;
    }
    const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const context = canvas.getContext('2d');
    // Transparent areas become white, as on the shop.
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    const blob = await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY); });

    return blob || file;
  };

  const addCard = (image) => {
    const card = template.content.firstElementChild.cloneNode(true);
    card.dataset.id = image.id;
    card.querySelector('.mintymcpserver-dropped-image__preview').src = image.previewUrl;
    const name = card.querySelector('.mintymcpserver-dropped-image__name');
    name.textContent = image.name;
    name.title = image.name;
    card.querySelector('.mintymcpserver-dropped-image__meta').textContent = format(messages.meta, {
      width: image.width, height: image.height, size: image.kilobytes,
    });
    card.querySelector('.mintymcpserver-dropped-image__delete').dataset.url = image.deleteUrl;
    grid.append(card);
    setCount(1);
  };

  const report = (line, status, text) => {
    line.querySelector('.mintymcpserver-dropped-images__status').textContent = text;
    line.dataset.status = status;
  };

  // name: the file with the folders it was dropped in ("MINISAC26/face.jpg").
  const send = async ({ file, name, inFolder }) => {
    // In a folder, what is not a picture is left aside without a word (notes, .DS_Store…);
    // a picture of another format is still reported.
    const isPicture = file.type.startsWith('image/') || /\.hei[cf]$/i.test(file.name);
    if (inFolder && (file.name.startsWith('.') || !isPicture)) {
      return;
    }
    const line = document.createElement('li');
    line.innerHTML = '<span class="mintymcpserver-dropped-images__file"></span> <span class="mintymcpserver-dropped-images__status"></span>';
    line.querySelector('.mintymcpserver-dropped-images__file').textContent = name;
    progress.append(line);

    if (/\.hei[cf]$/i.test(file.name) || /hei[cf]/.test(file.type)) {
      report(line, 'error', format(messages.failed, { reason: messages.heic }));

      return;
    }
    if (!ACCEPTED.includes(file.type)) {
      report(line, 'error', format(messages.failed, { reason: messages.notAPicture }));

      return;
    }
    report(line, 'sending', messages.sending);

    try {
      const picture = await shrink(file).catch(() => file);
      if (picture.size > maxBytes) {
        report(line, 'error', format(messages.failed, { reason: messages.tooLarge }));

        return;
      }
      const body = new FormData();
      body.append('image', picture, file.name);
      body.append('name', name);
      body.append('_csrf_token', csrfToken);

      const response = await fetch(uploadUrl, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.image) {
        report(line, 'error', format(messages.failed, { reason: data.error || messages.network }));

        return;
      }
      report(line, 'done', messages.sent);
      addCard(data.image);
    } catch {
      report(line, 'error', format(messages.failed, { reason: messages.network }));
    }
  };

  // One photo at a time, in the order chosen, even across several drops.
  let queue = Promise.resolve();
  const enqueue = (items) => {
    items.forEach((item) => {
      // A failed photo never stops the ones after it.
      queue = queue.then(() => send(item)).catch(() => {});
    });
  };
  const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true });

  // Every file of a dropped entry, down the sub-folders.
  const collect = async (entry, folder, items) => {
    if (entry.isFile) {
      const file = await new Promise((resolve, reject) => { entry.file(resolve, reject); });
      items.push({ file, name: folder + file.name, inFolder: '' !== folder });

      return;
    }
    if (!entry.isDirectory) {
      return;
    }
    const reader = entry.createReader();
    // readEntries() answers by batches, until an empty one.
    for (;;) {
      const batch = await new Promise((resolve, reject) => { reader.readEntries(resolve, reject); });
      if (0 === batch.length) {
        return;
      }
      for (const child of batch) {
        await collect(child, `${folder}${entry.name}/`, items);
      }
    }
  };

  input.addEventListener('change', () => {
    enqueue(Array.from(input.files, (file) => ({ file, name: file.name, inFolder: false })));
    input.value = '';
  });
  folderInput.addEventListener('change', () => {
    enqueue(Array.from(folderInput.files, (file) => ({ file, name: file.webkitRelativePath || file.name, inFolder: true }))
      .sort(byName));
    folderInput.value = '';
  });

  ['dragenter', 'dragover'].forEach((type) => {
    dropzone.addEventListener(type, (event) => {
      event.preventDefault();
      dropzone.classList.add('is-dragging');
    });
  });
  ['dragleave', 'drop'].forEach((type) => {
    dropzone.addEventListener(type, () => dropzone.classList.remove('is-dragging'));
  });
  dropzone.addEventListener('drop', async (event) => {
    event.preventDefault();
    // The entries are read during the event: the browser empties dataTransfer after it.
    const entries = Array.from(event.dataTransfer.items || [], (item) => item.webkitGetAsEntry?.()).filter(Boolean);
    if (0 === entries.length) {
      enqueue(Array.from(event.dataTransfer.files, (file) => ({ file, name: file.name, inFolder: false })));

      return;
    }
    const items = [];
    for (const entry of entries) {
      try {
        await collect(entry, '', items);
      } catch {
        // An unreadable entry is left aside; the others still go.
      }
    }
    enqueue(items.sort(byName));
  });

  grid.addEventListener('click', async (event) => {
    const button = event.target.closest('.mintymcpserver-dropped-image__delete');
    if (!button) {
      return;
    }
    button.disabled = true;
    try {
      const body = new FormData();
      body.append('_csrf_token', csrfToken);
      const response = await fetch(button.dataset.url, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      });
      if (!response.ok) {
        throw new Error();
      }
      button.closest('.mintymcpserver-dropped-image').remove();
      setCount(-1);
    } catch {
      button.disabled = false;
      window.showErrorMessage?.(messages.deleteFailed);
    }
  });
})();
