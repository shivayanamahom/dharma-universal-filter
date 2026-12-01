<?php
/**
 * @package     Dharma Universal Filter Module
 * @subpackage  mod_dharma_universal_filter
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\Component\RadicalMart\Administrator\Helper\PriceHelper;

/**
 * @var  array  $displayData
 * @var  Form   $form
 */

$form = $displayData['form'];
$hints = json_decode((string) $form->getFieldAttribute('price', 'hints', '{}', 'filter'), true);
$min = max(0, (float) ($hints['from'] ?? 0));
$max = max($min, (float) ($hints['to'] ?? 0));
$value = $form->getValue('price', 'filter', []);
$value = is_array($value) ? $value : [];
$currency = (string) $form->getFieldAttribute('price', 'currency', '', 'filter');
$from = isset($value['from']) && is_scalar($value['from']) && $value['from'] !== ''
	? PriceHelper::clean($value['from'], $currency) : '';
$to = isset($value['to']) && is_scalar($value['to']) && $value['to'] !== ''
	? PriceHelper::clean($value['to'], $currency) : '';
$rangeFrom = $from === '' ? $min : min($max, max($min, $from));
$rangeTo = $to === '' ? $max : min($max, max($min, $to));
$disabled = $form->getFieldAttribute('price', 'disabled', 'false', 'filter') === 'true';
$labels = [
	'from' => htmlspecialchars(Text::_('MOD_DHARMA_UNIVERSAL_FILTER_PRICE_FROM'), ENT_QUOTES, 'UTF-8'),
	'to'   => htmlspecialchars(Text::_('MOD_DHARMA_UNIVERSAL_FILTER_PRICE_TO'), ENT_QUOTES, 'UTF-8'),
];

if ($max <= 0)
{
	return;
}
?>
<div class="dharma-filter-price-slider" data-dharma-price-slider>
	<div class="row g-2 mb-2">
		<?php foreach (['from' => $from, 'to' => $to] as $bound => $amount): ?>
			<div class="col">
				<input type="number" class="form-control" name="filter[price][<?php echo $bound; ?>]"
					   step="any" min="0" aria-label="<?php echo $labels[$bound]; ?>"
					   data-duf-price="<?php echo $bound; ?>"
					   placeholder="<?php echo $bound === 'from' ? $min : $max; ?>"
					   value="<?php echo $amount; ?>" <?php if ($disabled) echo 'disabled'; ?>>
			</div>
		<?php endforeach; ?>
	</div>
	<div class="position-relative dharma-filter-price-slider__ranges" style="height: 2rem;">
		<?php foreach (['from' => $rangeFrom, 'to' => $rangeTo] as $bound => $amount): ?>
			<input type="range" class="form-range dharma-filter-price-slider__range position-absolute top-0 start-0 w-100"
				   min="<?php echo $min; ?>" max="<?php echo $max; ?>" step="any"
				   aria-label="<?php echo $labels[$bound]; ?>" data-duf-price="<?php echo $bound; ?>"
				   value="<?php echo $amount; ?>" <?php if ($disabled) echo 'disabled'; ?>>
		<?php endforeach; ?>
	</div>
</div>
