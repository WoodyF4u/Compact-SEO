<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\TextField;
use Joomla\CMS\Language\Text;

\defined('_JEXEC') or die;

/**
 * Verification code for Google or Bing. When the site is already verified another way
 * (a file in the root, a meta tag from the template or another extension), the field says so:
 * then nothing needs to be filled in.
 */
class VerifyCodeField extends TextField
{
    protected $type = 'VerifyCode';

    protected function getInput()
    {
        $engine = (string) ($this->element['engine'] ?? '');
        $note   = '';

        try {
            /** @var \CompactSeo\Component\CompactSeo\Administrator\Model\SearchEngineModel $model */
            $model  = Factory::getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('SearchEngine', 'Administrator', ['ignore_request' => true]);
            $status = $model->getStatus()['engines'][$engine] ?? null;
            $esc    = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
            $lines  = [];

            foreach ($status['found'] ?? [] as $found) {
                if ($found['type'] === 'file') {
                    $code    = $engine === 'bing' ? $model->bingFileCode() : '';
                    $lines[] = Text::sprintf('COM_COMPACTSEO_VERIFY_FILE_' . strtoupper($engine), '<code>' . $esc($found['detail']) . '</code>', $esc($code));
                } elseif ($found['type'] === 'page') {
                    $lines[] = Text::_('COM_COMPACTSEO_VERIFY_PAGE');
                } elseif ($found['type'] === 'dns') {
                    $lines[] = Text::sprintf('COM_COMPACTSEO_VERIFY_DNS', $esc($found['detail']));
                }
            }

            if ($lines) {
                $this->hint = Text::_('COM_COMPACTSEO_VERIFY_HINT');
                $note       = '<div class="form-text text-success"><span class="icon-check-circle" aria-hidden="true"></span> '
                    . implode('<br>', $lines) . '</div>';
            }
        } catch (\Throwable $e) {
            // Without a status the field still works.
        }

        return parent::getInput() . $note;
    }
}
