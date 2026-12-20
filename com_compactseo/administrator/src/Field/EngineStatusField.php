<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;

\defined('_JEXEC') or die;

/**
 * Shows in the options what Compact SEO already found on the site: verification of Google
 * Search Console and Bing Webmaster Tools (files in the root, meta tags from the template or
 * another extension, the codes filled in here) or an IndexNow key file.
 */
class EngineStatusField extends FormField
{
    protected $type = 'EngineStatus';

    /**
     * Button "Make a new key", with a confirmation in the page (no browser dialog).
     */
    private function newKeyButton(string $file): string
    {
        $app = Factory::getApplication();

        if (!$app->getIdentity()->authorise('core.admin', 'com_compactseo')) {
            return '';
        }

        $esc  = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $url  = \Joomla\CMS\Router\Route::_('index.php?option=com_compactseo&task=seo.indexnowkey&format=json', false);
        $tok  = \Joomla\CMS\Session\Session::getFormToken();
        $id   = 'cs-newkey-' . $this->id;

        $app->getDocument()->getWebAssetManager()->addInlineScript(<<<JS
document.addEventListener('DOMContentLoaded', () => {
  const box = document.getElementById('{$id}');
  if (!box) return;
  const ask = box.querySelector('.cs-ask');
  const confirm = box.querySelector('.cs-confirm');
  const out = box.querySelector('.cs-out');
  ask.addEventListener('click', () => confirm.classList.remove('d-none'));
  box.querySelector('.cs-no').addEventListener('click', () => confirm.classList.add('d-none'));
  box.querySelector('.cs-yes').addEventListener('click', async (ev) => {
    ev.currentTarget.disabled = true;
    const body = new FormData();
    body.append('{$tok}', '1');
    let text, ok = false, j = null;
    try {
      const r = await fetch('{$url}', { method: 'POST', body, credentials: 'same-origin' });
      const t = await r.text();
      j = JSON.parse(t.slice(t.indexOf('{')));
      ok = j.success; text = ok ? j.data.text : j.message;
    } catch (e) { text = e.message; }
    confirm.classList.add('d-none');
    ask.disabled = ok;
    out.className = 'cs-out alert mt-2 mb-0 ' + (ok ? 'alert-success' : 'alert-danger');
    out.textContent = text;
    // Keep the form in step: saving the options afterwards must not bring the old key back.
    if (ok) {
      const set = (name, value) => { const el = document.getElementById('jform_' + name); if (el) el.value = value; };
      set('indexnow_key', j.data.result.key);
      set('indexnow_adopted', '0');
      set('indexnow_noadopt', '1');
      set('indexnow_last', '');
    }
  });
});
JS);

        return '<div id="' . $id . '" class="mt-2">'
            . '<button type="button" class="btn btn-sm btn-outline-secondary cs-ask">' . Text::_('COM_COMPACTSEO_JS_IN_NEWKEY') . '</button>'
            . '<div class="cs-confirm alert alert-warning mt-2 mb-0 d-none"><p class="mb-2">'
            . str_replace('%1', $esc($file), $esc(Text::_('COM_COMPACTSEO_JS_IN_NEWKEY_CONFIRM'))) . '</p>'
            . '<button type="button" class="btn btn-sm btn-warning cs-yes">' . Text::_('COM_COMPACTSEO_JS_IN_NEWKEY_YES') . '</button> '
            . '<button type="button" class="btn btn-sm btn-outline-secondary cs-no">' . Text::_('COM_COMPACTSEO_JS_ROR_NO') . '</button></div>'
            . '<div class="cs-out" role="status"></div></div>';
    }

    protected function getInput()
    {
        $factory = Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory();
        $part    = (string) ($this->element['part'] ?? 'engines');
        $ok      = '<span class="icon-check-circle text-success" aria-hidden="true"></span> ';
        $warn    = '<span class="icon-exclamation-triangle text-warning" aria-hidden="true"></span> ';
        $esc     = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $lines   = [];

        try {
            if ($part === 'indexnow') {
                $status = $factory->createModel('IndexNow', 'Administrator', ['ignore_request' => true])->getStatus();

                if (!$status['enabled']) {
                    $lines[] = $warn . Text::_('COM_COMPACTSEO_STATUS_IN_OFF');
                } elseif ($status['keyFile']) {
                    $lines[] = $ok . Text::sprintf($status['adopted'] ? 'COM_COMPACTSEO_STATUS_IN_ADOPTED' : 'COM_COMPACTSEO_STATUS_IN_OK', '<code>' . $esc(basename($status['keyUrl'])) . '</code>');
                    $lines[] = $this->newKeyButton(basename($status['keyUrl']));

                    foreach ($status['others'] ?? [] as $other) {
                        $lines[] = $warn . Text::sprintf('COM_COMPACTSEO_STATUS_IN_OTHER', $esc($other));
                    }
                } else {
                    $lines[] = $warn . Text::_('COM_COMPACTSEO_STATUS_IN_MISSING');
                }
            } else {
                $status = $factory->createModel('SearchEngine', 'Administrator', ['ignore_request' => true])->getStatus(true);
                $names  = ['google' => 'Google Search Console', 'bing' => 'Bing Webmaster Tools'];

                foreach ($status['engines'] as $engine => $e) {
                    $found = array_map(fn ($f) => str_replace('%1', '<code>' . $esc($f['detail']) . '</code>', $esc(Text::_('COM_COMPACTSEO_JS_SE_FOUND_' . strtoupper($f['type'])))), $e['found']);

                    if ($e['done']) {
                        $found[] = str_replace('%1', Factory::getDate($e['done'])->format(Text::_('DATE_FORMAT_LC4')), $esc(Text::_('COM_COMPACTSEO_JS_SE_DONE')));
                    }

                    $lines[] = '<strong>' . $names[$engine] . '</strong><br>'
                        . ($found ? $ok . implode('<br>' . $ok, $found) : $warn . Text::_('COM_COMPACTSEO_JS_SE_NOT'));
                }
            }
        } catch (\Throwable $e) {
            $lines[] = $warn . $esc($e->getMessage());
        }

        return '<div class="cs-engine-status">' . implode('<div class="mb-2"></div>', $lines) . '</div>';
    }
}
