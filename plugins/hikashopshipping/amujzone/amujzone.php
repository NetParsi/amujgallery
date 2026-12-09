<?php
/**
 * Amuj shipping by area: a HikaShop shipping method that is offered only inside the courier cities
 * (e.g. motorbike courier, Tehran) or only outside them (e.g. Mahex for the other cities).
 *
 * Each method of this type picks its area in its own options. The courier cities are matched against
 * the city typed/chosen in the shipping address, inside the province named in "استان پیک". Before an
 * address exists every method of this type is shown; once it exists only the matching one is.
 * "پس‌کرایه" marks the method as paid on delivery: the template then shows "پس‌کرایه" instead of a price.
 */
defined('_JEXEC') or die('Restricted access');

class plgHikashopshippingAmujzone extends hikashopShippingPlugin
{
    public $multiple = true;
    public $name = 'amujzone';
    public $use_cache = false;

    public $pluginConfig = [
        'amuj_area' => ['منطقه ارسال', 'list', [
            'courier' => 'فقط شهرهای پیک (مثلاً تهران)',
            'outside' => 'همه شهرها به‌جز شهرهای پیک',
            'all'     => 'همه شهرها',
        ]],
        'amuj_province' => ['استان پیک', 'input'],
        'amuj_cities'   => ['شهرهای پیک (با ویرگول جدا کنید)', 'textarea'],
        'amuj_postpaid' => ['پس‌کرایه (هزینه هنگام تحویل)', 'boolean', '1'],
    ];

    public function getShippingDefaultValues(&$element)
    {
        $element->shipping_name = 'پیک موتوری تهران';
        $element->shipping_description = 'تحویل ۱ تا ۳ روز کاری — هزینه ارسال پس‌کرایه';
        $element->shipping_params->amuj_area = 'courier';
        $element->shipping_params->amuj_province = 'تهران';
        $element->shipping_params->amuj_cities = 'تهران';
        $element->shipping_params->amuj_postpaid = 1;
    }

    public function onShippingDisplay(&$order, &$dbrates, &$usable_rates, &$messages)
    {
        if (empty($dbrates)) {
            return false;
        }

        $place = $this->addressPlace($order);
        if ($place !== null) {
            $filtered = [];
            foreach ($dbrates as $k => $rate) {
                if ($rate->shipping_type === $this->name && !$this->rateMatches($rate, $place)) {
                    continue;
                }
                $filtered[$k] = $rate;
            }
            $dbrates_copy = $filtered;
            return parent::onShippingDisplay($order, $dbrates_copy, $usable_rates, $messages);
        }

        return parent::onShippingDisplay($order, $dbrates, $usable_rates, $messages);
    }

    /** ['province' => normalized province name, 'city' => normalized city] or null without an address. */
    protected function addressPlace($order)
    {
        $address = $order->shipping_address ?? null;
        if (empty($address) || !is_object($address)) {
            return null;
        }

        $city = self::normalize((string) ($address->address_city ?? ''));
        $state = $address->address_state ?? '';
        $province = '';
        if (is_object($state)) {
            $province = (string) ($state->zone_name ?? '');
            if ($province === '' && !empty($state->zone_namekey)) {
                $province = $this->zoneName((string) $state->zone_namekey);
            }
        } elseif (is_string($state) && $state !== '') {
            $province = $this->zoneName($state);
        }

        if ($city === '' && $province === '') {
            return null;
        }

        return ['province' => self::normalize($province), 'city' => $city];
    }

    protected function rateMatches($rate, array $place)
    {
        $params = $rate->shipping_params ?? null;
        $area = (string) ($params->amuj_area ?? 'all');
        if ($area === 'all') {
            return true;
        }

        $province = self::normalize((string) ($params->amuj_province ?? 'تهران'));
        $cities = array_filter(array_map([self::class, 'normalize'], preg_split('/[,،\n\r]+/u', (string) ($params->amuj_cities ?? 'تهران'))));

        $inCourier = ($province === '' || $place['province'] === '' || $place['province'] === $province)
            && in_array($place['city'], $cities, true);

        return $area === 'courier' ? $inCourier : !$inCourier;
    }

    protected function zoneName($namekey)
    {
        static $cache = [];
        if (!isset($cache[$namekey])) {
            $db = \Joomla\CMS\Factory::getDbo();
            $cache[$namekey] = (string) $db->setQuery('SELECT zone_name FROM ' . hikashop_table('zone')
                . ' WHERE zone_namekey = ' . $db->quote($namekey))->loadResult();
        }
        return $cache[$namekey];
    }

    /** Arabic/Persian letter variants, digits, ZWNJ and spaces folded so «تهران » == «تهران». */
    public static function normalize($text)
    {
        $text = str_replace(['ي', 'ى', 'ك', 'ة', 'أ', 'إ', "\u{200C}", "\u{200F}", "\u{200E}", 'ـ'], ['ی', 'ی', 'ک', 'ه', 'ا', 'ا', '', '', '', ''], (string) $text);
        $text = preg_replace('/\s+/u', '', $text);
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
