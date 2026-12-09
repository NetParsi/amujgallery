<?php
/** Run with PHP CLI; no database or external requests. Which amujzone shipping method fits which address. */
define('_JEXEC', 1);
class hikashopShippingPlugin
{
}
require dirname(__DIR__) . '/plugins/hikashopshipping/amujzone/amujzone.php';

/** Exposes the protected matching rule; zone names come from a fixed list instead of the database. */
class AmujzoneProbe extends plgHikashopshippingAmujzone
{
    public function __construct()
    {
    }

    public function place($city, $state)
    {
        $order = new stdClass();
        $order->shipping_address = (object) ['address_city' => $city, 'address_state' => $state];
        return $this->addressPlace($order);
    }

    public function fits($area, $place, $cities = 'تهران', $province = 'تهران')
    {
        $rate = (object) ['shipping_params' => (object) ['amuj_area' => $area, 'amuj_cities' => $cities, 'amuj_province' => $province]];
        return $this->rateMatches($rate, $place);
    }

    protected function zoneName($namekey)
    {
        return ['state_tehran' => 'تهران', 'state_fars' => 'فارس', 'state_alborz' => 'البرز'][$namekey] ?? '';
    }
}

$z = new AmujzoneProbe();
$tehran = $z->place('تهران', 'state_tehran');
$tehranArabicYe = $z->place(' تهران ', 'state_tehran');
$shahriar = $z->place('شهریار', 'state_tehran');
$jahrom = $z->place('جهرم', 'state_fars');
$karaj = $z->place('کرج', 'state_alborz');
$objState = $z->place('تهران', (object) ['zone_namekey' => 'state_tehran', 'zone_name' => 'تهران']);

$cases = [
    [$z->fits('courier', $tehran), true],
    [$z->fits('outside', $tehran), false],
    [$z->fits('courier', $tehranArabicYe), true],
    [$z->fits('courier', $objState), true],
    [$z->fits('courier', $shahriar), false],
    [$z->fits('outside', $shahriar), true],
    [$z->fits('courier', $jahrom), false],
    [$z->fits('outside', $jahrom), true],
    [$z->fits('outside', $karaj), true],
    [$z->fits('all', $jahrom), true],
    [$z->fits('courier', $shahriar, 'تهران، شهریار'), true],
    [$z->place('', ''), null],
    [plgHikashopshippingAmujzone::normalize('تهران‌ي ك'), plgHikashopshippingAmujzone::normalize('تهرانی ک')],
];

$failed = 0;
foreach ($cases as $i => [$actual, $expected]) {
    if ($actual !== $expected) {
        $failed++;
        fwrite(STDERR, 'Case ' . ($i + 1) . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL);
    }
}
if ($failed) {
    exit(1);
}
echo count($cases) . " shipping area checks passed.\n";
