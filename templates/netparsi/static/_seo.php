<?php

/**
 * Head tags for search engines and link previews, written by the template (index.php) for every page:
 * meta description, canonical link, Open Graph / Twitter card, and JSON-LD structured data.
 *
 * Pages add their own data before the template runs (component overrides):
 *   amuj_seo(['description' => ..., 'image' => ..., 'type' => 'product', 'schema' => [...], 'robots' => ..., 'canonical' => ...]);
 * Everything else falls back to the page title, the site description (global variable "site_description")
 * and the shop's share image.
 */

defined('_JEXEC') or die;
require_once __DIR__ . '/_social.php';

if (!function_exists('amuj_seo')) {

    /** Collect head data for this page (later calls add to / replace earlier values; 'schema' entries add up) */
    function amuj_seo(?array $data = null)
    {
        static $seo = ['schema' => []];
        if ($data !== null) {
            $schema = $data['schema'] ?? null;
            unset($data['schema']);
            $seo = array_merge($seo, array_filter($data, function ($v) { return $v !== null && $v !== ''; }));
            if ($schema) {
                $seo['schema'][] = $schema;
            }
        }

        return $seo;
    }

    /** Plain text for a meta description (no tags, one line, at most $max characters) */
    function amuj_seo_text($html, $max = 160)
    {
        $html = preg_replace('#</(?:p|li|div|h[1-6])\s*>|<br\s*/?>#i', ' ', (string) $html);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
        if (mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max - 1), ' ،,.') . '…';
        }

        return $text;
    }

    /** Absolute URL of a site path or URL */
    function amuj_seo_abs($url)
    {
        if ($url === '' || preg_match('#^https?://#', $url)) {
            return $url;
        }
        $base = \Joomla\CMS\Uri\Uri::getInstance()->toString(['scheme', 'host', 'port']);

        return $url[0] === '/' ? $base . $url : rtrim(\Joomla\CMS\Uri\Uri::root(), '/') . '/' . ltrim($url, '/');
    }

    /** Write the tags into the document (called once by index.php) */
    function amuj_seo_render(\Joomla\CMS\Document\HtmlDocument $doc)
    {
        $seo      = amuj_seo();
        $site     = \Joomla\CMS\Factory::getApplication()->get('sitename');
        $contact  = amuj_contact();
        $root     = rtrim(\Joomla\CMS\Uri\Uri::root(), '/') . '/';
        $title    = trim((string) $doc->getTitle()) ?: $site;
        $desc     = $seo['description'] ?? (trim((string) $doc->getDescription()) ?: amuj_seo_text(amuj_var('site_description',
            'گالری آموژ؛ فروشگاه لباس زنانه با کالکشن‌های مانتو، کت، پالتو و پیراهن. خرید آنلاین با ارسال به سراسر ایران و ۱۴ روز مهلت تعویض.')));
        $image    = amuj_seo_abs($seo['image'] ?? 'images/products/cream/1.jpg');
        $shareImage = amuj_social_image($image, JPATH_ROOT, $root);
        $image = $shareImage['url'];
        $shareTitle = $seo['title'] ?? $title;
        $current  = \Joomla\CMS\Uri\Uri::getInstance();
        $canonical = $seo['canonical'] ?? $current->toString(['scheme', 'host', 'port', 'path']);

        $doc->setGenerator('');
        $doc->setDescription($desc);
        if (!empty($seo['robots'])) {
            $doc->setMetaData('robots', $seo['robots']);
        }
        $robots = (string) $doc->getMetaData('robots');
        if (stripos($robots, 'noindex') === false || !empty($seo['canonical'])) {
            $doc->addHeadLink(htmlspecialchars(amuj_seo_abs($canonical)), 'canonical');
        }

        // Link previews (Telegram, WhatsApp, Instagram, X...)
        $og = [
            'og:site_name' => $site,
            'og:locale'    => 'fa_IR',
            'og:type'      => ($seo['type'] ?? '') === 'product' ? 'product' : 'website',
            'og:title'     => $shareTitle,
            'og:description' => $desc,
            'og:url'       => amuj_seo_abs($canonical),
            'og:image'     => $image,
            'og:image:secure_url' => str_starts_with($image, 'https://') ? $image : null,
            'og:image:type' => $shareImage['type'] ?? null,
            'og:image:width' => $shareImage['width'] ?? null,
            'og:image:height' => $shareImage['height'] ?? null,
            'og:image:alt' => $shareTitle,
        ];
        foreach ($seo['og'] ?? [] as $k => $v) {
            $og[$k] = $v;
        }
        foreach ($og as $property => $content) {
            if ($content !== '' && $content !== null) {
                $doc->setMetaData($property, (string) $content, 'property');
            }
        }
        $doc->setMetaData('twitter:card', 'summary_large_image');
        $doc->setMetaData('twitter:title', $shareTitle);
        $doc->setMetaData('twitter:description', $desc);
        $doc->setMetaData('twitter:image', $image);
        $doc->setMetaData('twitter:image:alt', $shareTitle);

        // Structured data: the shop on every page, plus the page's own (product, breadcrumb...)
        $graph = [[
            '@type'  => 'ClothingStore',
            '@id'    => $root . '#store',
            'name'   => $site,
            'url'    => $root,
            'logo'   => $root . 'images/amuj-logo-mail.png',
            'image'  => amuj_seo_abs('images/products/cream/1.jpg'),
            'telephone' => $contact['tel'] ?? '',
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => $contact['address'] ?? '', 'addressLocality' => 'تهران', 'addressCountry' => 'IR'],
            'sameAs' => array_values(array_filter([$contact['instagram'] ?? ''])),
        ], [
            '@type' => 'WebSite',
            '@id'   => $root . '#website',
            'url'   => $root,
            'name'  => $site,
            'inLanguage' => 'fa-IR',
            'publisher' => ['@id' => $root . '#store'],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $root . 'index.php?page=search&q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ]];
        foreach ($seo['schema'] as $node) {
            $graph[] = $node;
        }
        $doc->addCustomTag('<script type="application/ld+json">'
            . json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . '</script>');
    }

    /**
     * The one address of a product (canonical link, sitemap): under the "amuj-main" shop menu item of one of its
     * categories, a category section ("shop/categories/...") before collections and trends. Empty when none.
     */
    function amuj_product_url($productId)
    {
        static $shopItems = null;
        $app = \Joomla\CMS\Factory::getApplication();
        $db  = \Joomla\CMS\Factory::getDbo();
        if ($shopItems === null) {
            $shopItems = [];
            foreach ($app->getMenu('site')->getItems('menutype', 'amuj-main') as $item) {
                $hk  = (array) $item->getParams()->get('hk_product', []);
                $cat = (int) ($hk['selectparentlisting'] ?? 0);
                $rank = strpos($item->route, '/categories/') !== false ? 2 : 1;
                if ($item->type === 'component' && $cat && $rank > ($shopItems[$cat][1] ?? 0)) {
                    $shopItems[$cat] = [(int) $item->id, $rank];
                }
            }
        }
        $best = null;
        foreach ($db->setQuery('SELECT category_id FROM #__hikashop_product_category WHERE product_id = ' . (int) $productId . ' ORDER BY ordering')->loadColumn() as $cat) {
            $found = $shopItems[(int) $cat] ?? null;
            if ($found && (!$best || $found[1] > $best[1])) {
                $best = $found;
            }
        }
        if (!$best) {
            return '';
        }
        $alias = (string) $db->setQuery('SELECT product_alias FROM #__hikashop_product WHERE product_id = ' . (int) $productId)->loadResult();

        return \Joomla\CMS\Router\Route::_('index.php?option=com_hikashop&ctrl=product&task=show&cid=' . (int) $productId
            . ($alias !== '' ? '&name=' . $alias : '') . '&Itemid=' . $best[0]);
    }
}
