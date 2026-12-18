<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

namespace CompactSeo\Plugin\Task\CompactSeo\Extension;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

/**
 * Scheduler task "Compact SEO: update sitemap".
 */
final class CompactSeo extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'compactseo.sitemap' => [
            'langConstPrefix' => 'PLG_TASK_COMPACTSEO_SITEMAP',
            'method'          => 'updateSitemap',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    private function updateSitemap(ExecuteTaskEvent $event): int
    {
        $model = $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
            ->createModel('Sitemap', 'Administrator', ['ignore_request' => true]);

        $files = $model->generate();
        $count = 0;

        foreach (\array_slice($files, 1) as $file) {
            $count += (int) $file['count'];
        }

        $this->logTask(\sprintf('Sitemap updated: %d URLs in %d files.', $count, \count($files)));

        // Also tidy the image redirects in .htaccess (files deleted outside Joomla, e.g. by FTP).
        try {
            $gone = $this->getApplication()->bootComponent('com_compactseo')->getMVCFactory()
                ->createModel('Rename', 'Administrator', ['ignore_request' => true])->cleanRedirects();

            if ($gone) {
                $this->logTask(\sprintf('Image redirects: %d rule(s) for removed files taken out of .htaccess.', $gone));
            }
        } catch (\Throwable $e) {
            $this->logTask('Image redirects: ' . $e->getMessage(), 'warning');
        }

        return Status::OK;
    }
}
