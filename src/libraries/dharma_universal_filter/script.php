<?php
/*
 * @package     Dharma Universal Filter Library
 * @subpackage  lib_dharma_universal_filter
 * @version     0.2.0
 * @author      Dharma Design
 * @copyright   Copyright (c) 2026 Dharma Design. All rights reserved.
 * @license     GNU/GPL license: https://www.gnu.org/copyleft/gpl.html
 * @link
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Application\AdministratorApplication;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

return new class implements ServiceProviderInterface {
	public function register(Container $container): void
	{
		$container->set(InstallerScriptInterface::class, new class($container->get(AdministratorApplication::class)) implements InstallerScriptInterface {
			public function __construct(protected AdministratorApplication $app)
			{
			}

			public function install(InstallerAdapter $adapter): bool
			{
				return true;
			}

			public function update(InstallerAdapter $adapter): bool
			{
				return true;
			}

			public function uninstall(InstallerAdapter $adapter): bool
			{
				// Keep indexed data on uninstall by default; drop only when explicitly desired.
				return true;
			}

			public function preflight(string $type, InstallerAdapter $adapter): bool
			{
				return true;
			}

			public function postflight(string $type, InstallerAdapter $adapter): bool
			{
				if (in_array($type, ['install', 'update'], true))
				{
					$this->prepareIndexSchema($type === 'update');
				}

				return true;
			}

			private function prepareIndexSchema(bool $isUpdate): void
			{
				require_once JPATH_LIBRARIES . '/dharma_universal_filter/src/Indexer.php';

				$indexer  = new \Dharma\UniversalFilter\Indexer();
				$migrated = $indexer->ensureTables();
				if ($isUpdate && $migrated)
				{
					try
					{
						$indexer->refresh();
					}
					catch (\Throwable)
					{
						// Index rebuild can also be run via CLI/task if interrupted on large catalogs.
					}
				}
			}
		});
	}
};
