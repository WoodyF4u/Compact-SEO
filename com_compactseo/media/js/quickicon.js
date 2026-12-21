/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 *
 * Dashboard notification "SEO up to date": runs the Compact SEO checks in a hidden frame each time
 * the dashboard loads, then shows the result (green or red), like Joomla's own notifications.
 */
(() => {
  const opts = Joomla.getOptions('compactseo-quickicon');
  if (!opts) return;

  const update = (type, text) => {
    const link = document.getElementById('plg_quickicon_compactseo');
    if (!link) return;
    link.classList.remove('success', 'danger', 'warning');
    if (type) link.classList.add(type);
    link.querySelectorAll('span.j-links-link').forEach((span) => { span.innerHTML = Joomla.sanitizeHtml(text); });
  };

  const start = () => {
    const frame = document.createElement('iframe');
    frame.src = opts.url;
    frame.title = 'Compact SEO';
    frame.setAttribute('aria-hidden', 'true');
    frame.tabIndex = -1;
    frame.style.cssText = 'position:absolute;width:1200px;height:800px;left:-10000px;top:0;border:0;visibility:hidden;';

    const done = () => { window.removeEventListener('message', onMessage); clearTimeout(timer); frame.remove(); };
    const onMessage = (ev) => {
      if (ev.origin !== window.location.origin || ev.source !== frame.contentWindow || !ev.data || ev.data.type !== 'compactseo-stats') return;
      const open = (Number(ev.data.menu) || 0) + (Number(ev.data.articles) || 0) + (Number(ev.data.images) || 0);
      if (open === 0) update('success', Joomla.Text._('PLG_QUICKICON_COMPACTSEO_UPTODATE'));
      else update('danger', Joomla.Text._('PLG_QUICKICON_COMPACTSEO_OPEN').replace('%s', `<span class="badge text-dark bg-light">${open}</span>`));
      done();
    };
    // No answer in time: show the last known result.
    const timer = setTimeout(() => { if (opts.last) update(opts.last.class, opts.last.text); done(); }, opts.timeout || 60000);

    window.addEventListener('message', onMessage);
    document.body.append(frame);
  };

  // Let the dashboard and the other notifications settle first, as Joomla's own checks do.
  setTimeout(start, 500);
})();
