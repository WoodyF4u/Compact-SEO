<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \CompactSeo\Component\CompactSeo\Administrator\View\Overview\HtmlView $this */
?>
<?php
// Notices above the tool, so the tab bar and the version label stay on one line.
if ($this->otherSeo) :
    $names  = array_column($this->otherSeo, 'name');
    $import = array_column(array_filter($this->otherSeo, fn ($e) => $e['import']), 'name');
    $manual = array_column(array_filter($this->otherSeo, fn ($e) => !$e['import']), 'name');
    $list   = fn (array $n) => implode(' ' . Text::_('COM_COMPACTSEO_AND') . ' ', array_filter([implode(', ', \array_slice($n, 0, -1)), end($n)]));
    ?>
    <div class="alert alert-warning compactseo-other-seo" role="status">
        <h2 class="alert-heading h5"><?php echo Text::sprintf(\count($names) > 1 ? 'COM_COMPACTSEO_OTHER_SEO_TITLE_MORE' : 'COM_COMPACTSEO_OTHER_SEO_TITLE', $this->escape($list($names))); ?></h2>
        <p class="mb-1"><?php echo Text::_('COM_COMPACTSEO_OTHER_SEO_WHY'); ?></p>
        <?php if ($import) : ?>
            <p class="mb-1"><?php echo Text::sprintf('COM_COMPACTSEO_OTHER_SEO_IMPORT', $this->escape($list($import))); ?></p>
        <?php endif; ?>
        <?php if ($manual) : ?>
            <p class="mb-1"><?php echo Text::sprintf('COM_COMPACTSEO_OTHER_SEO_MANUAL', $this->escape($list($manual))); ?></p>
        <?php endif; ?>
        <p class="mb-0 small"><?php echo Text::_('COM_COMPACTSEO_OTHER_SEO_GONE'); ?></p>
    </div>
<?php endif; ?>
<?php if ($this->deviations && $this->canOptions) : ?>
        <div class="alert alert-info">
            <?php echo Text::plural('COM_COMPACTSEO_DEVIATIONS', \count($this->deviations)); ?>
            <a href="<?php echo Route::_('index.php?option=com_config&view=component&component=com_compactseo'); ?>"><?php echo Text::_('JOPTIONS'); ?></a>
        </div>
<?php endif; ?>
<div id="compactseo" class="compactseo">
    <div class="cs-version" title="Compact SEO">
        <span class="badge bg-secondary">Compact SEO v<?php echo $this->escape($this->version); ?></span>
    </div>

    <?php /* Placed under the tab bar by the script; filter and search only show on the list tabs. */ ?>
    <div class="cs-filterbar d-flex flex-wrap align-items-center gap-3">
        <div class="btn-group cs-filter-group" role="group" aria-label="<?php echo Text::_('COM_COMPACTSEO_FILTER'); ?>">
            <input type="radio" class="btn-check" name="cs-filter" id="cs-filter-all" value="all" checked>
            <label class="btn btn-outline-secondary" for="cs-filter-all"><?php echo Text::_('COM_COMPACTSEO_FILTER_ALL'); ?></label>
            <input type="radio" class="btn-check" name="cs-filter" id="cs-filter-open" value="open">
            <label class="btn btn-outline-secondary" for="cs-filter-open"><?php echo Text::_('COM_COMPACTSEO_FILTER_OPEN'); ?></label>
            <input type="radio" class="btn-check" name="cs-filter" id="cs-filter-ignored" value="ignored">
            <label class="btn btn-outline-secondary" for="cs-filter-ignored"><?php echo Text::_('COM_COMPACTSEO_FILTER_IGNORED'); ?></label>
        </div>
        <div class="cs-search">
            <label for="cs-search" class="visually-hidden"><?php echo Text::_('JSEARCH_FILTER'); ?></label>
            <input type="search" id="cs-search" class="form-control" placeholder="<?php echo Text::_('JSEARCH_FILTER'); ?>">
        </div>
        <div class="cs-limit ms-auto">
            <label for="cs-limit" class="visually-hidden"><?php echo Text::_('COM_COMPACTSEO_LIMIT'); ?></label>
            <select id="cs-limit" class="form-select" title="<?php echo Text::_('COM_COMPACTSEO_LIMIT'); ?>">
                <?php foreach ([5, 10, 15, 20, 25, 30, 50, 100, 200, 500] as $n) : ?>
                    <option value="<?php echo $n; ?>"><?php echo $n; ?></option>
                <?php endforeach; ?>
                <option value="0"><?php echo Text::_('JALL'); ?></option>
            </select>
        </div>
    </div>



    <?php echo HTMLHelper::_('uitab.startTabSet', 'compactseoTabs', ['active' => 'menu', 'recall' => true, 'breakpoint' => 768]); ?>

    <?php echo HTMLHelper::_('uitab.addTab', 'compactseoTabs', 'menu', Text::_('COM_COMPACTSEO_TAB_MENU') . ' <span class="badge bg-danger cs-count" data-count="menu"></span>'); ?>
        <div class="cs-list" data-list="menu"></div>
    <?php echo HTMLHelper::_('uitab.endTab'); ?>

    <?php echo HTMLHelper::_('uitab.addTab', 'compactseoTabs', 'articles', Text::_('COM_COMPACTSEO_TAB_ARTICLES') . ' <span class="badge bg-danger cs-count" data-count="articles"></span>'); ?>
        <div class="cs-list" data-list="articles"></div>
    <?php echo HTMLHelper::_('uitab.endTab'); ?>

    <?php echo HTMLHelper::_('uitab.addTab', 'compactseoTabs', 'images', Text::_('COM_COMPACTSEO_TAB_IMAGES') . ' <span class="badge bg-danger cs-count" data-count="images"></span>'); ?>
        <div class="cs-list" data-list="images"></div>
    <?php echo HTMLHelper::_('uitab.endTab'); ?>

    <?php echo HTMLHelper::_('uitab.addTab', 'compactseoTabs', 'sitemap', Text::_('COM_COMPACTSEO_TAB_SITEMAP')); ?>
        <div class="cs-sitemap" data-list="sitemap"></div>
    <?php echo HTMLHelper::_('uitab.endTab'); ?>

    <?php if ($this->hasRsseo) : ?>
        <?php echo HTMLHelper::_('uitab.addTab', 'compactseoTabs', 'rsseo', Text::_('COM_COMPACTSEO_TAB_RSSEO') . ' <span class="badge cs-badge cs-badge-dark cs-count" data-count="rsseo"></span>'); ?>
            <div class="cs-rsseo" data-list="rsseo"></div>
        <?php echo HTMLHelper::_('uitab.endTab'); ?>
    <?php endif; ?>

    <?php echo HTMLHelper::_('uitab.endTabSet'); ?>

    <div class="cs-toast" role="status" aria-live="polite"></div>
</div>
