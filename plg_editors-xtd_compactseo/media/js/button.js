/**
 * Compact SEO - button "Invisible H1" below the article text.
 *
 * The heading is stored in the article text as <h1 class="visually-hidden">: a class of Bootstrap,
 * which comes with Joomla. Visitors do not see it, screen readers and search engines do.
 */
import { JoomlaEditorButton } from 'editor-api';

const T = (key) => Joomla.Text._(`PLG_EDITORS-XTD_COMPACTSEO_${key}`);
const HIDDEN = /[ \t]*<h1\b(?=[^>]*\bclass\s*=\s*"[^"]*\bvisually-hidden\b)[^>]*>[\s\S]*?<\/h1>\s*/i;
const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** Headings 1 in the text: the invisible one, and how many visible ones. */
function read(html) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  const all = [...doc.querySelectorAll('h1')];
  const own = all.find((h) => h.classList.contains('visually-hidden'));
  return { text: own ? own.textContent.trim() : null, visible: all.filter((h) => !h.classList.contains('visually-hidden')).length };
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
  // Nothing to ask when the title is off already, or when the form does not have the field.
  el('hide').hidden = !show || show.value === '0';
  dialog.querySelector('[value="save"]').textContent = T(now.text === null ? 'ADD' : 'UPDATE');
  el('remove').textContent = T('REMOVE');
  el('remove').hidden = now.text === null;
  el('cancel').textContent = T('CANCEL');
  input.value = now.text ?? (title ? title.value.trim() : '');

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
