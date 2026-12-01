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

namespace Dharma\UniversalFilter;

\defined('_JEXEC') or die;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Shared products filter indexer.
 *
 * Single source of truth for building the Dharma Universal Filter index tables.
 * Used by both the system plugin (live, per-product reindex) and the task plugin
 * (scheduled full rebuild), so the indexing logic can never drift between them.
 *
 * @since  0.2.0
 */
class Indexer
{
	/**
	 * Field value index table.
	 *
	 * @since  0.2.0
	 */
	public const INDEX_TABLE = '#__dharma_universal_filter_index';

	/**
	 * Price index table.
	 *
	 * @since  0.2.0
	 */
	public const PRICE_TABLE = '#__dharma_universal_filter_price_index';

	/**
	 * Cache group used by the module read path. Must be cleared whenever the index changes.
	 *
	 * @since  0.2.0
	 */
	public const CACHE_GROUP = 'mod_dharma_universal_filter';

	/**
	 * Number of products loaded from the database per batch.
	 *
	 * @since  0.2.0
	 */
	private const PRODUCT_FETCH_CHUNK = 200;

	/**
	 * Number of value rows inserted per query.
	 *
	 * @since  0.2.0
	 */
	private const INSERT_CHUNK = 500;

	/**
	 * Database driver.
	 *
	 * @var  DatabaseInterface
	 *
	 * @since  0.2.0
	 */
	private DatabaseInterface $db;

	/**
	 * Cached filterable field aliases.
	 *
	 * @var  array|null
	 *
	 * @since  0.2.0
	 */
	private ?array $filterableFieldAliases = null;

	/**
	 * Constructor.
	 *
	 * @param   DatabaseInterface|null  $db  Database driver. Resolved from the container when omitted.
	 *
	 * @since  0.2.0
	 */
	public function __construct(?DatabaseInterface $db = null)
	{
		$this->db = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
	}

	/**
	 * Creates or migrates the index tables. Returns true when legacy columns were altered.
	 *
	 * @return  bool
	 *
	 * @since  0.2.0
	 */
	public function ensureTables(): bool
	{
		$file = \dirname(__DIR__) . '/sql/install.mysql.utf8.sql';
		$sql  = is_file($file) ? (string) file_get_contents($file) : '';
		if ($sql === '')
		{
			return false;
		}

		foreach ($this->db->splitSql($sql) as $statement)
		{
			$statement = trim($statement);
			if ($statement !== '')
			{
				$this->db->setQuery($statement)->execute();
			}
		}

		$migrated = false;
		foreach ([self::INDEX_TABLE, self::PRICE_TABLE] as $table)
		{
			$columns = $this->db->getTableColumns($table, false);
			if (isset($columns['item_id']->Type)
				&& str_contains(strtolower((string) $columns['item_id']->Type), 'unsigned'))
			{
				$this->db->setQuery('ALTER TABLE ' . $this->db->quoteName($table)
					. ' MODIFY item_id INT NOT NULL DEFAULT 0')->execute();
				$migrated = true;
			}
		}

		return $migrated;
	}

	/**
	 * Refresh catalog cards, or replace both indexes atomically when no IDs are supplied.
	 */
	public function refresh(?array $itemIds = null): array
	{
		if ($itemIds !== null)
		{
			$itemIds = $this->normalizeIds($itemIds);
			if (!$itemIds)
			{
				return [0, 0];
			}
		}

		$lock = $this->db->quote('dharma_filter_' . sha1($this->db->getPrefix()));
		if ((int) $this->db->setQuery('SELECT GET_LOCK(' . $lock . ', 15)')->loadResult() !== 1)
		{
			throw new \RuntimeException('Could not acquire the Dharma Universal Filter index lock.');
		}

		try
		{
			$this->filterableFieldAliases = null;
			$this->db->transactionStart(true);
			try
			{
				if ($itemIds === null)
				{
					foreach ([self::INDEX_TABLE, self::PRICE_TABLE] as $table)
					{
						$this->db->setQuery($this->db->getQuery(true)->delete($this->db->quoteName($table)))->execute();
					}
				}
				else
				{
					$this->deleteProductsIndex($itemIds);
				}

				$valueTotal = $priceTotal = 0;
				$batches = $itemIds === null
					? $this->getAllProductIdBatches(self::PRODUCT_FETCH_CHUNK)
					: array_chunk($itemIds, self::PRODUCT_FETCH_CHUNK);
				foreach ($batches as $chunk)
				{
					$valueRows = $priceRows = [];
					foreach ($this->loadProducts($chunk) as $row)
					{
						$this->appendProductIndexRows($row, $valueRows, $priceRows);
					}

					$this->insertRows(self::INDEX_TABLE, $this->valueColumns(), $valueRows);
					$this->insertRows(self::PRICE_TABLE, $this->priceColumns(), $priceRows);
					$valueTotal += count($valueRows);
					$priceTotal += count($priceRows);
				}

				$this->db->transactionCommit(true);
			}
			catch (\Throwable $exception)
			{
				$this->db->transactionRollback(true);
				throw $exception;
			}
		}
		finally
		{
			$this->db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();
		}

		$this->cleanCache();

		return [$valueTotal, $priceTotal];
	}

