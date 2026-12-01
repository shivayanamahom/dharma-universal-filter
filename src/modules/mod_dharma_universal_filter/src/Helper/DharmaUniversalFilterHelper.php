<?php
/*
 * @package     Dharma Universal Filter Module
 * @subpackage  mod_dharma_universal_filter
 * @version     0.1.0
 * @author      Dharma Design
 * @copyright   Copyright (c) 2026 Dharma Design. All rights reserved.
 * @license     GNU/GPL license: https://www.gnu.org/copyleft/gpl.html
 * @link
 */

namespace Joomla\Module\DharmaUniversalFilter\Site\Helper;

\defined('_JEXEC') or die;

use Dharma\UniversalFilter\Indexer;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Router\Route;
use Joomla\Component\RadicalMart\Administrator\Helper\ParamsHelper;
use Joomla\Component\RadicalMart\Administrator\Helper\PriceHelper;
use Joomla\Component\RadicalMart\Site\Helper\RouteHelper;
use Joomla\Component\RadicalMart\Site\Model\CategoryModel;
use Joomla\Component\RadicalMart\Site\Model\ProductsModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;
use Joomla\Registry\Registry;

class DharmaUniversalFilterHelper
{
	/**
	 * Products filter form object.
	 *
	 * @var  array|null
	 *
	 * @since  1.1.0
	 */
	protected ?array $_form = null;

	/**
	 * Products model object.
	 *
	 * @var  ProductsModel|null
	 *
	 * @since  1.1.0
	 */
	protected ?ProductsModel $_model = null;

	/**
	 * Category id.
	 *
	 * @var  array|null
	 *
	 * @since  1.1.0
	 */
	protected ?array $_category = null;

	/**
	 * Available product filter data by category id.
	 *
	 * @var  array|null
	 *
	 * @since  0.1.0
	 */
	protected ?array $_availableFilterData = null;

	/**
	 * Current request filters cache.
	 *
	 * @var  array|null
	 *
	 * @since  0.1.0
	 */
	protected ?array $_currentFilters = null;

	private ?array $filterableFields = null;
	private bool $cacheEnabled = false;

	/**
	 * Method to get correct category id.
	 *
	 * @param   Registry  $params  Module params.
	 *
	 * @throws  \Exception
	 *
	 * @return  int  Correct category id.
	 *
	 * @since  1.2.0
	 */
	public function getCategoryId(Registry $params): int
	{
		$app = Factory::getApplication();
		$pk  = (int) $params->get('category');
		if ($pk > 0)
		{
			$category = $pk;
		}
		elseif ($app->input->get('option') === 'com_radicalmart'
			&& $app->input->get('view') === 'category'
			&& $app->input->getInt('id'))
		{
			$category = $app->input->getInt('id');
		}
		else
		{
			$category = 1;
		}

		return $category;
	}

	/**
	 * Method to get form action url.
	 *
	 * @param   Registry  $params  Module params.
	 *
	 * @throws  \Exception
	 *
	 * @return  string  The action url.
	 *
	 * @since  1.1.0
	 */
	public function getAction(Registry $params): string
	{
		if ((int) $params->get('menu_item') > 0)
		{
			$link = 'index.php?Itemid=' . (int) $params->get('menu_item');
		}
		else
		{
			$link = RouteHelper::getCategoryViewRoute($this->getCategoryId($params));
		}

		return Route::link('site', $link, false);
	}

	/**
	 * Method to get filter form.
	 *
	 * @param   int|null  $pk  Category id.
	 *
	 * @throws  \Exception
	 *
	 * @return  Form|false  The Form object or false on error.
	 *
	 * @since  1.1.0
	 */
	public function getForm(?int $pk = null, ?Registry $params = null)
	{
		if (empty($pk))
		{
			$pk = 1;
		}
		$cascadeKey = ($params && (int) $params->get('cascade', 1) === 1) ? md5(json_encode($this->getCurrentFilters())) : '';
		$formKey = $pk . ':' . md5($params?->toString() ?? '') . ':' . $cascadeKey;
		if ($this->_form === null)
		{
			$this->_form = [];
		}
		if (!isset($this->_form[$formKey]))
		{
			$model = $this->getModel();
			$model->setState('category.id', $pk);

			Form::addFormPath(JPATH_ROOT . '/components/com_radicalmart/forms');

			$sourceForm = $model->getFilterForm();
			$form = new Form($sourceForm->getName(), ['control' => $sourceForm->getFormControl()]);
			$form->load($sourceForm->getXml()->asXML());
			$form->bind($sourceForm->getData());
			$this->cacheEnabled = (bool) $params?->get('cache', 0);
			$this->prepareAvailableFilterForm($form, $pk, $params);
			$this->_form[$formKey] = $this->hasFormFields($form) ? $form : false;

			return $this->_form[$formKey];
		}

		return $this->_form[$formKey];
	}

