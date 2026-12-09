<?php
/**
 * Amuj order SMS to the store administrators (replaces mass action 5 «اطلاع رسانی مدیر»).
 *
 *  - paid:  the order reached a confirmed status on the site (online payment callback, full wallet payment).
 *           Confirmations made by hand in the back end send nothing (the administrator did it).
 *  - card:  a card-to-card (bank transfer) order was placed; the store has to check the deposit.
 *
 * Reliability, compared with the mass action:
 *  - one SMS per order and kind: a row in #__amuj_order_sms is claimed before sending, so callbacks that
 *    run twice, or a later status change, never send again;
 *  - every error is caught and logged (administrator/logs/amuj-order-sms.php); checkout and the payment
 *    callback are never interrupted;
 *  - short network timeouts; REST web service of payamak-panel first, its SOAP service as a fallback;
 *  - several administrator numbers (comma, space or new line), Persian digits and +98 accepted;
 *  - independent of the customer SMS mass actions: a failure there does not stop this one.
 *
 * Panel credentials: this plugin's options, otherwise those of the SMS login (com_auth), otherwise the
 * global variables sms_panel_username / sms_panel_password. Numbers: this plugin, otherwise global "admins".
 */
defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;

class plgHikashopAmujordersms extends CMSPlugin
{
    const REST_URL = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';
    const SOAP_URL = 'http://api.payamak-panel.com/post/Send.asmx?wsdl';

    protected static $logReady = false;

    public function onAfterOrderCreate(&$order, &$send_email)
    {
        $this->safely(function () use ($order) {
            $full = $this->loadOrder($order);
            if (!$full) {
                return;
            }
            if (in_array((string) $full->order_payment_method, $this->cardMethods(), true)) {
                $this->notify('card', $full);
            }
            if ($this->isConfirmed($full->order_status) && !$this->byAdministrator()) {
                $this->notify('paid', $full);
            }
        });
    }

    public function onAfterOrderUpdate(&$order, &$send_email)
    {
        if (empty($order->order_status) || !$this->isConfirmed($order->order_status)) {
            return;
        }
        $old = $order->old->order_status ?? null;
        if ($old !== null && $this->isConfirmed($old)) {
            return;
        }
        if ($this->byAdministrator()) {
            return;
        }
        $this->safely(function () use ($order) {
            $full = $this->loadOrder($order);
            if ($full && $this->isConfirmed($full->order_status)) {
                $this->notify('paid', $full);
            }
        });
    }

