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
