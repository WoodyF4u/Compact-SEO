/**
 * Compact SEO - button "Invisible H1" below the article text.
 *
 * The heading is stored in the article text as <h1 class="visually-hidden">: a class of Bootstrap,
 * which comes with Joomla. Visitors do not see it, screen readers and search engines do.
 */
import { JoomlaEditorButton } from 'editor-api';

const T = (key) => Joomla.Text._(`PLG_EDITORS-XTD_COMPACTSEO_${key}`);
const C = (key, ...args) => args.reduce((s, a, i) => s.replace(`%${i + 1}`, a), Joomla.Text._(`COM_COMPACTSEO_JS_${key}`));
const HIDDEN = /[ \t]*<h1\b(?=[^>]*\bclass\s*=\s*"[^"]*\bvisually-hidden\b)[^>]*>[\s\S]*?<\/h1>\s*/i;
const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** Headings 1 in the text: the invisible one, and how many visible ones. */
function read(html) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  const all = [...doc.querySelectorAll('h1')];
  const own = all.find((h) => h.classList.contains('visually-hidden'));
  return { text: own ? own.textContent.trim() : null, visible: all.filter((h) => !h.classList.contains('visually-hidden')).length };
}

const modelName = (id) => String(id).replace(/^gemini-/, 'Gemini ').replace(/-/g, ' ').replace(/\b([a-z])/g, (c) => c.toUpperCase());
const sleep = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

async function post(opts, fields, signal) {
  const body = new FormData();
  Object.entries({ ...fields, [opts.token]: '1' }).forEach(([k, v]) => body.append(k, v));
  const response = await fetch(opts.url, { method: 'POST', body, credentials: 'same-origin', signal });
  const text = await response.text();
  let json;
  try {
    // PHP notices may be printed before the answer (error reporting on).
    json = JSON.parse(text.slice(Math.max(0, text.indexOf('{"success"'))));
  } catch (e) {
    throw new Error(`${C('SERVER_ERROR')} (HTTP ${response.status})`);
  }
  if (!json.success) throw new Error(json.message || C('SERVER_ERROR'));
  return json.data || {};
}

/** As on the screens of Compact SEO: each free model twice when Google is busy, every step is shown. */
async function askAi(opts, fields, status, signal) {
  let last = '';
  let allBusy = true;
  for (let m = 0; m < opts.ai.length; m += 1) {
    const name = modelName(opts.ai[m]);
    status(m ? C('AI_OTHER_MODEL', modelName(opts.ai[m - 1]), name) : C('AI_ASKING', name));
    for (let attempt = 1; attempt <= 2; attempt += 1) {
      if (attempt > 1) {
        status(C('AI_RETRY', attempt, 2, name));
        await sleep(2000);
      }
      const data = await post(opts, { ...fields, model: opts.ai[m] }, signal);
      if (data.status === 'ok') return { text: data.text, note: m ? ` ${C('AI_FALLBACK', name)}` : '' };
      last = data.message || '';
      if (data.status !== 'busy') { allBusy = false; break; }
    }
  }
  throw new Error(allBusy ? C('AI_FREE_BUSY') : (last || C('SERVER_ERROR')));
}

