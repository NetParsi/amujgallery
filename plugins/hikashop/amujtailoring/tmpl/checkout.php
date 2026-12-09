<?php
/**
 * Checkout block of the custom tailoring switch (template override: templates/{template}/plg_hikashop_amujtailoring/checkout.php).
 * Available: $choice ['on', 'notes'], $fee, $title, $step, $position, $ajax, $checkoutHelper.
 */
defined('_JEXEC') or die('Restricted access');

$id = $step . '_' . $position;
$amujHelpers = JPATH_THEMES . '/' . \Joomla\CMS\Factory::getApplication()->getTemplate() . '/static/_helpers.php';
if (!function_exists('amuj_price') && is_file($amujHelpers)) {
    defined('AMUJ_BASE') || define('AMUJ_BASE', \Joomla\CMS\Uri\Uri::root());
    defined('AMUJ_ROOT') || define('AMUJ_ROOT', JPATH_ROOT);
    require_once $amujHelpers;
}
$feeText = function_exists('amuj_price') ? amuj_price($fee) : number_format($fee) . ' تومان';
?>
<?php if (!$ajax) : ?>
<div id="hikashop_checkout_plg-shop-amujtailoring_<?php echo $id; ?>" class="hikashop_checkout_amujtailoring">
<?php endif; ?>
    <div class="hikashop_checkout_loading_elem"></div>
    <div class="hikashop_checkout_loading_spinner small_spinner"></div>
    <?php $checkoutHelper->displayMessages('plg.shop.amujtailoring'); ?>
    <div class="az-tailor<?php echo $choice['on'] ? ' is-on' : ''; ?>">
        <input type="hidden" name="amuj_tailoring" value="<?php echo $choice['on'] ? '1' : '0'; ?>" data-az-tailor-value>
        <label class="az-tailor-switch">
            <input type="checkbox" role="switch" id="amuj_tailoring_<?php echo $id; ?>" <?php echo $choice['on'] ? 'checked' : ''; ?>
                onchange="return window.checkout.submitTailoring(<?php echo $step; ?>, <?php echo $position; ?>, this.checked ? 1 : 0);">
            <span class="az-tailor-track" aria-hidden="true"></span>
            <span class="az-tailor-text">
                <strong>درخواست <?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></strong>
                <small><?php echo $feeText; ?> به مبلغ سفارش اضافه می‌شود</small>
            </span>
        </label>
        <?php if ($choice['on']) : ?>
            <div class="az-tailor-notes">
                <label for="amuj_tailoring_notes_<?php echo $id; ?>">توضیحات <?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?> <span class="az-req">*</span></label>
                <textarea class="az-textarea" id="amuj_tailoring_notes_<?php echo $id; ?>" name="amuj_tailoring_notes" rows="4" maxlength="2000" required
                    placeholder="توضیحات شخصی‌دوزی را وارد کنید (مثلاً اندازه‌ها، قد، تغییرات مدنظر)"
                    onchange="return window.checkout.submitTailoring(<?php echo $step; ?>, <?php echo $position; ?>, 1);"><?php
                    echo htmlspecialchars($choice['notes'], ENT_QUOTES, 'UTF-8'); ?></textarea>
            </div>
        <?php endif; ?>
    </div>
<?php if (!$ajax) : ?>
</div>
<script type="text/javascript">
if (!window.checkout) window.checkout = {};
window.Oby.registerAjax(['checkout.cart.updated', 'cart.updated'], function (params) {
	if (window.checkout.isSource(params, <?php echo $step; ?>, <?php echo $position; ?>)) return;
	window.checkout.refreshBlock('plg.shop.amujtailoring', <?php echo $step; ?>, <?php echo $position; ?>);
});
window.checkout.submitTailoring = function (step, id, on) {
	var box = document.getElementById('hikashop_checkout_plg-shop-amujtailoring_' + step + '_' + id);
	var notes = box ? box.querySelector('textarea[name="amuj_tailoring_notes"]') : null;
	var data = {'ajax': '1', 'amuj_tailoring': on ? '1' : '0'};
	if (notes) data.amuj_tailoring_notes = notes.value;
	return window.checkout.submitBlock('plg.shop.amujtailoring', step, id, data);
};
</script>
<?php endif;