	/**
	 * Checks whether the filter form still contains visible fields.
	 *
	 * @param   Form  $form  Filter form object.
	 *
	 * @return  bool
	 *
	 * @since  0.1.0
	 */
	protected function hasFormFields(Form $form): bool
	{
		foreach ($form->getFieldsets() as $key => $fieldset)
		{
			if (count($form->getFieldset($key)) > 0)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Removes filter fields and options that have no matching products in the active category.
	 *
	 * @param   Form  $form  Filter form object.
	 * @param   int   $pk    Category id.
	 *
	 * @throws  \Exception
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function prepareAvailableFilterForm(Form $form, int $pk, ?Registry $params = null): void
	{
		$currentFilters = ($params && (int) $params->get('cascade', 1) === 1) ? $this->getCurrentFilters() : [];
		$available = $this->getAvailableFilterData($pk, $currentFilters);
		$emptyMode = $params ? (string) $params->get('empty_options_mode', 'hide') : 'hide';
		$showOptionCounts = $params ? (int) $params->get('show_option_counts', 0) === 1 : false;
		$hasCurrentFilters = count($currentFilters) > 0;
		$optionsEmptyMode = ($pk <= 1 && !$hasCurrentFilters) ? 'hide' : $emptyMode;

		if ($available['count'] === 0 && !$hasCurrentFilters)
		{
			foreach ($form->getFieldsets() as $key => $fieldset)
			{
				foreach ($form->getFieldset($key) as $field)
				{
					$form->removeField($field->fieldname, $field->group);
				}
			}

			return;
		}

		$priceAvailable = $hasCurrentFilters
			? $this->getAvailableFilterData($pk, $this->getFiltersWithoutField($currentFilters, 'price'))
			: $available;

		if (!$priceAvailable['has_price'] && $emptyMode === 'hide')
		{
			$form->removeField('price', 'filter');
		}
		elseif (!$priceAvailable['has_price'] && $emptyMode === 'disable')
		{
			$form->setFieldAttribute('price', 'disabled', 'true', 'filter');
		}
		elseif ($priceAvailable['has_price'])
		{
			$form->setFieldAttribute('price', 'hints', (new Registry([
				'from' => $priceAvailable['price_min'],
				'to'   => $priceAvailable['price_max'],
			]))->toString(), 'filter');
		}

		if ($showOptionCounts || $emptyMode !== 'show')
		{
			foreach (['categories', 'manufacturers', 'badges'] as $fieldName)
			{
				$fieldAvailable = $hasCurrentFilters
					? $this->getAvailableFilterData($pk, $this->getFiltersWithoutField($currentFilters, $fieldName), false)
					: $available;
				if ($showOptionCounts)
				{
					$this->applyOptionCounts($form, $fieldName, 'filter', $fieldAvailable['categories']);
				}
				if ($emptyMode !== 'show')
				{
					$this->filterFormOptions($form, $fieldName, 'filter', $fieldAvailable['categories'], $optionsEmptyMode);
				}
			}
		}

		foreach ($form->getFieldsets() as $key => $fieldset)
		{
			foreach ($form->getFieldset($key) as $field)
			{
				if ($field->group !== 'fields' && !str_ends_with($field->group, '.fields'))
				{
					continue;
				}

				$fieldXml = $this->getFormFieldXml($form, $field->fieldname, $field->group);
				if (!$fieldXml || !isset($fieldXml->option))
				{
					continue;
				}

				$fieldAvailable = $hasCurrentFilters
					? $this->getAvailableFilterData($pk, $this->getFiltersWithoutField($currentFilters, $field->fieldname, true), false)
					: $available;
				$values = $fieldAvailable['fields'][$field->fieldname] ?? [];
				if ($showOptionCounts)
				{
					$this->applyOptionCounts($form, $field->fieldname, $field->group, $values);
				}

				if ($emptyMode !== 'show')
				{
					$this->filterFormOptions($form, $field->fieldname, $field->group, $values, $optionsEmptyMode);
				}
			}
		}

		if ($params)
		{
			$this->applyFieldsConfig($form, $params);
			$this->applyCheckboxOptionsBehavior($form, $params);
		}
	}

	/**
	 * Removes one field from active filters for per-field cascade calculations.
	 *
	 * @param   array   $filters  Active filters.
	 * @param   string  $name     Field name.
	 * @param   bool    $custom   Whether the field is under filter[fields].
	 *
	 * @return  array
	 *
	 * @since  0.1.0
	 */
	protected function getFiltersWithoutField(array $filters, string $name, bool $custom = false): array
	{
		if ($custom)
		{
			unset($filters['fields'][$name]);
			if (empty($filters['fields']))
			{
				unset($filters['fields']);
			}

			return $filters;
		}

		unset($filters[$name]);

		return $filters;
	}

	/**
	 * Applies checkbox rendering behavior to suitable fields.
	 *
	 * @param   Form      $form    Filter form object.
	 * @param   Registry  $params  Module params.
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function applyCheckboxOptionsBehavior(Form $form, Registry $params): void
	{
		$displayMode = (string) $params->get('checkbox_display_mode', 'all');
		$visibleCount = max(1, (int) $params->get('checkbox_visible_count', 6));
		$showOptionCounts = (int) $params->get('show_option_counts', 0) === 1;

		foreach ($form->getFieldsets() as $key => $fieldset)
		{
			foreach ($form->getFieldset($key) as $field)
			{
				$fieldXml = $this->getFormFieldXml($form, $field->fieldname, $field->group);
				if (!$fieldXml || !isset($fieldXml->option) || count($fieldXml->option) === 0)
				{
					continue;
				}

				$type = strtolower((string) $fieldXml['type']);
				if (!str_contains($type, 'checkbox'))
				{
					continue;
				}

				$fieldXml['dharma_display_mode']  = $displayMode;
				$fieldXml['dharma_visible_count'] = (string) $visibleCount;
				$fieldXml['dharma_hide_clean']    = 'true';
				$fieldXml['dharma_hide_disabled_toggle'] = 'true';
				$fieldXml['dharma_show_option_counts'] = $showOptionCounts ? 'true' : 'false';
			}
		}
	}

	/**
	 * Applies configured labels and display templates to form XML.
	 *
	 * @param   Form      $form    Filter form object.
	 * @param   Registry  $params  Module params.
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function applyFieldsConfig(Form $form, Registry $params): void
	{
		$config = $this->getFieldsConfig($params);
		if (count($config) === 0)
		{
			return;
		}

		foreach ($form->getFieldsets() as $key => $fieldset)
		{
			foreach ($form->getFieldset($key) as $field)
			{
				$fieldConfig = $config[$field->fieldname] ?? null;
				if (!$fieldConfig)
				{
					continue;
				}

				if (!empty($fieldConfig['title']))
				{
					$form->setFieldAttribute($field->fieldname, 'label', (string) $fieldConfig['title'], $field->group);
				}

				$display = (string) ($fieldConfig['display'] ?? 'auto');
				if ($display === 'auto')
				{
					continue;
				}

				$fieldXml = $this->getFormFieldXml($form, $field->fieldname, $field->group);
				if (!$fieldXml || !isset($fieldXml->option) || count($fieldXml->option) === 0)
				{
					continue;
				}

				if ($display === 'list')
				{
					$fieldXml['type'] = 'list';
					unset($fieldXml['addfieldprefix'], $fieldXml['multiple']);
				}
				elseif ($display === 'checkboxes')
				{
					// the "not selected" placeholder of a list has no meaning for checkboxes
					for ($i = count($fieldXml->option) - 1; $i >= 0; $i--)
					{
						if ((string) $fieldXml->option[$i]['value'] === '')
						{
							unset($fieldXml->option[$i]);
						}
					}

					$fieldXml['type']           = 'RMFieldsStandard_Filter_checkboxes';
					$fieldXml['addfieldprefix'] = 'Joomla\Plugin\RadicalMartFields\Standard\Field';
					$fieldXml['multiple']       = 'true';
				}
				elseif ($display === 'radio')
				{
					$fieldXml['type'] = 'radio';
					$fieldXml['class'] = trim((string) $fieldXml['class'] . ' btn-group duf-radio-native');
					unset($fieldXml['addfieldprefix'], $fieldXml['multiple']);

					$value = $form->getValue($field->fieldname, $field->group);
					if (is_array($value))
					{
						$value = array_values(array_filter($value, static fn($item): bool => (string) $item !== ''));
						$form->setValue($field->fieldname, $field->group, $value[0] ?? '');
					}
				}
			}
		}
	}

	/**
	 * Removes unavailable options from a form field. Fields without remaining options are removed.
	 *
	 * @param   Form    $form       Filter form object.
	 * @param   string  $fieldName  Field name.
	 * @param   string  $group      Field group.
	 * @param   array   $available  Available option values.
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function filterFormOptions(Form $form, string $fieldName, string $group, array $available, string $emptyMode = 'hide'): void
	{
		$fieldXml = $this->getFormFieldXml($form, $fieldName, $group);
		if (!$fieldXml)
		{
			return;
		}

		if (!isset($fieldXml->option) || count($fieldXml->option) === 0)
		{
			return;
		}

		$selected = $this->normalizeFilterValues($form->getValue($fieldName, $group));
		$hasAvailableOptions = false;
		for ($i = count($fieldXml->option) - 1; $i >= 0; $i--)
		{
			$value = (string) $fieldXml->option[$i]['value'];
			if ($value === '')
			{
				continue;
			}

			if (!isset($available[$value]) && !in_array($value, $selected, true))
			{
				if ($emptyMode === 'hide')
				{
					unset($fieldXml->option[$i]);
				}
				elseif ($emptyMode === 'disable')
				{
					$fieldXml->option[$i]['disabled'] = 'true';
					$fieldXml->option[$i]['disable'] = 'true';
					$fieldXml->option[$i]['class'] = trim((string) $fieldXml->option[$i]['class'] . ' dharma-filter-option-unavailable');
				}

				continue;
			}

			$fieldXml->option[$i]['dharma_option_count'] = (string) max(0, (int) ($available[$value] ?? 0));
			$hasAvailableOptions = true;
		}

		if (!$hasAvailableOptions && $emptyMode === 'hide')
		{
			$form->removeField($fieldName, $group);

			return;
		}

		$this->sortFieldOptionsByAvailability($fieldXml);
	}

	/**
	 * Adds product counts to field option XML.
	 *
	 * @param   Form    $form       Filter form object.
	 * @param   string  $fieldName  Field name.
	 * @param   string  $group      Field group.
	 * @param   array   $counts     Option value counts.
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function applyOptionCounts(Form $form, string $fieldName, string $group, array $counts): void
	{
		$fieldXml = $this->getFormFieldXml($form, $fieldName, $group);
		if (!$fieldXml || !isset($fieldXml->option) || count($fieldXml->option) === 0)
		{
			return;
		}

		foreach ($fieldXml->option as $option)
		{
			$value = (string) $option['value'];
			if ($value === '')
			{
				continue;
			}

			$option['dharma_option_count'] = (string) max(0, (int) ($counts[$value] ?? 0));
			if ((string) $option['dharma_count_label'] === '')
			{
				$option['dharma_count_label'] = (string) $option;
			}

			$option[0] = (string) $option['dharma_count_label'] . ' (' . (string) $option['dharma_option_count'] . ')';
		}
	}

	/**
	 * Moves enabled/available options before disabled/unavailable options.
	 *
	 * @param   \SimpleXMLElement  $fieldXml  Field XML element.
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function sortFieldOptionsByAvailability(\SimpleXMLElement $fieldXml): void
	{
		$options = [];
		foreach ($fieldXml->option as $option)
		{
			$attributes = [];
			foreach ($option->attributes() as $name => $value)
			{
				$attributes[(string) $name] = (string) $value;
			}

			$options[] = [
				'text'       => (string) $option,
				'attributes' => $attributes,
				'disabled'   => !empty($attributes['disabled']) || !empty($attributes['disable']),
				'order'      => count($options),
			];
		}

		usort($options, static function (array $a, array $b): int {
			$disabled = (int) $a['disabled'] <=> (int) $b['disabled'];
			if ($disabled !== 0)
			{
				return $disabled;
			}

			$sort = strnatcasecmp($a['attributes']['value'] ?? $a['text'], $b['attributes']['value'] ?? $b['text']);

			return $sort !== 0 ? $sort : $a['order'] <=> $b['order'];
		});

		for ($i = count($fieldXml->option) - 1; $i >= 0; $i--)
		{
			unset($fieldXml->option[$i]);
		}

		foreach ($options as $option)
		{
			$optionXml = $fieldXml->addChild('option', htmlspecialchars($option['text']));
			foreach ($option['attributes'] as $name => $value)
			{
				$optionXml->addAttribute($name, $value);
			}
		}
	}

	/**
	 * Gets available filter values from published products in the active category.
	 *
	 * @param   int    $pk              Category id.
	 * @param   array  $currentFilters  Active request filters.
	 * @param   bool   $includePrice    Whether to calculate price range data.
	 *
	 * @throws  \Exception
	 *
	 * @return  array
	 *
	 * @since  0.1.0
	 */
	protected function getAvailableFilterData(int $pk, array $currentFilters = [], bool $includePrice = true): array
	{
		if ($this->_availableFilterData === null)
		{
			$this->_availableFilterData = [];
		}

		$filtersHash = md5(json_encode($currentFilters));
		$cacheKey = $pk . ':' . $this->getCurrency()['group'] . ':' . ($includePrice ? 'price' : 'no-price') . ':' . $filtersHash;
		if (isset($this->_availableFilterData[$cacheKey]))
		{
			return $this->_availableFilterData[$cacheKey];
		}

		$priceCacheKey = $pk . ':' . $this->getCurrency()['group'] . ':price:' . $filtersHash;
		if (!$includePrice && isset($this->_availableFilterData[$priceCacheKey]))
		{
			return $this->_availableFilterData[$priceCacheKey];
		}

		// Use persistent cache for unfiltered data — it only changes when the index is rebuilt.
		$noActiveFilters = count($currentFilters) === 0;
		if ($noActiveFilters && $this->cacheEnabled)
		{
			try
			{
				/** @var \Joomla\CMS\Cache\Controller\CallbackController $persistentCache */
				$persistentCache = Factory::getContainer()
					->get(CacheControllerFactoryInterface::class)
					->createCacheController('callback', ['defaultgroup' => 'mod_dharma_universal_filter', 'caching' => true, 'lifetime' => 15]);

				$langKey      = $this->getLanguageCacheKey();
				$persistKey   = $pk . ':' . ($includePrice ? 'price' : 'no-price') . ':' . $langKey . ':' . $this->getCurrency()['group'];
				$cachedResult = $persistentCache->get(
					function () use ($pk, $currentFilters, $includePrice): ?array {
						return $this->getIndexedAvailableFilterData($pk, $currentFilters, $includePrice);
					},
					[],
					$persistKey
				);

				if ($cachedResult !== null)
				{
					$this->_availableFilterData[$cacheKey] = $cachedResult;

					return $cachedResult;
				}
			}
			catch (\Throwable)
			{
				// Fall through to normal flow if cache is unavailable.
			}
		}

		$indexed = $this->getIndexedAvailableFilterData($pk, $currentFilters, $includePrice);
		if ($indexed !== null)
		{
			$this->_availableFilterData[$cacheKey] = $indexed;

			return $indexed;
		}

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$query = $this->getCatalogQuery($db, $pk, $currentFilters)
			->clear('select')
			->select($db->quoteName(['ci.filter_categories', 'ci.filter_prices', 'ci.filter_fields']));
		$result = $this->emptyFilterData();
		$currencyGroup = $this->getCurrency()['group'];
		$customFields = $this->getFilterableFields($db);
		$minPrice = null;
		$maxPrice = null;

		foreach ($db->setQuery($query)->getIterator() as $row)
		{
			$result['count']++;
			foreach (array_unique(array_filter(explode(',', (string) $row->filter_categories))) as $categoryId)
			{
				$result['categories'][$categoryId] = ($result['categories'][$categoryId] ?? 0) + 1;
			}

			$price = $includePrice ? ($this->decodeJsonObject((string) $row->filter_prices)[$currencyGroup] ?? []) : [];
			if (is_array($price) && !empty($price['max']) && (float) $price['max'] > 0)
			{
				$max = (float) $price['max'];
				$min = (!empty($price['min']) && (float) $price['min'] > 0) ? (float) $price['min'] : $max;
				$minPrice = $minPrice === null ? $min : min($minPrice, $min);
				$maxPrice = $maxPrice === null ? $max : max($maxPrice, $max);
			}

			$cardOptions = [];
			foreach ($this->decodeJsonObject((string) $row->filter_fields) as $variant)
			{
				if (!is_array($variant) || (int) ($variant['com_radicalmart_state'] ?? 0) !== 1
					|| !$this->productFieldsMatchFilters($variant, $currentFilters, $customFields))
				{
					continue;
				}

				foreach (array_intersect_key($variant, $customFields) as $alias => $value)
				{
					foreach ($this->normalizeFilterValues($value) as $option)
					{
						$cardOptions[$alias][$option] = true;
					}
				}
			}
			foreach ($cardOptions as $alias => $options)
			{
				foreach ($options as $value => $unused)
				{
					$result['fields'][$alias][$value] = ($result['fields'][$alias][$value] ?? 0) + 1;
				}
			}
		}

		$result['has_price'] = $maxPrice > 0;
		$result['price_min'] = $minPrice ?? 0;
		$result['price_max'] = $maxPrice ?? 0;

		return $this->_availableFilterData[$cacheKey] = $result;
	}

	private function emptyFilterData(): array
	{
		return [
			'count' => 0, 'has_price' => false, 'price_min' => 0, 'price_max' => 0,
			'categories' => [], 'fields' => [],
		];
	}

	private function getCatalogQuery(DatabaseInterface $db, int $pk, array $filters): QueryInterface
	{
		$model = new class(['name' => 'category', 'ignore_request' => true, 'dbo' => null]) extends CategoryModel {
			protected $option = 'com_radicalmart';

			public function getCatalogQuery(): QueryInterface
			{
				return $this->getListQuery()->clear('order');
			}
		};
		$model->setDatabase($db);
		$model->setDispatcher(Factory::getApplication()->getDispatcher());
		$model->setContext('com_radicalmart.category');
		$model->setState('params', ParamsHelper::getComponentParams());
		$model->setState('category.id', $pk);
		$model->setState('list.ordering', 'ordering');
		$model->setState('filter.published', 1);
		$model->setState('filter.language', Multilanguage::isEnabled());
		$model->setState('filter.currency', $this->getCurrency()['code']);
		foreach ($filters as $key => $value)
		{
			$model->setState('filter.' . $key, $value);
		}

		return $model->getCatalogQuery()
			->leftJoin($db->quoteName('#__radicalmart_products', 'duf_p') . ' ON duf_p.id = ci.item_id AND ci.item_id > 0')
			->leftJoin($db->quoteName('#__radicalmart_metas', 'duf_m') . ' ON duf_m.id = -ci.item_id AND ci.item_id < 0')
			->where('(duf_p.id IS NOT NULL OR duf_m.id IS NOT NULL)');
	}

	private function getCurrency(): array
	{
		$filter = Factory::getApplication()->getInput()->get('filter', [], 'array');

		return PriceHelper::getCurrency(is_string($filter['currency'] ?? null) ? $filter['currency'] : null);
	}

	private function getFilterableFields(DatabaseInterface $db): array
	{
		return $this->filterableFields ??= Indexer::getFilterableFields($db);
	}

	/**
	 * Gets available filter data from Dharma Universal Filter task indexes.
	 *
	 * @param   int    $pk              Category id.
	 * @param   array  $currentFilters  Active request filters.
	 * @param   bool   $includePrice    Whether to calculate price range data.
	 *
	 * @return  array|null  Indexed data, or null when indexes are not available.
	 *
	 * @since  0.1.0
	 */
	protected function getIndexedAvailableFilterData(int $pk, array $currentFilters = [], bool $includePrice = true): ?array
	{
		// An indexed card can contain several variants. With a custom filter or
		// stock restriction the available options must come from matching variants.
		if (!empty($currentFilters['fields']) || !empty($currentFilters['in_stock']))
		{
			return null;
		}

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		try
		{
			$query = $db->getQuery(true)
				->select('COUNT(DISTINCT ' . $db->quoteName('item_id') . ')')
				->from($db->quoteName(Indexer::INDEX_TABLE))
				->where($db->quoteName('category_id') . ' = :category_id')
				->bind(':category_id', $pk, ParameterType::INTEGER);
			$this->addIndexedLanguageFilter($query);
			$count = (int) $db->setQuery($query)->loadResult();
		}
		catch (\RuntimeException)
		{
			return null;
		}

		if (!$count)
		{
			return null;
		}

		$result = $this->emptyFilterData();
		$result['count'] = $count;
		if ($currentFilters)
		{
			$itemIds = array_map('intval', $db->setQuery($this->getCatalogQuery($db, $pk, $currentFilters))->loadColumn());
			$result['count'] = count($itemIds);
			if (!$itemIds)
			{
				return $result;
			}
		}

		$restrictToItemIds = count($currentFilters) > 0;
		$categoryFields = ['categories', 'manufacturers', 'badges'];
		$query = $db->getQuery(true)
			->select([
				$db->quoteName('field_name'),
				'MIN(' . $db->quoteName('field_value') . ') AS ' . $db->quoteName('field_value'),
				'COUNT(DISTINCT ' . $db->quoteName('item_id') . ') AS ' . $db->quoteName('option_count'),
			])
			->from($db->quoteName('#__dharma_universal_filter_index'))
			->where($db->quoteName('category_id') . ' = :category_id')
			->group($db->quoteName(['field_name', 'field_value_hash']))
			->bind(':category_id', $pk, ParameterType::INTEGER);

		if ($restrictToItemIds)
		{
			$query->whereIn($db->quoteName('item_id'), $itemIds, ParameterType::INTEGER);
		}

		$this->addIndexedLanguageFilter($query);

		foreach ($db->setQuery($query)->loadObjectList() as $row)
		{
			$fieldName = (string) $row->field_name;
			$value     = (string) $row->field_value;

			if ($value === '')
			{
				continue;
			}

			if (in_array($fieldName, $categoryFields, true))
			{
				$result['categories'][$value] = (int) $row->option_count;
				continue;
			}

			if ($fieldName === 'in_stock')
			{
				continue;
			}

			$result['fields'][$fieldName][$value] = (int) $row->option_count;
		}

		if ($includePrice)
		{
			$currency = $this->getCurrency();
			$currencyGroup = (string) $currency['group'];
			$query = $db->getQuery(true)
				->select([
					'MIN(NULLIF(' . $db->quoteName('price_min') . ', 0)) AS ' . $db->quoteName('price_min'),
					'MAX(' . $db->quoteName('price_max') . ') AS ' . $db->quoteName('price_max'),
				])
				->from($db->quoteName('#__dharma_universal_filter_price_index'))
				->where($db->quoteName('category_id') . ' = :category_id')
				->where($db->quoteName('currency') . ' = :currency')
				->bind(':category_id', $pk, ParameterType::INTEGER)
				->bind(':currency', $currencyGroup);

			if ($restrictToItemIds)
			{
				$query->whereIn($db->quoteName('item_id'), $itemIds, ParameterType::INTEGER);
			}

			$this->addIndexedLanguageFilter($query);

			$price = $db->setQuery($query)->loadObject();
			if ($price && (float) $price->price_max > 0)
			{
				$result['has_price'] = true;
				$result['price_min'] = $price->price_min !== null ? (float) $price->price_min : 0;
				$result['price_max'] = (float) $price->price_max;
			}
		}

		return $result;
	}

	/**
	 * Gets current language cache key for indexed queries.
	 *
	 * @return  string
	 *
	 * @since  0.1.0
	 */
	protected function getLanguageCacheKey(): string
	{
		if (!Multilanguage::isEnabled())
		{
			return '*';
		}

		return Factory::getApplication()->getLanguage()->getTag();
	}

	/**
	 * Adds current language condition to an index query when multilingual mode is enabled.
	 *
	 * @param   \Joomla\Database\DatabaseQuery  $query  Query object.
	 *
	 * @return  void
	 *
	 * @since  0.1.0
	 */
	protected function addIndexedLanguageFilter(\Joomla\Database\DatabaseQuery $query): void
	{
		if (!Multilanguage::isEnabled())
		{
			return;
		}

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$query->whereIn(
			$db->quoteName('language'),
			[Factory::getApplication()->getLanguage()->getTag(), '*'],
			ParameterType::STRING
		);
	}

	/**
	 * Gets active request filters for cascade calculations.
	 *
	 * @return  array
	 *
	 * @since  0.1.0
	 */
	protected function getCurrentFilters(): array
	{
		if ($this->_currentFilters !== null)
		{
			return $this->_currentFilters;
		}

		$filter = Factory::getApplication()->getInput()->get('filter', [], 'array');
		if (!is_array($filter))
		{
			$this->_currentFilters = [];

			return $this->_currentFilters;
		}

		$result = [];
		foreach (['categories', 'manufacturers', 'badges'] as $name)
		{
			if ($values = $this->normalizeFilterValues($filter[$name] ?? []))
			{
				$result[$name] = array_map('intval', $values);
			}
		}

		if (is_array($filter['in_stock'] ?? null))
		{
			$result['in_stock'] = array_filter($filter['in_stock'], 'is_scalar');
			$result['in_stock'] = array_filter($result['in_stock']);
		}

		if (is_array($filter['fields'] ?? null))
		{
			$db = Factory::getContainer()->get(DatabaseInterface::class);
			foreach (array_intersect_key($filter['fields'], $this->getFilterableFields($db)) as $alias => $value)
			{
				if (is_array($value) && (isset($value['from']) || isset($value['to'])))
				{
					$bounds = array_filter(array_intersect_key($value, ['from' => true, 'to' => true]), 'is_scalar');
					if (array_filter($bounds))
					{
						$result['fields'][$alias] = $bounds;
					}
				}
				elseif ($values = $this->normalizeFilterValues($value))
				{
					$result['fields'][$alias] = $values;
				}
			}
		}

		if (is_array($filter['price'] ?? null))
		{
			$price = array_filter(array_intersect_key($filter['price'], ['from' => true, 'to' => true]), 'is_scalar');
			if (array_filter($price))
			{
				$result['price'] = $price;
			}
		}

		if (is_string($filter['search'] ?? null) && trim($filter['search']) !== '')
		{
			$result['search'] = $filter['search'];
		}

		$this->_currentFilters = $result;

		return $this->_currentFilters;
	}

	/**
	 * Normalizes filter value into string array.
	 *
	 * @param   mixed  $value  Filter value.
	 *
	 * @return  array
	 *
	 * @since  0.1.0
	 */
	protected function normalizeFilterValues(mixed $value): array
	{
		if (!is_array($value))
		{
			$value = [$value];
		}

		$result = [];
		foreach ($value as $item)
		{
			$item = is_scalar($item) ? trim((string) $item) : '';
			if ($item !== '')
			{
				$result[] = $item;
			}
		}

		return array_values(array_unique($result));
	}

	private function productFieldsMatchFilters(array $variant, array $filters, array $customFields): bool
	{
		if (!empty($filters['in_stock']) && (int) ($variant['com_radicalmart_in_stock'] ?? 0) !== 1)
		{
			return false;
		}

		foreach ($filters['fields'] ?? [] as $alias => $values)
		{
			$params = $customFields[$alias]->params;
			$value = $variant[$alias] ?? null;
			$type = $params->get('type');
			if ($type === 'number' || $type === 'range')
			{
				$minRaw = $type === 'range' ? (is_array($value) ? ($value['from'] ?? null) : null) : $value;
				$maxRaw = $type === 'range' ? (is_array($value) ? ($value['to'] ?? null) : null) : $value;
				$min = ($minRaw !== null && $minRaw !== '' && is_scalar($minRaw)) ? (float) str_replace(',', '.', (string) $minRaw) : null;
				$max = ($maxRaw !== null && $maxRaw !== '' && is_scalar($maxRaw)) ? (float) str_replace(',', '.', (string) $maxRaw) : null;
				$filterFrom = isset($values['from']) && $values['from'] !== '' ? (float) str_replace(',', '.', (string) $values['from']) : null;
				$filterTo = isset($values['to']) && $values['to'] !== '' ? (float) str_replace(',', '.', (string) $values['to']) : null;
				if (($filterFrom !== null && ($max === null || $max < $filterFrom))
					|| ($filterTo !== null && ($min === null || $min > $filterTo)))
				{
					return false;
				}
				continue;
			}

			$matches = count(array_intersect($values, $this->normalizeFilterValues($value)));
			$multiple = $type === 'checkboxes' || $params->get('multiple', false);
			$required = $multiple && $params->get('display_filter_operator') === 'and' ? count($values) : 1;
			if ($matches < $required)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Gets field XML by Joomla Form group path.
	 *
	 * @param   Form    $form       Filter form object.
	 * @param   string  $fieldName  Field name.
	 * @param   string  $group      Dot-separated field group.
	 *
	 * @return  \SimpleXMLElement|null
	 *
	 * @since  0.1.0
	 */
	protected function getFormFieldXml(Form $form, string $fieldName, string $group): ?\SimpleXMLElement
	{
		$xml = $form->getXml();
		$groupPath = '';
		foreach (explode('.', $group) as $groupPart)
		{
			$groupPath .= '//fields[@name="' . $groupPart . '"]';
		}

		$matches = $xml->xpath($groupPath . '//field[@name="' . $fieldName . '"]');

		return !empty($matches[0]) ? $matches[0] : null;
	}

	/**
	 * Normalizes module field configuration into an alias-indexed array.
	 *
	 * @param   Registry  $params  Module params.
	 *
	 * @return  array
	 *
	 * @since  0.1.0
	 */
	protected function getFieldsConfig(Registry $params): array
	{
		$value = $params->get('fields_config', []);
		if ($value instanceof Registry)
		{
			$value = $value->toArray();
		}
		elseif (is_object($value))
		{
			$value = (array) $value;
		}
		elseif (is_string($value) && $value !== '')
		{
			$decoded = json_decode($value, true);
			$value   = is_array($decoded) ? $decoded : [];
		}

		if (!is_array($value))
		{
			return [];
		}

		$result = [];
		foreach ($value as $row)
		{
			if ($row instanceof Registry)
			{
				$row = $row->toArray();
			}
			elseif (is_object($row))
			{
				$row = (array) $row;
			}

			if (!is_array($row) || empty($row['field']))
			{
				continue;
			}

			$result[(string) $row['field']] = $row;
		}

		return $result;
	}

	/**
	 * Decodes a JSON object into an array.
	 *
	 * @param   string  $json  JSON string.
	 *
	 * @return  array
	 *
	 * @since  0.1.0
	 */
	protected function decodeJsonObject(string $json): array
	{
		if ($json === '')
		{
			return [];
		}

		$value = json_decode($json, true);

		return is_array($value) ? $value : [];
	}

	/**
	 * Method to get category object.
	 *
	 * @param   int|null  $pk  Category id.
	 *
	 * @throws  \Exception
	 *
	 * @return  object|false  Category object.
	 *
	 * @since  1.2.0
	 */
	public function getCategory(?int $pk = null)
	{
		if (empty($pk))
		{
			$pk = 1;
		}

		if ($this->_category === null)
		{
			$this->_category = [];
		}

		if (!isset($this->_category[$pk]))
		{
			$model      = $this->getModel();
			$categories = $model->getCategories([$pk]);

			$this->_category[$pk] = (!empty($categories[$pk])) ? $categories[$pk] : false;
		}

		return $this->_category[$pk];
	}

	/**
	 * Method to get products model.
	 *
	 * @throws  \Exception
	 *
	 * @return  ProductsModel  Products mode.
	 *
	 * @since  1.1.0
	 */
	protected function getModel(): ProductsModel
	{
		if ($this->_model === null)
		{
			$app = Factory::getApplication();

			// Load language
			$app->getLanguage()->load('com_radicalmart');
			if (isset(Factory::$language))
			{
				Factory::getLanguage()->load('com_radicalmart');
			}

			// Get model
			$this->_model = $app->bootComponent('com_radicalmart')->getMVCFactory()
				->createModel('Products', 'Site', ['ignore_request' => true]);
			$this->_model->setContext('com_radicalmart.category');
			$this->_model->setState('params', ParamsHelper::getComponentParams());
			$this->_model->setState('filter.published', 1);
			$this->_model->setState('filter.language', Multilanguage::isEnabled());
		}

		return $this->_model;
	}
}
