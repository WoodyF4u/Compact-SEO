<?php

/**
 * @package     Compact SEO
 * @copyright   (C) 2026 Wouter (Woody F4u)
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use CompactSeo\Plugin\EditorsXtd\CompactSeo\Extension\CompactSeo;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            \Joomla\CMS\Extension\PluginInterface::class,
            function (Container $container) {
                $plugin = new CompactSeo((array) PluginHelper::getPlugin('editors-xtd', 'compactseo'));
                $plugin->setApplication(Factory::getApplication());
                $plugin->setDispatcher($container->get(DispatcherInterface::class));

                return $plugin;
            }
        );
    }
};
