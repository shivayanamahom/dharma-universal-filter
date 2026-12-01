<?php
/*
 * @package     Dharma Universal Filter System Plugin
 * @subpackage  plg_system_dharma_universal_filter
 * @version     0.2.0
 * @author      Dharma Design
 * @copyright   Copyright (c) 2026 Dharma Design. All rights reserved.
 * @license     GNU/GPL license: https://www.gnu.org/copyleft/gpl.html
 * @link
 */

namespace Joomla\Plugin\System\DharmaUniversalFilter\Extension;

\defined('_JEXEC') or die;

use Dharma\UniversalFilter\Indexer;
use Joomla\CMS\Log\Log;
use Joomla\Component\RadicalMart\Administrator\Helper\PermissionsHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;
use Joomla\Input\Input;

final class DharmaUniversalFilter extends CMSPlugin implements SubscriberInterface
{
	use DatabaseAwareTrait;

	protected $autoloadLanguage = true;

	private ?Indexer $indexer = null;
	private array $dirtyIds = [];
	private array $previousMetaIds = [];
	private bool $rebuildPending = false;
	private bool $shutdownRegistered = false;

	public static function getSubscribedEvents(): array
	{
		return [
			'onContentBeforeSave'    => 'rememberProductMeta',
			'onContentAfterSave'     => 'afterSave',
			'onContentBeforeDelete'  => 'rememberProductMeta',
			'onContentAfterDelete'   => 'afterDelete',
			'onContentChangeState'   => 'afterStateChange',
			'onAfterRespond'         => 'flushIndex',
		];
	}

	public function rememberProductMeta(object $event): void
	{
		$context = $this->extractEventContext($event);
		$id = $this->extractEventItemId($event);
		if ($context === 'com_radicalmart.product' && $id > 0)
		{
			$this->previousMetaIds[$id] = $this->getAffectedCards([$id]);
		}
	}

	public function afterSave(object $event): void
	{
		$context = $this->extractEventContext($event);
		$id = $this->extractEventItemId($event);
		if ($context !== '')
		{
			$this->queueChange($context, $id > 0 ? [$id] : []);
		}
	}

	public function afterDelete(object $event): void
	{
		$context = $this->extractEventContext($event);
		$id = $this->extractEventItemId($event);
		if ($context !== '')
		{
			$this->queueChange($context, $id > 0 ? [$id] : []);
		}
	}

	public function afterStateChange(object $event): void
	{
		$context = $this->extractEventContext($event);
		$pks = $this->extractEventPks($event);
		if ($context !== '')
		{
			$this->queueChange($context, $pks);
		}
	}

	// RadicalMart calls these methods directly through PluginsHelper.
	public function onRadicalMartAfterSaveProduct(mixed $context = null, mixed $id = 0): void
	{
		$id = (int) $id;
		if ($id > 0)
		{
			$this->queueChange('com_radicalmart.product', [$id]);
		}
	}

	public function onRadicalMartBeforeUpdateProductPrices(mixed $context = null, mixed $product = null): void
	{
		$id = is_object($product) ? (int) ($product->id ?? 0) : (is_array($product) ? (int) ($product['id'] ?? 0) : 0);
		if ($id > 0)
		{
			$this->queueChange('com_radicalmart.product', [$id]);
		}
	}

	public function onRadicalMartBeforeUpdateProductStock(mixed $context = null, mixed $product = null): void
	{
		$id = is_object($product) ? (int) ($product->id ?? 0) : (is_array($product) ? (int) ($product['id'] ?? 0) : 0);
		if ($id > 0)
		{
			$this->queueChange('com_radicalmart.product', [$id]);
		}
	}

	public function onRadicalMartAfterUpdateProductStockAtomic(mixed $context = null, mixed $result = []): void
	{
		// This event does not carry the product ID.
		$this->queueChange('com_radicalmart.category', []);
	}

	public function onRadicalMartBeforeUpdateCategoryPrices(mixed $context = null, mixed $category = null): void
	{
		$this->queueChange('com_radicalmart.category', []);
	}

	private function extractEventContext(object $event): string
	{
		if (method_exists($event, 'getContext'))
		{
			return (string) $event->getContext();
		}

		if (method_exists($event, 'getArgument'))
		{
			return (string) $event->getArgument('context', '');
		}

		return '';
	}

	private function extractEventItemId(object $event): int
	{
		$item = method_exists($event, 'getItem')
			? $event->getItem()
			: (method_exists($event, 'getArgument') ? $event->getArgument('subject') : null);

		if (is_object($item))
		{
			return (int) ($item->id ?? 0);
		}

		if (is_array($item))
		{
			return (int) ($item['id'] ?? 0);
		}

		return 0;
	}

	private function extractEventPks(object $event): array
	{
		$pks = method_exists($event, 'getPks')
			? $event->getPks()
			: (method_exists($event, 'getArgument') ? $event->getArgument('pks', []) : []);

		return is_array($pks) ? $pks : [];
	}

	private function queueChange(string $context, array $ids): void
	{
		try
		{
			switch ($context)
			{
				case 'com_radicalmart.product':
					$this->dirtyIds = array_merge($this->dirtyIds, $this->getAffectedCards($ids));
					foreach ($ids as $id)
					{
						$this->dirtyIds = array_merge($this->dirtyIds, $this->previousMetaIds[$id] ?? []);
					}
					break;
				case 'com_radicalmart.meta':
					$this->dirtyIds = array_merge($this->dirtyIds, array_map(static fn($id) => -abs((int) $id), $ids));
					break;
				case 'com_radicalmart.category':
				case 'com_radicalmart.field':
					$this->rebuildPending = true;
					break;
				default:
					return;
			}
		}
		catch (\Throwable $exception)
		{
			$this->rebuildPending = true;
			$this->logIndexError($exception);
		}

		if (!$this->shutdownRegistered)
		{
			$this->shutdownRegistered = true;
			// CLI and redirects can bypass onAfterRespond.
			register_shutdown_function($this->flushIndex(...));
		}
	}

