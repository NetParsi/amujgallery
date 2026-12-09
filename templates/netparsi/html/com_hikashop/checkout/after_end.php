<?php
/**
 * Return from a payment gateway (and from the full-wallet payment): the Amuj order card in the state
 * the payment plugin left the order in (paid / waiting / failed). HikaShop's own messages are not repeated.
 */
defined('_JEXEC') or die;

$app = \Joomla\CMS\Factory::getApplication();
$app->getMessageQueue(true);

if (empty($this->order)) {
    echo '<div class="az-thanks"><h1>سفارشی پیدا نشد</h1><p class="az-muted"><a class="az-link" href="' . \Joomla\CMS\Uri\Uri::root() . '">بازگشت به فروشگاه</a></p></div>';
    return;
}

$order = $this->order;
$url   = $this->url;
$paymentInfo = '';

// Card-to-card order opened again: the same card instructions as right after ordering (end.php)
if (($order->order_payment_method ?? '') === 'banktransfer' && !empty($order->order_payment_id)) {
    defined('AMUJ_BASE') || define('AMUJ_BASE', \Joomla\CMS\Uri\Uri::root());
    defined('AMUJ_ROOT') || define('AMUJ_ROOT', JPATH_ROOT);
    require_once JPATH_THEMES . '/netparsi/static/_helpers.php';
    $params = \Joomla\CMS\Factory::getDbo()->setQuery('SELECT payment_params FROM ' . hikashop_table('payment')
        . ' WHERE payment_id = ' . (int) $order->order_payment_id)->loadResult();
    $params = hikashop_unserialize($params);
    $paymentInfo = !empty($params->information) ? amuj_bank_info(hikashop_translate($params->information)) : '';
}

$app->triggerEvent('onHikashopOrderTrackingDisplay', [$order]);

require __DIR__ . '/_amuj_thanks.php';