/** The AI buttons below the text field. Only there with a key in the Options of Compact SEO. */
function addAi(dialog, input, editor, title) {
  const opts = Joomla.getOptions('plg_editors-xtd_compactseo');
  if (!opts || !Array.isArray(opts.ai) || !opts.ai.length) return;

  const box = document.createElement('div');
  box.className = 'mb-3';
  box.innerHTML = `<div class="d-flex flex-wrap gap-2">
      <button type="button" class="btn btn-sm btn-outline-secondary" data-ai="ask"><span class="icon-lightbulb" aria-hidden="true"></span> <span></span></button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-ai="reset" hidden></button></div>
    <div class="small mt-1" data-ai="note"></div><div class="mt-2" data-ai="status" role="status"></div>`;
  const el = (name) => box.querySelector(`[data-ai="${name}"]`);
  const [ask, reset, state] = [el('ask'), el('reset'), el('status')];
  ask.lastElementChild.textContent = C('AI');
  reset.textContent = C('AI_RESET');
  el('note').textContent = T('AI_NOTE');
  input.classList.replace('mb-3', 'mb-2');
  input.after(box);

  const show = (text, kind = '') => {
    state.className = `mt-2${kind ? ` alert alert-${kind} py-2 mb-0` : ''}`;
    state.textContent = text;
  };
  const stop = new AbortController();
  dialog.addEventListener('close', () => stop.abort());
  let before = null;

  ask.addEventListener('click', async () => {
    const label = ask.lastElementChild;
    ask.disabled = true;
    label.textContent = C('AI_BUSY');
    try {
      const answer = await askAi(opts, {
        type: 'editor',
        title: title ? title.value : '',
        // Without the invisible H1 that is there now, and without images pasted into the text itself.
        text: editor.getValue().replace(HIDDEN, '').replace(/(["'])data:[^"']*\1/gi, '""').slice(0, 100000),
        language: document.getElementById('jform_language')?.value || '',
      }, show, stop.signal);
      if (stop.signal.aborted) return;
      if (before === null) before = input.value;
      input.value = answer.text.slice(0, input.maxLength);
      reset.hidden = false;
      show(T('AI_FILLED') + answer.note, 'success');
      input.focus();
    } catch (e) {
      if (!stop.signal.aborted) show(e.message, 'warning');
    } finally {
      ask.disabled = false;
      label.textContent = C('AI');
    }
  });
  reset.addEventListener('click', () => {
    input.value = before;
    before = null;
    reset.hidden = true;
    show(C('AI_RESET_DONE'));
    input.focus();
  });
}

/** Menu items that still show a title above the text of this article: say which setting, with a link. */
function menuNotice(box) {
  const items = Joomla.getOptions('plg_editors-xtd_compactseo.menu') || [];
  box.hidden = !items.length;
  items.forEach((item) => {
    const what = [item.title && T('MENU_TITLE'), item.heading && T('MENU_HEADING')].filter(Boolean).join(T('MENU_AND'));
    const line = document.createElement('div');
    // Functions, so that a "$" in a menu title stays as it is.
    line.textContent = `${T('MENU_SHOWS').replace('%1', () => item.name).replace('%2', () => what)} `;
    if (item.url) {
      const link = document.createElement('a');
      link.href = item.url;
      link.target = '_blank';
      link.rel = 'noopener';
      link.className = 'alert-link';
      link.textContent = T('MENU_OPEN');
      line.append(link);
    }
    box.append(line);
  });
}

function open(editor) {
  const now = read(editor.getValue());
  const title = document.getElementById('jform_title');
  const show = document.getElementById('jform_attribs_show_title');
  const dialog = document.createElement('dialog');
  dialog.setAttribute('aria-labelledby', 'cs-h1-title');
  dialog.style.cssText = 'width:min(34rem,92vw);padding:1.5rem;border:1px solid #adb5bd;border-radius:.4rem;color:var(--body-color,#212529);background:var(--body-bg,#fff)';
  dialog.innerHTML = `<form method="dialog">
    <h2 id="cs-h1-title" class="h4"></h2>
    <p data-cs="why"></p>
    <label class="form-label" for="cs-h1-text"></label>
    <input class="form-control mb-3" id="cs-h1-text" type="text" required maxlength="200" autocomplete="off">
    <div class="form-check mb-1" data-cs="hide"><input class="form-check-input" id="cs-h1-hide" type="checkbox" checked>
      <label class="form-check-label" for="cs-h1-hide"></label><div class="small" data-cs="note"></div></div>
    <p class="alert alert-warning mt-3" data-cs="other" hidden></p>
    <div class="alert alert-warning mt-3" data-cs="menu" hidden></div>
    <div class="d-flex flex-wrap gap-2 mt-4">
      <button type="submit" class="btn btn-primary" value="save"></button>
      <button type="button" class="btn btn-danger" data-cs="remove"></button>
      <button type="button" class="btn btn-secondary" data-cs="cancel"></button>
    </div></form>`;
  const el = (name) => dialog.querySelector(`[data-cs="${name}"]`);
  const input = dialog.querySelector('#cs-h1-text');
  const hide = dialog.querySelector('#cs-h1-hide');
  dialog.querySelector('h2').textContent = T('BUTTON');
  el('why').textContent = T('WHY');
  dialog.querySelector('label[for="cs-h1-text"]').textContent = T('TEXT');
  dialog.querySelector('label[for="cs-h1-hide"]').textContent = T('HIDE_TITLE');
  el('note').textContent = T('HIDE_TITLE_NOTE');
  el('other').textContent = T('OTHER_H1');
  el('other').hidden = !now.visible;
  menuNotice(el('menu'));
  // Nothing to ask when the title is off already, or when the form does not have the field.
  el('hide').hidden = !show || show.value === '0';
  dialog.querySelector('[value="save"]').textContent = T(now.text === null ? 'ADD' : 'UPDATE');
  el('remove').textContent = T('REMOVE');
  el('remove').hidden = now.text === null;
  el('cancel').textContent = T('CANCEL');
  input.value = now.text ?? (title ? title.value.trim() : '');

  addAi(dialog, input, editor, title);

  const done = (key) => {
    dialog.close();
    Joomla.renderMessages({ success: [T(key)] });
  };

  dialog.querySelector('form').addEventListener('submit', (ev) => {
    ev.preventDefault();
    const text = input.value.replace(/\s+/g, ' ').trim();
    if (!text) { input.value = ''; input.reportValidity(); return; }
    editor.setValue(`<h1 class="visually-hidden">${esc(text)}</h1>\n${editor.getValue().replace(HIDDEN, '')}`);
    if (show && !el('hide').hidden && hide.checked) {
      show.value = '0';
      show.dispatchEvent(new Event('change', { bubbles: true }));
    }
    done('ADDED');
  });
  el('remove').addEventListener('click', () => {
    editor.setValue(editor.getValue().replace(HIDDEN, ''));
    done('REMOVED');
  });
  el('cancel').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => dialog.remove());
  document.body.append(dialog);
  dialog.showModal();
  input.focus();
  input.select();
}

JoomlaEditorButton.registerAction('compactseo-h1', (editor) => open(editor));