    /**
     * Test from a browser signed in as Super User:
     * index.php?option=com_ajax&group=hikashop&plugin=amujordersms&format=json&kind=paid|card&order_id=N&{token}=1
     * Sends (or logs, in test mode) the message of the order without the once-per-order guard.
     */
    public function onAjaxAmujordersms()
    {
        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.admin') || !Session::checkToken('get')) {
            throw new \RuntimeException('Forbidden', 403);
        }
        $kind = $app->getInput()->getCmd('kind', 'paid') === 'card' ? 'card' : 'paid';
        $orderId = $app->getInput()->getInt('order_id', 0);
        if (!$orderId) {
            $orderId = (int) Factory::getDbo()->setQuery('SELECT MAX(order_id) FROM ' . hikashop_table('order') . " WHERE order_type = 'sale'")->loadResult();
        }
        $order = new stdClass();
        $order->order_id = $orderId;
        $full = $this->loadOrder($order);
        if (!$full) {
            return ['ok' => false, 'error' => 'order not found'];
        }
        return $this->send($kind, $full);
    }

    /* ---------------------------------------------------------------- rules */

    protected function cardMethods()
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->params->get('card_methods', 'banktransfer')))));
    }

    protected function isConfirmed($status)
    {
        $config = hikashop_config();
        $list = array_filter(array_map('trim', explode(',', (string) $this->params->get('paid_statuses', ''))));
        if (!$list) {
            $list = [(string) $config->get('order_confirmed_status', 'confirmed')];
        }
        return in_array((string) $status, $list, true);
    }

    protected function byAdministrator()
    {
        return Factory::getApplication()->isClient('administrator') && (int) $this->params->get('skip_backend', 1) === 1;
    }

    /* ---------------------------------------------------------------- sending */

    protected function notify($kind, $order)
    {
        if (!$this->bodyId($kind)) {
            return;
        }
        if (!$this->claim((int) $order->order_id, $kind)) {
            return; // already sent (or being sent) for this order
        }
        $result = $this->send($kind, $order);
        $this->record((int) $order->order_id, $kind, $result);
    }

    /** @return array ['ok' => bool, 'sent' => [number => result], 'error' => string] */
    protected function send($kind, $order)
    {
        $bodyId = $this->bodyId($kind);
        $numbers = $this->adminNumbers();
        [$user, $pass] = $this->credentials();

        if (!$bodyId || !$numbers || $user === '' || $pass === '') {
            $error = 'تنظیمات ناقص: ' . implode('، ', array_filter([
                !$bodyId ? 'bodyId' : '', !$numbers ? 'شماره مدیر' : '', $user === '' || $pass === '' ? 'نام کاربری/رمز پنل' : '',
            ]));
            $this->log("order {$order->order_id} {$kind}: {$error}", Log::WARNING);
            return ['ok' => false, 'error' => $error, 'sent' => []];
        }

        $args = $this->arguments($kind, $order);
        $sent = [];
        $ok = false;
        foreach ($numbers as $to) {
            if ((int) $this->params->get('test_mode', 0) === 1) {
                $sent[$to] = 'test-mode';
                $this->log("TEST order {$order->order_id} {$kind} to {$to} body {$bodyId}: " . implode(' | ', $args));
                $ok = true;
                continue;
            }
            $res = $this->sendOne($user, $pass, $to, $bodyId, $args);
            $sent[$to] = $res['detail'];
            $ok = $ok || $res['ok'];
            $this->log("order {$order->order_id} {$kind} to {$to}: " . ($res['ok'] ? 'OK ' : 'FAILED ') . $res['detail'], $res['ok'] ? Log::INFO : Log::ERROR);
        }

        return ['ok' => $ok, 'sent' => $sent, 'error' => $ok ? '' : 'ارسال ناموفق'];
    }

    /** REST first, SOAP if REST could not be reached or answered with an unknown error. */
    protected function sendOne($user, $pass, $to, $bodyId, array $args)
    {
        $rest = $this->sendRest($user, $pass, $to, $bodyId, $args);
        if ($rest['ok'] || !empty($rest['final'])) {
            return $rest;
        }
        $soap = $this->sendSoap($user, $pass, $to, $bodyId, $args);
        if (!$soap['ok']) {
            $soap['detail'] = 'rest: ' . $rest['detail'] . ' / soap: ' . $soap['detail'];
        }
        return $soap;
    }

    protected function sendRest($user, $pass, $to, $bodyId, array $args)
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'detail' => 'curl missing'];
        }
        $text = implode(';', array_map(function ($a) {
            return str_replace(';', '،', $a);
        }, $args));
        $ch = curl_init(self::REST_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => $pass, 'to' => $to, 'bodyId' => $bodyId, 'text' => $text]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code >= 500 || $code === 0) {
            return ['ok' => false, 'detail' => 'http ' . $code . ' ' . $err];
        }
        $json = json_decode((string) $body);
        if (!is_object($json)) {
            return ['ok' => false, 'detail' => 'http ' . $code . ' ' . mb_substr(strip_tags((string) $body), 0, 120)];
        }
        $value = (string) ($json->Value ?? '');
        $ok = (int) ($json->RetStatus ?? 0) === 1 && strlen($value) > 5;
        // A clear answer from the panel (wrong credentials, credit, bodyId) is final: SOAP would say the same.
        return ['ok' => $ok, 'final' => true, 'detail' => 'status ' . ($json->RetStatus ?? '?') . ' ' . ($json->StrRetStatus ?? '') . ' value ' . $value];
    }

    protected function sendSoap($user, $pass, $to, $bodyId, array $args)
    {
        if (!class_exists('SoapClient')) {
            return ['ok' => false, 'detail' => 'soap missing'];
        }
        $timeout = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', '10');
        try {
            $client = new SoapClient(self::SOAP_URL, ['encoding' => 'UTF-8', 'connection_timeout' => 5, 'exceptions' => true, 'cache_wsdl' => WSDL_CACHE_DISK]);
            $res = $client->SendByBaseNumber([
                'username' => $user, 'password' => $pass, 'text' => array_values($args), 'to' => $to, 'bodyId' => (int) $bodyId,
            ]);
            $value = (string) ($res->SendByBaseNumberResult ?? '');
            return ['ok' => strlen($value) > 5, 'detail' => 'result ' . $value];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => get_class($e) . ' ' . $e->getMessage()];
        } finally {
            ini_set('default_socket_timeout', (string) $timeout);
        }
    }

    /* ---------------------------------------------------------------- message */

    protected function arguments($kind, $order)
    {
        $default = $kind === 'card' ? '{order_number};{total};{customer} - {mobile}' : '{date};{total};{customer} - {mobile}';
        $template = trim((string) $this->params->get($kind . '_args', '')) ?: $default;
        $vars = $this->variables($order);
        $args = [];
        foreach (explode(';', $template) as $part) {
            $args[] = trim(strtr($part, $vars));
        }
        return $args;
    }

    protected function variables($order)
    {
        $customer = $order->customer ?? null;
        $address = $order->billing_address ?? $order->shipping_address ?? null;
        $name = trim((string) ($customer->name ?? ''));
        if ($name === '' && $address) {
            $name = trim(($address->address_firstname ?? '') . ' ' . ($address->address_lastname ?? ''));
        }
        $mobile = (string) ($customer->username ?? '');
        if (!preg_match('/^0?9\d{9}$/', self::digits($mobile)) && $address && !empty($address->address_telephone)) {
            $mobile = (string) $address->address_telephone;
        }
        $created = (int) ($order->order_created ?? time());

        $payment = (string) ($order->payment->payment_name ?? $order->order_payment_method ?? '');
        $shipping = '';
        if (!empty($order->shippings)) {
            $shipping = implode('، ', array_map(function ($s) {
                return (string) ($s->shipping_name ?? '');
            }, (array) $order->shippings));
        }
        $tailoring = 'ندارد';
        foreach ((array) ($order->additional ?? []) as $add) {
            $p = is_string($add->order_product_params ?? null) ? json_decode($add->order_product_params) : ($add->order_product_params ?? null);
            if (!empty($p->additional_key) && $p->additional_key === 'amujtailoring') {
                $tailoring = 'دارد';
            }
        }

        return [
            '{order_number}' => (string) $order->order_number,
            '{order_id}'     => (string) $order->order_id,
            '{date}'         => HTMLHelper::_('date', $created, 'd M Y'),
            '{time}'         => HTMLHelper::_('date', $created, 'H:i'),
            '{total}'        => number_format((float) $order->order_full_price) . ' تومان',
            '{customer}'     => $name !== '' ? $name : 'مشتری',
            '{mobile}'       => $mobile,
            '{payment}'      => strip_tags($payment),
            '{shipping}'     => strip_tags($shipping),
            '{tailoring}'    => $tailoring,
        ];
    }

    /* ---------------------------------------------------------------- settings */

    protected function bodyId($kind)
    {
        $id = trim((string) $this->params->get($kind . '_body_id', ''));
        if ($id === '' && $kind === 'paid') {
            $id = trim((string) $this->globalVar('sms_admins'));
        }
        return ctype_digit($id) ? $id : '';
    }

    protected function adminNumbers()
    {
        $raw = trim((string) $this->params->get('admins', ''));
        if ($raw === '') {
            $raw = (string) $this->globalVar('admins');
        }
        $numbers = [];
        foreach (preg_split('/[\s,،;]+/u', self::digits($raw)) as $n) {
            $n = preg_replace('/\D/', '', $n);
            if (strpos($n, '0098') === 0) {
                $n = '0' . substr($n, 4);
            } elseif (strpos($n, '98') === 0 && strlen($n) === 12) {
                $n = '0' . substr($n, 2);
            } elseif (strlen($n) === 10 && $n[0] === '9') {
                $n = '0' . $n;
            }
            if (preg_match('/^09\d{9}$/', $n)) {
                $numbers[$n] = $n;
            }
        }
        return array_values($numbers);
    }

    protected function credentials()
    {
        $user = trim((string) $this->params->get('username', ''));
        $pass = (string) $this->params->get('password', '');
        if ($user === '' || $pass === '') {
            $auth = ComponentHelper::isInstalled('com_auth') ? ComponentHelper::getParams('com_auth') : null;
            if ($auth && $auth->get('username') && $auth->get('password')) {
                $user = trim((string) $auth->get('username'));
                $pass = (string) $auth->get('password');
            }
        }
        if ($user === '' || $pass === '') {
            $user = trim((string) $this->globalVar('sms_panel_username'));
            $pass = (string) $this->globalVar('sms_panel_password');
        }
        return [$user, $pass];
    }

    protected function globalVar($key)
    {
        $file = JPATH_ADMINISTRATOR . '/components/com_globalvars/helpers/globalvars.php';
        if (!is_file($file)) {
            return '';
        }
        require_once $file;
        try {
            return class_exists('GlobalVarsHelper') ? (string) GlobalVarsHelper::get($key) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /* ---------------------------------------------------------------- storage */

    protected function loadOrder($order)
    {
        $id = (int) ($order->order_id ?? 0);
        if (!$id) {
            return null;
        }
        $orderClass = hikashop_get('class.order');
        $full = $orderClass->loadFullOrder($id, true, false);
        if (empty($full) || ($full->order_type ?? 'sale') !== 'sale') {
            return null;
        }
        if (empty($full->customer) && !empty($full->order_user_id)) {
            $full->customer = hikashop_get('class.user')->get((int) $full->order_user_id);
        }
        return $full;
    }

    protected function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        Factory::getDbo()->setQuery('CREATE TABLE IF NOT EXISTS `#__amuj_order_sms` (
            `order_id` INT UNSIGNED NOT NULL,
            `kind` VARCHAR(20) NOT NULL,
            `created` DATETIME NOT NULL,
            `ok` TINYINT(1) NOT NULL DEFAULT 0,
            `result` TEXT NULL,
            PRIMARY KEY (`order_id`, `kind`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $done = true;
    }

    /** True when this call reserved the (order, kind) pair; false when it was sent before. */
    protected function claim($orderId, $kind)
    {
        $this->ensureTable();
        $db = Factory::getDbo();
        $db->setQuery('INSERT IGNORE INTO `#__amuj_order_sms` (order_id, kind, created, ok) VALUES ('
            . (int) $orderId . ', ' . $db->quote($kind) . ', ' . $db->quote(Factory::getDate()->toSql()) . ', 0)')->execute();
        return $db->getAffectedRows() > 0;
    }

    protected function record($orderId, $kind, array $result)
    {
        $db = Factory::getDbo();
        $db->setQuery('UPDATE `#__amuj_order_sms` SET ok = ' . (!empty($result['ok']) ? 1 : 0) . ', result = '
            . $db->quote(json_encode($result, JSON_UNESCAPED_UNICODE)) . ' WHERE order_id = ' . (int) $orderId . ' AND kind = ' . $db->quote($kind))->execute();
    }

    /* ---------------------------------------------------------------- helpers */

    protected function safely(callable $fn)
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->log(get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), Log::ERROR);
        }
    }

    protected function log($message, $priority = Log::INFO)
    {
        if (!self::$logReady) {
            Log::addLogger(['text_file' => 'amuj-order-sms.php'], Log::ALL, ['amujordersms']);
            self::$logReady = true;
        }
        Log::add($message, $priority, 'amujordersms');
    }

    public static function digits($text)
    {
        return strtr((string) $text, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }
}
