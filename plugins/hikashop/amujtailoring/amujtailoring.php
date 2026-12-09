<?php
/**
 * Amuj custom tailoring (شخصی‌دوزی) for the whole order.
 *
 * A checkout block («plg.shop.amujtailoring», added to the checkout workflow in HikaShop > Configuration >
 * Checkout) shows a switch; switched on, the fixed fee of the plugin options is added to the cart as the
 * "amujtailoring" additional line and a textarea asks for the tailoring notes. The notes are required while
 * the switch is on. The line and its notes are saved with the order (order_product_options of the
 * additional line), so the order page, emails and the back end all show them.
 *
 * The choice lives in the user session (like the club wallet switch) and is cleared once the order exists.
 */
defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;

class plgHikashopAmujtailoring extends CMSPlugin
{
    const BLOCK = 'plg.shop.amujtailoring';
    const KEY = 'amujtailoring';
    const STATE = 'com_hikashop.amuj_tailoring';

    public function onCheckoutStepList(&$list)
    {
        $list[self::BLOCK] = ['name' => 'آموژ: درخواست شخصی‌دوزی'];
    }

    /** Session choice: ['on' => bool, 'notes' => string]. */
    public static function choice()
    {
        $state = Factory::getApplication()->getUserState(self::STATE, null);
        return [
            'on'    => !empty($state['on']),
            'notes' => isset($state['notes']) ? (string) $state['notes'] : '',
        ];
    }

    protected function saveChoice($on, $notes)
    {
        // Control characters out (new lines kept); ZWNJ (نیم‌فاصله) and other format characters stay
        $notes = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', '', str_replace("\r\n", "\n", (string) $notes)));
        if (function_exists('mb_substr')) {
            $notes = mb_substr($notes, 0, 2000, 'UTF-8');
        }
        Factory::getApplication()->setUserState(self::STATE, ['on' => (bool) $on, 'notes' => $notes]);
    }

    public function fee()
    {
        return max(0, (float) $this->params->get('fee', 1500000));
    }

    public function title()
    {
        return trim((string) $this->params->get('title', '')) ?: 'شخصی‌دوزی';
    }

    /** Adds the fee line while the switch is on. */
    public function onAfterCartShippingLoad(&$cart)
    {
        if (empty($cart) || (!empty($cart->cart_type) && $cart->cart_type === 'wishlist') || empty($cart->products)) {
            return;
        }
        if (isset($cart->additional[self::KEY])) {
            return;
        }
        $choice = self::choice();
        if (!$choice['on'] || $this->fee() <= 0) {
            return;
        }

        $line = new stdClass();
        $line->name = $this->title();
        $line->value = $choice['notes'];
        $line->price_currency_id = !empty($cart->cart_currency_id) ? (int) $cart->cart_currency_id : hikashop_getCurrency();
        $line->price_value = $this->fee();
        $line->price_value_with_tax = $this->fee();
        if (!isset($cart->additional) || !is_array($cart->additional)) {
            $cart->additional = [];
        }
        $cart->additional[self::KEY] = $line;
    }

    public function onCheckoutStepDisplay($layoutName, &$html, &$view, $pos = null, $options = null)
    {
        if ($layoutName !== self::BLOCK) {
            return;
        }

        $choice = self::choice();
        $fee = $this->fee();
        $title = $this->title();
        $step = (int) $view->step;
        $position = (int) $view->module_position;
        $ajax = !empty($view->ajax);
        $checkoutHelper = $view->checkoutHelper;

        $path = JPATH_THEMES . '/' . Factory::getApplication()->getTemplate() . '/plg_hikashop_amujtailoring/checkout.php';
        if (!is_file($path)) {
            $path = __DIR__ . '/tmpl/checkout.php';
        }

        ob_start();
        require $path;
        $html .= ob_get_clean();
    }

    /**
     * Ajax: the switch or the notes changed. Full submit (the confirm button): the posted switch and notes are
     * taken over and checked; a missing note keeps the customer on the page.
     */
    public function onAfterCheckoutStep($controllerName, &$go_back, $original_go_back, &$controller)
    {
        if ($controllerName !== self::BLOCK) {
            return true;
        }

        $input = Factory::getApplication()->getInput();
        $posted = $input->post->get('amuj_tailoring', null, 'raw');
        $notes = $input->post->get('amuj_tailoring_notes', null, 'raw');
        $before = self::choice();

        if ($posted !== null && $posted !== '') {
            $on = (string) $posted === '1';
            $this->saveChoice($on, $notes !== null ? $notes : $before['notes']);
        }
        $choice = self::choice();

        $isAjax = $input->getString('ajax', '0') !== '0';
        if ($isAjax || $choice['on'] !== $before['on']) {
            $this->refreshCart();
        }

        if (!$isAjax) {
            if ($choice['on'] !== $before['on']) {
                // The total changed with this submit: show it before the order is placed.
                $go_back = true;
                return true;
            }
            if ($choice['on'] && $choice['notes'] === '') {
                hikashopCheckoutHelper::get()->addMessage(self::BLOCK . '.notes', [
                    'msg' => 'توضیحات شخصی‌دوزی را وارد کنید، یا گزینه «درخواست شخصی‌دوزی» را خاموش کنید.',
                    'type' => 'error',
                ]);
                $go_back = true;
            }
        }

        return true;
    }

    protected function refreshCart()
    {
        if (hikashop_config()->get('checkout_legacy', 0)) {
            return;
        }
        $checkoutHelper = hikashopCheckoutHelper::get();
        $cart = $checkoutHelper->getCart();
        if (empty($cart->cart_id)) {
            return;
        }
        $cartId = (int) $cart->cart_id;
        $cartClass = hikashop_get('class.cart');
        $cartClass->get('reset_cache', $cartId);
        $cartClass->getFullCart($cartId);
        $cart = $checkoutHelper->getCart(true);
        $cartClass->save($cart);
        $eventParams = null;
        $checkoutHelper->addEvent('checkout.cart.updated', $eventParams);
    }

    /** Last guard: notes required, latest notes written into the order line. */
    public function onBeforeOrderCreate(&$order, &$do)
    {
        if (!Factory::getApplication()->isClient('site') || empty($order->cart)) {
            return;
        }
        $choice = self::choice();
        $hasLine = isset($order->cart->additional[self::KEY]);

        if ($hasLine && !$choice['on']) {
            unset($order->cart->additional[self::KEY]);
            return;
        }
        if (!$hasLine) {
            return;
        }
        if ($choice['notes'] === '') {
            Factory::getApplication()->enqueueMessage('توضیحات شخصی‌دوزی را وارد کنید.', 'error');
            $do = false;
            return;
        }
        $order->cart->additional[self::KEY]->value = $choice['notes'];
    }

    public function onAfterOrderCreate(&$order, &$send_email)
    {
        if (Factory::getApplication()->isClient('site')) {
            Factory::getApplication()->setUserState(self::STATE, null);
        }
    }
}