	public function rebuildAll(): array
	{
		return $this->refresh();
	}

	/**
	 * Reindexes a single product or meta item.
	 */
	public function reindexProduct(int $productId): void
	{
		$this->reindexProducts([$productId]);
	}

	/**
	 * Reindexes a list of product or meta items.
	 */
	public function reindexProducts(array $productIds, bool $deleteExisting = true): void
	{
		$productIds = $this->normalizeIds($productIds);
		if ($productIds !== [])
		{
			$this->refresh($productIds);
		}
	}

	/**
	 * Empties both index tables safely under the indexer lock.
	 */
	public function truncateIndexes(): void
	{
		$this->ensureTables();
		$lock = $this->db->quote('dharma_filter_' . sha1($this->db->getPrefix()));
		if ((int) $this->db->setQuery('SELECT GET_LOCK(' . $lock . ', 15)')->loadResult() !== 1)
		{
			throw new \RuntimeException('Could not acquire the Dharma Universal Filter index lock.');
		}

		try
		{
			foreach ([self::INDEX_TABLE, self::PRICE_TABLE] as $table)
			{
				$this->db->truncateTable($table);
			}
		}
		finally
		{
			$this->db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();
		}

		$this->cleanCache();
	}

	/**
	 * Removes index rows for the given products.
	 *
	 * @param   array  $productIds  Product ids.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	private function deleteProductsIndex(array $productIds): void
	{
		$productIds = $this->normalizeIds($productIds);
		if (count($productIds) === 0)
		{
			return;
		}

		foreach ([self::INDEX_TABLE, self::PRICE_TABLE] as $table)
		{
			$query = $this->db->getQuery(true)
				->delete($this->db->quoteName($table))
				->whereIn($this->db->quoteName('item_id'), $productIds, ParameterType::INTEGER);

			$this->db->setQuery($query)->execute();
		}
	}

	/**
	 * Clears the module read cache so freshly indexed data becomes visible immediately.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	public function cleanCache(): void
	{
		try
		{
			$cache = Factory::getContainer()
				->get(CacheControllerFactoryInterface::class)
				->createCacheController('callback', ['defaultgroup' => self::CACHE_GROUP]);

			$cache->clean(self::CACHE_GROUP);
		}
		catch (\Throwable)
		{
			// Cache cleaning is best-effort; stale cache must never break an index write.
		}
	}

	/**
	 * Column list for the value index table.
	 *
	 * @return  array
	 *
	 * @since  0.2.0
	 */
	private function valueColumns(): array
	{
		return ['category_id', 'item_id', 'field_name', 'field_value', 'field_value_hash', 'language', 'in_stock'];
	}

	/**
	 * Column list for the price index table.
	 *
	 * @return  array
	 *
	 * @since  0.2.0
	 */
	private function priceColumns(): array
	{
		return ['category_id', 'item_id', 'currency', 'price_min', 'price_max', 'language', 'in_stock'];
	}

	/**
	 * Yields published product id batches.
	 *
	 * @param   int  $size  Batch size.
	 *
	 * @return  \Generator
	 *
	 * @since  0.2.0
	 */
	private function getAllProductIdBatches(int $size): \Generator
	{
		$last = -2147483649;

		do
		{
			$query = $this->db->getQuery(true)
				->select('DISTINCT ' . $this->db->quoteName('item_id'))
				->from($this->db->quoteName('#__radicalmart_categories_items'))
				->where($this->db->quoteName('state') . ' = 1')
				->where($this->db->quoteName('item_id') . ' > :last')
				->order($this->db->quoteName('item_id') . ' ASC')
				->bind(':last', $last, ParameterType::INTEGER);

			$ids = array_map('intval', $this->db->setQuery($query, 0, $size)->loadColumn());
			if (count($ids) === 0)
			{
				break;
			}

			$last = (int) end($ids);

			yield $ids;
		}
		while (count($ids) === $size);
	}

