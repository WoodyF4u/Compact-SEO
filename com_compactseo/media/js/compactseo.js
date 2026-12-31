/**
 * Compact SEO – overview, live checks and per-line saving.
 *
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */
(() => {
  'use strict';

  const opts = Joomla.getOptions('com_compactseo');
  // Links to the administrator: relative in the back end, full address on the site.
  const ADMIN = opts.adminBase || '';

  if (!opts) {
    return;
  }

  const R = opts.rules;
  const state = { filters: {}, search: '', showSystem: localStorage.getItem('compactseo.showSystem') === '1', menu: localStorage.getItem('compactseo.menu') || '' };
  // (the import source is chosen once the helpers below exist)

  /* Pagination per list tab, like Joomla's own lists: the number per page is remembered per tab. */
  const PAGE_TABS = ['menu', 'articles', 'images'];
  const LIMITS = [5, 10, 15, 20, 25, 30, 50, 100, 200, 500, 0];
  const page = {};
  const limit = {};
  PAGE_TABS.forEach((tab) => {
    page[tab] = 1;
    const saved = Number(localStorage.getItem(`compactseo.limit.${tab}`));
    limit[tab] = LIMITS.includes(saved) && localStorage.getItem(`compactseo.limit.${tab}`) !== null ? saved : 20;
  });
  /*
   * Published / unpublished / all, on Menu items and Articles; remembered per tab.
   * The numbers on these tabs follow the choice. The dashboard always counts published items only.
   */
  const PUB_TABS = ['menu', 'articles'];
  const PUB_VALUES = ['published', 'unpublished', 'all'];
  const pub = {};
  PUB_TABS.forEach((tab) => {
    const saved = localStorage.getItem(`compactseo.pub.${tab}`);
    pub[tab] = PUB_VALUES.includes(saved) ? saved : 'published';
  });
  const lists = { menu: opts.menu || [], articles: opts.articles || [], images: opts.images || [] };

  /* SEO import: one tab, one or more sources (RSSEO, Route 66). opts.rsseo is the chosen source's data. */
  const IMPORT = opts.rsseo && opts.rsseo.sources ? opts.rsseo : null;
  function useSource(key) {
    state.source = key;
    opts.rsseo = IMPORT.sources[key];
    opts.rsseo.pluginUrl = IMPORT.pluginUrl;
    opts.rsseo.redirectsUrl = IMPORT.redirectsUrl;
    state.rsseoChecked = null;
    state.redirChecked = null;
    state.rsseoResult = null;
    state.redirResult = null;
  }

  /* ---------- helpers ---------- */

  const T = (key, ...args) => {
    let s = Joomla.Text._(`COM_COMPACTSEO_JS_${key}`, key);
    args.forEach((v, i) => { s = s.split(`%${i + 1}`).join(v); });
    return s;
  };
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const len = (v) => [...String(v ?? '')].length;
  const norm = (v) => String(v ?? '').trim().toLowerCase().replace(/\s+/g, ' ');
  const LEVELS = { ok: 0, info: 0, busy: 0, ignored: 0, warn: 1, error: 2 };
  let ignored = new Set(opts.ignored || []);
  const worst = (issues) => issues.reduce((w, i) => (LEVELS[i.level] > LEVELS[w] ? i.level : w), 'ok');
  const issue = (level, text) => ({ level, text });
  const kb = (bytes) => (bytes == null ? '' : `${Math.round(bytes / 1024)} KB`);

  /* ---------- checks ---------- */

  /** Can visitors reach the item? Archived articles (state 2) are still online. Images have no such state. */
  function isPublished(tab, item) {
    if (!item || !PUB_TABS.includes(tab)) return true;
    return tab === 'menu' ? Number(item.published) === 1 : [1, 2].includes(Number(item.state));
  }

  /** Does the item belong in the list with the chosen published filter? */
  function pubMatch(tab, item) {
    return !PUB_TABS.includes(tab) || pub[tab] === 'all' || isPublished(tab, item) === (pub[tab] === 'published');
  }

  // A published item is only compared with other published items: nobody sees the unpublished ones.
  const dupCount = (tab, field, value, item) => {
    const n = norm(value);
    if (!n) return 0;
    const online = isPublished(tab, item);
    return lists[tab].filter((it) => (!online || isPublished(tab, it)) && norm(effective(tab, it, field)) === n).length;
  };

  function effective(tab, item, field) {
    if (field === 'page_title') return item.pageTitle || item.title;
    if (field === 'meta_description') return item.metaDesc;
    return '';
  }

  /** Joomla puts the site name before or after every page title ("Site - Title"): characters that takes. */
  const SITE_EXTRA = Number(opts.siteNameTitle) && String(opts.siteName || '').trim() ? len(String(opts.siteName).trim()) + 3 : 0;
  /** Room left for the title itself. With a very long site name hardly anything would remain: then only a tip. */
  const SITE_FITS = R.titleMax - SITE_EXTRA >= R.titleMin + 10;
  const TITLE_ROOM = SITE_FITS ? R.titleMax - SITE_EXTRA : R.titleMax;

  function checkTitle(tab, item, value) {
    const eff = value || item.title;
    const n = len(eff);
    const total = eff.trim() ? n + SITE_EXTRA : 0;
    const issues = [];

    if (!value) issues.push(issue('info', T('USES_FALLBACK', item.title)));
    if (!eff.trim()) issues.push(issue('error', T('EMPTY')));
    else if (n > R.titleMax) issues.push(issue('error', T('TOO_LONG', n - R.titleMax)));
    else if (n < R.titleMin) issues.push(issue('warn', T('TOO_SHORT', R.titleMin)));
    if (SITE_EXTRA && n <= R.titleMax && total > R.titleMax) {
      issues.push(issue(SITE_FITS ? 'warn' : 'info', T('TITLE_WITH_SITE', String(opts.siteName).trim(), total, total - R.titleMax)));
    }
    if (dupCount(tab, 'page_title', eff, item) > 1) issues.push(issue('error', T('DUPLICATE')));

    return { count: total, max: R.titleMax, soft: n <= R.titleMax, issues };
  }

  function checkDesc(tab, item, value) {
    const n = len(value);
    const issues = [];

    if (!value.trim()) issues.push(issue('error', T('DESC_EMPTY')));
    else if (n > R.descMax) issues.push(issue('error', T('TOO_LONG', n - R.descMax)));
    else if (n < R.descMin) issues.push(issue('warn', T('TOO_SHORT', R.descMin)));
    if (value.trim() && dupCount(tab, 'meta_description', value, item) > 1) issues.push(issue('error', T('DUPLICATE')));

    return { count: n, max: R.descMax, min: R.descMin, issues };
  }

  function checkAlias(value) {
    const n = len(value);
    const issues = [];

    if (!value) issues.push(issue('error', T('EMPTY')));
    else {
      if (n > R.aliasMax) issues.push(issue('warn', T('ALIAS_LONG', n - R.aliasMax)));
      if (/[^a-z0-9-]/.test(value)) issues.push(issue('error', T('ALIAS_CHARS')));
      if (/(^|-)(19|20)\d{2}(-|$)/.test(value)) issues.push(issue('warn', T('ALIAS_YEAR')));
      if (/--|^-|-$/.test(value)) issues.push(issue('warn', T('ALIAS_DASHES')));
      const stop = value.split('-').filter((w) => R.stopwords.includes(w));
      if (stop.length) issues.push(issue('info', T('ALIAS_STOPWORDS', [...new Set(stop)].join(', '))));
    }

    return { count: n, max: R.aliasMax, soft: true, issues };
  }

  function h1Check(text, extra = []) {
    const n = len(text);
    const issues = [...extra];

    if (!String(text || '').trim()) issues.push(issue('warn', T('NO_H1')));
    else if (n > R.h1Max) issues.push(issue('warn', T('TOO_LONG', n - R.h1Max)));

    return { count: n, max: R.h1Max, issues };
  }

  /** Is the invisible H1 chosen? (Switching the heading or title on in Joomla itself ends that.) */
  function isHiddenH1(tab, item) {
    if (!item) return false;
    // Moved into the article text (button below the editor): nothing is left of the old way.
    const article = tab === 'menu' ? (item.component === 'com_content' && item.view === 'article' && lists.articles.find((a) => a.id === item.targetId)) : item;
    if (article && article.h1InText) return false;
    return ignored.has(`${tab === 'menu' ? 'menu' : 'article'}|${item.id}|h1hidden`) && (tab === 'menu' ? item.showHeading : item.showTitleSet) === '0';
  }

  /** Published menu item that shows this article: its settings decide about the title, not those of the article. */
  function ownMenu(item) {
    return (item.menuItemId && lists.menu.find((m) => m.id === item.menuItemId && Number(m.published) === 1)) || null;
  }

  /**
   * The old invisible H1 of an overview page (a blog, for example) is no longer used: the page has one H1
   * of its own now, e.g. placed in an article with the button. Our plugin then leaves the old one out.
   * Not for a single article: there the choice also decides whether the article title is visible.
   */
  function oldH1Done(item) {
    if (!item || !isHiddenH1('menu', item) || (item.component === 'com_content' && item.view === 'article')) return '';
    const r = pageResults[pageKey('menu', item)];
    if (!r || r.skip || r.n !== 1 || !r.h[0]) return '';
    // Results from before 0.1.21 do not say whose H1 it is: then only a different text is certain.
    const old = item.pageHeading || item.articleTitle || item.pageTitle || item.title;
    const other = r.c === undefined ? norm(r.h[0]) !== norm(old) : !r.c;
    return other ? r.h[0] : '';
  }

  /** "Remove old choice": heading of the menu item on Hide, without the old text. */
  function removeOldH1(btn) {
    const line = btn.closest('.cs-line');
    btn.disabled = true;
    line.querySelector('.cs-show').value = '0';
    line.querySelector('.cs-value').value = '';
    saveLine(line);
  }

  function menuH1(item, show, heading) {
    if (show === 'hidden') {
      // Pages of other extensions (a booking calendar, a form) have no article to put the H1 in:
      // there the invisible H1 from Compact SEO is the right way, not an old one.
      const old = item.component === 'com_content';
      return { text: heading || item.articleTitle || item.pageTitle || item.title, extra: [issue(old ? 'warn' : 'info', T(old ? 'H1_INVISIBLE_OLD' : 'H1_INVISIBLE_COMPONENT'))], from: 'hidden' };
    }
    const on = show === '' ? Number(item.globalHeading) === 1 : show === '1';

    if (on) {
      return { text: heading || item.pageTitle || item.title, extra: heading ? [] : [issue('info', T('H1_DEFAULT_HEADING'))], from: 'heading' };
    }
    if (item.fallbackSource === 'article') {
      return { text: item.fallbackH1, extra: [issue('info', T('H1_FROM_ARTICLE'))], from: 'article' };
    }
    if (item.fallbackSource === 'articletext') {
      const key = !item.fallbackH1 ? 'H1_NONE_AT_ARTICLE' : item.fallbackHidden ? 'H1_FROM_ARTICLE_HIDDEN' : 'H1_TEXT_AT_ARTICLE';
      return { text: item.fallbackH1, extra: [issue('info', T(key))], from: 'article', textH1: !!item.fallbackH1 && !item.fallbackHidden };
    }
    if (item.fallbackSource === 'category') {
      return { text: item.fallbackH1, extra: [issue('info', T('H1_FROM_CATEGORY'))], from: 'category' };
    }
    if (item.fallbackSource === 'unknown') {
      return { text: item.title, extra: [issue('warn', T('H1_UNKNOWN'))], from: 'unknown' };
    }
    return { text: '', extra: [issue('warn', T('H1_NONE'))], from: 'none' };
  }

  /** Does the article's own menu item show a page heading (then that is the H1)? */
  function menuHeadingOn(item) {
    const menu = item.menuItemId && lists.menu.find((m) => m.id === item.menuItemId);
    if (!menu) return null;
    return (menu.showHeading === '' ? Number(menu.globalHeading) === 1 : menu.showHeading === '1') ? menu : null;
  }

  /** "Show Title" off and no page heading: the first H1 in the text is the H1 of the page. */
  function h1FromText(item) {
    return item.showTitle === false && !menuHeadingOn(item);
  }

  function articleH1Extra(item) {
    const extra = [];
    const extraH1 = h1FromText(item) ? Math.max(0, item.h1InText - 1) : item.h1InText;
    if (extraH1 > 0) extra.push(issue('warn', T('H1_IN_TEXT', extraH1)));
    const menu = menuHeadingOn(item);
    if (menu) extra.push(issue('info', T('H1_FROM_MENU', menu.id)));
    return extra;
  }

  /**
   * Title hidden: the title line is the article title only, the checks are about the H1 in the text.
   */
  function articleTextH1Check(item, value) {
    const issues = [];
    if (!value) issues.push(issue('error', T('EMPTY')));
    const own = ownMenu(item);
    // The invisible H1 of the button below the editor: put in the text on purpose, that is fine.
    if (item.textH1 && item.textH1Hidden) {
      const n = len(item.textH1);
      issues.push(issue('info', T('H1_TEXT_HIDDEN', item.textH1)));
      if (n > R.h1Max) issues.push(issue('warn', T('H1_TEXT_HIDDEN_LONG', n - R.h1Max)));
      return { count: n, max: R.h1Max, soft: true, issues: issues.concat(articleH1Extra(item)) };
    }
    // "Show Title" off for the whole site: the Heading 1 in the text is the chosen way there. One is fine
    // (a tip, the counter is about that heading); too long or more than one is still a warning.
    if (item.textH1 && Number(item.globalTitle) === 0) {
      const n = len(item.textH1);
      issues.push(issue('info', T('H1_TEXT_SITE', item.textH1)));
      if (n > R.h1Max) issues.push(issue('warn', T('H1_TEXT_LONG', n - R.h1Max)));
      return { count: n, max: R.h1Max, soft: true, issues: issues.concat(articleH1Extra(item)) };
    }
    // A visible Heading 1 in the text, or none at all. The H1 belongs to the article title: the
    // counter is about the title, because that is what becomes the H1.
    if (item.textH1) issues.push(issue('warn', T('H1_TEXT_MOVE', item.textH1)));
    else issues.push(issue('warn', T('H1_TEXT_NONE')));
    issues.push(issue('info', own ? T('H1_STEP_TITLE_MENU', own.id) : T('H1_STEP_TITLE')));
    if (own) issues.push(issue('info', T('H1_STEP_SHOW_MENU', own.id)));
    if (item.textH1) issues.push(issue('info', T('H1_STEP_H2', own ? 3 : 2)));
    issues.push(issue('info', T('H1_STEP_HIDDEN')));
    const extraH1 = Math.max(0, item.h1InText - 1);
    if (extraH1 > 0) issues.push(issue('warn', T('H1_IN_TEXT', extraH1)));
    return { count: len(value), max: R.h1Max, soft: true, issues };
  }

  /** <meta> tags pasted into the article text, for example a second description. */
  function metaTextIssues(item) {
    const m = item.metaInText || {};
    if (m.description) return [issue('error', T('META_IN_TEXT_DESC', m.total))];
    return m.total ? [issue('warn', T('META_IN_TEXT', m.total))] : [];
  }

  /**
   * Code in the article text that does not belong there (pasted from AI chats or Word).
   * Empty paragraphs are only a tip; everything else is a warning.
   */
  const HTML_CODES = ['ai', 'data', 'word', 'tags', 'invisible', 'comment', 'style', 'attr', 'font', 'span', 'empty'];

  /** What "Clean up" can remove by itself; inline styles, old tags and page parts need a person. */
  const CLEAN_CODES = ['meta', 'ai', 'data', 'word', 'invisible', 'comment', 'span'];

  const cleanSummary = (removed) => CLEAN_CODES.filter((c) => removed[c]).map((c) => T(`CLEAN_R_${c.toUpperCase()}`, removed[c])).join(', ');

  /** "Clean up" for one article: preview first, then save after a yes; undo while the page is open. */
  async function cleanArticle(card, mode) {
    const id = Number(card.dataset.id);
    const item = findItem('articles', id);
    const panel = card.querySelector('.cs-clean-panel');
    const open = card.querySelector('.cs-clean-open');
    const busy = (btn) => { if (btn) { btn.disabled = true; btn.innerHTML = spinner(T('IGNORE_BUSY')); } };
    try {
      if (mode === 'preview') {
        busy(open);
        const json = await post('clean', { id, mode: 'preview' });
        if (!json.data.changed) {
          panel.hidden = false;
          panel.innerHTML = `<p class="mb-1">${esc(T('CLEAN_NOTHING'))}</p><button type="button" class="btn btn-sm btn-outline-secondary cs-clean-no">${esc(T('ROR_NO'))}</button>`;
        } else {
          panel.hidden = false;
          panel.innerHTML = `<p class="mb-2">${esc(T('CLEAN_ASK', cleanSummary(json.data.removed)))}</p>
            <button type="button" class="btn btn-sm btn-primary cs-clean-yes">${esc(T('CLEAN_YES'))}</button>
            <button type="button" class="btn btn-sm btn-outline-secondary cs-clean-no">${esc(T('ROR_NO'))}</button>`;
        }
      } else if (mode === 'apply') {
        busy(panel.querySelector('.cs-clean-yes'));
        const json = await post('clean', { id, mode: 'apply' });
        item.htmlIssues = json.data.issues || {};
        item.metaInText = json.data.metaInText || {};
        panel.hidden = false;
        panel.innerHTML = `<button type="button" class="btn btn-sm btn-outline-secondary cs-clean-undo">${RESET_ICON} ${esc(T('CLEAN_UNDO'))}</button>`;
        cardNotice(card, json.data.changed ? T('CLEAN_DONE', cleanSummary(json.data.removed)) : T('CLEAN_NOTHING'));
      } else if (mode === 'undo') {
        busy(panel.querySelector('.cs-clean-undo'));
        const json = await post('clean', { id, mode: 'undo' });
        item.htmlIssues = json.data.issues || {};
        item.metaInText = json.data.metaInText || {};
        panel.hidden = true;
        panel.innerHTML = '';
        cardNotice(card, T('CLEAN_UNDONE'));
      }
    } catch (e) {
      panel.hidden = false;
      panel.innerHTML = `<p class="cs-issue cs-error mb-1">${esc(e.message)}</p><button type="button" class="btn btn-sm btn-outline-secondary cs-clean-no">${esc(T('ROR_NO'))}</button>`;
    }
    if (open) open.disabled = false;
    card.querySelector('.cs-html-clean').innerHTML = '';
    evaluateCard(card);
    applyFilter('articles');
  }

  /** Styling for the marked article inside the preview frame. */
  const SHOW_CSS = `body{font:16px/1.6 Roboto,Arial,sans-serif;color:#1c1c1c;margin:1rem 1.25rem}
    img{max-width:100%;height:auto}
    .csm{display:inline-block;font:600 12px/1.3 Arial,sans-serif;padding:1px 6px;margin:0 2px;border-radius:3px;vertical-align:middle;cursor:pointer;white-space:nowrap}
    .csm-y{background:#ffe066;color:#000;border:1px solid #c99a00}
    .csm-r{background:#f8d0d0;color:#7a0000;border:1px solid #c62828}
    .csm-b{background:#d6e9ff;color:#003c7a;border:1px solid #2f6fb5}
    [data-csm=y]{background-color:#fff3a8!important;outline:2px dashed #c99a00;outline-offset:1px;cursor:pointer}
    .csm-g{background:#e9ecef;color:#333;border:1px dashed #6b7682}
    [data-csm=g]{outline:1px dashed #6b7682;outline-offset:1px;cursor:pointer}
    [data-csm=r]{background-color:#fde0e0!important;outline:2px solid #c62828;outline-offset:1px;cursor:pointer}
    .csm-now{box-shadow:0 0 0 4px #0d6efd!important}`;

  /**
   * "Show in article": the article in a pop-up with every finding marked, and beside it a list with,
   * per finding, what it is, the code or note itself, and its own clean-up button.
   */
  async function showArticle(card) {
    const id = Number(card.dataset.id);
    const item = findItem('articles', id);
    const btn = card.querySelector('.cs-show-open');
    const label = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = spinner(T('IGNORE_BUSY')); }
    let view;
    try {
      view = (await post('clean', { id, mode: 'show' })).data;
    } catch (e) {
      cardNotice(card, e.message, 'danger');
      if (btn) { btn.disabled = false; btn.innerHTML = label; }
      return;
    }
    if (btn) { btn.disabled = false; btn.innerHTML = label; }

    let changed = false;
    let selected = -1;
    let leftSeen = false;
    const back = document.createElement('div');
    back.className = 'cs-modal-back';
    back.innerHTML = `<div class="cs-modal cs-modal-wide" role="dialog" aria-modal="true" aria-labelledby="cs-modal-h">
        <div class="cs-modal-head"><h2 id="cs-modal-h">${esc(T('SHOW_HEAD', item.title || ''))}</h2>
          <button type="button" class="btn-close cs-modal-x" aria-label="${esc(T('SHOW_CLOSE'))}"></button></div>
        <div class="cs-modal-body">
          <iframe class="cs-modal-frame" sandbox="allow-same-origin" referrerpolicy="no-referrer" title="${esc(T('SHOW'))}"></iframe>
          <div class="cs-modal-side">
            <p class="cs-modal-intro">${esc(T('SHOW_INTRO'))}</p>
            <div class="cs-modal-msg" aria-live="polite"></div>
            <div class="cs-modal-left" hidden></div>
            <ol class="cs-find-list"></ol>
          </div>
        </div>
        <div class="cs-modal-foot">
          <span class="cs-modal-count me-auto"></span>
          <button type="button" class="btn btn-outline-secondary cs-modal-undo" hidden>${RESET_ICON} ${esc(T('CLEAN_UNDO'))}</button>
          <button type="button" class="btn btn-primary cs-modal-all" hidden><span class="icon-wand" aria-hidden="true"></span> ${esc(T('CLEAN_ALL'))}</button>
          <button type="button" class="btn btn-secondary cs-modal-x">${esc(T('SHOW_CLOSE'))}</button></div></div>`;
    const frame = back.querySelector('iframe');
    const list = back.querySelector('.cs-find-list');
    const msg = back.querySelector('.cs-modal-msg');
    const say = (text, type = 'success') => { msg.innerHTML = text ? `<div class="alert alert-${type} py-2 px-3 mb-2">${esc(text)}</div>` : ''; };

    const marksOf = (n) => (frame.contentDocument ? [...frame.contentDocument.querySelectorAll(`[data-csid="${n}"]`)] : []);
    const select = (n, scrollList) => {
      if (frame.contentDocument) frame.contentDocument.querySelectorAll('.csm-now').forEach((el) => el.classList.remove('csm-now'));
      list.querySelectorAll('.cs-find.is-active').forEach((el) => el.classList.remove('is-active'));
      selected = n;
      const row = list.querySelector(`.cs-find[data-n="${n}"]`);
      const marks = marksOf(n);
      marks.forEach((el) => el.classList.add('csm-now'));
      if (marks[0]) marks[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
      if (row) { row.classList.add('is-active'); if (scrollList) row.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
    };

    const row = (x, i) => `<li class="cs-find cs-find-${x.colour}" data-n="${x.id}">
          <div class="cs-find-head"><span class="cs-find-nr">${i + 1}</span><strong>${esc(x.label)}</strong></div>
          <div class="cs-find-info">${esc(x.info)}</div>
          ${x.segments && x.segments.length
            ? `<code class="cs-find-detail">${x.segments.map(([t, gone]) => (gone ? `<del class="cs-del">${esc(t)}</del>` : esc(t))).join('')}</code>`
            : (x.detail ? `<code class="cs-find-detail cs-find-note">${esc(x.detail)}</code>` : '')}
          ${x.keep ? `<div class="cs-find-keep"><span class="icon-check" aria-hidden="true"></span> ${esc(x.keep)}</div>` : ''}
          <div class="cs-find-btns">
            <button type="button" class="btn btn-sm btn-outline-secondary cs-find-goto"><span class="icon-search" aria-hidden="true"></span> ${esc(T('SHOW_GOTO'))}</button>
            ${x.ignored
              ? `<button type="button" class="btn btn-sm btn-outline-secondary cs-find-ignore" data-on="0"><span class="icon-eye" aria-hidden="true"></span> ${esc(T('UNIGNORE'))}</button>`
              : `${x.fix ? `<button type="button" class="btn btn-sm ${x.colour === 'r' ? 'btn-outline-danger' : 'btn-outline-primary'} cs-find-fix"><span class="icon-wand" aria-hidden="true"></span> ${esc(T(x.fix))}</button>` : ''}
                 ${x.colour !== 'y' ? `<button type="button" class="btn btn-sm btn-outline-secondary cs-find-ignore" data-on="1"><span class="icon-eye-close" aria-hidden="true"></span> ${esc(T('IGNORE'))}</button>` : ''}`}
          </div></li>`;

    const render = () => {
      const every = view.findings || [];
      const f = every.filter((x) => !x.ignored);
      const ign = every.filter((x) => x.ignored);
      const base = String(view.base || '').replace(/"/g, '&quot;');
      // Sandboxed without scripts and with a strict policy: only images may load.
      frame.srcdoc = `<!DOCTYPE html><html><head><meta charset="utf-8">
        <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src * data:; style-src 'unsafe-inline'">
        <base href="${base}"><style>${SHOW_CSS}</style></head><body>${view.html || ''}</body></html>`;
      list.innerHTML = (f.length ? f.map(row).join('') : `<li class="cs-find-none">${esc(T('HTML_CLEAN'))}</li>`)
        + (ign.length ? `<li class="cs-find-sep">${esc(T('SHOW_IGNORED', ign.length))}</li>${ign.map(row).join('')}` : '');
      const by = (c) => f.filter((x) => x.colour === c).length;
      const [y, r, b] = [by('y'), by('r'), by('b')];
      back.querySelector('.cs-modal-count').textContent = f.length ? T('SHOW_COUNT_SPLIT', y, r, b) : T('SHOW_COUNT', 0);
      // The yellow points are done, but red or blue ones are left: say what they mean before closing.
      const left = back.querySelector('.cs-modal-left');
      // Once "Go to the first point" was used, the box has done its job: the list itself remains.
      left.hidden = leftSeen || !(y === 0 && (r || b));
      left.classList.toggle('cs-modal-left-b', !r);
      if (!left.hidden) {
        const first = f.find((x) => x.colour === 'r') || f.find((x) => x.colour === 'b');
        left.innerHTML = `<p class="mb-1"><strong>${esc(T('SHOW_LEFT_HEAD'))}</strong></p>
          ${r ? `<p class="mb-1"><span class="cs-dot cs-dot-r"></span>${esc(T(r === 1 ? 'SHOW_LEFT_RED_1' : 'SHOW_LEFT_RED', r))}</p>` : ''}
          ${b ? `<p class="mb-1"><span class="cs-dot cs-dot-b"></span>${esc(T(b === 1 ? 'SHOW_LEFT_BLUE_1' : 'SHOW_LEFT_BLUE', b))}</p>` : ''}
          <button type="button" class="btn btn-sm btn-primary cs-left-first" data-n="${first.id}">${esc(T('SHOW_LEFT_GO'))}</button>`;
      }
      back.querySelector('.cs-modal-all').hidden = !f.some((x) => x.colour === 'y');
      back.querySelector('.cs-modal-undo').hidden = !changed;
    };

    frame.addEventListener('load', () => {
      const doc = frame.contentDocument;
      if (!doc) return;
      // A click on a mark selects it in the list (the frame itself runs no scripts).
      doc.addEventListener('click', (e) => {
        const el = e.target.closest ? e.target.closest('[data-csid]') : null;
        e.preventDefault();
        if (el) select(Number(el.dataset.csid), true);
      });
      if (selected >= 0) select(selected, true);
    });

    // After a change: new view, and the article card in the overview follows. The list may have been
    // drawn again meanwhile (coming back from another browser tab reloads it), so look the card and the
    // item up again instead of using the ones from when the window opened.
    const liveCard = () => document.querySelector(`.cs-item[data-tab="articles"][data-id="${id}"]`);
    let fixedCount = 0;
    const update = (data, text, fixed = 0) => {
      view = data;
      fixedCount = Math.max(0, fixedCount + fixed);
      const now = findItem('articles', id) || item;
      [now, item].forEach((it) => { it.htmlIssues = data.issues || {}; it.metaInText = data.metaInText || {}; });
      const c = liveCard();
      if (c) {
        c.querySelector('.cs-html-clean').innerHTML = '';
        c.querySelector('.cs-clean-panel').hidden = true;
        evaluateCard(c);
        if (text && fixed !== 0) cardNotice(c, fixed > 0 ? T('CLEAN_SAVED_N', fixedCount) : T('CLEAN_UNDONE'));
      }
      render();
      say(text);
    };
    const run = async (button, fields, text) => {
      const all = back.querySelectorAll('button');
      all.forEach((b) => { b.disabled = true; });
      const html = button.innerHTML;
      button.innerHTML = spinner(T('IGNORE_BUSY'));
      try {
        const json = await post('clean', { id, ...fields });
        const before = (view.findings || []).length;
        const after = (json.data.findings || []).length;
        update(json.data, typeof text === 'function' ? text(json.data) : text, fields.mode === 'undo' ? -fixedCount : fields.mode === 'ignore' ? 0 : Math.max(1, before - after));
        return true;
      } catch (e) {
        say(e.message, 'danger');
        if (/gewijzigd|changed/i.test(e.message)) {
          try { update((await post('clean', { id, mode: 'show' })).data, ''); } catch (e2) { /* keep the message */ }
        }
        button.innerHTML = html;
        return false;
      } finally {
        all.forEach((b) => { if (b.isConnected) b.disabled = false; });
      }
    };

    const close = () => {
      back.remove();
      document.removeEventListener('keydown', onKey);
      applyFilter('articles');
      const c = liveCard();
      const b = c && c.querySelector('.cs-show-open');
      if (b) b.focus();
    };
    const onKey = (e) => { if (e.key === 'Escape') close(); };
    back.addEventListener('click', async (e) => {
      const row = e.target.closest('.cs-find');
      if (e.target === back || e.target.closest('.cs-modal-x')) { close(); return; }
      if (e.target.closest('.cs-find-goto') && row) { select(Number(row.dataset.n), false); return; }
      const firstLeft = e.target.closest('.cs-left-first');
      if (firstLeft) {
        leftSeen = true;
        back.querySelector('.cs-modal-left').hidden = true;
        select(Number(firstLeft.dataset.n), true);
        return;
      }
      const ign = e.target.closest('.cs-find-ignore');
      if (ign && row) {
        const on = ign.dataset.on === '1';
        await run(ign, { mode: 'ignore', finding: Number(row.dataset.n), hash: view.hash, on: on ? 1 : 0 }, T(on ? 'SHOW_IGNORE_DONE' : 'SHOW_UNIGNORE_DONE'));
        return;
      }
      const fix = e.target.closest('.cs-find-fix');
      if (fix && row) {
        const n = Number(row.dataset.n);
        const pos = (view.findings || []).findIndex((x) => x.id === n);
        const what = row.querySelector('strong').textContent;
        if (await run(fix, { mode: 'fix', finding: n, hash: view.hash, first: changed ? 0 : 1 }, T('CLEAN_ONE_DONE', what))) {
          changed = true;
          back.querySelector('.cs-modal-undo').hidden = false;
          const next = (view.findings || [])[Math.min(pos, (view.findings || []).length - 1)];
          selected = next ? next.id : -1;
        }
        return;
      }
      if (e.target.closest('.cs-modal-all')) {
        const first = !changed;
        if (await run(e.target.closest('.cs-modal-all'), { mode: 'apply', first: changed ? 0 : 1 }, (d) => (d.changed ? T('CLEAN_DONE', cleanSummary(d.removed || {})) : T('CLEAN_NOTHING')))) {
          changed = changed || first;
          back.querySelector('.cs-modal-undo').hidden = false;
          selected = -1;
        }
        return;
      }
      if (e.target.closest('.cs-modal-undo')) {
        if (await run(e.target.closest('.cs-modal-undo'), { mode: 'undo' }, T('CLEAN_UNDONE'))) {
          changed = false;
          back.querySelector('.cs-modal-undo').hidden = true;
          selected = -1;
        }
        return;
      }
      if (row && !e.target.closest('button')) select(Number(row.dataset.n), false);
    });
    document.addEventListener('keydown', onKey);
    document.body.appendChild(back);
    render();
    back.querySelector('.cs-modal-foot .cs-modal-x').focus();
  }

  function htmlIssues(item) {
    const found = item.htmlIssues || {};
    return HTML_CODES.filter((code) => found[code]).map((code) => issue(code === 'empty' ? 'info' : 'warn', T(`HTML_${code.toUpperCase()}`, found[code])));
  }

  /* ---------- the H1 on the page itself ---------- */

  /*
   * What the H1 should be follows from the settings, but the template decides what is really printed
   * (some print the article title as H2). So the public page is fetched and its headings are read.
   * Results are kept in this browser, per address: { t: time, n: number of H1s, h: [H1 texts],
   * o: [[tag, text] of other headings] } or { t, skip: reason } when the page could not be read.
   */
  const PAGE_STORE = 'compactseo.pagecheck';
  const PAGE_PARALLEL = 3;
  const PAGE_AUTO_MAX = 300;
  const PAGE_WEEK = 7 * 86400000;
  let pageResults = {};
  // Pages that got a notice from the check ("tab|address"): read again each time Compact SEO is opened.
  const pageNoted = new Set();
  try { pageResults = JSON.parse(localStorage.getItem(PAGE_STORE)) || {}; } catch (e) { pageResults = {}; }
  Object.keys(pageResults).forEach((k) => { if (Date.now() - pageResults[k].t > 4 * PAGE_WEEK) delete pageResults[k]; });
  const pageQueue = [];
  const pageBusy = new Set();
  let pageTotal = 0;
  let pageDone = 0;
  let pageStoreTimer = null;

  /** Address of the public page on this host (path and query), or '' when there is nothing to check. */
  function pageKey(tab, item) {
    if (!item || !PUB_TABS.includes(tab) || !item.viewUrl || item.addressChanged || !isPublished(tab, item) || exemptReason(tab, item)) return '';
    try {
      const u = new URL(item.viewUrl, window.location.href);
      return u.pathname + u.search;
    } catch (e) {
      return '';
    }
  }

  function storePages() {
    clearTimeout(pageStoreTimer);
    pageStoreTimer = setTimeout(() => {
      try { localStorage.setItem(PAGE_STORE, JSON.stringify(pageResults)); } catch (e) { /* full or blocked: only kept for this visit */ }
    }, 300);
  }

  async function readPage(key) {
    const u = new URL(key, window.location.origin);
    // hitcount=0: Joomla does not count this as a visit. The second one gets past a page cache.
    u.searchParams.set('hitcount', '0');
    u.searchParams.set('cscheck', String(Date.now()));
    const stop = new AbortController();
    const timer = setTimeout(() => stop.abort(), 20000);
    try {
      // Without cookies: the page as a visitor sees it.
      const response = await fetch(u.href, { credentials: 'omit', cache: 'no-store', signal: stop.signal });
      if (!response.ok) return { skip: `HTTP ${response.status}` };
      // A page for registered users sends visitors to the login form.
      if (response.redirected && new URL(response.url).searchParams.has('return')) return { skip: T('PAGE_LOGIN') };
      if (!/html/i.test(response.headers.get('content-type') || '')) return { skip: T('PAGE_NO_HTML') };
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      const text = (el) => el.textContent.replace(/\s+/g, ' ').trim().slice(0, 200);
      const heads = [...doc.querySelectorAll('h1, h2, h3, h4, h5, h6')].filter((el) => !el.closest('noscript, template'));
      const h1 = heads.filter((el) => el.tagName === 'H1');
      return {
        n: h1.length,
        h: h1.slice(0, 5).map(text),
        // Out of sight for visitors: ours, or a class of the template for screen readers.
        v: !!h1[0] && !!h1[0].closest('.cs-h1-hidden, .visually-hidden, .sr-only, .screen-reader-text, .uk-hidden-visually'),
        // Placed by our own system plugin (the old choice in Compact SEO), not by the text, a module or the template.
        c: !!h1[0] && !!h1[0].closest('.cs-h1-hidden'),
        o: heads.filter((el) => el.tagName !== 'H1').slice(0, 6).map((el) => [el.tagName, text(el)]),
      };
    } catch (e) {
      return { skip: T('PAGE_UNREACHABLE') };
    } finally {
      clearTimeout(timer);
    }
  }

  /** Add pages to the queue; first = in front (a page that was just saved). */
  function queuePages(keys, first = false) {
    if (opts.statsOnly) return;
    [...new Set(keys)].filter((k) => k && !pageBusy.has(k) && !pageQueue.includes(k)).forEach((k) => {
      if (first) pageQueue.unshift(k); else pageQueue.push(k);
      pageTotal += 1;
    });
    while (pageBusy.size < PAGE_PARALLEL && pageQueue.length) runPage(pageQueue.shift());
    renderPageStatus();
  }

  async function runPage(key) {
    pageBusy.add(key);
    const result = await readPage(key);
    pageBusy.delete(key);
    pageResults[key] = { t: Date.now(), s: pageSigns()[key], ...result };
    pageDone += 1;
    storePages();
    PUB_TABS.forEach((tab) => {
      lists[tab].filter((it) => pageKey(tab, it) === key).forEach((it) => {
        const card = document.querySelector(`[data-list="${tab}"] .cs-item[data-id="${it.id}"]`);
        if (card) evaluateCard(card);
      });
    });
    if (!pageQueue.length && !pageBusy.size) { pageTotal = 0; pageDone = 0; settlePages(); }
    queuePages([]);
  }

  /** All done: bring lists and numbers up to date, but never while someone is working in an item. */
  function settlePages() {
    if (document.activeElement && document.activeElement.closest('.cs-item')) {
      document.addEventListener('focusout', () => setTimeout(settlePages, 300), { once: true });
      return;
    }
    PUB_TABS.forEach(applyFilter);
  }

  const allPageKeys = (tab) => [...new Set(lists[tab].map((it) => pageKey(tab, it)).filter(Boolean))];

  /**
   * What Joomla says about the H1 of each page, and the state of the template (overrides, settings, updates).
   * Changed since the check? Then check again.
   */
  function pageSigns() {
    const signs = {};
    const template = opts.templateSign || '';
    const articles = new Map(lists.articles.map((a) => [a.id, a]));
    PUB_TABS.forEach((tab) => lists[tab].forEach((it) => {
      const key = pageKey(tab, it);
      if (!key) return;
      const article = tab === 'menu' && it.component === 'com_content' && it.view === 'article' ? articles.get(it.targetId) : null;
      const parts = [it, article].filter(Boolean).map((x) => [x.title, x.pageTitle, x.showHeading, x.pageHeading, x.showTitle, x.showTitleSet, x.textH1, x.h1InText]);
      const text = JSON.stringify(parts);
      let hash = 0;
      for (let i = 0; i < text.length; i += 1) hash = (hash * 31 + text.charCodeAt(i)) | 0;
      signs[key] = `${signs[key] || template}${tab[0]}${hash}`;
    }));
    return signs;
  }

  /**
   * In the background: pages with a notice, without a result, changed since (the item or the template),
   * or checked more than a week ago. Pages with a notice go first.
   */
  function autoCheckPages() {
    const old = Date.now() - PAGE_WEEK;
    const signs = pageSigns();
    // An old invisible H1, and a result from before 0.1.21 that does not say whose H1 is on the page.
    const unsure = new Set(lists.menu.filter((it) => isHiddenH1('menu', it)).map((it) => pageKey('menu', it))
      .filter((k) => k && pageResults[k] && !pageResults[k].skip && pageResults[k].c === undefined));
    const noted = (k) => PUB_TABS.some((tab) => pageNoted.has(`${tab}|${k}`));
    const keys = [...new Set(PUB_TABS.flatMap(allPageKeys))]
      .filter((k) => noted(k) || !pageResults[k] || pageResults[k].t < old || pageResults[k].s !== signs[k] || unsure.has(k))
      .sort((a, b) => noted(b) - noted(a));
    queuePages(keys.slice(0, PAGE_AUTO_MAX));
  }

  /** Small notice in the corner, only while pages are being read. */
  function renderPageStatus() {
    let box = document.getElementById('cs-pagecheck');
    if (!box) {
      box = document.createElement('div');
      box.id = 'cs-pagecheck';
      box.className = 'cs-pagecheck';
      document.getElementById('compactseo').append(box);
    }
    const busy = pageBusy.size + pageQueue.length > 0;
    box.hidden = !busy;
    box.innerHTML = busy ? spinner(T('PAGE_BUSY', pageDone, pageTotal)) : '';
  }

  /** Something about the heading was saved: the old result no longer counts. */
  function recheckPage(tab, item) {
    const key = pageKey(tab, item);
    if (!key) return;
    delete pageResults[key];
    storePages();
    queuePages([key], true);
  }

  /**
   * Compare the expected H1 with the page. known: is the expected text certain?
   * Returns the issues, corrected where the page shows something else.
   */
  function pageH1Issues(tab, item, issues, expected, known, invisible = false) {
    const key = pageKey(tab, item);
    const r = pageResults[key];
    if (!r) return issues;
    const result = comparePage(r, issues, expected, known, invisible);
    const noted = !!r.skip || r.n === 0 || result.some((x) => LEVELS[x.level] > 0 && !issues.includes(x));
    if (noted) pageNoted.add(`${tab}|${key}`); else pageNoted.delete(`${tab}|${key}`);
    return result;
  }

  function comparePage(r, issues, expected, known, invisible) {
    if (r.skip) return [...issues, issue('info', T('PAGE_SKIPPED', r.skip))];

    const guesses = ['H1_FROM_ARTICLE', 'H1_FROM_CATEGORY', 'H1_FROM_ARTICLE_TEXT', 'H1_FROM_ARTICLE_HIDDEN', 'H1_UNKNOWN'].map((k) => T(k));
    const rest = issues.filter((x) => !guesses.includes(x.text));
    const plain = (s) => norm(s).replace(/[\u2018\u2019]/g, "'").replace(/[\u201c\u201d]/g, '"');
    const want = plain(expected);
    const same = (s) => { const p = plain(s); return !!p && !!want && (p.includes(want) || want.includes(p)); };

    if (r.n === 0 && invisible) return [...rest, issue('warn', T('PAGE_H1_PLUGIN'))];
    if (r.n === 0) {
      const other = known && r.o.find((x) => plain(x[1]) === want);
      if (other) return [...rest, issue('warn', T('PAGE_H1_AS', other[0]))];
      // "No H1" is already there when none was expected.
      return issues.some((x) => x.text === T('NO_H1') || x.text === T('H1_TEXT_NONE')) ? rest : [...rest, issue('warn', T('PAGE_H1_NONE'))];
    }
    if (r.n > 1) return [...rest, issue('warn', T('PAGE_H1_MORE', r.n, r.h.map((x) => `“${x || T('PAGE_EMPTY')}”`).join(', ')))];
    if (!r.h[0]) return [...rest, issue('warn', T('PAGE_H1_EMPTY'))];
    if (known && want && !same(r.h[0])) return [...rest, issue('warn', T('PAGE_H1_OTHER', r.h[0]))];
    if (!known || !want) {
      const none = [T('NO_H1'), T('H1_NONE')];
      return [...rest.filter((x) => !none.includes(x.text)), issue('info', T('PAGE_H1_IS', r.h[0]))];
    }
    return [...issues, issue('info', T(r.v ? 'PAGE_H1_OK_INVISIBLE' : 'PAGE_H1_OK'))];
  }

  function checkAlt(usage, value, decorative, fileName) {
    const n = len(value);
    const issues = [];

    if (decorative) {
      issues.push(issue('info', T('ALT_DECORATIVE')));
    } else if (!value.trim()) {
      issues.push(issue('error', T('ALT_EMPTY')));
    } else {
      if (n > R.altMax) issues.push(issue('warn', T('TOO_LONG', n - R.altMax)));
      // Looks like a file name instead of a sentence: equal to the file name, "artikel-knoppenbalk", or ends in .jpg.
      const words = (t) => norm(String(t).replace(/\.(jpe?g|png|gif|webp|avif|svg)$/i, '').replace(/[-_]+/g, ' '));
      const isName = words(value) === words(fileName)
        || (!/\s/.test(value.trim()) && /[-_]/.test(value))
        || /\.(jpe?g|png|gif|webp|avif|svg)$/i.test(value.trim());
      if (isName) issues.push(issue('warn', T('ALT_IS_FILENAME')));
    }

    return { count: n, max: R.altMax, issues };
  }

  function fileIssues(img) {
    const issues = [];
    const ext = (img.name.split('.').pop() || '').toLowerCase();
    const base = img.name.replace(/\.[^.]+$/, '');

    if (!img.local) {
      issues.push(issue('info', T('IMG_EXTERNAL')));
    } else if (!img.exists) {
      issues.push(issue('error', T('IMG_MISSING')));
    }

    // External image, or a file of an extension (e.g. iCagenda): its name cannot or must not
    // be changed here, so no advice about it.
    if (img.owner) {
      issues.push(issue('info', T('IMG_OWNER', img.owner)));
    } else if (!img.local) {
      // nothing
    } else if (/^(img|dsc|dscn|dcim|pxl|mvimg|screenshot|schermafbeelding|whatsapp|image|afbeelding|foto|photo|untitled|naamloos|scan)([-_ ]?\d.*)?$/i.test(base)
      || /^[\d\s_\-.()]+$/.test(base) || len(base) < 3) {
      issues.push(issue('error', T('IMG_NAME_VAGUE')));
    } else if (/[^a-z0-9-]/.test(base)) {
      issues.push(issue('warn', T('IMG_NAME_CHARS')));
    }

    // The weight limit depends on the size of the image: a page-wide photo may be heavier than an icon.
    const side = Math.max(img.width || 0, img.height || 0);
    const cls = !side ? 'medium' : side <= R.imageSmallPx ? 'small' : side <= R.imageMediumPx ? 'medium' : 'large';
    const maxKb = { small: R.imageKbSmall, medium: R.imageKbMedium, large: R.imageKbLarge }[cls];
    if (img.size != null && maxKb > 0 && img.size > maxKb * 1024) {
      issues.push(issue('error', side ? T('IMG_TOO_HEAVY_SIZE', kb(img.size), maxKb, side) : T('IMG_TOO_HEAVY', kb(img.size), maxKb)));
    }
    if (img.width && img.width > R.imageMaxWidth) {
      issues.push(issue('warn', T('IMG_TOO_WIDE', img.width, R.imageMaxWidth)));
    }
    if (['jpg', 'jpeg', 'png', 'gif'].includes(ext) && R.formatTipKb > 0 && img.size != null && img.size >= R.formatTipKb * 1024) {
      issues.push(issue('info', T('IMG_FORMAT_TIP')));
    }
    if (!img.usages.length) {
      issues.push(issue('info', T('IMG_UNUSED')));
    }

    return issues;
  }

  /* ---------- rendering ---------- */

  const icon = (level) => ({
    ok: '<span class="icon-check-circle text-success" aria-hidden="true"></span>',
    info: '<span class="icon-check-circle text-success" aria-hidden="true"></span>',
    warn: '<span class="icon-exclamation-triangle text-warning" aria-hidden="true"></span>',
    error: '<span class="icon-exclamation-circle text-danger" aria-hidden="true"></span>',
    ignored: '<span class="icon-eye-slash text-muted" aria-hidden="true"></span>',
    // An AI suggestion is on its way: nothing to judge yet.
    busy: '<span class="cs-state-empty" aria-hidden="true"></span>',
  }[level]);

  // Keys being sent to the server right now: the button stays busy, also when the line is redrawn.
  const ignoring = new Set();
  // big: a real button in the action column (file checks of an image); otherwise a small link in the line.
  const ignoreButton = (key, on, big = false) => {
    const cls = big ? 'btn btn-sm btn-outline-secondary cs-ignore' : 'btn btn-link btn-sm p-0 cs-ignore';
    const ico = big ? `<span class="${on ? 'icon-eye-slash' : 'icon-eye'}" aria-hidden="true"></span> ` : '';
    return ignoring.has(key)
      ? `<button type="button" class="${cls}" data-key="${esc(key)}" data-on="${on ? 1 : 0}" disabled><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${esc(T('IGNORE_BUSY'))}</button>`
      : `<button type="button" class="${cls}" data-key="${esc(key)}" data-on="${on ? 1 : 0}">${ico}${esc(on ? T('IGNORE') : T('UNIGNORE'))}</button>`;
  };

  function lineKey(card, line) {
    const tab = card.dataset.tab;
    if (tab === 'images') {
      const usage = lists.images[Number(card.dataset.id)].usages[Number(line.dataset.key)];
      return `image|${usage.articleId}|alt:${usage.location}:${usage.index}`;
    }
    return `${tab === 'menu' ? 'menu' : 'article'}|${card.dataset.id}|${line.dataset.field}`;
  }

  /** Classic floppy disk (body, metal shutter with slider, label): clearer than the small Font Awesome icon. */
  const SAVE_ICON = '<svg class="cs-disk" viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
    + '<path fill-rule="evenodd" d="M1 1h11.2L15 3.8V15H1z M4 2.2h7v3.6H4z M3.4 9h9.2v4.8H3.4z"/>'
    + '<rect x="8.6" y="2.8" width="1.6" height="2.4"/>'
    + '<rect x="4.6" y="10.4" width="6.8" height=".9"/><rect x="4.6" y="12" width="6.8" height=".9"/></svg>';

  function lineHtml({ field, label, value, placeholder = '', textarea = false, extraControl = '', afterControl = '', key = '' }) {
    const input = textarea
      ? `<textarea class="form-control form-control-sm cs-value" rows="2" placeholder="${esc(placeholder)}">${esc(value)}</textarea>`
      : `<input type="text" class="form-control form-control-sm cs-value" value="${esc(value)}" placeholder="${esc(placeholder)}">`;

    return `
      <div class="cs-line" data-field="${field}" data-key="${esc(key)}">
        <label class="cs-label">${esc(label)}</label>
        <div class="cs-control">${extraControl}${input}${afterControl}</div>
        <span class="cs-counter"></span>
        <span class="cs-state"></span>
        <button type="button" class="btn btn-sm btn-outline-primary cs-save" disabled title="${esc(T('SAVE'))}" aria-label="${esc(T('SAVE'))}">
          ${SAVE_ICON} ${esc(T('SAVE'))}
        </button>
        <div class="cs-msg"></div>
      </div>`;
  }

  function badge(text, cls = 'cs-badge-plain') {
    return `<span class="badge ${cls}">${esc(text)}</span>`;
  }

  /**
   * "In sitemap" switch. Stored as ignore key type|id|sitemap; noindex items and articles
   * shown through their own menu item are decided elsewhere, so the switch is locked there.
   */
  function sitemapSwitch(tab, item) {
    const type = tab === 'menu' ? 'menu' : 'article';
    const off = ignored.has(`${type}|${item.id}|sitemap`);
    let locked = '';
    if (/noindex/.test(item.robots || '')) locked = T('SM_LOCKED_NOINDEX');
    else if (tab === 'articles' && item.menuItemId) locked = T('SM_LOCKED_MENU', item.menuItemId);
    else if (tab === 'articles' && !opts.sitemap.articlesOn) locked = T('SM_LOCKED_ARTICLES');
    const id = `cs-sm-${type}-${item.id}`;
    return `
      <div class="form-check form-switch cs-insitemap mb-0" ${locked ? `title="${esc(locked)}"` : ''}>
        <input class="form-check-input cs-sitemap-toggle" type="checkbox" role="switch" id="${id}" data-type="${type}" data-id="${item.id}"
          ${!off && !locked ? 'checked' : ''} ${locked ? 'disabled' : ''}>
        <label class="form-check-label small" for="${id}">${esc(T('IN_SITEMAP'))}</label>
      </div>${tab === 'articles' && item.menuItemId && !/noindex/.test(item.robots || '') && lists.menu.some((m) => m.id === item.menuItemId)
        ? `<button type="button" class="btn btn-link btn-sm cs-goto-menu" data-id="${item.menuItemId}" title="${esc(locked)}">${esc(T('GOTO_MENU_ITEM', item.menuItemId))}</button>` : ''}`;
  }

  /** Open the Menu items tab at one menu item (all filters off so it is surely visible) and highlight it. */
  function gotoMenuItem(id, tab = 'menu') {
    document.querySelector(`#compactseo button[role="tab"][aria-controls="${tab}"]`)?.click();
    state.filters[tab] = 'all';
    if (tab === 'menu') {
      state.menu = '';
      localStorage.setItem('compactseo.menu', '');
      const sel = document.getElementById('cs-menu-filter');
      if (sel) sel.value = '';
    }
    // Only for now: the remembered choice stays as it was.
    pub[tab] = 'all';
    if (state.search) {
      state.search = '';
      const search = document.getElementById('cs-search');
      if (search) search.value = '';
      PAGE_TABS.forEach((tab) => applyFilter(tab));
    }
    const cards = [...document.querySelectorAll(`[data-list="${tab}"] .cs-item`)];
    const index = cards.findIndex((c) => Number(c.dataset.id) === id);
    if (index < 0) return;
    const per = limit[tab] || cards.length || 1;
    page[tab] = Math.floor(index / per) + 1;
    applyFilter(tab);
    const card = cards[index];
    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    card.classList.add('cs-highlight');
    setTimeout(() => card.classList.remove('cs-highlight'), 2500);
  }

  async function toggleSitemap(input) {
    const on = input.checked;
    input.disabled = true;
    try {
      const json = await post('ignore', { type: input.dataset.type, id: input.dataset.id, field: 'sitemap', ignore: on ? 0 : 1 });
      ignored = new Set(json.data.ignored || []);
      if (json.data.urls) opts.sitemap.urls = json.data.urls;
      if (json.data.status) opts.sitemap.status = json.data.status;
      renderSitemap();
      evaluateCard(input.closest('.cs-item'));
      if (input.dataset.type === 'menu') renderMenuBulk();
      cardNotice(input.closest('.cs-item'), `${on ? T('SM_INCLUDED') : T('SM_EXCLUDED')} ${json.data.sitemapUpdated ? T('SM_UPDATED') : T('SM_NOT_UPDATED')}`);
    } catch (e) {
      input.checked = !on;
      cardNotice(input.closest('.cs-item'), e.message, 'danger');
    }
    input.disabled = false;
  }

  function actions(item, viewLabel, tab) {
    return `
      <div class="ms-auto cs-actions">
        ${sitemapSwitch(tab, item)}
        ${item.viewUrl ? `<a class="btn btn-sm btn-outline-secondary" href="${esc(item.viewUrl)}" target="_blank" rel="noopener">${esc(viewLabel)}</a>` : ''}
        <a class="btn btn-sm btn-outline-primary" href="${esc(item.editUrl)}" target="_blank" rel="noopener">${esc(Joomla.Text._('JACTION_EDIT'))} #${item.id}</a>
      </div>`;
  }

  /** "AI-voorstel" button: only when a Gemini key is set in the Options. */
  function aiButton(titleKey = 'AI_TITLE') {
    if (!opts.ai) return '';
    return `<button type="button" class="btn btn-sm btn-outline-secondary cs-propose cs-ai" title="${esc(T(titleKey))}"><span class="icon-lightbulb" aria-hidden="true"></span> ${esc(T('AI'))}</button>`;
  }

  /** The buttons after a field: "Proposal" (no AI), "AI suggestion" and the reset arrow, as far as they apply. */
  function tools(proposal, aiKey) {
    const ai = aiKey ? aiButton(aiKey) : '';
    const html = proposal + ai;
    return html ? html + resetButton('cs-propose cs-ai-reset', 'btn-sm') : '';
  }

  /** "Proposal" button of one kind: desc (first sentences), title, h1, alias. */
  function proposalButton(kind) {
    return `<button type="button" class="btn btn-sm btn-outline-secondary cs-propose cs-proposal" data-propose="${kind}" title="${esc(T(`PROPOSE_${kind.toUpperCase()}_TITLE`))}">${esc(T('PROPOSE'))}</button>`;
  }

  /** Cut a text at a word boundary so it is at most max characters. */
  function cutWords(text, max) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (len(clean) <= max) return clean;
    let out = '';
    for (const w of clean.split(' ')) {
      const next = out ? `${out} ${w}` : w;
      if (len(next) > max) break;
      out = next;
    }
    return (out || [...clean].slice(0, max).join('')).replace(/[\s,;:–-]+$/, '');
  }

  /** Text for a "Proposal" button, or '' when there is nothing sensible to propose. */
  function proposalText(kind, card, line, item) {
    const field = (name) => card.querySelector(`.cs-line[data-field="${name}"] .cs-value`)?.value.trim() || '';
    if (kind === 'desc') return propose(item.excerpt);
    if (kind === 'title') {
      const base = cutWords(item.title, TITLE_ROOM);
      const site = String(opts.siteName || '').trim();
      // Joomla adds the site name itself when "Site Name in Page Titles" is on: do not add it twice.
      if (site && !Number(opts.siteNameTitle) && base.toLowerCase() !== site.toLowerCase()) {
        const full = `${base} | ${site}`;
        if (len(full) <= R.titleMax) return full;
      }
      return base;
    }
    if (kind === 'h1') {
      const source = card.dataset.tab === 'menu' ? (field('page_title') || item.title) : (field('page_title') || item.title);
      // A page title with the site name in it is not a heading: drop "| Site".
      return cutWords(source.replace(/\s+[|–-]\s+[^|–-]+$/, '') || source, R.h1Max);
    }
    if (kind === 'alias') {
      const words = [...new Set(slug(field('title') || item.title).split('-')
        .filter((w) => w && !R.stopwords.includes(w) && !/^(19|20)\d{2}$/.test(w)))];
      // Too long: leave out the shortest words first (they carry the least meaning), keeping the
      // order, instead of cutting the title off halfway a sentence.
      while (words.length > 1 && len(words.join('-')) > R.aliasMax) {
        let at = words.length - 1;
        words.forEach((w, i) => { if (len(w) < len(words[at]) || (len(w) === len(words[at]) && i > at)) at = i; });
        words.splice(at, 1);
      }
      const out = words.join('-');
      return len(out) <= R.aliasMax ? out : out.slice(0, R.aliasMax).replace(/-[^-]*$/, '') || out.slice(0, R.aliasMax);
    }
    return '';
  }

  /** Round arrow: puts back the text from before the AI suggestion. Disabled until there is one. */
  const RESET_ICON = '<svg class="cs-reset-icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
    + '<path fill-rule="evenodd" d="M8 3a5 5 0 1 1-4.546 2.914.5.5 0 0 0-.908-.417A6 6 0 1 0 8 2v1z"/>'
    + '<path d="M8 4.466V.534a.25.25 0 0 0-.41-.192L5.23 2.308a.25.25 0 0 0 0 .384l2.36 1.966A.25.25 0 0 0 8 4.466z"/></svg>';

  function resetButton(cls, size = '') {
    return `<button type="button" class="btn ${size} btn-outline-secondary cs-reset ${cls}" disabled title="${esc(T('AI_RESET'))}" aria-label="${esc(T('AI_RESET'))}">${RESET_ICON}</button>`;
  }

  /** Remember the text from before the first AI suggestion, so the reset button can put it back. */
  function rememberBeforeAi(holder, input, dirty) {
    if (holder.dataset.beforeAi === undefined) {
      holder.dataset.beforeAi = input.value;
      holder.dataset.beforeAiDirty = dirty ? '1' : '';
    }
  }

  function forgetBeforeAi(holder) {
    delete holder.dataset.beforeAi;
    delete holder.dataset.beforeAiDirty;
    holder.querySelectorAll('.cs-ai-reset, .cs-rename-ai-reset').forEach((b) => { b.disabled = true; });
  }

  function resetAi(btn) {
    const rename = btn.classList.contains('cs-rename-ai-reset');
    const holder = rename ? btn.closest('.cs-rename-form') : btn.closest('.cs-line');
    if (!holder || holder.dataset.beforeAi === undefined) return;
    const card = holder.closest('.cs-item');
    const input = holder.querySelector(rename ? '.cs-rename-input' : '.cs-value');
    const wasDirty = holder.dataset.beforeAiDirty === '1';
    input.value = holder.dataset.beforeAi;
    forgetBeforeAi(holder);
    if (rename) {
      const msg = card.querySelector('.cs-rename-ai-msg');
      msg.className = 'cs-rename-ai-msg small mt-1 text-muted';
      msg.textContent = T('AI_RESET_DONE');
      input.focus();
      return;
    }
    delete holder.dataset.serverError;
    delete holder.dataset.notice;
    // Back to the saved text: nothing left to save.
    holder.classList.toggle('cs-dirty', wasDirty);
    holder.querySelector('.cs-save').disabled = !wasDirty;
    holder.dataset.notice = T('AI_RESET_DONE');
    evaluateCard(card);
    input.focus();
  }

  /** Seconds to wait before each attempt with one model: at once, then once more after 2 seconds. */
  const AI_PAUSES = [0, 2];

  const modelName = (id) => String(id).replace(/^gemini-/, 'Gemini ').replace(/-/g, ' ')
    .replace(/\b([a-z])/g, (c) => c.toUpperCase());

  const sleep = (sec) => new Promise((resolve) => { setTimeout(resolve, sec * 1000); });

  /**
   * Ask Gemini, one request per attempt, and report each step through status(text):
   * when Google is busy, try again after a pause, then move on to the next free model.
   * Resolves with the answer data ({ text, model, fallback }), rejects with a readable error.
   */
  async function runAi(fields, status) {
    const models = Array.isArray(opts.ai) ? opts.ai : [];
    let lastMessage = '';
    let allBusy = true;
    status(T('AI_ASKING', modelName(models[0])));

    for (let m = 0; m < models.length; m += 1) {
      if (m > 0) status(T('AI_OTHER_MODEL', modelName(models[m - 1]), modelName(models[m])));

      for (let a = 0; a < AI_PAUSES.length; a += 1) {
        if (AI_PAUSES[a] > 0) {
          status(T('AI_RETRY', a + 1, AI_PAUSES.length, modelName(models[m])));
          await sleep(AI_PAUSES[a]);
        }

        const json = await post('suggest', { ...fields, model: models[m] });
        const data = json.data || {};
        if (data.status === 'ok') return { ...data, fallback: m > 0 };

        lastMessage = data.message || '';
        if (data.status !== 'busy') allBusy = false;
        // Out of free quota or unknown model: another attempt with this model will not help.
        if (data.status !== 'busy') break;
      }
    }
    // Every model busy or not answering: a plain explanation instead of the technical error.
    const error = new Error(allBusy && models.length ? T('AI_FREE_BUSY') : (lastMessage || T('SERVER_ERROR')));
    error.busy = allBusy && models.length > 0;
    throw error;
  }

  const spinner = (text) => `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${esc(text)}`;

  /** "AI-voorstel" next to a page title, meta description or alt text. */
  async function aiSuggest(btn) {
    const line = btn.closest('.cs-line');
    const card = line.closest('.cs-item');
    let fields;
    if (card.dataset.tab === 'images') {
      const img = lists.images[Number(card.dataset.id)];
      const usage = img.usages[Number(line.dataset.key)] || {};
      fields = { type: 'image', id: usage.articleId || 0, path: img.path, field: 'alt' };
    } else {
      fields = { type: card.dataset.tab === 'menu' ? 'menu' : 'article', id: card.dataset.id, field: line.dataset.field };
    }
    const label = btn.innerHTML;
    const status = (text) => {
      line.dataset.aiStatus = text;
      evaluateCard(card);
    };

    btn.disabled = true;
    btn.innerHTML = spinner(T('AI_BUSY'));
    delete line.dataset.serverError; delete line.dataset.serverLevel;

    try {
      const data = await runAi(fields, status);
      delete line.dataset.aiStatus;
      const input = line.querySelector('.cs-value');
      rememberBeforeAi(line, input, line.classList.contains('cs-dirty'));
      line.querySelector('.cs-ai-reset')?.removeAttribute('disabled');
      input.value = data.text;
      input.focus();
      input.dispatchEvent(new Event('input', { bubbles: true }));
      line.dataset.notice = `${T('AI_FILLED')}${data.fallback ? ` ${T('AI_FALLBACK', modelName(data.model))}` : ''}`;
      evaluateCard(card);
    } catch (e) {
      // Keep the error next to the line, like save errors, until the next edit.
      delete line.dataset.aiStatus;
      // Gemini busy: an orange note with advice (and the non-AI "Proposal" button where there is one), not a red error.
      const propose = line.querySelector('.cs-propose:not(.cs-ai):not(.cs-ai-reset)');
      line.dataset.serverError = e.busy && propose ? `${e.message} ${T('AI_FREE_BUSY_PROPOSE')}` : e.message;
      if (e.busy) line.dataset.serverLevel = 'warn'; else delete line.dataset.serverLevel;
      evaluateCard(card);
    } finally {
      delete line.dataset.aiStatus;
      btn.disabled = false;
      btn.innerHTML = label;
    }
  }

  /** "AI-voorstel" in the rename panel: a file name from what is in the image. */
  async function aiRename(btn) {
    const card = btn.closest('.cs-item');
    const img = lists.images[Number(card.dataset.id)];
    const msg = card.querySelector('.cs-rename-ai-msg');
    const label = btn.innerHTML;
    const status = (text) => { msg.className = 'cs-rename-ai-msg small mt-1 cs-issue cs-busy'; msg.textContent = text; };

    btn.disabled = true;
    btn.innerHTML = spinner(T('AI_BUSY'));
    try {
      const data = await runAi({ type: 'image', id: (img.usages[0] || {}).articleId || 0, path: img.path, field: 'filename' }, status);
      const input = card.querySelector('.cs-rename-input');
      const form = card.querySelector('.cs-rename-form');
      rememberBeforeAi(form, input, false);
      form.querySelector('.cs-rename-ai-reset')?.removeAttribute('disabled');
      input.value = data.text;
      input.focus();
      msg.className = 'cs-rename-ai-msg small mt-1 text-muted';
      msg.textContent = `${T('AI_NAME_FILLED')}${data.fallback ? ` ${T('AI_FALLBACK', modelName(data.model))}` : ''}`;
    } catch (e) {
      msg.className = `cs-rename-ai-msg small mt-1 ${e.busy ? 'cs-issue cs-warn' : 'text-danger'}`;
      msg.textContent = e.message;
    } finally {
      btn.disabled = false;
      btn.innerHTML = label;
    }
  }

  function proposeButton(item) {
    if (!item.excerpt) return '';
    return proposalButton('desc');
  }

  /**
   * Meta description proposal without AI: the first sentences of the text, within the limits.
   */
  function propose(text) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (!clean) return '';
    const sentences = clean.match(/[^.!?]+[.!?]+(\s|$)|[^.!?]+$/g) || [clean];
    let out = '';
    for (const raw of sentences) {
      const sentence = raw.trim();
      const next = out ? `${out} ${sentence}` : sentence;
      if (len(next) > R.descMax) break;
      out = next;
      if (len(out) >= R.descMin) break;
    }
    if (!out) {
      const words = clean.split(' ');
      out = '';
      for (const w of words) {
        if (len(`${out} ${w}`.trim()) > R.descMax - 1) break;
        out = `${out} ${w}`.trim();
      }
      out = `${out.replace(/[,;:\-–]+$/, '')}…`;
    }
    return out;
  }

  function stateBadge(stateValue) {
    if (stateValue === 1) return '';
    if (stateValue === 2) return badge(Joomla.Text._('JARCHIVED'), 'cs-badge-muted');
    return badge(Joomla.Text._('JUNPUBLISHED'), 'cs-badge-warn');
  }

  function renderMenu(item) {
    const invisible = isHiddenH1('menu', item);
    const showSelect = `
      <select class="form-select form-select-sm cs-show" aria-label="${esc(T('SHOW_HEADING'))}" title="${esc(T('SHOW_HEADING'))}">
        <option value="" ${item.showHeading === '' ? 'selected' : ''}>${esc(T('SHOW_GLOBAL', Number(item.globalHeading) === 1 ? T('SHOW') : T('HIDE')))}</option>
        <option value="1" ${item.showHeading === '1' ? 'selected' : ''}>${esc(T('SHOW'))}</option>
        <option value="0" ${item.showHeading === '0' && !invisible ? 'selected' : ''}>${esc(T('HIDE'))}</option>
        ${invisible ? `<option value="hidden" selected>${esc(T('INVISIBLE'))}</option>` : ''}
      </select> ${helpLink('h1-hidden')}`;

    return `
      <div class="card cs-item" data-tab="menu" data-id="${item.id}">
        <div class="card-header cs-head">
          <span class="cs-item-state"></span>
          <strong>${esc(item.title)}</strong>
          ${badge(T('ID', item.id), 'cs-badge-id')}
          ${item.home ? badge(T('HOME'), 'cs-badge-info') : ''}
          ${badge(item.menu)}
          ${badge(`${item.component}${item.view ? ` › ${item.view}` : ''}`)}
          ${item.published ? '' : badge(Joomla.Text._('JUNPUBLISHED'), 'cs-badge-warn')}
          ${/noindex/.test(item.robots) ? badge('noindex', 'cs-badge-dark') : ''}
          ${item.language && item.language !== '*' ? badge(item.language) : ''}
          ${actions(item, T('VIEW_PAGE'), 'menu')}
        </div>
        <div class="card-body">
          ${lineHtml({ field: 'page_title', label: T('PAGE_TITLE'), value: item.pageTitle, placeholder: item.title, afterControl: tools(proposalButton('title'), 'AI_TITLE') })}
          ${lineHtml({ field: 'meta_description', label: T('META_DESC'), value: item.metaDesc, textarea: true, afterControl: tools(proposeButton(item), 'AI_TITLE') })}
          ${lineHtml({ field: 'alias', label: T('ALIAS'), value: item.alias, afterControl: item.home ? '' : tools(proposalButton('alias'), '') })}
          ${lineHtml({ field: 'h1', label: 'H1', value: item.pageHeading, placeholder: item.pageTitle || item.title, extraControl: showSelect, afterControl: tools(proposalButton('h1'), 'AI_H1_TITLE')
            + (item.component === 'com_content' && item.view === 'article' && item.targetId
              ? `<a class="btn btn-sm btn-outline-primary cs-goto-article" href="${esc(ADMIN)}index.php?option=com_content&amp;task=article.edit&amp;id=${Number(item.targetId)}" target="_blank" rel="noopener" hidden title="${esc(T('GOTO_ARTICLE_TITLE'))}"><span class="icon-edit" aria-hidden="true"></span> ${esc(T('GOTO_ARTICLE', item.targetId))}</a>` : '') })}
        </div>
      </div>`;
  }

  /** Article title on the page: shown, not shown, or as invisible H1. With its own menu item, that decides. */
  function titleSelect(item) {
    const own = ownMenu(item);
    const now = own ? '' : isHiddenH1('articles', item) ? 'hidden' : item.showTitleSet;
    const option = (value, text) => `<option value="${value}" ${now === value ? 'selected' : ''}>${esc(text)}</option>`;
    const tip = own ? T('SHOW_TITLE_MENU', own.id) : T('SHOW_TITLE_SELECT');
    return `
      <select class="form-select form-select-sm cs-show" aria-label="${esc(tip)}" title="${esc(tip)}" ${own ? 'disabled' : ''}>
        ${own ? option('', T('VIA_MENU', own.id)) : `${option('', T('SHOW_GLOBAL', Number(item.globalTitle) === 1 ? T('SHOW') : T('HIDE')))}
        ${option('1', T('SHOW'))}${option('0', T('HIDE'))}${now === 'hidden' ? option('hidden', T('INVISIBLE')) : ''}`}
      </select> ${helpLink('h1-hidden')}`;
  }

  function renderArticle(item) {
    return `
      <div class="card cs-item" data-tab="articles" data-id="${item.id}">
        <div class="card-header cs-head">
          <span class="cs-item-state"></span>
          <strong>${esc(item.title)}</strong>
          ${badge(T('ID', item.id), 'cs-badge-id')}
          ${badge(item.category || '')}
          ${stateBadge(item.state)}
          ${/noindex/.test(item.robots) ? badge('noindex', 'cs-badge-dark') : ''}
          ${item.menuItemId ? badge(T('OWN_MENU_ITEM', item.menuItemId), 'cs-badge-info') : ''}
          ${item.language && item.language !== '*' ? badge(item.language) : ''}
          ${actions(item, T('VIEW_ARTICLE'), 'articles')}
        </div>
        <div class="card-body">
          ${lineHtml({ field: 'page_title', label: T('PAGE_TITLE'), value: item.pageTitle, placeholder: item.title, afterControl: tools(proposalButton('title'), 'AI_TITLE') })}
          ${lineHtml({ field: 'meta_description', label: T('META_DESC'), value: item.metaDesc, textarea: true, afterControl: tools(proposeButton(item), 'AI_TITLE') })}
          ${lineHtml({ field: 'alias', label: T('ALIAS'), value: item.alias, afterControl: tools(proposalButton('alias'), '') })}
          ${lineHtml({ field: 'title', label: T('H1_TITLE'), value: item.title, extraControl: titleSelect(item), afterControl: (h1FromText(item) ? '' : tools(proposalButton('h1'), 'AI_H1_TITLE'))
            + `<a class="btn btn-sm btn-outline-primary cs-edit-text-h1" href="${esc(ADMIN)}index.php?option=com_content&amp;task=article.edit&amp;id=${Number(item.id)}" target="_blank" rel="noopener" hidden title="${esc(T('EDIT_TEXT_H1_TITLE'))}"><span class="icon-edit" aria-hidden="true"></span> ${esc(T('EDIT_TEXT_H1'))}</a>` })}
          <div class="cs-htmlcheck">
            <span class="cs-label">${esc(T('HTML_LABEL'))} ${helpLink('html-clean')}</span>
            <ul class="cs-html-issues"></ul>
            <span class="cs-html-state"></span>
            <div class="cs-html-actions"><span class="cs-html-show"></span><span class="cs-html-clean"></span><span class="cs-html-ignore"></span></div>
            <div class="cs-clean-panel" hidden></div>
          </div>
        </div>
      </div>`;
  }

  const LOCATION = { intro: 'LOC_INTRO', full: 'LOC_FULL', inline: 'LOC_INLINE' };

  /** Clean file name: lower case, no accents, words joined by hyphens. */
  function slug(text) {
    return String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
      .replace(/['’]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80).replace(/-+$/, '');
  }

  /** Proposal for a new name; for a meaningless name (IMG_0023) use the alt text or the article title. */
  function proposeName(img) {
    const base = img.name.replace(/\.[^.]+$/, '');
    const vague = /^(img|dsc|dscn|dcim|pxl|mvimg|screenshot|schermafbeelding|whatsapp|image|afbeelding|foto|photo|untitled|naamloos|scan)([-_ ]?\d.*)?$/i.test(base) || /^[\d\s_\-.()]+$/.test(base);
    const source = vague ? ((img.usages.find((u) => u.alt) || {}).alt || (img.usages[0] || {}).article || base) : base;
    return slug(source) || slug(base);
  }

  /** Rename button for the actions on the right of the image header. */
  function renameButton(img) {
    const named = fileIssues(img).some((x) => x.text === T('IMG_NAME_CHARS') || x.text === T('IMG_NAME_VAGUE'));
    return `<button type="button" class="btn btn-sm ${named ? 'btn-outline-primary' : 'btn-outline-secondary'} cs-rename-open"><span class="icon-pencil" aria-hidden="true"></span> ${esc(T('RENAME'))}</button>`;
  }

  /** Rename panel, full width below the header; hidden until the button is used. */
  function renameForm(img) {
    const ext = (img.name.split('.').pop() || '').toLowerCase();
    return `
      <div class="cs-rename-form d-none">
        <label class="small d-inline-block mb-1" for="cs-rename-${esc(img.ignoreKey)}">${esc(T('RENAME_LABEL'))}</label> ${helpLink('img-rename')}
        <div class="input-group input-group-sm cs-rename-group">
          <input type="text" class="form-control cs-rename-input" id="cs-rename-${esc(img.ignoreKey)}" value="${esc(proposeName(img))}" spellcheck="false">
          <span class="input-group-text">.${esc(ext)}</span>
          ${opts.ai ? `<button type="button" class="btn btn-outline-secondary cs-rename-ai" title="${esc(T('AI_NAME_TITLE'))}"><span class="icon-lightbulb" aria-hidden="true"></span> ${esc(T('AI'))}</button>${resetButton('cs-rename-ai-reset')}` : ''}
          <button type="button" class="btn btn-primary cs-rename-go">${esc(T('RENAME_GO'))}</button>
          <button type="button" class="btn btn-outline-secondary cs-rename-cancel">${esc(T('ROR_NO'))}</button>
        </div>
        <div class="cs-rename-ai-msg"></div>
        <p class="small text-muted mb-0 mt-1">${esc(T('RENAME_NOTE'))}</p>
      </div>`;
  }

  async function renameImage(card) {
    const img = lists.images[Number(card.dataset.id)];
    const input = card.querySelector('.cs-rename-input');
    const name = slug(input.value);
    input.value = name;
    if (!name) { cardNotice(card, T('RENAME_INVALID'), 'danger'); return; }
    const btn = card.querySelector('.cs-rename-go');
    const force = btn.dataset.force === '1';
    btn.disabled = true;
    try {
      const json = await post('rename', { path: img.path, name, force: force ? 1 : 0 });
      if (json.data.confirm) {
        // Used in a gallery or template: nothing was changed yet, a second click goes on.
        const msg = card.querySelector('.cs-rename-ai-msg');
        msg.className = 'cs-rename-ai-msg small mt-1 cs-issue cs-warn';
        msg.textContent = T('RENAME_CONFIRM', json.data.usedIn.join(', '));
        btn.dataset.force = '1';
        btn.textContent = T('RENAME_ANYWAY');
        btn.disabled = false;
        return;
      }
      const oldPath = img.path;
      const enc = (p) => p.split('/').map(encodeURIComponent).join('/');
      const oldKey = `file|0|${img.ignoreKey}`;
      img.usages.forEach((u) => { u.src = u.src.split(oldPath).join(json.data.path).split(enc(oldPath)).join(enc(json.data.path)); });
      img.path = json.data.path;
      img.name = json.data.name;
      img.url = json.data.url;
      if (ignored.has(oldKey)) { ignored.delete(oldKey); img.ignoreKey = img.path; ignored.add(`file|0|${img.ignoreKey}`); } else { img.ignoreKey = img.path.length <= 180 ? img.path : img.ignoreKey; }
      renderTab('images');
      // Short when all went well; only a missing or failed redirect gets an extra line.
      const note = { no_htaccess: 'RENAME_REDIRECT_NONE', failed: 'RENAME_REDIRECT_FAILED' }[json.data.redirect];
      cardNotice(document.querySelector(`[data-list="images"] .cs-item[data-id="${card.dataset.id}"]`) || card,
        `${T('RENAMED', json.data.name)}${note ? ` ${T(note)}` : ''}`, note ? 'warning' : 'success');
    } catch (e) {
      btn.disabled = false;
      cardNotice(card, e.message, 'danger');
    }
  }

  function usageWhere(u) {
    return u.location === 'inline' ? T('USED_INLINE', u.index + 1) : T(u.location === 'intro' ? 'USED_INTRO' : 'USED_FULL');
  }

  function usageButtons(u) {
    const article = findItem('articles', Number(u.articleId));
    return `${article && article.viewUrl ? `<a class="btn btn-sm btn-outline-secondary" href="${esc(article.viewUrl)}" target="_blank" rel="noopener">${esc(T('VIEW_ARTICLE'))}</a>` : ''}
      <a class="btn btn-sm btn-outline-primary" href="${esc(ADMIN)}index.php?option=com_content&amp;task=article.edit&amp;id=${Number(u.articleId)}" target="_blank" rel="noopener">${esc(T('EDIT_ARTICLE'))}</a>`;
  }

  function usageText(u, where) {
    return `${esc(T('USED_IN'))} “${esc(u.article)}” – ${esc(where)}`;
  }

  function usageLine(u, where) {
    return `<div class="cs-usage"><div class="cs-usage-info small">${usageText(u, where)}</div><div class="cs-actions">${usageButtons(u)}</div></div>`;
  }

  function renderImage(img, i) {
    const meta = [img.size != null ? kb(img.size) : '', img.width ? `${img.width}×${img.height}px` : ''].filter(Boolean).join(' · ');
    const usages = img.usages.map((u, k) => {
      const decoId = `cs-deco-${i}-${k}`;
      const decorative = `
        <div class="form-check form-switch cs-deco mb-0" title="${esc(T('DECORATIVE_TIP'))}">
          <input class="form-check-input cs-decorative" type="checkbox" role="switch" id="${decoId}" ${u.decorative ? 'checked' : ''}>
          <label class="form-check-label small" for="${decoId}">${esc(T('DECORATIVE'))}</label>
        </div>`;
      const where = usageWhere(u);
      // One use: its article line sits in the header, under the path. More uses: one line above each alt field.
      const context = img.usages.length === 1 ? '' : usageLine(u, where);
      return context + lineHtml({ field: 'alt', label: T('ALT_TEXT'), value: u.alt, key: String(k), extraControl: decorative,
        afterControl: (img.local && img.exists) || !img.local ? tools('', img.local ? 'AI_ALT_TITLE' : 'AI_ALT_TITLE_EXTERNAL') : '' });
    }).join('');

    return `
      <div class="card cs-item" data-tab="images" data-id="${i}">
        <div class="card-header cs-head">
          <span class="cs-item-state"></span>
          ${img.exists || !img.local
    ? `<button type="button" class="cs-thumb-btn" title="${esc(T('PREVIEW'))}" aria-label="${esc(T('PREVIEW'))}: ${esc(img.name)}">
            <img class="cs-thumb" src="${esc(img.url)}" alt="" loading="lazy"><span class="cs-thumb-zoom icon-search" aria-hidden="true"></span></button>`
    : '<span class="cs-thumb cs-thumb-missing icon-image" aria-hidden="true"></span>'}
          <div class="cs-file">
            <strong>${esc(img.name)}</strong>
            <div class="small text-muted">${esc(img.path)}${meta ? ` · ${esc(meta)}` : ''}</div>
            ${img.usages.length === 1 ? `<div class="cs-usage-info small">${usageText(img.usages[0], usageWhere(img.usages[0]))}</div>` : ''}
            <ul class="cs-file-issues small mb-0"></ul>
          </div>
          <div class="ms-auto cs-actions">
            <div class="cs-file-actions">
              ${img.local && img.exists && !img.owner && !img.system && opts.sitemap.canAdmin ? renameButton(img) : ''}
              <span class="cs-file-ignore"></span>
            </div>
            ${img.usages.length === 1 ? usageButtons(img.usages[0]) : ''}
          </div>
        </div>
        ${img.local && img.exists && !img.owner && !img.system && opts.sitemap.canAdmin ? `<div class="cs-rename-panel">${renameForm(img)}</div>` : ''}
        ${usages ? `<div class="card-body">${usages}</div>` : ''}
      </div>`;
  }

  /** Large preview of an image in a pop-up in the middle of the screen (native dialog: Esc closes it). */
  function previewImage(img) {
    let dialog = document.getElementById('cs-preview');
    if (!dialog) {
      dialog = document.createElement('dialog');
      dialog.id = 'cs-preview';
      dialog.className = 'cs-preview';
      document.body.append(dialog);
      // A click outside the image (on the dark backdrop) closes it.
      dialog.addEventListener('click', (ev) => {
        if (ev.target === dialog || ev.target.closest('.cs-preview-close')) dialog.close();
      });
      dialog.addEventListener('close', () => { dialog.innerHTML = ''; });
    }
    const meta = [img.width ? `${img.width} × ${img.height} px` : '', img.size != null ? kb(img.size) : ''].filter(Boolean).join(' · ');
    dialog.innerHTML = `
      <div class="cs-preview-box">
        <div class="cs-preview-head">
          <div><strong>${esc(img.name)}</strong>${meta ? `<div class="small text-muted">${esc(meta)}</div>` : ''}</div>
          <button type="button" class="btn-close cs-preview-close" aria-label="${esc(T('CLOSE'))}"></button>
        </div>
        <img src="${esc(img.url)}" alt="${esc((img.usages.find((u) => u.alt) || {}).alt || '')}">
        <div class="small text-muted cs-preview-path">${esc(img.path)}</div>
      </div>`;
    dialog.showModal();
  }

  /* ---------- evaluation of a rendered card ---------- */

  /**
   * The article text changed a lot since the title and description were written: neither is certain any more.
   * The full notice ("main", with the button) is at the description, or at the page title when there is
   * no description; the page title above a description gets a short one ("also").
   */
  function textChanged(tab, item, line) {
    if (tab === 'images' || !item || !item.textChanged || line.classList.contains('cs-dirty')) return '';
    if (line.dataset.field === 'meta_description') return item.metaDesc ? 'main' : '';
    if (line.dataset.field === 'page_title' && item.pageTitle) return item.metaDesc ? 'also' : 'main';
    return '';
  }

  /** "Still correct": the title and description also fit the new text. */
  async function acceptText(btn) {
    const card = btn.closest('.cs-item');
    const tab = card.dataset.tab;
    const item = findItem(tab, Number(card.dataset.id));
    btn.disabled = true;
    try {
      await post('textok', { type: tab === 'menu' ? 'menu' : 'article', id: item.id });
      item.textChanged = 0;
      cardNotice(card, T('TEXT_OK_DONE'));
      refreshTab(tab);
    } catch (e) {
      btn.disabled = false;
      cardNotice(card, e.message, 'danger');
    }
  }

  function evaluateLine(card, line) {
    const tab = card.dataset.tab;
    const field = line.dataset.field;
    const input = line.querySelector('.cs-value');
    const value = input.value.trim();
    let res;
    let oldDone = false;

    if (tab === 'images') {
      const img = lists.images[Number(card.dataset.id)];
      const usage = img.usages[Number(line.dataset.key)];
      const deco = line.querySelector('.cs-decorative').checked;
      input.disabled = deco;
      const aiBtn = line.querySelector('.cs-ai');
      if (aiBtn && !line.dataset.aiStatus) aiBtn.disabled = deco;
      res = checkAlt(usage, value, deco, img.name);
    } else {
      const it = findItem(tab, Number(card.dataset.id));
      if (field === 'page_title') res = checkTitle(tab, it, value);
      else if (field === 'meta_description') {
        res = checkDesc(tab, it, value);
        if (tab === 'articles') res.issues = res.issues.concat(metaTextIssues(it));
      }
      else if (field === 'alias') {
        res = checkAlias(value);
        // An article with its own menu item: the web address uses the menu item's alias, so the
        // length of this one does not matter. Wrong characters still do (Joomla needs a valid alias).
        const own = tab === 'articles' ? ownMenu(it) : null;
        if (own) {
          res.issues = res.issues.filter((x) => x.level === 'error');
          res.issues.push(issue('info', T('ALIAS_OWN_MENU', own.id, own.alias || '')));
          res.soft = true;
          res.neutral = true;
        }
      }
      else if (field === 'title') {
        const select = line.querySelector('.cs-show');
        const menu = ownMenu(it);
        const headed = menuHeadingOn(it);
        const invisible = menu ? isHiddenH1('menu', menu) : select.value === 'hidden';
        // The choice in the list may not be saved yet.
        const now = menu ? it : { ...it, showTitle: select.value === '' ? Number(it.globalTitle) === 1 : select.value === '1' };
        const inText = h1FromText(now);
        let expected;
        if (invisible) {
          expected = menu ? menuH1(menu, 'hidden', menu.pageHeading).text : value;
          res = h1Check(expected, [issue('warn', T('H1_INVISIBLE_OLD'))]);
          if (!value) res.issues.unshift(issue('error', T('EMPTY')));
          if (menu && menu.pageHeading) res.issues.push(issue('info', T('H1_INVISIBLE_MENU', menu.id, expected)));
        } else {
          expected = headed ? menuH1(headed, headed.showHeading, headed.pageHeading).text : inText ? it.textH1 : value;
          res = inText ? articleTextH1Check(now, value) : h1Check(value, articleH1Extra(now));
        }
        line.querySelector('.cs-label').textContent = invisible ? T('TITLE_INVISIBLE_LABEL') : inText ? T('TITLE_HIDDEN_LABEL') : T('H1_TITLE');
        // The H1 is a heading in the text: the way to change it is the article itself.
        const editText = line.querySelector('.cs-edit-text-h1');
        if (editText) editText.hidden = !(inText && !invisible);
        // Changed but not saved yet: the page still shows the old heading.
        if (!line.classList.contains('cs-dirty')) res.issues = pageH1Issues(tab, it, res.issues, expected, true, invisible);
      }
      else if (field === 'h1') {
        const show = line.querySelector('.cs-show').value;
        const h = menuH1(it, show, value);
        const editable = h.from === 'heading' || h.from === 'hidden';
        input.disabled = !editable;
        const h1Ai = line.querySelector('.cs-ai');
        if (h1Ai && !line.dataset.aiStatus) h1Ai.disabled = input.disabled;
        const h1Prop = line.querySelector('.cs-proposal');
        if (h1Prop) h1Prop.disabled = input.disabled;
        if (h.from === 'hidden') input.placeholder = it.articleTitle || it.pageTitle || it.title;
        else if (!editable) input.placeholder = h.text || '';
        else input.placeholder = it.pageTitle || it.title;
        res = h1Check(h.text, h.extra);
        res.count = len(h.text);
        // The H1 comes from the linked article: it can only be changed there, and the article itself
        // already warns. Here it is a note with a button to that article, not a second warning.
        const viaArticle = h.from === 'article' && it.component === 'com_content' && it.view === 'article' && lists.articles.some((a) => a.id === it.targetId);
        const gotoArticle = line.querySelector('.cs-goto-article');
        if (gotoArticle) {
          gotoArticle.hidden = !viaArticle;
          // Disabled anyway here: make room for the button to the article.
          line.querySelectorAll('.cs-proposal, .cs-ai, .cs-ai-reset').forEach((el) => { el.hidden = viaArticle; });
        }
        if (viaArticle) {
          const over = res.count - R.h1Max;
          res.issues = [...h.extra];
          // A Heading 1 in the text has to become a Heading 2 anyway: its length does not matter.
          if (it.fallbackSource === 'articletext') { /* note is in h.extra */ }
          else if (!String(h.text || '').trim()) res.issues.push(issue('info', T('H1_NONE_AT_ARTICLE')));
          else if (over > 0) res.issues.push(issue('info', T('H1_LONG_AT_ARTICLE', over)));
          res.soft = true;
        }
        if (!line.classList.contains('cs-dirty')) {
          const done = h.from === 'hidden' ? oldH1Done(it) : '';
          // An overview may well have another H1 than the category title: one good H1 is enough.
          const page = pageResults[pageKey(tab, it)];
          const free = h.from === 'category' && page && page.n === 1 && !!page.h[0];
          if (done) {
            res = { ...h1Check(done), count: len(done) };
            res.issues.push(issue('warn', T('H1_OLD_DONE', done)));
            oldDone = true;
          } else {
            res.issues = pageH1Issues(tab, it, res.issues, h.text, h.from !== 'unknown' && h.from !== 'none' && !free, h.from === 'hidden');
          }
        }
      }
    }

    const changed = tab === 'images' ? null : findItem(tab, Number(card.dataset.id));
    const textNote = textChanged(tab, changed, line);
    // Only this notice: "Still correct" is the answer, so no "Ignore" (that would silence the line for good).
    const onlyText = textNote && LEVELS[worst(res.issues)] === 0;
    if (textNote) res.issues.push(issue('warn', textNote === 'main' ? T('TEXT_CHANGED', changed.textChanged) : T('TEXT_CHANGED_TITLE')));

    if (line.dataset.serverError) res.issues.unshift(issue(line.dataset.serverLevel || 'error', line.dataset.serverError));
    if (line.dataset.notice) res.issues.push(issue('info', line.dataset.notice));

    const level = worst(res.issues);
    const counter = line.querySelector('.cs-counter');
    counter.textContent = `${res.count}/${res.max}`;
    counter.className = `cs-counter ${res.neutral ? '' : res.count > res.max ? (res.soft ? 'text-warning' : 'text-danger') : (res.min && res.count < res.min ? 'text-warning' : textNote ? '' : 'text-success')}`;
    counter.title = res.min ? T('RANGE', res.min, res.max) : T('MAX', res.max);
    if (res.count >= res.max && res.count > 0) counter.classList.add('cs-full');

    const key = lineKey(card, line);
    const bad = (level === 'warn' || level === 'error') && !line.dataset.serverError;
    const exempt = tab !== 'images' && bad && !ignored.has(key) && exemptReason(tab, findItem(tab, Number(card.dataset.id)));
    const isIgnored = bad && (ignored.has(key) || !!exempt);
    const shown = isIgnored ? 'ignored' : level;

    line.querySelector('.cs-state').innerHTML = icon(shown);
    line.dataset.level = shown;
    line.classList.toggle('cs-is-ignored', isIgnored);
    // Ignored by the user (not just exempt because the page is out of the sitemap): for the "Ignored" filter.
    line.classList.toggle('cs-user-ignored', bad && ignored.has(key));
    line.querySelector('.cs-msg').innerHTML = res.issues
      .map((x) => `<span class="cs-issue cs-${isIgnored ? 'info' : x.level}">${esc(x.text)}</span>`).join('')
      + (exempt ? `<span class="cs-issue cs-info"><strong>${esc(T(exempt === 'noindex' ? 'EXEMPT_NOINDEX' : 'EXEMPT_SITEMAP'))}</strong></span>`
        : isIgnored ? `<span class="cs-issue cs-info"><strong>${esc(T('IGNORED'))}</strong></span>${ignoreButton(key, false)}`
        : `${textNote === 'main' ? `<button type="button" class="btn btn-sm btn-outline-secondary cs-text-ok" title="${esc(T('TEXT_OK_TIP'))}">${esc(T('TEXT_OK'))}</button>` : ''}${
          oldDone ? `<button type="button" class="btn btn-sm btn-outline-secondary cs-old-h1" title="${esc(T('H1_OLD_REMOVE_TIP'))}">${esc(T('H1_OLD_REMOVE'))}</button>` : ''}${
          (level === 'warn' || level === 'error') && !line.dataset.serverError && !onlyText && !oldDone ? ignoreButton(key, true) : ''}`);

    // An AI suggestion is on its way: what we know is about the old text, so show no verdict until it is there.
    // The level itself stays, so that the item does not drop out of the list in the meantime.
    if (line.dataset.aiStatus) {
      counter.className = 'cs-counter';
      line.querySelector('.cs-state').innerHTML = icon('busy');
      line.querySelector('.cs-msg').innerHTML = `<span class="cs-issue cs-busy">${esc(line.dataset.aiStatus)}</span>`;
    }

    return shown;
  }

  /**
   * Pages that search engines should not show (out of the sitemap with the switch, or noindex):
   * their checks do not count towards "not complete". Returns '' or the reason key.
   */
  function exemptReason(tab, item) {
    if (!item || (tab !== 'menu' && tab !== 'articles')) return '';
    if (/noindex/.test(item.robots || '')) return 'noindex';
    if (ignored.has(`${tab === 'menu' ? 'menu' : 'article'}|${item.id}|sitemap`)) return 'sitemap';
    return '';
  }

  function findItem(tab, id) {
    return lists[tab].find((x) => x.id === id);
  }

  function evaluateCard(card) {
    let levels = [...card.querySelectorAll('.cs-line')].map((line) => evaluateLine(card, line));

    if (card.dataset.tab === 'images') {
      const img = lists.images[Number(card.dataset.id)];
      const issues = fileIssues(img);
      const key = `file|0|${img.ignoreKey}`;
      const bad = issues.some((x) => x.level === 'warn' || x.level === 'error');
      const isIgnored = bad && (ignored.has(key) || !!img.system);
      card.querySelector('.cs-file-issues').innerHTML = issues
        .map((x) => `<li class="cs-issue cs-${isIgnored && x.level !== 'info' ? 'info' : x.level}">${icon(isIgnored && x.level !== 'info' ? 'ignored' : x.level)} ${esc(x.text)}</li>`).join('')
        + (img.system ? `<li class="cs-issue cs-info"><strong>${esc(T('SYSTEM_IMAGE', img.system))}</strong></li>`
          : isIgnored ? `<li class="cs-issue cs-info"><strong>${esc(T('IGNORED'))}</strong></li>` : '');
      // The ignore button sits in the action column on the right, under "Rename".
      card.querySelector('.cs-file-ignore').innerHTML = img.system ? '' : isIgnored ? ignoreButton(key, false, true) : bad ? ignoreButton(key, true, true) : '';
      levels = levels.concat(issues.map((x) => (isIgnored ? 'ignored' : x.level)));
      card.dataset.fileIgnored = bad && ignored.has(key) && !img.system ? '1' : '';
    }

    if (card.dataset.tab === 'articles' && card.querySelector('.cs-htmlcheck')) {
      const item = findItem('articles', Number(card.dataset.id));
      const issues = htmlIssues(item || {});
      const key = `article|${card.dataset.id}|html`;
      const bad = issues.some((x) => x.level === 'warn' || x.level === 'error');
      const exempt = bad && !ignored.has(key) && exemptReason('articles', item);
      const isIgnored = bad && (ignored.has(key) || !!exempt);
      const list = issues.length ? issues : [issue('ok', T('HTML_CLEAN'))];
      card.querySelector('.cs-html-issues').innerHTML = list
        .map((x) => `<li class="cs-issue cs-${isIgnored && x.level !== 'info' ? 'info' : x.level}">${esc(x.text)}</li>`).join('')
        + (bad ? `<li class="cs-issue cs-info">${esc(T('HTML_HOWTO'))}</li>` : '')
        + (exempt ? `<li class="cs-issue cs-info"><strong>${esc(T(exempt === 'noindex' ? 'EXEMPT_NOINDEX' : 'EXEMPT_SITEMAP'))}</strong></li>`
          : isIgnored ? `<li class="cs-issue cs-info"><strong>${esc(T('IGNORED'))}</strong></li>` : '');
      const shown = isIgnored ? 'ignored' : worst(issues.length ? issues : [issue('ok', '')]);
      card.querySelector('.cs-html-state').innerHTML = icon(shown);
      card.querySelector('.cs-html-ignore').innerHTML = exempt ? '' : isIgnored ? ignoreButton(key, false, true) : bad ? ignoreButton(key, true, true) : '';
      const cleanable = (item.metaInText || {}).total > 0 || CLEAN_CODES.some((code) => (item.htmlIssues || {})[code]);
      const anyHtml = (item.metaInText || {}).total > 0 || HTML_CODES.some((code) => (item.htmlIssues || {})[code]);
      card.querySelector('.cs-html-show').innerHTML = anyHtml
        ? `<button type="button" class="btn btn-sm btn-outline-primary cs-show-open" title="${esc(T('SHOW_TITLE'))}"><span class="icon-search" aria-hidden="true"></span> ${esc(T('SHOW'))}</button>` : '';
      const cleanBox = card.querySelector('.cs-html-clean');
      if (!cleanBox.querySelector('.cs-clean-open[disabled]')) {
        cleanBox.innerHTML = cleanable
          ? `<button type="button" class="btn btn-sm btn-outline-primary cs-clean-open" title="${esc(T('CLEAN_TITLE'))}"><span class="icon-wand" aria-hidden="true"></span> ${esc(T('CLEAN'))}</button>` : '';
      }
      levels.push(shown);
      card.dataset.htmlIgnored = bad && ignored.has(key) ? '1' : '';
    }

    const level = levels.reduce((w, l) => (LEVELS[l] > LEVELS[w] ? l : w), 'ok');
    card.dataset.level = level;
    exemptNote(card);
    // All other fields in order, but one is waiting for AI: no green check for the item yet.
    const waiting = LEVELS[level] === 0 && [...card.querySelectorAll('.cs-line')].some((line) => line.dataset.aiStatus);
    card.querySelector('.cs-item-state').innerHTML = icon(waiting ? 'busy' : level);
    placeNotices(card);
    return level;
  }

  /** Short explanation under the title bar of a page that is out of the sitemap or set to noindex. */
  function exemptNote(card) {
    const tab = card.dataset.tab;
    const reason = exemptReason(tab, tab === 'images' ? null : findItem(tab, Number(card.dataset.id)));
    let note = card.querySelector(':scope > .cs-exempt-note');
    if (!reason) { note?.remove(); return; }
    if (!note) {
      note = document.createElement('div');
      note.className = 'cs-exempt-note';
      card.querySelector(':scope > .card-header').insertAdjacentElement('afterend', note);
    }
    note.innerHTML = `${icon('ignored')} ${esc(T(reason === 'noindex' ? 'EXEMPT_NOTE_NOINDEX' : 'EXEMPT_NOTE_SITEMAP'))} ${helpLink('sm-insitemap')}`;
  }

  /** Success messages (and any message on a fully green item) sit at the very top, above the title bar (close button top right), otherwise at the bottom. */
  function placeNotices(card) {
    const box = card.querySelector(':scope > .cs-card-notices');
    if (!box) return;
    // A success message (saved) always goes to the top; errors stay at the bottom, near the fields.
    const list = notices.get(noticeKey(card)) || [];
    const green = LEVELS[card.dataset.level] === 0 || (list.length > 0 && list.every((n) => n.type === 'success'));
    const head = card.querySelector(':scope > .card-header');
    if (green && head) {
      if (card.firstElementChild !== box) card.prepend(box);
    } else if (card.lastElementChild !== box) {
      card.append(box);
    }
    box.classList.toggle('cs-notices-top', green && !!head);
  }

  /** The filter buttons show the filter of the tab that is open. */
  function syncFilterRadio() {
    const active = document.querySelector('#compactseo joomla-tab-element[active]');
    const f = active && state.filters[active.id];
    if (!f) return;
    const radio = document.querySelector(`#compactseo input[name="cs-filter"][value="${f}"]`);
    if (radio && !radio.checked) radio.checked = true;
  }

  /**
   * The number of published items (and images) that are not complete per tab, stored on the server (debounced) for the
   * "SEO up to date" notification on the Joomla dashboard. Only from the administrator.
   */
  const openCounts = {};
  let statsTimer = null;
  let statsSent = '';

  function queueStats() {
    if (!opts.statsOn || opts.statsOnly) return;
    clearTimeout(statsTimer);
    statsTimer = setTimeout(() => {
      if (!['menu', 'articles', 'images'].every((t) => t in openCounts)) return;
      const key = JSON.stringify(openCounts);
      if (key === statsSent) return;
      statsSent = key;
      post('stats', { menu: openCounts.menu, articles: openCounts.articles, images: openCounts.images }).catch(() => { statsSent = ''; });
    }, 1500);
  }

  function applyFilter(tab) {
    const container = document.querySelector(`[data-list="${tab}"]`);
    let open = 0;
    // For the dashboard: whatever the filter shows, only published items count there.
    let openOnline = 0;
    const matching = [];
    const cards = [];

    container.querySelectorAll('.cs-item').forEach((card) => {
      card.hidden = true;
      // System images (Community Builder and the like) only when the user asks for them.
      if (tab === 'images' && !state.showSystem && (lists.images[Number(card.dataset.id)] || {}).system) return;
      // Menu items: only those of the chosen menu (the counter on the tab still counts all).
      const incomplete = card.dataset.level === 'warn' || card.dataset.level === 'error';
      const item = tab === 'images' ? null : findItem(tab, Number(card.dataset.id));
      if (incomplete && isPublished(tab, item)) openOnline += 1;
      if (!pubMatch(tab, item)) return;
      if (incomplete) open += 1;
      if (tab === 'menu' && activeMenu() && (findItem('menu', Number(card.dataset.id)) || {}).menu !== activeMenu()) return;
      cards.push({ card, incomplete });
    });

    // Each list tab has its own filter. Until the user picks one, it starts on "not complete"
    // while there is still something to do, otherwise on "show all".
    if (!state.filters[tab]) state.filters[tab] = open ? 'open' : 'all';
    const filter = state.filters[tab];
    syncFilterRadio();

    cards.forEach(({ card, incomplete }) => {
      const text = card.textContent.toLowerCase() + [...card.querySelectorAll('.cs-value')].map((i) => i.value.toLowerCase()).join(' ');
      const matches = !state.search || text.includes(state.search);
      const hasIgnored = card.dataset.fileIgnored === '1' || card.dataset.htmlIgnored === '1' || !!card.querySelector('.cs-line.cs-user-ignored');
      const visible = matches && (filter === 'all'
        || (filter === 'ignored' ? hasIgnored : incomplete)
        || card.querySelector('.cs-dirty') || notices.has(noticeKey(card)));
      if (visible) matching.push(card);
    });

    // Only the cards of the current page are shown.
    const per = limit[tab] || matching.length || 1;
    const pages = Math.max(1, Math.ceil(matching.length / per));
    page[tab] = Math.min(Math.max(1, page[tab]), pages);
    const from = (page[tab] - 1) * per;
    matching.slice(from, from + per).forEach((card) => { card.hidden = false; });
    renderPager(tab, matching.length, from, Math.min(from + per, matching.length), pages);

    const counter = document.querySelector(`[data-count="${tab}"]`);
    if (counter) counter.textContent = open ? String(open) : '';
    openCounts[tab] = openOnline;
    queueStats();
    syncPubFilter();
    if (tab === 'menu') { updateMenuCounts(filter); renderMenuBulk(); }

    let empty = container.querySelector('.cs-empty');
    if (!matching.length) {
      if (!empty) {
        empty = document.createElement('p');
        empty.className = 'cs-empty alert alert-success';
        container.append(empty);
      }
      empty.textContent = !cards.length ? T('NOTHING_FOUND') : filter === 'open' && !state.search ? T('ALL_DONE')
        : filter === 'ignored' && !state.search ? T('NONE_IGNORED') : T('NOTHING_FOUND');
    } else if (empty) {
      empty.remove();
    }
  }

  /** Page navigation under a list, in the style of Joomla's own pagination. */
  function renderPager(tab, total, from, to, pages) {
    const container = document.querySelector(`[data-list="${tab}"]`);
    let pager = container.parentElement.querySelector(`.cs-pager[data-pager="${tab}"]`);
    if (!pager) {
      pager = document.createElement('nav');
      pager.className = 'cs-pager';
      pager.dataset.pager = tab;
      pager.setAttribute('aria-label', T('PAGES'));
      container.insertAdjacentElement('afterend', pager);
    }
    if (!total) { pager.innerHTML = ''; return; }

    const current = page[tab];
    const item = (target, label, aria, { active = false, disabled = false } = {}) => `
      <li class="page-item ${active ? 'active' : ''} ${disabled ? 'disabled' : ''}">
        <button type="button" class="page-link cs-page" data-page="${target}" ${disabled ? 'disabled' : ''}
          ${active ? 'aria-current="page"' : ''} aria-label="${esc(aria)}">${label}</button></li>`;

    // At most 10 page numbers around the current page, like Joomla.
    let first = Math.max(1, current - 4);
    const last = Math.min(pages, first + 9);
    first = Math.max(1, last - 9);
    let numbers = '';
    for (let p = first; p <= last; p += 1) numbers += item(p, String(p), T('PAGE_N', p), { active: p === current });

    pager.innerHTML = `
      <div class="cs-pager-info small text-muted">${esc(T('PAGE_RANGE', from + 1, to, total))}</div>
      ${pages > 1 ? `<ul class="pagination pagination-sm mb-0">
        ${item(1, '<span class="icon-angle-double-left" aria-hidden="true"></span>', T('PAGE_FIRST'), { disabled: current === 1 })}
        ${item(current - 1, '<span class="icon-angle-left" aria-hidden="true"></span>', T('PAGE_PREV'), { disabled: current === 1 })}
        ${numbers}
        ${item(current + 1, '<span class="icon-angle-right" aria-hidden="true"></span>', T('PAGE_NEXT'), { disabled: current === pages })}
        ${item(pages, '<span class="icon-angle-double-right" aria-hidden="true"></span>', T('PAGE_LAST'), { disabled: current === pages })}
      </ul>` : ''}`;
  }

  /** The "number per page" list in the filter bar shows the value of the open tab. */
  function syncLimit() {
    const select = document.getElementById('cs-limit');
    if (!select) return;
    const active = document.querySelector('#compactseo joomla-tab-element[active]');
    if (active && PAGE_TABS.includes(active.id)) select.value = String(limit[active.id]);
  }

  function refreshTab(tab) {
    document.querySelectorAll(`[data-list="${tab}"] .cs-item`).forEach(evaluateCard);
    applyFilter(tab);
  }

  function renderTab(tab) {
    const container = document.querySelector(`[data-list="${tab}"]`);
    const render = { menu: renderMenu, articles: renderArticle, images: renderImage }[tab];
    container.innerHTML = lists[tab].length ? lists[tab].map((it, i) => render(it, i)).join('') : `<p class="alert alert-info">${esc(T('EMPTY_LIST'))}</p>`;

    // menu/articles cards use the item id; keep the index for images only.
    container.querySelectorAll('.cs-item').forEach(renderNotices);
    refreshTab(tab);
  }

  /* ---------- saving ---------- */

  /** Round question-mark button that opens the help page at the matching explanation. */
  function helpLink(anchor, cls = '') {
    if (!opts.help) return '';
    return `<a class="cs-help ${cls}" href="${esc(opts.help)}overview.html#${esc(anchor)}" target="cs-help" rel="noopener" title="${esc(T('HELP_TIP'))}" aria-label="${esc(T('HELP_TIP'))}">?</a>`;
  }

  document.addEventListener('click', (ev) => {
    const a = ev.target.closest('a.cs-help');
    if (!a) return;
    ev.preventDefault();
    const w = window.open(a.href, 'cs-help', 'width=860,height=760,scrollbars=yes,resizable=yes');
    if (w) w.focus(); else window.location.href = a.href;
  });

  async function post(task, fields) {
    const body = new FormData();
    Object.entries(fields).forEach(([k, v]) => body.append(k, v));
    body.append(opts.token, '1');

    const response = await fetch(`${opts.url}&task=seo.${task}`, { method: 'POST', body, credentials: 'same-origin' });
    const text = await response.text();
    let json;

    try {
      json = JSON.parse(text);
    } catch (e) {
      // PHP notices printed before the answer (error reporting on): use the JSON after them.
      const start = text.indexOf('{"success"');
      try {
        json = JSON.parse(text.slice(start));
      } catch (e2) {
        throw new Error(`${T('SERVER_ERROR')} (HTTP ${response.status})`);
      }
      if (start < 0) throw new Error(`${T('SERVER_ERROR')} (HTTP ${response.status})`);
    }
    if (!json.success) throw new Error(json.message || T('SERVER_ERROR'));
    return json;
  }

  /* ---------- messages under an item: stay until closed ---------- */

  const notices = new Map();
  const noticeKey = (card) => `${card.dataset.tab}|${card.dataset.id}`;

  /** Show a message under the item (success, warning or danger); it stays until the cross is clicked. */
  function cardNotice(card, text, type = 'success') {
    // One bar per item: a new message replaces the previous one.
    notices.set(noticeKey(card), [{ text, type }]);
    renderNotices(card);
    // The bar may sit at the top of a tall item, out of view: bring it into view.
    const box = card.querySelector(':scope > .cs-card-notices');
    if (box && card.offsetParent) {
      const r = box.getBoundingClientRect();
      if (r.top < 0 || r.bottom > window.innerHeight) box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
  }

  /**
   * A green (success) bar goes away as soon as work starts again in the item: a click in a field
   * or on a suggestion button. Errors stay until closed. The filter is not re-applied here, so the
   * item does not vanish from under the cursor; it leaves the "not complete" list on the next refresh.
   */
  function dismissSuccess(card) {
    const key = noticeKey(card);
    const list = notices.get(key);
    if (!list || !list.some((n) => n.type === 'success')) return;
    const rest = list.filter((n) => n.type !== 'success');
    if (rest.length) notices.set(key, rest); else notices.delete(key);
    renderNotices(card);
  }

  function renderNotices(card) {
    const list = notices.get(noticeKey(card)) || [];
    let box = card.querySelector(':scope > .cs-card-notices');
    if (!list.length) { box?.remove(); return; }
    if (!box) {
      box = document.createElement('div');
      box.className = 'cs-card-notices';
      card.append(box);
    }
    box.innerHTML = list.map((n, i) => `
      <div class="alert alert-${n.type} alert-dismissible mb-0" role="${n.type === 'danger' ? 'alert' : 'status'}">
        ${esc(n.text)}
        <button type="button" class="btn-close cs-notice-close" data-index="${i}" aria-label="${esc(T('CLOSE'))}"></button>
      </div>`).join('');
    placeNotices(card);
  }

  /** Closing a message: the item may then leave the "not complete" list if everything is green. */
  function closeNotice(btn) {
    const card = btn.closest('.cs-item');
    const key = noticeKey(card);
    const list = notices.get(key) || [];
    list.splice(Number(btn.dataset.index), 1);
    if (list.length) notices.set(key, list); else notices.delete(key);
    renderNotices(card);
    applyFilter(card.dataset.tab);
  }

  /** Result on the Sitemap tab, above the buttons; stays until closed. */
  function sitemapNotice(text, type = 'success') {
    const result = document.querySelector('.cs-sm-result');
    if (!result) return;
    result.innerHTML = `<div class="alert alert-${type} alert-dismissible mb-0" role="${type === 'danger' ? 'alert' : 'status'}">${esc(text)}
      <button type="button" class="btn-close cs-sm-close" aria-label="${esc(T('CLOSE'))}"></button></div>`;
  }

  function toast(message, error = false) {
    const el = document.querySelector('.cs-toast');
    el.textContent = message;
    el.className = `cs-toast show ${error ? 'cs-toast-error' : ''}`;
    clearTimeout(toast.timer);
    toast.timer = setTimeout(() => { el.className = 'cs-toast'; }, error ? 10000 : 3000);
    el.onclick = () => { el.className = 'cs-toast'; };
  }

  /** After another alias: which old addresses are redirected now, or the tip to do it by hand. */
  function aliasNotice(redirects) {
    const from = (redirects && redirects.from) || [];
    if (!from.length) return T(redirects && redirects.enabled ? 'ALIAS_SAME_ADDRESS' : 'ALIAS_REDIRECT_TIP');
    const text = from.length === 1 ? T('ALIAS_REDIRECTED', `/${from[0]}`) : T('ALIAS_REDIRECTED_MORE', from.length);
    return redirects.active ? text : `${text} ${T('REDIRECT_PLUGIN_OFF')}`;
  }

  async function saveLine(line) {
    const card = line.closest('.cs-item');
    const tab = card.dataset.tab;
    const field = line.dataset.field;
    const value = line.querySelector('.cs-value').value.trim();
    const button = line.querySelector('.cs-save');
    let fields;

    if (tab === 'images') {
      const img = lists.images[Number(card.dataset.id)];
      const usage = img.usages[Number(line.dataset.key)];
      const deco = line.querySelector('.cs-decorative').checked;
      fields = { type: 'image', id: usage.articleId, field: 'alt', location: usage.location, index: usage.index, src: usage.src, value, decorative: deco ? 1 : 0 };
    } else {
      fields = { type: tab === 'menu' ? 'menu' : 'article', id: card.dataset.id, field, value };
      const show = line.querySelector('.cs-show');
      if ((field === 'h1' || field === 'title') && show && !show.disabled) fields.show = show.value;
    }

    button.disabled = true;
    button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';

    try {
      const json = await post('save', fields);
      if (json.data && json.data.ignored) ignored = new Set(json.data.ignored);
      applySaved(tab, card, line, fields);
      delete line.dataset.serverError; delete line.dataset.serverLevel;
      if (field === 'alias') line.dataset.notice = aliasNotice(json.data && json.data.redirects);
      line.classList.remove('cs-dirty');
      forgetBeforeAi(line);
      line.classList.add('cs-saved');
      setTimeout(() => line.classList.remove('cs-saved'), 1500);
      const label = line.querySelector('.cs-label')?.textContent.trim();
      cardNotice(card, label ? `${label}: ${json.message}` : json.message);
    } catch (e) {
      button.disabled = false;
      // The error stays in red under the line itself until the field is changed.
      line.dataset.serverError = e.message;
      evaluateLine(card, line);
      return;
    } finally {
      button.innerHTML = `${SAVE_ICON} ${esc(T('SAVE'))}`;
    }

    if (field === 'h1' || field === 'title') recheckPage(tab, findItem(tab, Number(card.dataset.id)));

    refreshTab(tab);
    if (tab === 'articles') { refreshTab('menu'); }
    if (tab === 'menu') { refreshTab('articles'); }
    // The choice also changes whether the title of the linked article is shown: fetch the lists again.
    if (fields.show !== undefined) { lastRefresh = 0; reloadLists(); }
  }

  function applySaved(tab, card, line, f) {
    if (tab === 'images') {
      const img = lists.images[Number(card.dataset.id)];
      const usage = img.usages[Number(line.dataset.key)];
      usage.alt = f.decorative ? '' : f.value;
      usage.decorative = !!f.decorative;
      usage.hasAlt = true;
      // The same usage can be listed under the same article elsewhere: nothing else to update.
      return;
    }

    const item = findItem(tab, Number(f.id));
    if (f.field === 'page_title') item.pageTitle = f.value;
    if (f.field === 'meta_description') item.metaDesc = f.value;
    // Written for the text as it is now (the server does the same).
    if (f.field === 'page_title' || f.field === 'meta_description') item.textChanged = 0;
    // The address is new too: known again after the lists are fetched.
    if (f.field === 'alias') { item.addressChanged = item.addressChanged || item.alias !== f.value; item.alias = f.value; }
    if (f.field === 'h1') { item.pageHeading = f.value; item.showHeading = f.show === 'hidden' ? '0' : f.show; }
    if (f.field === 'title') {
      if (f.show !== undefined) {
        item.showTitleSet = f.show === 'hidden' ? '0' : f.show;
        item.showTitle = item.showTitleSet === '' ? Number(item.globalTitle) === 1 : item.showTitleSet === '1';
      }
      item.title = f.value;
      card.querySelector('.cs-head strong').textContent = f.value;
      lists.menu.filter((m) => m.fallbackSource === 'article' && m.targetId === item.id).forEach((m) => { m.fallbackH1 = f.value; });
      lists.images.forEach((img) => img.usages.forEach((u) => { if (u.articleId === item.id) u.article = f.value; }));
    }
  }

  async function toggleIgnore(button) {
    const [type, id, ...rest] = button.dataset.key.split('|');
    const on = button.dataset.on === '1';
    const card = button.closest('.cs-item');
    const tab = card.dataset.tab;
    const key = button.dataset.key;
    if (ignoring.has(key)) return;
    ignoring.add(key);
    button.disabled = true;
    button.innerHTML = spinner(T('IGNORE_BUSY'));
    try {
      const json = await post('ignore', { type, id, field: rest.join('|'), ignore: on ? 1 : 0 });
      ignored = new Set(json.data.ignored || []);
      ignoring.delete(key);
      // The message first: an item that is now complete stays in view until the bar is closed.
      cardNotice(card, on ? T('IGNORED') : T('UNIGNORED'));
      refreshTab(tab);
    } catch (e) {
      ignoring.delete(key);
      cardNotice(card, e.message, 'danger');
      evaluateCard(card);
    }
  }

  /* ---------- sitemap tab ---------- */

  /** IndexNow block on the Sitemap tab: tells Bing and others straight away what changed. */
  function indexNowCard(sm) {
    const ix = sm.indexnow || {};
    const last = ix.last;
    let body;
    if (!ix.enabled) {
      body = `<p>${icon('warn')} ${esc(T('IN_OFF'))}</p>
        ${sm.optionsUrl ? `<a class="btn btn-sm btn-outline-secondary" href="${esc(sm.optionsUrl)}">${esc(T('IN_OPEN_OPTIONS'))}</a>` : ''}`;
    } else {
      const when = last && last.time ? new Date(last.time).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '';
      body = `<ul class="list-unstyled cs-sm-status">
          <li>${icon('ok')} ${esc(T('IN_ON'))}</li>
          <li>${ix.keyFile ? `${icon('ok')} ${esc(T('IN_KEYFILE_OK'))}<br><a href="${esc(ix.keyUrl)}" target="_blank" rel="noopener">${esc(ix.keyUrl)}</a>` : `${icon('error')} ${esc(T('IN_KEYFILE_MISSING'))}`}</li>
          ${ix.local ? `<li>${icon('warn')} ${esc(T('IN_LOCAL'))}</li>` : ''}
          ${ix.adopted ? `<li>${icon('ok')} ${esc(T('IN_ADOPTED'))}</li>` : ''}
          ${(ix.others || []).map((name) => `<li>${icon('warn')} ${esc(T('IN_OTHER', name))}</li>`).join('')}
          <li>${last ? `${icon(last.ok ? 'ok' : 'warn')} ${esc(T(last.reason === 'all' ? 'IN_LAST_ALL' : 'IN_LAST_AUTO', when, last.count))}
              <br><span class="small">${esc(last.code ? `${last.code}: ${last.message}` : last.message)}</span>
              ${last.urls && last.urls.length ? `<ul class="small mb-0">${last.urls.map((u) => `<li>${esc(u)}</li>`).join('')}${last.count > last.urls.length ? `<li>…</li>` : ''}</ul>` : ''}`
            : `${icon('info')} ${esc(T('IN_NEVER'))}`}</li>
        </ul>
        ${sm.canAdmin ? `<div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-outline-primary cs-in-all">${esc(T('IN_SEND_ALL'))}</button>
            <button type="button" class="btn btn-outline-secondary cs-in-newkey-ask">${esc(T('IN_NEWKEY'))}</button>
          </div>
          <div class="cs-in-newkey-confirm alert alert-warning mt-2 mb-0 d-none">
            <p class="mb-2">${esc(T('IN_NEWKEY_CONFIRM', ix.keyUrl ? ix.keyUrl.split('/').pop() : ''))}</p>
            <button type="button" class="btn btn-sm btn-warning cs-in-newkey-yes">${esc(T('IN_NEWKEY_YES'))}</button>
            <button type="button" class="btn btn-sm btn-outline-secondary cs-in-newkey-no">${esc(T('ROR_NO'))}</button>
          </div>` : ''}
        <div class="cs-in-result mt-3"></div>`;
    }
    return `<div class="card mt-3"><div class="card-body cs-indexnow">
      <h3 class="h5">${esc(T('IN_TITLE'))} ${helpLink('indexnow')}</h3>
      <p class="small">${esc(T('IN_INTRO'))}</p>
      ${body}
      <p class="small mt-3 mb-0"><a href="https://www.bing.com/webmasters" target="_blank" rel="noopener">${esc(T('IN_BING'))}</a></p>
    </div></div>`;
  }

  /* ---------- Google Search Console and Bing Webmaster Tools ---------- */

  const ENGINE_NAMES = { google: 'Google Search Console', bing: 'Bing Webmaster Tools' };

  function engineLine(key, e, canAdmin) {
    const name = ENGINE_NAMES[key];
    const date = (iso) => new Date(iso).toLocaleDateString(document.documentElement.lang || undefined, { dateStyle: 'medium' });
    const found = (e.found || []).map((f) => esc(T(`SE_FOUND_${f.type.toUpperCase()}`, f.detail))).join('<br>');
    let state;
    if (e.done) state = `${icon('ok')} ${esc(T('SE_DONE', date(e.done)))}${found ? `<br><span class="small">${found}</span>` : ''}`;
    else if (found) state = `${icon('ok')} ${found}`;
    else state = `${icon('warn')} ${esc(T('SE_NOT'))}`;
    return `<li class="cs-engine" data-engine="${key}">
        <div class="cs-engine-info"><strong>${esc(name)}</strong><br>${state}</div>
        <div class="cs-engine-actions">
          <a class="btn btn-sm btn-outline-secondary" href="${esc(e.url)}" target="_blank" rel="noopener">${esc(T('SE_OPEN'))}</a>
          ${canAdmin ? (e.done
            ? `<button type="button" class="btn btn-sm btn-outline-secondary cs-engine-set" data-done="0">${esc(T('SE_UNDO'))}</button>`
            : (found ? '' : `<button type="button" class="btn btn-sm btn-primary cs-engine-set" data-done="1">${esc(T('SE_CONFIRM'))}</button>`)) : ''}
        </div>
      </li>`;
  }

  function enginesCard(sm) {
    const se = sm.engines;
    if (!se) return '';
    return `<div class="card mt-3"><div class="card-body cs-engines">
      <h3 class="h5">${esc(T('SE_TITLE'))} ${helpLink('engines')}</h3>
      <p class="small">${esc(T('SE_INTRO'))}</p>
      ${se.local ? `<p class="small">${icon('warn')} ${esc(T('SE_LOCAL'))}</p>` : ''}
      <ul class="list-unstyled cs-engine-list">${Object.entries(se.engines).map(([k, e]) => engineLine(k, e, sm.canAdmin)).join('')}</ul>
      <p class="small mb-0">${esc(T('SE_HOWTO'))} ${helpLink('engines-check')}
        ${sm.optionsUrl ? `<br><a href="${esc(sm.optionsUrl)}">${esc(T('SE_VERIFY_LINK'))}</a>` : ''}</p>
      <div class="cs-engine-result mt-2"></div>
    </div></div>`;
  }

  /** Yellow notice above the tool while the site has not been added to Google and/or Bing. */
  function renderEnginesNotice() {
    const root = document.getElementById('compactseo');
    if (!root) return;
    let box = document.getElementById('cs-engines-notice');
    const se = opts.sitemap && opts.sitemap.engines;
    const missing = se && opts.enginesNotice && se.notice
      ? Object.entries(se.engines).filter(([, e]) => !e.ok).map(([k]) => ENGINE_NAMES[k]) : [];
    if (!missing.length) { box?.remove(); return; }
    if (!box) {
      box = document.createElement('div');
      box.id = 'cs-engines-notice';
      box.className = 'alert alert-warning cs-engines-notice';
      box.setAttribute('role', 'status');
      root.insertAdjacentElement('beforebegin', box);
    }
    box.innerHTML = `<h2 class="alert-heading h5">${icon('warn')} ${esc(T('SE_NOTICE_TITLE', missing.join(T('SE_AND'))))} ${helpLink('engines')}</h2>
      <p class="mb-2">${esc(T('SE_NOTICE_TEXT'))}</p>
      <button type="button" class="btn btn-sm btn-warning cs-engines-go">${esc(T('SE_NOTICE_GO'))}</button>`;
    box.querySelector('.cs-engines-go').addEventListener('click', () => {
      const btn = document.querySelector('#compactseo button[role="tab"][aria-controls="sitemap"]');
      btn?.click();
      document.querySelector('.cs-engines')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  }

  function renderSitemap() {
    const box = document.querySelector('[data-list="sitemap"]');
    const sm = opts.sitemap;
    const st = sm.status;
    const urls = sm.urls;
    const list = (items) => items.map((u) => `<li><a href="${esc(u.loc)}" target="_blank" rel="noopener">${esc(u.loc)}</a>${u.lastmod ? ` <span class="text-muted">(${esc(u.lastmod)})</span>` : ''}${u.images && u.images.length ? ` <span class="text-muted">· ${esc(T('SM_IMAGES', u.images.length))}</span>` : ''}</li>`).join('');
    const yes = (ok, good, bad) => `${icon(ok ? 'ok' : 'warn')} ${esc(ok ? good : bad)}`;

    box.innerHTML = `
      <div class="row g-3">
        <div class="col-lg-5">
          <div class="card"><div class="card-body">
            <h3 class="h5">${esc(T('SM_STATUS'))} ${helpLink('sitemap')}</h3>
            <ul class="list-unstyled cs-sm-status">
              <li>${yes(st.sitemapExists, T('SM_EXISTS', st.sitemapDate || ''), T('SM_MISSING'))}
                ${st.sitemapExists ? `<br><a href="${esc(st.sitemapUrl)}" target="_blank" rel="noopener">${esc(st.sitemapUrl)}</a>` : ''}</li>
              <li>${yes(st.robotsHasLine, T('SM_ROBOTS_OK'), st.robotsExists ? T('SM_ROBOTS_NO_LINE') : T('SM_ROBOTS_MISSING'))}</li>
              <li>${yes(st.rootWritable, T('SM_WRITABLE'), T('SM_NOT_WRITABLE'))}</li>
              ${/noindex/.test(st.siteRobots) ? `<li>${icon('error')} ${esc(T('SM_SITE_NOINDEX'))}</li>` : ''}
            </ul>
            ${st.rorFile ? `
              <div class="alert alert-warning cs-ror">
                <p class="mb-2">${icon('warn')} ${esc(T('ROR_FOUND', st.rorFile, st.rorDate || ''))}${st.rorInRobots ? ` ${esc(T('ROR_IN_ROBOTS'))}` : ''} ${helpLink('ror')}</p>
                ${sm.canAdmin ? `
                  <button type="button" class="btn btn-sm btn-outline-danger cs-ror-ask">${esc(T('ROR_DELETE', st.rorFile))}</button>
                  <div class="cs-ror-confirm d-none">
                    <p class="mb-2"><strong>${esc(T('ROR_CONFIRM', st.rorFile))}</strong></p>
                    <button type="button" class="btn btn-sm btn-danger cs-ror-yes">${esc(T('ROR_YES'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary cs-ror-no">${esc(T('ROR_NO'))}</button>
                  </div>` : ''}
              </div>` : ''}
            <h3 class="h6 mt-3">${esc(T('SM_AUTO'))}</h3>
            <ul class="list-unstyled cs-sm-status">
              <li>${!st.systemPlugin ? `${icon('warn')} ${esc(T('SM_PLUGIN_OFF'))}`
                : !st.auto ? `${icon('warn')} ${esc(T('SM_AUTO_OFF'))}`
                : st.generatedByUs ? `${icon('ok')} ${esc(T('SM_AUTO_ON'))}` : `${icon('warn')} ${esc(T('SM_AUTO_FIRST'))}`}</li>
            </ul>
            <h3 class="h6 mt-3">${esc(T('SM_TASK'))}</h3>
            <ul class="list-unstyled cs-sm-status">
              <li>${!st.taskPlugin ? `${icon('warn')} ${esc(T('SM_TASK_PLUGIN_OFF'))}`
                : st.tasks ? `${icon('ok')} ${esc(T('SM_TASK_OK'))}`
                : `${icon('info')} ${esc(T('SM_TASK_NONE'))}<br><a class="btn btn-sm btn-outline-secondary mt-1" href="${esc(ADMIN)}index.php?option=com_scheduler&amp;task=task.add&amp;type=compactseo.sitemap">${esc(T('SM_TASK_CREATE'))}</a>`}</li>
            </ul>
            ${sm.canAdmin ? `
              <button type="button" class="btn btn-primary cs-sm-generate">${esc(T('SM_GENERATE'))}</button>
              <button type="button" class="btn btn-outline-secondary cs-sm-robots" ${st.robotsHasLine ? 'disabled' : ''}>${esc(T('SM_ADD_ROBOTS'))}</button>`
              : `<p class="text-muted">${esc(T('SM_NO_PERMISSION'))}</p>`}
            <div class="cs-sm-result mt-3"></div>
            <p class="small text-muted mt-3 mb-0">${esc(T('SM_HELP'))}</p>
          </div></div>
          ${enginesCard(sm)}
          ${indexNowCard(sm)}
        </div>
        <div class="col-lg-7">
          ${urls.error ? `<div class="alert alert-danger">${esc(urls.error)}</div>` : ''}
          <details class="card mb-3" open><summary class="card-header">${esc(T('SM_PAGES', urls.pages.length))}</summary>
            <ul class="card-body small cs-sm-list">${list(urls.pages)}</ul></details>
          <details class="card"><summary class="card-header">${esc(T('SM_ARTICLES', urls.articles.length))}</summary>
            <ul class="card-body small cs-sm-list">${list(urls.articles)}</ul></details>
        </div>
      </div>`;

    box.querySelectorAll('.cs-engine-set').forEach((b) => b.addEventListener('click', async (ev) => {
      const btn = ev.currentTarget;
      const engine = btn.closest('.cs-engine').dataset.engine;
      btn.disabled = true;
      btn.innerHTML = spinner(T('SE_BUSY'));
      let error = '';
      try {
        const json = await post('engine', { engine, done: btn.dataset.done });
        opts.sitemap.engines = json.data.engines;
      } catch (e) {
        error = e.message;
      }
      renderSitemap();
      renderEnginesNotice();
      if (error) {
        const result = document.querySelector('.cs-engine-result');
        if (result) result.innerHTML = `<div class="alert alert-danger alert-dismissible mb-0" role="alert">${esc(error)}
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="${esc(T('CLOSE'))}"></button></div>`;
      }
    }));

    const keyConfirm = box.querySelector('.cs-in-newkey-confirm');
    box.querySelector('.cs-in-newkey-ask')?.addEventListener('click', () => keyConfirm?.classList.remove('d-none'));
    box.querySelector('.cs-in-newkey-no')?.addEventListener('click', () => keyConfirm?.classList.add('d-none'));
    box.querySelector('.cs-in-newkey-yes')?.addEventListener('click', async (ev) => {
      const btn = ev.currentTarget;
      btn.disabled = true;
      btn.innerHTML = spinner(T('SE_BUSY'));
      let notice;
      try {
        const json = await post('indexnowkey', {});
        opts.sitemap.indexnow = json.data.indexnow;
        notice = { text: json.data.text, type: 'success' };
      } catch (e) {
        notice = { text: e.message, type: 'danger' };
      }
      renderSitemap();
      const result = document.querySelector('.cs-in-result');
      if (result) {
        result.innerHTML = `<div class="alert alert-${notice.type} alert-dismissible mb-0" role="status">${esc(notice.text)}
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="${esc(T('CLOSE'))}"></button></div>`;
      }
    });

    box.querySelector('.cs-in-all')?.addEventListener('click', async (ev) => {
      const btn = ev.currentTarget;
      btn.disabled = true;
      btn.innerHTML = spinner(T('IN_BUSY'));
      let notice;
      try {
        const json = await post('indexnow', {});
        opts.sitemap.indexnow = json.data.indexnow;
        notice = json.data.result.ok
          ? { text: T('IN_SENT_ALL', json.data.result.count), type: 'success' }
          : { text: json.data.result.message, type: 'danger' };
      } catch (e) {
        notice = { text: e.message, type: 'danger' };
      }
      renderSitemap();
      const result = document.querySelector('.cs-in-result');
      if (result) {
        result.innerHTML = `<div class="alert alert-${notice.type} alert-dismissible mb-0" role="status">${esc(notice.text)}
          <button type="button" class="btn-close cs-sm-close" aria-label="${esc(T('CLOSE'))}"></button></div>`;
      }
    });

    box.querySelector('.cs-sm-generate')?.addEventListener('click', async (ev) => {
      const btn = ev.currentTarget;
      btn.disabled = true;
      try {
        const json = await post('sitemap', {});
        opts.sitemap.status = json.data.status;
        renderSitemap();
        const result = document.querySelector('.cs-sm-result');
        result.innerHTML = `<div class="alert alert-success mb-0">${esc(json.message)}<ul class="mb-0">${json.data.files
          .map((f) => `<li><a href="${esc(`${st.sitemapUrl.replace(/sitemap\.xml$/, '')}${f.file}`)}" target="_blank" rel="noopener">${esc(f.file)}</a> – ${esc(T('SM_COUNT', f.count))}</li>`).join('')}</ul></div>`;
      } catch (e) {
        btn.disabled = false;
        sitemapNotice(e.message, 'danger');
      }
    });

    const ask = box.querySelector('.cs-ror-ask');
    const confirmBox = box.querySelector('.cs-ror-confirm');
    ask?.addEventListener('click', () => { ask.classList.add('d-none'); confirmBox.classList.remove('d-none'); confirmBox.querySelector('.cs-ror-no').focus(); });
    box.querySelector('.cs-ror-no')?.addEventListener('click', () => { confirmBox.classList.add('d-none'); ask.classList.remove('d-none'); ask.focus(); });
    box.querySelector('.cs-ror-yes')?.addEventListener('click', async (ev) => {
      const yes = ev.currentTarget;
      yes.disabled = true;
      try {
        const json = await post('removeror', {});
        opts.sitemap.status = json.data.status;
        renderSitemap();
        sitemapNotice(json.message);
      } catch (e) {
        yes.disabled = false;
        sitemapNotice(e.message, 'danger');
      }
    });

    box.querySelector('.cs-sm-robots')?.addEventListener('click', async (ev) => {
      const btn = ev.currentTarget;
      btn.disabled = true;
      try {
        const json = await post('robots', {});
        opts.sitemap.status = json.data.status;
        renderSitemap();
        sitemapNotice(json.message);
      } catch (e) {
        btn.disabled = false;
        sitemapNotice(e.message, 'danger');
      }
    });
  }

  /* ---------- RSSEO import (one time) ---------- */

  function rsseoRows() {
    const rows = [];
    (opts.rsseo.matched || []).forEach((m, mi) => m.fields.forEach((f, fi) => {
      if (!f.done) rows.push({ m, f, key: `${mi}-${fi}`, filled: f.current !== '' });
    }));
    return rows;
  }

  /** Selected keys; by default only fields that are still empty in Joomla. */
  function rsseoSelection() {
    if (!state.rsseoChecked) {
      state.rsseoChecked = new Set(rsseoRows().filter((r) => !r.filled).map((r) => r.key));
    }
    return state.rsseoChecked;
  }

  /**
   * Word differences between the text in Joomla and the text from RSSEO: words only in Joomla
   * are marked red (they disappear), words only in RSSEO green (they come in).
   * Returns null when the texts have too little in common for a useful comparison.
   */
  function diffWords(a, b) {
    const split = (v) => String(v ?? '').trim().split(/\s+/).filter(Boolean);
    const x = split(a);
    const y = split(b);
    if (!x.length || !y.length || x.length * y.length > 250000) return null;
    const key = (w) => w.toLowerCase();
    // Longest common subsequence of words.
    const L = Array.from({ length: x.length + 1 }, () => new Uint16Array(y.length + 1));
    for (let i = x.length - 1; i >= 0; i -= 1) {
      for (let j = y.length - 1; j >= 0; j -= 1) {
        L[i][j] = key(x[i]) === key(y[j]) ? L[i + 1][j + 1] + 1 : Math.max(L[i + 1][j], L[i][j + 1]);
      }
    }
    if (L[0][0] / Math.max(x.length, y.length) < 0.4) return null;
    const outA = [];
    const outB = [];
    let i = 0;
    let j = 0;
    while (i < x.length || j < y.length) {
      if (i < x.length && j < y.length && key(x[i]) === key(y[j])) {
        // Same word, other capitals: mark softly on both sides.
        if (x[i] === y[j]) { outA.push(esc(x[i])); outB.push(esc(y[j])); } else { outA.push(`<mark class="cs-diff-del">${esc(x[i])}</mark>`); outB.push(`<mark class="cs-diff-ins">${esc(y[j])}</mark>`); }
        i += 1; j += 1;
      } else if (j < y.length && (i >= x.length || L[i][j + 1] >= L[i + 1][j])) {
        outB.push(`<mark class="cs-diff-ins">${esc(y[j])}</mark>`); j += 1;
      } else {
        outA.push(`<mark class="cs-diff-del">${esc(x[i])}</mark>`); i += 1;
      }
    }
    // Neighbouring marks become one marked stretch.
    const join = (list) => list.join(' ').replace(/<\/mark> <mark class="cs-diff-(del|ins)">/g, ' ');
    return [join(outA), join(outB)];
  }

  function renderRsseo() {
    const box = document.querySelector('[data-list="rsseo"]');
    if (!box || !opts.rsseo) return;
    const overwrite = state.rsseoOverwrite || false;
    const selected = rsseoSelection();
    const unmatched = opts.rsseo.unmatched || [];
    const fieldName = (f) => (f.field === 'page_title' ? T('PAGE_TITLE') : T('META_DESC'));
    const typeName = (m) => (m.type === 'menu' ? T('RSSEO_MENU') : T('RSSEO_ARTICLE'));

    // Selected rows on top, then the rest. Within each group fields that are still empty
    // in Joomla come first, then filled ones, each in their original order.
    const rows = rsseoRows().sort((a, b) => Number(a.filled) - Number(b.filled));
    const on = rows.filter((r) => selected.has(r.key));
    const off = rows.filter((r) => !selected.has(r.key));

    const row = ({ m, f, key, filled }) => {
      const locked = filled && !overwrite;
      const checked = selected.has(key);
      return `<tr data-key="${key}" class="${checked ? 'cs-rsseo-on' : ''} ${locked ? 'cs-rsseo-locked' : ''}">
        <td><input type="checkbox" class="form-check-input cs-rsseo-check" data-key="${key}" ${checked ? 'checked' : ''} ${locked ? 'disabled' : ''}
          aria-label="${esc(T('RSSEO_SELECT'))}" ${locked ? `title="${esc(T('RSSEO_LOCKED'))}"` : ''}></td>
        <td><strong>${esc(m.label)}</strong><br>${badge(typeName(m))}
          ${m.url ? `<a href="${esc(m.url)}" target="_blank" rel="noopener" class="small">${esc(T('VIEW_PAGE'))}</a>` : ''}</td>
        <td>${esc(fieldName(f))}</td>
        ${(() => {
          if (!filled) return `<td><em class="text-muted">${esc(T('RSSEO_EMPTY'))}</em></td><td>${esc(f.rsseo)}</td>`;
          const d = diffWords(f.current, f.rsseo);
          return d ? `<td class="cs-diff">${d[0]}</td><td class="cs-diff">${d[1]}</td>`
            : `<td>${esc(f.current)}</td><td>${esc(f.rsseo)}<br><span class="small cs-diff-other">${esc(T('RSSEO_DIFF_OTHER'))}</span></td>`;
        })()}
      </tr>`;
    };
    const group = (label, list, note = '') => (list.length
      ? `<tr class="cs-rsseo-group"><th colspan="5" scope="rowgroup">${esc(label)} (${list.length})${note ? `<div class="cs-rsseo-group-note">${esc(note)}</div>` : ''}</th></tr>${list.map(row).join('')}` : '');
    const lockedOff = off.filter((r) => r.filled).length;

    box.innerHTML = `
      ${rsseoResultHtml()}
      ${Object.keys(IMPORT.sources).length > 1 ? `<fieldset class="cs-rsseo-mode mb-3"><legend class="h6">${esc(T('IMPORT_SOURCE'))}</legend>
        ${Object.entries(IMPORT.sources).map(([key, src]) => `<div class="form-check form-check-inline">
          <input class="form-check-input" type="radio" name="cs-import-source" id="cs-import-source-${key}" value="${key}" ${key === state.source ? 'checked' : ''}>
          <label class="form-check-label" for="cs-import-source-${key}">${esc(src.name)}</label></div>`).join('')}</fieldset>` : ''}
      <div class="alert alert-info">${esc(T('RSSEO_INTRO', opts.rsseo.name))} ${helpLink(state.source === 'route66' ? 'import-route66' : 'import-rsseo')}</div>
      ${rows.length ? `
        <fieldset class="cs-rsseo-mode mb-3">
          <legend>${esc(T('RSSEO_MODE'))}</legend>
          <div class="form-check">
            <input class="form-check-input" type="radio" name="cs-rsseo-mode" id="cs-rsseo-mode-empty" value="0" ${overwrite ? '' : 'checked'}>
            <label class="form-check-label" for="cs-rsseo-mode-empty"><strong>${esc(T('RSSEO_MODE_EMPTY'))}</strong> – ${esc(T('RSSEO_MODE_EMPTY_DESC', opts.rsseo.name))}</label>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="radio" name="cs-rsseo-mode" id="cs-rsseo-mode-overwrite" value="1" ${overwrite ? 'checked' : ''}>
            <label class="form-check-label" for="cs-rsseo-mode-overwrite"><strong>${esc(T('RSSEO_MODE_OVERWRITE'))}</strong> – ${esc(T('RSSEO_MODE_OVERWRITE_DESC', opts.rsseo.name))}</label>
          </div>
        </fieldset>
        <div class="d-flex flex-wrap gap-3 align-items-center mb-2">
          <button type="button" class="btn btn-primary cs-rsseo-import"><span class="icon-download" aria-hidden="true"></span> ${esc(T('RSSEO_IMPORT'))} (<span class="cs-rsseo-n">0</span>)</button>
          <button type="button" class="btn btn-outline-secondary cs-rsseo-all">${esc(T('RSSEO_SELECT_ALL'))}</button>
          <button type="button" class="btn btn-outline-secondary cs-rsseo-none">${esc(T('RSSEO_SELECT_NONE'))}</button>
        </div>
        ${state.rsseoAllNote ? `<div class="alert alert-info alert-dismissible py-2 cs-rsseo-allnote" role="status">${icon('warn')} ${esc(T('RSSEO_ALL_SWITCHED'))}
          <button type="button" class="btn-close cs-rsseo-close" aria-label="${esc(T('CLOSE'))}"></button></div>` : ''}
        ${rows.some((r) => r.filled) ? `<p class="small cs-diff-legend">${esc(T('RSSEO_DIFF_LEGEND_A'))} <mark class="cs-diff-del">${esc(T('RSSEO_DIFF_DEL'))}</mark> ${esc(T('RSSEO_DIFF_LEGEND_B'))} <mark class="cs-diff-ins">${esc(T('RSSEO_DIFF_INS'))}</mark></p>` : ''}
        <div class="table-responsive"><table class="table table-sm cs-rsseo-table">
          <thead><tr><th scope="col"><span class="visually-hidden">${esc(T('RSSEO_SELECT'))}</span></th>
            <th scope="col">${esc(T('RSSEO_ITEM'))}</th><th scope="col">${esc(T('RSSEO_FIELD'))}</th>
            <th scope="col">${esc(T('RSSEO_NOW'))}</th><th scope="col">${esc(T('RSSEO_VALUE', opts.rsseo.name))}</th></tr></thead>
          <tbody>${group(T('RSSEO_GROUP_ON'), on)}${group(T('RSSEO_GROUP_OFF'), off, !overwrite && lockedOff ? T('RSSEO_GROUP_OFF_LOCKED', lockedOff) : '')}</tbody></table></div>`
        : `<p class="alert alert-success">${esc(T('RSSEO_NOTHING', opts.rsseo.name))}</p>`}
      ${unmatched.length ? `<h3 class="h5 mt-4">${esc(T('RSSEO_UNMATCHED', unmatched.length, opts.rsseo.name))}</h3>
        <p>${esc(T('RSSEO_UNMATCHED_DESC'))}</p>
        <div class="table-responsive"><table class="table table-sm"><thead><tr><th scope="col">URL</th><th scope="col">${esc(T('PAGE_TITLE'))}</th><th scope="col">${esc(T('META_DESC'))}</th></tr></thead>
        <tbody>${unmatched.map((u) => `<tr><td>${esc(u.url)}</td><td>${esc(u.title)}</td><td>${esc(u.description)}</td></tr>`).join('')}</tbody></table></div>` : ''}
      ${redirectsHtml()}
      <p class="small text-muted mt-3">${esc(T('RSSEO_AFTER', opts.rsseo.name))}</p>`;

    rsseoCount();
  }

  /* RSSEO redirects to Joomla's own System › Redirects */

  const rsRedirects = () => ((opts.rsseo && opts.rsseo.redirects) || { rows: [] });

  function redirectSelection() {
    if (!state.redirChecked) state.redirChecked = new Set(rsRedirects().rows.filter((r) => r.status === 'new').map((r) => r.id));
    return state.redirChecked;
  }

  function redirectsHtml() {
    const data = rsRedirects();
    if (!data.rows.length) return '';
    const sel = redirectSelection();
    const fresh = data.rows.filter((r) => r.status === 'new');
    const statusBadge = (r) => ({
      new: badge(T('REDIR_NEW'), 'cs-badge-info'),
      exists: badge(T('REDIR_EXISTS'), 'cs-badge-muted'),
      pattern: badge(T('REDIR_PATTERN'), 'cs-badge-warn'),
      empty: badge(T('REDIR_EMPTY'), 'cs-badge-warn'),
    }[r.status]);
    // New ones first, then the rest.
    const rows = [...fresh, ...data.rows.filter((r) => r.status !== 'new')];
    const r = state.redirResult;
    return `
      <h3 class="h5 mt-4" id="cs-redirects">${esc(T('REDIR_TITLE', data.rows.length))} ${helpLink('import-redirects')}</h3>
      <p>${esc(T('REDIR_INTRO'))} <a href="${esc(opts.rsseo.redirectsUrl)}">${esc(T('REDIR_OPEN'))}</a></p>
      ${data.plugin ? '' : `<div class="alert alert-warning">${esc(T('REDIR_PLUGIN_OFF'))} <a href="${esc(opts.rsseo.pluginUrl)}">${esc(T('REDIR_PLUGIN_LINK'))}</a></div>`}
      ${!data.mode && data.rows.some((x) => x.type === 302) ? `<p class="small text-muted">${esc(T('REDIR_302'))}</p>` : ''}
      ${r ? `<div class="alert cs-redir-result ${r.error ? 'alert-danger' : 'alert-success'} alert-dismissible" role="status">${esc(r.text)}
        <button type="button" class="btn-close cs-rsseo-close" aria-label="${esc(T('CLOSE'))}"></button></div>` : ''}
      ${fresh.length ? `<div class="d-flex flex-wrap gap-3 align-items-center mb-2">
        <button type="button" class="btn btn-primary cs-redir-import" ${sel.size ? '' : 'disabled'}><span class="icon-download" aria-hidden="true"></span> ${esc(T('REDIR_IMPORT'))} (${sel.size})</button>
      </div>` : `<p class="alert alert-success">${esc(T('REDIR_NOTHING'))}</p>`}
      <div class="table-responsive"><table class="table table-sm cs-rsseo-table">
        <thead><tr><th scope="col"><span class="visually-hidden">${esc(T('RSSEO_SELECT'))}</span></th>
          <th scope="col">${esc(T('REDIR_FROM'))}</th><th scope="col">${esc(T('REDIR_TO'))}</th><th scope="col">${esc(T('REDIR_TYPE'))}</th><th scope="col">${esc(T('REDIR_STATUS'))}</th></tr></thead>
        <tbody>${rows.map((x) => `<tr class="${sel.has(x.id) ? 'cs-rsseo-on' : ''} ${x.status !== 'new' ? 'cs-rsseo-locked' : ''}">
          <td>${x.status === 'new' ? `<input type="checkbox" class="form-check-input cs-redir-check" data-id="${x.id}" ${sel.has(x.id) ? 'checked' : ''} aria-label="${esc(T('RSSEO_SELECT'))}">` : ''}</td>
          <td><code>${esc(x.from)}</code></td><td><code>${esc(x.to)}</code></td>
          <td>${x.type}${x.published ? '' : ` ${badge(Joomla.Text._('JUNPUBLISHED'), 'cs-badge-muted')}`}</td>
          <td>${statusBadge(x)}</td></tr>`).join('')}</tbody></table></div>`;
  }

  /**
   * A bar that fills up while an import runs, placed above the button that started it
   * and kept in view (sticky). total 0 gives a moving bar without a count.
   */
  function progressBar(button, total) {
    const wrap = document.createElement('div');
    wrap.className = 'cs-progress';
    wrap.setAttribute('role', 'status');
    wrap.innerHTML = `<div class="cs-progress-text"></div>
      <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="${total || 100}">
        <div class="progress-bar progress-bar-striped progress-bar-animated" style="width: ${total ? 0 : 100}%"></div></div>
      <div class="cs-progress-item small"></div>`;
    (button.closest('.cs-rsseo-actions, .d-flex, p, div') || button).insertAdjacentElement('beforebegin', wrap);
    wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    const bar = wrap.querySelector('.progress-bar');
    const set = (n, label) => {
      if (total) {
        const pct = Math.round((n / total) * 100);
        bar.style.width = `${pct}%`;
        wrap.querySelector('.progress').setAttribute('aria-valuenow', String(n));
        wrap.querySelector('.cs-progress-text').textContent = T('PROGRESS', n, total, pct);
      } else {
        wrap.querySelector('.cs-progress-text').textContent = T('RSSEO_BUSY');
      }
      wrap.querySelector('.cs-progress-item').textContent = label || '';
    };
    set(0, '');
    return { set, remove: () => wrap.remove() };
  }

  async function importRedirects(btn) {
    const ids = [...redirectSelection()];
    const fields = {};
    ids.forEach((id, i) => { fields[`ids[${i}]`] = id; });
    btn.disabled = true;
    btn.innerHTML = spinner(T('RSSEO_BUSY'));
    progressBar(btn, 0);
    try {
      const json = await post('rsseoredirects', fields);
      opts.rsseo.redirects = json.data.redirects;
      state.redirChecked = null;
      state.redirResult = { text: `${T('REDIR_DONE', json.data.added.length)}${json.data.skipped.length ? ` ${T('REDIR_SKIPPED', json.data.skipped.length)}` : ''}` };
    } catch (e) {
      state.redirResult = { text: e.message, error: true };
    }
    renderRsseo();
    document.getElementById('cs-redirects')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function rsseoCount() {
    const box = document.querySelector('[data-list="rsseo"]');
    const n = rsseoSelection().size;
    const counter = box.querySelector('.cs-rsseo-n');
    if (counter) counter.textContent = n;
    const button = box.querySelector('.cs-rsseo-import');
    if (button) button.disabled = n === 0;
    let open = 0;
    Object.values(IMPORT.sources).forEach((src) => {
      (src.matched || []).forEach((m) => m.fields.forEach((f) => { if (!f.done) open += 1; }));
      open += ((src.redirects || {}).rows || []).filter((r) => r.status === 'new').length;
    });
    document.querySelectorAll('[data-count="rsseo"]').forEach((b) => { b.textContent = open || ''; b.title = open ? T('RSSEO_BADGE_TIP', open) : ''; });
  }

  async function rsseoImport() {
    const box = document.querySelector('[data-list="rsseo"]');
    const selected = rsseoSelection();
    const rows = rsseoRows().filter((r) => selected.has(r.key));
    const button = box.querySelector('.cs-rsseo-import');
    const done = [];
    const errors = [];
    const fieldName = (f) => (f.field === 'page_title' ? T('PAGE_TITLE') : T('META_DESC'));
    button.disabled = true;
    button.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${esc(T('RSSEO_BUSY'))}`;
    box.querySelectorAll('.cs-rsseo-check, .cs-rsseo-mode input, .cs-rsseo-all, .cs-rsseo-none').forEach((el) => { el.disabled = true; });
    const progress = progressBar(button, rows.length);

    for (const [i, { m, f }] of rows.entries()) {
      progress.set(i, `${m.label} – ${fieldName(f)}`);
      try {
        await post('save', { type: m.type, id: m.id, field: f.field, value: f.rsseo });
        f.done = true;
        done.push(`${m.label} – ${fieldName(f)}`);
        const tab = m.type === 'menu' ? 'menu' : 'articles';
        const item = findItem(tab, Number(m.id));
        if (item) {
          if (f.field === 'page_title') item.pageTitle = f.rsseo;
          else item.metaDesc = f.rsseo;
          const input = document.querySelector(`[data-list="${tab}"] .cs-item[data-id="${m.id}"] .cs-line[data-field="${f.field}"]:not(.cs-dirty) .cs-value`);
          if (input) input.value = f.rsseo;
        }
      } catch (e) {
        errors.push({ text: `${m.label} – ${fieldName(f)}`, reason: e.message, key: rows.find((r) => r.f === f)?.key });
      }
    }

    progress.set(rows.length, '');
    await new Promise((r) => { setTimeout(r, 400); });

    // Back to the default selection (all fields still empty in Joomla), and failed rows
    // stay selected, so they can be tried again after fixing the cause.
    state.rsseoChecked = new Set([
      ...rsseoRows().filter((r) => !r.filled).map((r) => r.key),
      ...errors.map((e) => e.key).filter(Boolean),
    ]);
    state.rsseoResult = { done, errors };
    refreshTab('menu');
    refreshTab('articles');
    renderRsseo();
    box.querySelector('.cs-rsseo-result')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  /** Result of the last import: stays on the page until closed. */
  function rsseoResultHtml() {
    const r = state.rsseoResult;
    if (!r) return '';
    const list = (items) => `<ul class="mb-0">${items.join('')}</ul>`;
    return `<div class="cs-rsseo-result">
      ${r.done.length ? `<div class="alert alert-success alert-dismissible" role="status">
        <h3 class="alert-heading h6">${esc(T('RSSEO_DONE', r.done.length))}</h3>
        ${list(r.done.map((t) => `<li>${esc(t)}</li>`))}
        <button type="button" class="btn-close cs-rsseo-close" aria-label="${esc(T('CLOSE'))}"></button></div>` : ''}
      ${r.errors.length ? `<div class="alert alert-danger alert-dismissible" role="alert">
        <h3 class="alert-heading h6">${esc(T('RSSEO_FAILED', r.errors.length))}</h3>
        ${list(r.errors.map((e) => `<li><strong>${esc(e.text)}</strong>: ${esc(e.reason)}</li>`))}
        <p class="mt-2 mb-0 small">${esc(T('RSSEO_FAILED_HINT'))}</p>
        <button type="button" class="btn-close cs-rsseo-close" aria-label="${esc(T('CLOSE'))}"></button></div>` : ''}
    </div>`;
  }

  function bindRsseo() {
    const box = document.querySelector('[data-list="rsseo"]');
    if (!box) return;
    box.addEventListener('change', (ev) => {
      const selected = rsseoSelection();
      if (ev.target.name === 'cs-import-source') {
        useSource(ev.target.value);
        renderRsseo();
        return;
      }
      if (ev.target.name === 'cs-rsseo-mode') {
        state.rsseoOverwrite = ev.target.value === '1';
        state.rsseoAllNote = false;
        // Back to "only empty fields": drop filled fields from the selection.
        if (!state.rsseoOverwrite) rsseoRows().filter((r) => r.filled).forEach((r) => selected.delete(r.key));
      } else if (ev.target.classList.contains('cs-redir-check')) {
        const ids = redirectSelection();
        if (ev.target.checked) ids.add(Number(ev.target.dataset.id)); else ids.delete(Number(ev.target.dataset.id));
      } else if (ev.target.classList.contains('cs-rsseo-check')) {
        if (ev.target.checked) selected.add(ev.target.dataset.key);
        else selected.delete(ev.target.dataset.key);
      } else {
        return;
      }
      renderRsseo();
    });
    box.addEventListener('click', (ev) => {
      if (ev.target.closest('.cs-rsseo-import')) { rsseoImport(); return; }
      if (ev.target.closest('.cs-redir-import')) { importRedirects(ev.target.closest('.cs-redir-import')); return; }
      if (ev.target.closest('.cs-rsseo-close')) {
        if (ev.target.closest('.cs-redir-result')) state.redirResult = null;
        if (ev.target.closest('.cs-rsseo-allnote')) state.rsseoAllNote = false;
        ev.target.closest('.alert').remove();
        return;
      }
      const all = ev.target.closest('.cs-rsseo-all');
      const none = ev.target.closest('.cs-rsseo-none');
      if (!all && !none) return;
      const selected = rsseoSelection();
      // "Select all" means all: filled fields can only be ticked when overwriting is allowed,
      // so the choice switches to that, with a notice that says so.
      if (all && !state.rsseoOverwrite && rsseoRows().some((r) => r.filled)) {
        state.rsseoOverwrite = true;
        state.rsseoAllNote = true;
      }
      if (none) state.rsseoAllNote = false;
      rsseoRows().forEach((r) => {
        if (none) selected.delete(r.key);
        else if (!r.filled || state.rsseoOverwrite) selected.add(r.key);
      });
      renderRsseo();
    });
  }

  /* ---------- events ---------- */

  /** The filter buttons and search only work on the lists; hide them on Sitemap and RSSEO-import. */
  const NO_FILTER_TABS = ['sitemap', 'rsseo'];

  function syncFilterBar() {
    const root = document.getElementById('compactseo');
    const active = root.querySelector('joomla-tab-element[active]');
    const hide = !!active && NO_FILTER_TABS.includes(active.id);
    root.querySelector('.cs-filterbar')?.classList.toggle('d-none', hide);
    root.querySelector('.cs-system-switch')?.classList.toggle('d-none', !active || active.id !== 'images');
    root.querySelector('.cs-menu-filter')?.classList.toggle('d-none', !active || active.id !== 'menu');
    const tabHelp = root.querySelector('.cs-help-tab');
    if (tabHelp && active && PAGE_TABS.includes(active.id)) tabHelp.href = `${opts.help}overview.html#${active.id}`;
    syncLimit();
    syncPubFilter();
    syncFilterRadio();
  }

  /**
   * Layout: tab bar at the top (version label on the same line), filter and search under it.
   * joomla-tab builds its tab bar itself, so the filter bar is moved there once it exists.
   */
  /** The menus that have items in the list, in list order. */
  function menuNames() {
    return [...new Set(lists.menu.map((it) => it.menu).filter(Boolean))];
  }

  /** The chosen menu, or '' (all menus) when it no longer exists. */
  function activeMenu() {
    return state.menu && menuNames().includes(state.menu) ? state.menu : '';
  }

  /** Drop-down "Published / Unpublished / All" in the filter bar, on Menu items and Articles. */
  function addPubFilter() {
    const bar = document.querySelector('#compactseo .cs-filterbar');
    if (!bar || bar.querySelector('.cs-pub-filter')) return;
    const wrap = document.createElement('div');
    wrap.className = 'cs-pub-filter';
    wrap.innerHTML = `<label for="cs-pub-filter" class="visually-hidden">${esc(T('PUB_FILTER'))}</label>
      <select id="cs-pub-filter" class="form-select" title="${esc(T('PUB_FILTER'))}">
        ${PUB_VALUES.map((v) => `<option value="${v}">${esc(T(`PUB_${v.toUpperCase()}`))}</option>`).join('')}
      </select> ${helpLink('pub-filter')}`;
    bar.querySelector('.cs-search')?.insertAdjacentElement('afterend', wrap);
  }

  /** Show the choice of the open tab; the numbers follow the filter buttons, as in the menu list. */
  function syncPubFilter() {
    const select = document.getElementById('cs-pub-filter');
    if (!select) return;
    const active = document.querySelector('#compactseo joomla-tab-element[active]');
    const tab = active && PUB_TABS.includes(active.id) ? active.id : '';
    select.closest('.cs-pub-filter').classList.toggle('d-none', !tab);
    if (!tab) return;
    select.value = pub[tab];
    const counts = { published: 0, unpublished: 0, all: 0 };
    const filter = state.filters[tab];
    document.querySelectorAll(`[data-list="${tab}"] .cs-item`).forEach((card) => {
      const item = findItem(tab, Number(card.dataset.id));
      if (!item || !filterMatch(card, filter)) return;
      counts[isPublished(tab, item) ? 'published' : 'unpublished'] += 1;
      counts.all += 1;
    });
    [...select.options].forEach((o) => { o.textContent = `${T(`PUB_${o.value.toUpperCase()}`)} (${counts[o.value]})`; });
  }

  /** Is the card in the list with this filter button (all, open, ignored)? */
  function filterMatch(card, filter) {
    if (filter === 'open') return card.dataset.level === 'warn' || card.dataset.level === 'error';
    if (filter === 'ignored') return card.dataset.fileIgnored === '1' || card.dataset.htmlIgnored === '1' || !!card.querySelector('.cs-line.cs-user-ignored');
    return true;
  }

  /** Drop-down "All menus / <menu>" in the filter bar, only on Menu items and only with two menus or more. */
  function addMenuFilter() {
    const bar = document.querySelector('#compactseo .cs-filterbar');
    bar?.querySelector('.cs-menu-filter')?.remove();
    const names = menuNames();
    if (!bar || names.length < 2) return;
    const current = activeMenu();
    const wrap = document.createElement('div');
    wrap.className = 'cs-menu-filter';
    wrap.innerHTML = `<label for="cs-menu-filter" class="visually-hidden">${esc(T('MENU_FILTER'))}</label>
      <select id="cs-menu-filter" class="form-select" title="${esc(T('MENU_FILTER'))}">
        <option value="">${esc(T('MENU_ALL'))}</option>
        ${names.map((n) => `<option value="${esc(n)}" ${n === current ? 'selected' : ''}>${esc(n)}</option>`).join('')}
      </select> ${helpLink('menu-filter')}`;
    bar.querySelector('.cs-search')?.insertAdjacentElement('afterend', wrap);
  }

  /**
   * The numbers in the menu list follow the filter buttons: with "not complete" the open items
   * of each menu (the same count as on the tab), with "ignored" the items with an ignored check,
   * otherwise all items.
   */
  function updateMenuCounts(filter) {
    const select = document.getElementById('cs-menu-filter');
    if (!select) return;
    const counts = {};
    let total = 0;
    document.querySelectorAll('[data-list="menu"] .cs-item').forEach((card) => {
      const it = findItem('menu', Number(card.dataset.id));
      if (!it || !pubMatch('menu', it) || !filterMatch(card, filter)) return;
      counts[it.menu] = (counts[it.menu] || 0) + 1;
      total += 1;
    });
    [...select.options].forEach((o) => {
      const n = o.value ? (counts[o.value] || 0) : total;
      o.textContent = `${o.value || T('MENU_ALL')} (${n})`;
    });
  }

  /**
   * With one menu chosen: a bar above the list to switch "In sitemap" off (or on) for all its items at once.
   * Pages with noindex are left alone: they are never in the sitemap.
   */
  function renderMenuBulk() {
    const list = document.querySelector('[data-list="menu"]');
    if (!list) return;
    let bar = list.parentElement.querySelector(':scope > .cs-menu-bulk');
    const menu = activeMenu();
    if (!menu) { bar?.remove(); return; }
    if (!bar) {
      bar = document.createElement('div');
      bar.className = 'cs-menu-bulk';
      list.insertAdjacentElement('beforebegin', bar);
    }
    const items = lists.menu.filter((it) => it.menu === menu && !/noindex/.test(it.robots || ''));
    const inMap = items.filter((it) => !ignored.has(`menu|${it.id}|sitemap`)).length;
    const key = `${menu}|${items.length}|${inMap}`;
    if (bar.dataset.busy || bar.dataset.key === key) return;
    bar.dataset.key = key;
    const result = bar.querySelector('.cs-menu-bulk-result')?.outerHTML || '';
    bar.innerHTML = `
      <div class="cs-menu-bulk-row">
        <div class="cs-menu-bulk-info">
          <strong>${esc(T('MENU_BULK_TITLE', menu))}</strong>
          <span>${esc(T('MENU_BULK_COUNT', items.length, inMap))}</span> ${helpLink('menu-bulk')}
        </div>
        <div class="cs-menu-bulk-actions">
          <button type="button" class="btn btn-sm btn-outline-primary cs-menu-bulk-ask" data-ignore="1" ${inMap ? '' : 'disabled'}>${esc(T('MENU_BULK_OFF'))}</button>
          <button type="button" class="btn btn-sm btn-outline-secondary cs-menu-bulk-ask" data-ignore="0" ${inMap < items.length ? '' : 'disabled'}>${esc(T('MENU_BULK_ON'))}</button>
        </div>
      </div>
      <div class="cs-menu-bulk-confirm alert alert-warning mt-2 mb-0 d-none">
        <p class="mb-2"></p>
        <button type="button" class="btn btn-sm btn-warning cs-menu-bulk-yes">${esc(T('MENU_BULK_YES'))}</button>
        <button type="button" class="btn btn-sm btn-outline-secondary cs-menu-bulk-no">${esc(T('ROR_NO'))}</button>
      </div>${result}`;
  }

  async function menuBulk(bar, ignore) {
    const menu = activeMenu();
    const items = lists.menu.filter((it) => it.menu === menu && !/noindex/.test(it.robots || ''))
      .filter((it) => ignored.has(`menu|${it.id}|sitemap`) !== (ignore === 1));
    bar.querySelector('.cs-menu-bulk-result')?.remove();
    if (!items.length) return;
    bar.dataset.busy = '1';
    bar.querySelectorAll('button').forEach((b) => { b.disabled = true; });
    const yes = bar.querySelector('.cs-menu-bulk-yes');
    yes.innerHTML = `<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ${esc(T('IGNORE_BUSY'))}`;
    let html;
    try {
      const json = await post('ignoremany', { type: 'menu', ids: items.map((it) => it.id).join(','), field: 'sitemap', ignore });
      ignored = new Set(json.data.ignored || []);
      if (json.data.urls) opts.sitemap.urls = json.data.urls;
      if (json.data.status) opts.sitemap.status = json.data.status;
      renderSitemap();
      html = `<div class="cs-menu-bulk-result alert alert-success mt-2 mb-0">${esc(T(ignore ? 'MENU_BULK_DONE_OFF' : 'MENU_BULK_DONE_ON', items.length, menu))} ${esc(json.data.sitemapUpdated ? T('SM_UPDATED') : T('SM_NOT_UPDATED'))}</div>`;
    } catch (e) {
      html = `<div class="cs-menu-bulk-result alert alert-danger mt-2 mb-0">${esc(e.message)}</div>`;
    }
    delete bar.dataset.busy;
    delete bar.dataset.key;
    // Redraw the switches of these cards and re-check them (exempt items no longer count as "not complete").
    document.querySelectorAll('[data-list="menu"] .cs-item').forEach((card) => {
      const it = findItem('menu', Number(card.dataset.id));
      const sw = card.querySelector('.cs-sitemap-toggle');
      if (it && sw && it.menu === menu) sw.checked = !ignored.has(`menu|${it.id}|sitemap`) && !sw.disabled;
    });
    bar.innerHTML = '';
    refreshTab('menu');
    bar.insertAdjacentHTML('beforeend', html);
  }

  /** Switch "Show system images" in the filter bar, only when there are any. */
  function addSystemSwitch() {
    const n = lists.images.filter((img) => img.system).length;
    const bar = document.querySelector('#compactseo .cs-filterbar');
    bar?.querySelector('.cs-system-switch')?.remove();
    if (!n || !bar) return;
    const wrap = document.createElement('div');
    wrap.className = 'form-check form-switch cs-system-switch mb-0';
    wrap.title = T('SHOW_SYSTEM_TIP');
    wrap.innerHTML = `<input class="form-check-input" type="checkbox" role="switch" id="cs-show-system" ${state.showSystem ? 'checked' : ''}>
      <label class="form-check-label" for="cs-show-system">${esc(T('SHOW_SYSTEM', n))}</label> ${helpLink('img-system')}`;
    bar.querySelector('.cs-limit')?.insertAdjacentElement('beforebegin', wrap);
  }

  /** Question marks in the filter bar: one for the filter buttons, one for the open tab. */
  function addFilterHelp() {
    const bar = document.querySelector('#compactseo .cs-filterbar');
    if (!bar || !opts.help || bar.querySelector('.cs-help-filter')) return;
    bar.querySelector('.cs-filter-group')?.insertAdjacentHTML('afterend', helpLink('filter', 'cs-help-filter'));
    (bar.querySelector('.cs-limit') || bar).insertAdjacentHTML('beforeend', helpLink('menu', 'cs-help-tab'));
    const tab = bar.querySelector('.cs-help-tab');
    tab.title = T('HELP_TAB');
    tab.setAttribute('aria-label', T('HELP_TAB'));
  }

  function placeFilterBar() {
    const tabs = document.querySelector('#compactseo joomla-tab');
    const bar = document.querySelector('#compactseo .cs-filterbar');
    const tablist = tabs?.querySelector(':scope > [role="tablist"]');
    if (!tablist || !bar) return false;
    tablist.insertAdjacentElement('afterend', bar);
    document.getElementById('compactseo').classList.add('cs-tabs-ready');
    return true;
  }

  function bindFilterBar() {
    const tabs = document.querySelector('#compactseo joomla-tab');
    if (!tabs) return;
    const place = () => { if (!placeFilterBar()) requestAnimationFrame(place); };
    customElements.whenDefined('joomla-tab').then(place);
    new MutationObserver(syncFilterBar).observe(tabs, { subtree: true, attributes: true, attributeFilter: ['active'] });
    syncFilterBar();
  }

  function bind() {
    const root = document.getElementById('compactseo');
    bindFilterBar();

    root.addEventListener('input', (ev) => {
      const line = ev.target.closest('.cs-line');
      if (!line) return;
      line.classList.add('cs-dirty');
      delete line.dataset.serverError; delete line.dataset.serverLevel;
      delete line.dataset.notice;
      line.querySelector('.cs-save').disabled = false;
      evaluateCard(line.closest('.cs-item'));
    });

    root.addEventListener('change', (ev) => {
      if (ev.target.id === 'cs-limit') {
        const active = document.querySelector('#compactseo joomla-tab-element[active]');
        if (!active || !PAGE_TABS.includes(active.id)) return;
        limit[active.id] = Number(ev.target.value);
        localStorage.setItem(`compactseo.limit.${active.id}`, ev.target.value);
        page[active.id] = 1;
        applyFilter(active.id);
        return;
      }
      if (ev.target.id === 'cs-pub-filter') {
        const active = document.querySelector('#compactseo joomla-tab-element[active]');
        if (!active || !PUB_TABS.includes(active.id)) return;
        pub[active.id] = ev.target.value;
        localStorage.setItem(`compactseo.pub.${active.id}`, ev.target.value);
        page[active.id] = 1;
        applyFilter(active.id);
        return;
      }
      if (ev.target.id === 'cs-menu-filter') {
        state.menu = ev.target.value;
        localStorage.setItem('compactseo.menu', state.menu);
        document.querySelector('.cs-menu-bulk .cs-menu-bulk-result')?.remove();
        page.menu = 1;
        applyFilter('menu');
        return;
      }
      if (ev.target.id === 'cs-show-system') {
        state.showSystem = ev.target.checked;
        localStorage.setItem('compactseo.showSystem', state.showSystem ? '1' : '0');
        page.images = 1;
        applyFilter('images');
        return;
      }
      if (ev.target.name === 'cs-filter') {
        const active = document.querySelector('#compactseo joomla-tab-element[active]');
        const tab = active && PAGE_TABS.includes(active.id) ? active.id : null;
        if (tab) { state.filters[tab] = ev.target.value; page[tab] = 1; applyFilter(tab); }
        return;
      }
      if (ev.target.classList.contains('cs-sitemap-toggle')) {
        toggleSitemap(ev.target);
        return;
      }
      const line = ev.target.closest('.cs-line');
      if (line && ev.target.classList.contains('cs-decorative')) {
        const input = line.querySelector('.cs-value');
        if (ev.target.checked) { line.dataset.prevAlt = input.value; input.value = ''; } else if (line.dataset.prevAlt) { input.value = line.dataset.prevAlt; }
      }
      if (line && (ev.target.classList.contains('cs-show') || ev.target.classList.contains('cs-decorative'))) {
        line.classList.add('cs-dirty');
        line.querySelector('.cs-save').disabled = false;
        evaluateCard(line.closest('.cs-item'));
      }
    });

    root.addEventListener('focusin', (ev) => {
      if (!ev.target.matches('.cs-value, .cs-rename-input')) return;
      const card = ev.target.closest('.cs-item');
      if (card) dismissSuccess(card);
    });

    root.addEventListener('click', (ev) => {
      const goto = ev.target.closest('.cs-goto-menu');
      if (goto) { gotoMenuItem(Number(goto.dataset.id)); return; }
      const bulk = ev.target.closest('.cs-menu-bulk');
      if (bulk) {
        const confirmBox = bulk.querySelector('.cs-menu-bulk-confirm');
        const ask = ev.target.closest('.cs-menu-bulk-ask');
        if (ask) {
          const ignore = Number(ask.dataset.ignore);
          const menu = activeMenu();
          const n = lists.menu.filter((it) => it.menu === menu && !/noindex/.test(it.robots || ''))
            .filter((it) => ignored.has(`menu|${it.id}|sitemap`) !== (ignore === 1)).length;
          bulk.querySelector('.cs-menu-bulk-result')?.remove();
          confirmBox.dataset.ignore = String(ignore);
          confirmBox.querySelector('p').textContent = T(ignore ? 'MENU_BULK_ASK_OFF' : 'MENU_BULK_ASK_ON', n, menu);
          confirmBox.classList.remove('d-none');
          return;
        }
        if (ev.target.closest('.cs-menu-bulk-no')) { confirmBox.classList.add('d-none'); return; }
        if (ev.target.closest('.cs-menu-bulk-yes')) { menuBulk(bulk, Number(confirmBox.dataset.ignore)); return; }
      }
      const workBtn = ev.target.closest('.cs-ai, .cs-rename-ai, .cs-propose, .cs-rename-open');
      if (workBtn && workBtn.closest('.cs-item')) dismissSuccess(workBtn.closest('.cs-item'));

      const button = ev.target.closest('.cs-save');
      if (button) saveLine(button.closest('.cs-line'));

      if (ev.target.closest('.cs-rename-open')) {
        const card = ev.target.closest('.cs-item');
        card.querySelector('.cs-rename-open').disabled = true;
        card.querySelector('.cs-rename-form').classList.remove('d-none');
        card.querySelector('.cs-rename-input').focus();
      }
      if (ev.target.closest('.cs-rename-cancel')) {
        const card = ev.target.closest('.cs-item');
        card.querySelector('.cs-rename-form').classList.add('d-none');
        card.querySelector('.cs-rename-open').disabled = false;
        // Forget an earlier "Rename anyway": the next time the warning is shown again.
        const go = card.querySelector('.cs-rename-go');
        if (go.dataset.force) {
          delete go.dataset.force;
          go.textContent = T('RENAME_GO');
          const msg = card.querySelector('.cs-rename-ai-msg');
          msg.className = 'cs-rename-ai-msg';
          msg.textContent = '';
        }
      }
      if (ev.target.closest('.cs-rename-go')) renameImage(ev.target.closest('.cs-item'));

      const oldH1 = ev.target.closest('.cs-old-h1');
      if (oldH1) removeOldH1(oldH1);

      const textOk = ev.target.closest('.cs-text-ok');
      if (textOk) acceptText(textOk);

      const ignoreBtn = ev.target.closest('.cs-ignore');
      if (ignoreBtn) toggleIgnore(ignoreBtn);

      const pageBtn = ev.target.closest('.cs-page');
      if (pageBtn && !pageBtn.disabled) {
        const tab = pageBtn.closest('.cs-pager').dataset.pager;
        page[tab] = Number(pageBtn.dataset.page);
        applyFilter(tab);
        document.querySelector(`[data-list="${tab}"]`).closest('joomla-tab-element')
          ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        return;
      }

      const smClose = ev.target.closest('.cs-sm-close');
      if (smClose) { smClose.closest('.alert').remove(); return; }

      const noticeBtn = ev.target.closest('.cs-notice-close');
      if (noticeBtn) { closeNotice(noticeBtn); return; }

      const thumbBtn = ev.target.closest('.cs-thumb-btn');
      if (thumbBtn) { previewImage(lists.images[Number(thumbBtn.closest('.cs-item').dataset.id)]); return; }

      const aiRenameBtn = ev.target.closest('.cs-rename-ai');
      if (aiRenameBtn) { aiRename(aiRenameBtn); return; }

      const showBtn = ev.target.closest('.cs-show-open');
      if (showBtn && !showBtn.disabled) { showArticle(showBtn.closest('.cs-item')); return; }

      const cleanBtn = ev.target.closest('.cs-clean-open, .cs-clean-yes, .cs-clean-no, .cs-clean-undo');
      if (cleanBtn && !cleanBtn.disabled) {
        const card = cleanBtn.closest('.cs-item');
        if (cleanBtn.classList.contains('cs-clean-no')) { const panel = card.querySelector('.cs-clean-panel'); panel.hidden = true; panel.innerHTML = ''; return; }
        cleanArticle(card, cleanBtn.classList.contains('cs-clean-open') ? 'preview' : cleanBtn.classList.contains('cs-clean-yes') ? 'apply' : 'undo');
        return;
      }

      const resetBtn = ev.target.closest('.cs-ai-reset, .cs-rename-ai-reset');
      if (resetBtn) { if (!resetBtn.disabled) resetAi(resetBtn); return; }

      const aiBtn = ev.target.closest('.cs-ai');
      if (aiBtn) { aiSuggest(aiBtn); return; }

      const proposeBtn = ev.target.closest('.cs-propose');
      if (proposeBtn) {
        const line = proposeBtn.closest('.cs-line');
        const card = line.closest('.cs-item');
        const item = findItem(card.dataset.tab, Number(card.dataset.id));
        const input = line.querySelector('.cs-value');
        const text = proposalText(proposeBtn.dataset.propose || 'desc', card, line, item);
        if (!text) { line.dataset.notice = T('PROPOSE_NONE'); evaluateCard(card); return; }
        if (text === input.value.trim()) { line.dataset.notice = T('PROPOSE_SAME'); evaluateCard(card); return; }
        rememberBeforeAi(line, input, line.classList.contains('cs-dirty'));
        line.querySelector('.cs-ai-reset')?.removeAttribute('disabled');
        input.value = text;
        input.focus();
        input.dispatchEvent(new Event('input', { bubbles: true }));
      }
    });

    root.addEventListener('keydown', (ev) => {
      if (ev.key === 'Enter' && ev.target.matches('input.cs-rename-input')) {
        ev.preventDefault();
        renameImage(ev.target.closest('.cs-item'));
        return;
      }
      if (ev.key === 'Enter' && ev.target.matches('input.cs-value')) {
        ev.preventDefault();
        const line = ev.target.closest('.cs-line');
        if (line.classList.contains('cs-dirty')) saveLine(line);
      }
    });

    let timer;
    document.getElementById('cs-search').addEventListener('input', (ev) => {
      clearTimeout(timer);
      timer = setTimeout(() => {
        state.search = ev.target.value.trim().toLowerCase();
        PAGE_TABS.forEach((tab) => { page[tab] = 1; applyFilter(tab); });
      }, 200);
    });

    window.addEventListener('beforeunload', (ev) => {
      if (document.querySelector('.cs-dirty')) {
        ev.preventDefault();
        ev.returnValue = '';
      }
    });
  }

  /* ---------- fresh lists after editing elsewhere ---------- */

  /**
   * "Edit" opens Joomla's own edit screen in a new browser tab. When the user comes back here,
   * fetch the lists again, so trashed, deleted or changed items do not linger. Fields being
   * typed in (not saved yet) keep their text.
   */
  const cardIdentity = (tab, card) => (tab === 'images' ? (lists.images[Number(card.dataset.id)] || {}).path : card.dataset.id);
  let refreshing = false;
  let lastRefresh = Date.now();

  async function reloadLists() {
    if (refreshing || Date.now() - lastRefresh < 1500) return;
    refreshing = true;
    lastRefresh = Date.now();
    try {
      const json = await post('lists', {});
      ['menu', 'articles', 'images'].forEach((tab) => {
        const fresh = json.data[tab];
        if (!Array.isArray(fresh)) return;
        const typed = [];
        document.querySelectorAll(`[data-list="${tab}"] .cs-line.cs-dirty`).forEach((line) => {
          const card = line.closest('.cs-item');
          const input = line.querySelector('.cs-value');
          if (input) typed.push({ who: cardIdentity(tab, card), field: line.dataset.field, key: line.dataset.key, value: input.value });
        });
        if (JSON.stringify(fresh) === JSON.stringify(lists[tab])) return;
        const oldIds = lists[tab].map((it) => (tab === 'images' ? it.path : String(it.id)));
        const before = new Set(lists[tab].map((it) => JSON.stringify(it)));
        lists[tab] = fresh;
        const newIds = new Set(fresh.map((it) => (tab === 'images' ? it.path : String(it.id))));
        // Messages of items that are gone are dropped; images are keyed by position, so start clean there.
        if (tab === 'images') [...notices.keys()].filter((k) => k.startsWith('images|')).forEach((k) => notices.delete(k));
        else oldIds.filter((id) => !newIds.has(id)).forEach((id) => notices.delete(`${tab}|${id}`));
        renderTab(tab);
        if (tab === 'images') { addSystemSwitch(); syncFilterBar(); }
        if (tab === 'menu') { addMenuFilter(); syncFilterBar(); }
        typed.forEach((t) => {
          document.querySelectorAll(`[data-list="${tab}"] .cs-item`).forEach((card) => {
            if (cardIdentity(tab, card) !== t.who) return;
            card.querySelectorAll(`.cs-line[data-field="${t.field}"]`).forEach((line) => {
              if (line.dataset.key !== t.key) return;
              const input = line.querySelector('.cs-value');
              input.value = t.value;
              line.classList.add('cs-dirty');
              line.querySelector('.cs-save').disabled = false;
            });
            evaluateCard(card);
          });
        });
        refreshTab(tab);
        // Read the pages of new or changed items again.
        if (tab !== 'images') {
          const changed = fresh.filter((it) => !before.has(JSON.stringify(it))).map((it) => pageKey(tab, it));
          if (changed.length <= PAGE_AUTO_MAX) queuePages(changed, true);
        }
      });
      // The template was changed in the meantime (an override, say): read the pages again.
      if (json.data.template && json.data.template !== opts.templateSign) {
        opts.templateSign = json.data.template;
        autoCheckPages();
      }
    } catch (e) {
      // Keep the page as it is; the next visit tries again.
    } finally {
      refreshing = false;
    }
  }

  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') reloadLists(); });
  window.addEventListener('pageshow', (ev) => { if (ev.persisted) { lastRefresh = 0; reloadLists(); } });

  /**
   * Loaded invisibly by the dashboard notification: run the checks, store the counts and tell the
   * dashboard (same site only), without the rest of the screen.
   */
  async function statsOnly() {
    ['menu', 'articles', 'images'].forEach(renderTab);
    const counts = { menu: openCounts.menu || 0, articles: openCounts.articles || 0, images: openCounts.images || 0 };
    let ok = true;
    try { await post('stats', counts); } catch (e) { ok = false; }
    if (window.parent && window.parent !== window) {
      window.parent.postMessage({ type: 'compactseo-stats', ok, ...counts }, window.location.origin);
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    if (opts.statsOnly) { statsOnly(); return; }
    if (IMPORT && Object.keys(IMPORT.sources).length) useSource(Object.keys(IMPORT.sources)[0]); else opts.rsseo = null;
    addPubFilter();
    addMenuFilter();
    ['menu', 'articles', 'images'].forEach(renderTab);
    addSystemSwitch();
    addFilterHelp();
    renderSitemap();
    renderEnginesNotice();
    renderRsseo();
    bind();
    bindRsseo();
    // Let the screen settle first.
    setTimeout(autoCheckPages, 1000);
  });
})();
