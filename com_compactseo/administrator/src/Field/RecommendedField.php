<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Component\CompactSeo\Administrator\Field;

use CompactSeo\Component\CompactSeo\Administrator\Helper\SeoHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\NumberField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

\defined('_JEXEC') or die;

/**
 * Number field that shows the recommended value next to the current value,
 * with a button to use it. Recommended values ship with each version of the extension.
 */
class RecommendedField extends NumberField
{
    protected $type = 'Recommended';

    protected function getInput()
    {
        $input       = parent::getInput();
        $recommended = SeoHelper::RECOMMENDED[$this->fieldname] ?? null;

        if ($recommended === null) {
            return $input;
        }

        $this->loadAssets();

        $date = HTMLHelper::_('date', SeoHelper::RECOMMENDED_CHECKED, Text::_('DATE_FORMAT_LC4'));

        if ((string) $this->value === (string) $recommended || $this->value === null || $this->value === '') {
            $hint = '<div class="form-text text-success"><span class="icon-check" aria-hidden="true"></span> '
                . Text::sprintf('COM_COMPACTSEO_RECOMMENDED_OK', $date) . '</div>';
        } else {
            $hint = '<div class="form-text cs-recommended">'
                . '<span class="icon-info-circle" aria-hidden="true"></span> '
                . Text::sprintf('COM_COMPACTSEO_RECOMMENDED_OTHER', (int) $recommended, $date)
                . ' <button type="button" class="btn btn-sm btn-outline-secondary cs-use-recommended" data-target="'
                . htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8') . '" data-value="' . (int) $recommended . '">'
                . Text::_('COM_COMPACTSEO_RECOMMENDED_USE') . '</button></div>';
        }

        return $input . $hint;
    }

    private function loadAssets(): void
    {
        static $done = false;

        if ($done) {
            return;
        }

        $done = true;
        $wa   = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('com_compactseo');
        $wa->useScript('com_compactseo.recommended');
    }
}