	/**
	 * Loads product rows for the given ids in a single query.
	 *
	 * @param   array  $productIds  Product ids.
	 *
	 * @return  object[]
	 *
	 * @since  0.2.0
	 */
	private function loadProducts(array $productIds): array
	{
		$productIds = $this->normalizeIds($productIds);
		if (count($productIds) === 0)
		{
			return [];
		}

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['ci.item_id', 'ci.category_id', 'ci.filter_categories',
				'ci.filter_prices', 'ci.filter_fields', 'ci.in_stock', 'ci.language']))
			->from($this->db->quoteName('#__radicalmart_categories_items', 'ci'))
			->leftJoin($this->db->quoteName('#__radicalmart_products', 'p') . ' ON p.id = ci.item_id AND ci.item_id > 0')
			->leftJoin($this->db->quoteName('#__radicalmart_metas', 'm') . ' ON m.id = -ci.item_id AND ci.item_id < 0')
			->where('ci.state = 1')
			->where('(p.id IS NOT NULL OR m.id IS NOT NULL)')
			->whereIn($this->db->quoteName('ci.item_id'), $productIds, ParameterType::INTEGER);

		return $this->db->setQuery($query)->loadObjectList() ?: [];
	}

	/**
	 * Builds index rows for one product.
	 *
	 * @param   object  $product    Product row.
	 * @param   array   $valueRows  Value rows accumulator.
	 * @param   array   $priceRows  Price rows accumulator.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	private function appendProductIndexRows(object $product, array &$valueRows, array &$priceRows): void
	{
		$this->appendCategoryValues($valueRows, $product);
		$this->appendFieldValues($valueRows, $product);
		$this->appendPriceValues($priceRows, $product);
	}

	/**
	 * Appends category/manufacturer/badge and stock values.
	 *
	 * @param   array   $rows  Accumulator.
	 * @param   object  $row   Category item row.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	private function appendCategoryValues(array &$rows, object $row): void
	{

		// RadicalMart uses the same membership list for categories, manufacturers and badges.
		foreach ($this->normalizeIds(explode(',', (string) $row->filter_categories)) as $categoryId)
		{
			$rows[] = $this->buildValueRow($row, 'categories', (string) $categoryId);
		}

		$rows[] = $this->buildValueRow($row, 'in_stock', (string) (int) $row->in_stock);
	}

	/**
	 * Appends product custom field values.
	 *
	 * @param   array   $rows  Accumulator.
	 * @param   object  $row   Category item row.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	private function appendFieldValues(array &$rows, object $row): void
	{
		$filterableAliases = $this->getFilterableFieldAliases();
		$seen = [];

		foreach ($this->decodeJsonObject((string) $row->filter_fields) as $productFields)
		{
			if (!is_array($productFields) || (int) ($productFields['com_radicalmart_state'] ?? 0) !== 1)
			{
				continue;
			}

			foreach ($productFields as $alias => $value)
			{
				if (!isset($filterableAliases[(string) $alias]))
				{
					continue;
				}

				foreach ($this->normalizeValues($value) as $normalizedValue)
				{
					if (!isset($seen[$alias][$normalizedValue]))
					{
						$seen[$alias][$normalizedValue] = true;
						$rows[] = $this->buildValueRow($row, (string) $alias, $normalizedValue);
					}
				}
			}
		}
	}

	/**
	 * Returns the aliases of RadicalMart fields that are exposed in the filter.
	 *
	 * @return  array
	 *
	 * @since  0.2.0
	 */
	private function getFilterableFieldAliases(): array
	{
		if ($this->filterableFieldAliases !== null)
		{
			return $this->filterableFieldAliases;
		}

		return $this->filterableFieldAliases = array_filter(
			self::getFilterableFields($this->db),
			static fn(object $field): bool => in_array($field->params->get('type'), ['list', 'checkboxes'], true)
		);
	}

	/**
	 * Standard fields for which RadicalMart provides a native filter.
	 * Only discrete fields are indexed. Numeric and range filters use the native catalog query.
	 */
	public static function getFilterableFields(DatabaseInterface $db): array
	{
		$query = $db->getQuery(true)
			->select($db->quoteName(['alias', 'title', 'params']))
			->from($db->quoteName('#__radicalmart_fields'))
			->where($db->quoteName('state') . ' = 1')
			->where($db->quoteName('area') . ' = ' . $db->quote('products'))
			->where($db->quoteName('plugin') . ' = ' . $db->quote('standard'))
			->order($db->quoteName('ordering'));

		$fields = [];
		foreach ($db->setQuery($query)->loadObjectList() as $field)
		{
			$field->params = new Registry((string) $field->params);
			if ((int) $field->params->get('display_filter', 0) === 1
				&& in_array($field->params->get('type'), ['list', 'checkboxes', 'number', 'range'], true))
			{
				$fields[$field->alias] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Appends price index values.
	 *
	 * @param   array   $rows  Accumulator.
	 * @param   object  $row   Category item row.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	private function appendPriceValues(array &$rows, object $row): void
	{
		foreach ($this->decodeJsonObject((string) $row->filter_prices) as $currency => $price)
		{
			if (!is_array($price) || empty($price['max']) || (float) $price['max'] <= 0)
			{
				continue;
			}

			$max = (float) $price['max'];
			$min = (!empty($price['min']) && (float) $price['min'] > 0) ? (float) $price['min'] : $max;

			$rows[] = [
				(int) $row->category_id,
				(int) $row->item_id,
				(string) $currency,
				$min,
				$max,
				(string) $row->language,
				(int) $row->in_stock,
			];
		}
	}

	/**
	 * Builds a value index row.
	 *
	 * @param   object  $row        Category item row.
	 * @param   string  $fieldName  Field name.
	 * @param   string  $value      Field value.
	 *
	 * @return  array
	 *
	 * @since  0.2.0
	 */
	private function buildValueRow(object $row, string $fieldName, string $value): array
	{
		return [
			(int) $row->category_id,
			(int) $row->item_id,
			$fieldName,
			$value,
			sha1($value),
			(string) $row->language,
			(int) $row->in_stock,
		];
	}

	/**
	 * Inserts rows in chunks.
	 *
	 * @param   string  $table    Table name.
	 * @param   array   $columns  Column names.
	 * @param   array   $rows     Rows to insert.
	 *
	 * @return  void
	 *
	 * @since  0.2.0
	 */
	private function insertRows(string $table, array $columns, array $rows): void
	{
		if (count($rows) === 0)
		{
			return;
		}

		foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk)
		{
			$query = $this->db->getQuery(true)
				->insert($this->db->quoteName($table))
				->columns($this->db->quoteName($columns));

			foreach ($chunk as $row)
			{
				$quoted = [];
				foreach ($row as $value)
				{
					$quoted[] = is_int($value) || is_float($value) ? (string) $value : $this->db->quote((string) $value);
				}

				$query->values(implode(',', $quoted));
			}

			$this->db->setQuery($query)->execute();
		}
	}

	/**
	 * Normalizes a value into a flat string list.
	 *
	 * @param   mixed  $value  Raw value.
	 *
	 * @return  array
	 *
	 * @since  0.2.0
	 */
	private function normalizeValues(mixed $value): array
	{
		if (is_array($value))
		{
			$result = [];
			foreach ($value as $item)
			{
				$result = array_merge($result, $this->normalizeValues($item));
			}

			return array_values(array_unique($result));
		}

		$value = trim((string) $value);

		return $value !== '' ? [$value] : [];
	}

	/**
	 * Decodes a JSON object into an array.
	 *
	 * @param   string  $json  JSON string.
	 *
	 * @return  array
	 *
	 * @since  0.2.0
	 */
	private function decodeJsonObject(string $json): array
	{
		if ($json === '')
		{
			return [];
		}

		$value = json_decode($json, true);

		return is_array($value) ? $value : [];
	}

	/**
	 * Normalizes a list of ids into a unique nonzero integer list.
	 *
	 * @param   array  $ids  Raw ids.
	 *
	 * @return  int[]
	 *
	 * @since  0.2.0
	 */
	private function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(array_map('intval', $ids))));
	}
}