	public function flushIndex(): void
	{
		$ids = $this->dirtyIds;
		$rebuild = $this->rebuildPending;
		$this->dirtyIds = [];
		$this->previousMetaIds = [];
		$this->rebuildPending = false;
		if (!$rebuild && !$ids)
		{
			return;
		}

		try
		{
			$this->getIndexer()->refresh($rebuild ? null : $ids);
		}
		catch (\Throwable $exception)
		{
			$this->logIndexError($exception);
		}
	}

	private function getAffectedCards(array $ids): array
	{
		$products = array_values(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0));
		if (!$products)
		{
			return $ids;
		}

		$db = $this->getDatabase();
		$query = $db->getQuery(true)
			->select('DISTINCT ' . $db->quoteName('meta_variability'))
			->from($db->quoteName('#__radicalmart_products'))
			->where($db->quoteName('meta_variability') . ' > 0')
			->whereIn($db->quoteName('id'), $products, ParameterType::INTEGER);

		return array_merge($ids, array_map(static fn($id) => -(int) $id, $db->setQuery($query)->loadColumn()));
	}

	private function logIndexError(\Throwable $exception): void
	{
		Log::add($exception->getMessage(), Log::ERROR, 'dharma_universal_filter');
	}

	public function onRadicalMartGetAdministratorCommands(?string $context = null, ?array &$commands = []): void
	{
		if (!in_array($context, ['com_radicalmart.product', 'com_radicalmart.products', 'com_radicalmart.commands'], true)
			|| !PermissionsHelper::canDo('core.edit', 'com_radicalmart'))
		{
			return;
		}

		$commands[] = [
			'command' => 'dharma:universal-filter:reindex',
			'text'    => 'PLG_SYSTEM_DHARMA_UNIVERSAL_FILTER_COMMAND_REINDEX',
			'all'     => $context === 'com_radicalmart.products',
			'method'  => [$this, 'commandReindex'],
		];
	}

	public function commandReindex(string $task, Input $input, array $data = []): array|bool
	{
		if (!PermissionsHelper::canDo('core.edit', 'com_radicalmart'))
		{
			throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
		}

		if ($task === 'load')
		{
			$data['groups'] = [
				'index' => [
					'title' => Text::_('PLG_SYSTEM_DHARMA_UNIVERSAL_FILTER_COMMAND_GROUP'),
					'tasks' => [
						'total'   => [
							'title'  => Text::_('PLG_SYSTEM_DHARMA_UNIVERSAL_FILTER_COMMAND_TOTAL'),
							'render' => $this->getProgressBar(),
						],
						'reindex' => [
							'title'  => Text::_('PLG_SYSTEM_DHARMA_UNIVERSAL_FILTER_COMMAND_REINDEX_ITEMS'),
							'render' => $this->getProgressBar(),
						],
					],
				],
			];

			return $data;
		}

		$productIds = $this->getCommandProductIds($input);
		$all = $input->getInt('all', 0) === 1 || $input->get('context') === 'com_radicalmart.commands';
		foreach ($productIds as $id)
		{
			if (!PermissionsHelper::canDo('core.edit', 'com_radicalmart', $id > 0 ? 'products' : 'metas', abs($id)))
			{
				throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
			}
		}

		if ($task === 'total')
		{
			$data['groups']['index']['tasks']['total']['render'] = $this->getProgressBar(1);
			$data['groups']['index']['tasks']['reindex']['render'] = $this->getProgressBar();
			$data['action'] = $all || $productIds ? 'next' : 'break';

			return $data;
		}

		if ($task === 'reindex')
		{
			if ($all || $productIds)
			{
				$this->getIndexer()->refresh($all ? null : $this->getAffectedCards($productIds));
			}

			$data['groups']['index']['tasks']['reindex']['render'] = $this->getProgressBar(1);
			$data['action'] = 'next';

			return $data;
		}

		if ($task === 'finish')
		{
			return [
				'task'    => $input->get('context') === 'com_radicalmart.products' ? 'window.reload' : 'close',
				'message' => Text::_('PLG_SYSTEM_DHARMA_UNIVERSAL_FILTER_COMMAND_SUCCESS'),
			];
		}

		return false;
	}

	private function getIndexer(): Indexer
	{
		return $this->indexer ??= new Indexer($this->getDatabase());
	}

	private function getProgressBar(int $current = 0, int $total = 1): string
	{
		if ($total <= 0)
		{
			$total = 1;
		}

		$percent = min(100, round(($current / $total) * 100));

		return '<div class="progress">'
			. '<div class="progress-bar" role="progressbar" style="width: ' . $percent . '%;" aria-valuenow="' . $percent . '" aria-valuemin="0" aria-valuemax="100">'
			. $current . ' / ' . $total
			. '</div></div>';
	}

	private function getCommandProductIds(Input $input): array
	{
		if ($input->getInt('all', 0) === 1)
		{
			return [];
		}

		$ids = $input->get('cid', [], 'array');
		if (count($ids) === 0 && $input->getInt('item_pk', 0) > 0)
		{
			$ids = [$input->getInt('item_pk')];
		}

		if (count($ids) === 0)
		{
			$form = $input->get('jform', [], 'array');
			if (!empty($form['id']))
			{
				$ids = [(int) $form['id']];
			}
		}

		return array_values(array_unique(array_filter(array_map('intval', $ids))));
	}

}
