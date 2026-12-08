<?php

namespace GShoppingFlux\Traits;

use Address;
use Carrier;
use Category;
use Configuration;
use Country;
use Currency;
use Db;
use Exception;
use GShoppingFlux\ArrayHelper;
use GShoppingFlux\GCategories;
use GShoppingFlux\GLangAndCurrency;
use Image;
use Language;
use Manufacturer;
use Product;
use ProductSupplier;
use RuntimeException;
use Shop;
use StockAvailable;
use Supplier;
use Tax;
use Tools;
use Validate;

/**
 * GShoppingFlux feed generation engine: builds the standard and local
 * inventory Google Shopping XML feeds, one <item> at a time.
 *
 * @package GShoppingFlux
 * @copyright 2014-2026 Google Shopping Flux Contributors
 * @license Apache License 2.0
 */
trait FeedGeneratorTrait
{
    private function getPriceDisplayPrecision()
    {
        if (defined('PS_PRICE_DISPLAY_PRECISION')) {
            return (int) PS_PRICE_DISPLAY_PRECISION;
        }
        // Note: Configuration::get signature is (key, id_lang, id_shop_group, id_shop, default)
        // The 5th argument is the default, not the 2nd — so we must check the result
        // explicitly and fall back to 2 (standard currency precision) when unset.
        $value = Configuration::get('PS_PRICE_DISPLAY_PRECISION');
        if ($value === false || $value === null || $value === '') {
            return 2;
        }
        return (int) $value;
    }
    /**
     * Encode URL for XML output
     *
     * Properly encodes URL components while preserving structure.
     * Handles special characters and internationalized domain names.
     *
     * @param string $url URL to encode
     * @return string Properly encoded URL
     */
    private function linkencode($url)
    {
        // Parse URL into components
        $components = parse_url($url);

        // Handle scheme
        if (!empty($components['scheme'])) {
            $components['scheme'] .= '://';
        }

        // Handle authentication
        if (!empty($components['pass']) && !empty($components['user'])) {
            $components['user'] .= ':';
            $components['pass'] = rawurlencode($components['pass']) . '@';
        } elseif (!empty($components['user'])) {
            $components['user'] .= '@';
        } else {
            $components['user'] = '';
            $components['pass'] = '';
        }

        // Handle host and port
        if (!empty($components['port']) && !empty($components['host'])) {
            $components['host'] = $components['host'] . ':';
        } elseif (empty($components['host'])) {
            $components['host'] = '';
            $components['port'] = '';
        } elseif (empty($components['port'])) {
            $components['port'] = '';
        }

        // Handle path encoding
        if (!empty($components['path'])) {
            $path_parts = [];
            $path_tokens = explode('/', trim($components['path'], '/'));
            foreach ($path_tokens as $token) {
                $path_parts[] = rawurlencode($token);
            }
            $components['path'] = '/' . implode('/', $path_parts);
        }

        // Handle query string
        if (!empty($components['query'])) {
            $components['query'] = '?' . $components['query'];
        } else {
            $components['query'] = '';
        }

        // Handle fragment
        if (!empty($components['fragment'])) {
            $components['fragment'] = '#' . $components['fragment'];
        } else {
            $components['fragment'] = '';
        }

        return implode('', [
            $components['scheme'],
            $components['user'],
            $components['pass'],
            $components['host'],
            $components['port'],
            $components['path'],
            $components['query'],
            $components['fragment']
        ]);
    }
    /**
     * Remove HTML tags and clean whitespace
     *
     * Strips HTML/XML tags and normalizes whitespace for text export.
     * Useful for cleaning product descriptions for XML feed.
     *
     * @param string $string Input string with potential HTML
     * @return string Cleaned string
     */
    private function rip_tags($string)
    {
        // A NULL source column (e.g. an empty meta_description) must not
        // reach preg_replace()/str_replace()/trim() as null: deprecated
        // since PHP 8.1 for non-nullable internal function parameters.
        $string = (string) $string;

        // Remove HTML/XML tags
        $string = preg_replace('/<[^>]*>/', ' ', $string);

        // Remove control characters
        $string = str_replace("\r", '', $string);
        $string = str_replace("\n", ' ', $string);
        $string = str_replace("\t", ' ', $string);

        // Normalize multiple spaces to single space
        $string = trim(preg_replace('/ {2,}/', ' ', $string));

        return $string;
    }

    /**
     * Escape a string so it cannot prematurely close a CDATA section.
     *
     * A literal "]]>" inside product/review data would otherwise terminate
     * the enclosing <![CDATA[ ... ]]> block early and let raw markup leak
     * into the feed, so every "]]>" sequence is split across two CDATA
     * sections using the standard XML escaping trick.
     */
    private function cdataSafe($string)
    {
        return str_replace(']]>', ']]]]><![CDATA[>', (string) $string);
    }

    /**
     * Truncate $string to at most $limit characters, snapping back to the
     * last space in the truncated result so the cut doesn't land mid-word.
     *
     * If the truncated prefix has no space to snap to, the hard cut at
     * $limit is kept as-is: strrpos() returning false must never be fed
     * straight back into substr()'s length argument, since false casts to
     * 0 there and silently produces an empty string.
     *
     * @param string $string
     * @param int $limit
     * @return string $string unchanged if already within $limit
     */
    private function truncateAtWordBoundary($string, $limit)
    {
        if (Tools::strlen($string) <= $limit) {
            return $string;
        }

        $truncated = Tools::substr($string, 0, $limit - 1);
        $pos = strrpos($truncated, ' ');

        return $pos !== false ? Tools::substr($truncated, 0, $pos) : $truncated;
    }

    private function generateXMLFiles($lang_id, $shop_id, $shop_group_id, $local_inventory = false, $reviews = false)
    {
        try {
            if (isset($lang_id) && $lang_id != 0) {
                $count = $this->generateLangFileList($lang_id, $shop_id, $local_inventory);
                $languages = GLangAndCurrency::getLangCurrencies($lang_id, $shop_id);
            } else {
                $count = $this->generateShopFileList($shop_id, $local_inventory, $reviews);
                $languages = GLangAndCurrency::getAllLangCurrencies(1, (int) $shop_id);
                if ($reviews) {
                    if (Configuration::get('GS_GEN_FILE_IN_ROOT', 0, $shop_group_id, $shop_id) == 1) {
                        $get_file_url = $this->uri . $this->_getOutputFileName(0, 0, $shop_id, $local_inventory, $reviews);
                    } else {
                        $get_file_url = $this->uri . 'modules/' . $this->name . '/export/' . $this->_getOutputFileName(0, 0, $shop_id, $local_inventory, $reviews);
                    }
                    $this->confirm .= '<br /> <a href="' . $get_file_url . '" target="_blank">' . $get_file_url . '</a> : ' . $count['nb_reviews'] . ' ' . $this->l('reviews exported');
                    $this->_html .= $this->displayConfirmation(html_entity_decode($this->confirm));

                    return;
                }
            }
        } catch (RuntimeException $e) {
            // Surfaced from generateFile()/generateReviewsFile() when the
            // export file couldn't be opened for writing (e.g. export/ not
            // writable): show it as an admin error instead of a fatal one.
            $this->_html .= $this->displayError($e->getMessage());

            return;
        }

        foreach ($languages as $i => $lang) {
            $currencies = ArrayHelper::safeExplode($lang['id_currency']);
            foreach ($currencies as $curr) {
                $currency = new Currency($curr);
                if (Configuration::get('GS_GEN_FILE_IN_ROOT', 0, $shop_group_id, $shop_id) == 1) {
                    $get_file_url = $this->uri . $this->_getOutputFileName($lang['iso_code'], $currency->iso_code, $shop_id, $local_inventory);
                } else {
                    $get_file_url = $this->uri . 'modules/' . $this->name . '/export/' . $this->_getOutputFileName($lang['iso_code'], $currency->iso_code, $shop_id, $local_inventory);
                }

                $this->confirm .= '<br /> <a href="' . $get_file_url . '" target="_blank">' . $get_file_url . '</a> : ' . ($count[$i]['nb_products'] - $count[$i]['nb_combinations']) . ' ' . $this->l('products exported');

                if ($count[$i]['nb_combinations'] > 0) {
                    $this->confirm .= ': ' . $count[$i]['nb_prod_w_attr'] . ' ' . $this->l('products with attributes');
                    $this->confirm .= ', ' . $count[$i]['nb_combinations'] . ' ' . $this->l('attributes combinations');
                    $this->confirm .= '.<br/> ' . $this->l('Total') . ': ' . $count[$i]['nb_products'] . ' ' . $this->l('exported products');

                    if ($count[$i]['non_exported_products'] > 0) {
                        $this->confirm .= ', ' . $this->l('and') . ' ' . $count[$i]['non_exported_products'] . ' ' . $this->l('not-exported products (non-available)');
                    }
                    $this->confirm .= '.';
                } else {
                    $this->confirm .= '.';
                }
            }
        }
        $this->_html .= $this->displayConfirmation(html_entity_decode($this->confirm));

        return;
    }
    /**
     * Get Google category values with inheritance
     *
     * Retrieves Google Shopping configuration for all categories with inheritance logic.
     * If a category has no specific value set, inherits from parent category up to root.
     * Also applies module-level default values if category inheritance finds nothing.
     *
     * Populates $this->categories_values array used during XML generation.
     *
     * @param int $id_lang Language ID for configuration retrieval
     * @param int $id_shop Shop ID to scope configuration
     * @return void Populates $this->categories_values property with inherited values
     */
    public function getGCategValues($id_lang, $id_shop)
    {
        // Get categories' export values, or it's parents ones :
        // Matching Google category, condition, availability, gender, age_group...
        $sql = 'SELECT k.*, g.*, gl.*
		FROM ' . _DB_PREFIX_ . 'category k
		LEFT JOIN ' . _DB_PREFIX_ . 'gshoppingflux g ON (g.id_gcategory=k.id_category AND g.id_shop=' . $id_shop . ')
		LEFT JOIN ' . _DB_PREFIX_ . 'gshoppingflux_lang gl ON (gl.id_gcategory=k.id_category AND gl.id_lang = ' . (int) $id_lang . ' AND gl.id_shop=' . (int) $id_shop . ')
		WHERE g.id_shop = ' . (int) $id_shop;

        $ret = Db::getInstance()->executeS($sql);
        $shop = new Shop($id_shop);
        $root = Category::getRootCategory($id_lang, $shop);

        foreach ($ret as $cat) {
            $parent_id = $cat['id_category'];
            $gcategory = $cat['gcategory'];
            $condition = $cat['condition'];
            $availability = $cat['availability'];
            $gender = $cat['gender'];
            $age_group = $cat['age_group'];
            $color = $cat['color'];
            $material = $cat['material'];
            $pattern = $cat['pattern'];
            $size = $cat['size'];
            $return_policy_label = isset($cat['return_policy_label']) ? $cat['return_policy_label'] : '';

            while ((empty($gcategory) || empty($condition) || empty($availability) || empty($gender) || empty($age_group) || empty($color) || empty($material) || empty($pattern) || empty($size) || $return_policy_label === '') && $parent_id >= $root->id_category) {
                $parentsql = $sql . ' AND k.id_category = ' . $parent_id . ';';
                $parentret = Db::getInstance()->executeS($parentsql);

                if (!count($parentret)) {
                    break;
                }

                foreach ($parentret as $parentcat) {
                    $parent_id = $parentcat['id_parent'];
                    if (empty($gcategory)) {
                        $gcategory = $parentcat['gcategory'];
                    }
                    if (empty($condition)) {
                        $condition = $parentcat['condition'];
                    }
                    if (empty($availability)) {
                        $availability = $parentcat['availability'];
                    }
                    if (empty($gender)) {
                        $gender = $parentcat['gender'];
                    }
                    if (empty($age_group)) {
                        $age_group = $parentcat['age_group'];
                    }
                    if (empty($color)) {
                        $color = $parentcat['color'];
                    }
                    if (empty($material)) {
                        $material = $parentcat['material'];
                    }
                    if (empty($pattern)) {
                        $pattern = $parentcat['pattern'];
                    }
                    if (empty($size)) {
                        $size = $parentcat['size'];
                    }
                    if ($return_policy_label === '' && isset($parentcat['return_policy_label'])) {
                        $return_policy_label = $parentcat['return_policy_label'];
                    }
                }
            }

            if (!$color && !empty($this->module_conf['color'])) {
                $color = $this->module_conf['color'];
            }
            if (!$material && !empty($this->module_conf['material'])) {
                $material = $this->module_conf['material'];
            }
            if (!$pattern && !empty($this->module_conf['pattern'])) {
                $pattern = $this->module_conf['pattern'];
            }
            if (!$size && !empty($this->module_conf['size'])) {
                $size = $this->module_conf['size'];
            }

            $this->categories_values[$cat['id_category']]['gcategory'] = html_entity_decode($gcategory);
            $this->categories_values[$cat['id_category']]['gcat_condition'] = $condition;
            $this->categories_values[$cat['id_category']]['gcat_avail'] = $availability;
            $this->categories_values[$cat['id_category']]['gcat_gender'] = $gender;
            $this->categories_values[$cat['id_category']]['gcat_age_group'] = $age_group;
            $this->categories_values[$cat['id_category']]['gcat_color'] = explode(';', $color);
            $this->categories_values[$cat['id_category']]['gcat_material'] = explode(';', $material);
            $this->categories_values[$cat['id_category']]['gcat_pattern'] = explode(';', $pattern);
            $this->categories_values[$cat['id_category']]['gcat_size'] = explode(';', $size);
            $this->categories_values[$cat['id_category']]['gcat_return_policy_label'] = (string) $return_policy_label;
        }
    }
    /**
     * Get output filename for export file
     *
     * Generates standardized filename for XML feed export files.
     * Filename includes optional prefix, file type, shop ID, language, and currency codes.
     * Format: [prefix_]googleshopping[-variant]-s{shop}[-{lang}][-{curr}].xml
     *
     * @param string $lang Language ISO code (2-char code like 'en', 'fr')
     * @param string $curr Currency ISO code (3-char code like 'USD', 'EUR')
     * @param int $shop Shop ID appended to filename
     * @param bool $local_inventory Include 'local-inventory' in filename (default: false)
     * @param bool $reviews Include 'reviews' in filename (default: false)
     * @return string Generated filename with extension
     */
    private function _getOutputFileName($lang, $curr, $shop, $local_inventory = false, $reviews = false)
    {
        $file_prefix = Configuration::get('GS_FILE_PREFIX', '', $this->context->shop->id_shop_group, $this->context->shop->id);
        // Strip anything that isn't a plain filename character: GS_FILE_PREFIX
        // is free text an employee can set, and it lands directly in the
        // path this method's caller opens for writing. Without this, a
        // prefix containing "/" or ".." could write the feed outside export/.
        $file_prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $file_prefix);

        return ($file_prefix ? $file_prefix . '_' : '') . 'googleshopping'
            . ($local_inventory ? '-local-inventory' : ($reviews ? '-reviews' : ''))
            . '-s' . $shop
            . (!empty($lang) ? '-' . $lang : '')
            . (!empty($curr) ? '-' . $curr : '')
            . '.xml';
    }
    /**
     * Get shop meta description
     *
     * Retrieves shop meta description from Prestashop meta configuration.
     * Used as shop description in XML feed header when generating product feeds.
     *
     * @param int $id_lang Language ID for description retrieval
     * @param int $id_shop Shop ID to scope description
     * @return string Shop meta description for homepage
     */
    public function getShopDescription($id_lang, $id_shop)
    {
        $ret = Db::getInstance()->executeS('
			SELECT ml.description
			FROM ' . _DB_PREFIX_ . 'meta_lang ml
			LEFT JOIN ' . _DB_PREFIX_ . 'meta m ON (m.id_meta = ml.id_meta)
			WHERE m.page="index"
				AND ml.id_shop = ' . (int) $id_shop . '
				AND ml.id_lang = ' . (int) $id_lang);

        return isset($ret[0]['description']) ? $ret[0]['description'] : '';
    }

    /**
     * Generate file lists for all shops
     *
     * Triggers XML feed generation for all shops configured in Prestashop.
     * Returns array of generation results for each shop.
     *
     * @return array Array of generation results indexed by shop ID
     */
    public function generateAllShopsFileList()
    {
        $ret = [];

        // Get all shops
        $shops = Shop::getShops(true, null, true);
        foreach ($shops as $i => $shop) {
            $ret[$i] = $this->generateShopFileList($shop);
        }

        return $ret;
    }

    /**
     * Generate file list for specific shop
     *
     * Generates XML feeds for all language-currency pairs in a specific shop.
     * Optionally generates local inventory or reviews feeds instead of standard feeds.
     *
     * @param int $id_shop Shop ID to generate files for
     * @param bool $local_inventory Generate local inventory feed instead (default: false)
     * @param bool $reviews Generate reviews feed instead (default: false)
     * @return array Array of generation results for each language-currency pair
     */
    public function generateShopFileList($id_shop, $local_inventory = false, $reviews = false)
    {
        if ($reviews) {
            return $this->generateReviewsFile($id_shop);
        }
        $ret = [];

        // Get all shop languages
        $languages = GLangAndCurrency::getAllLangCurrencies(1, (int) $id_shop);
        foreach ($languages as $i => $lang) {
            $currencies = explode(';', $lang['id_currency']);
            foreach ($currencies as $id_curr) {
                $ret[] = $this->generateFile($lang, $id_curr, $id_shop, $local_inventory);
            }
        }

        return $ret;
    }

    /**
     * Generate file list for specific language
     *
     * Generates XML feed for all currencies configured for a specific language in a shop.
     * Useful for regenerating feeds for only one language without regenerating all.
     *
     * @param int $id_lang Language ID to generate files for
     * @param int $id_shop Shop ID for feed scope
     * @param bool $local_inventory Generate local inventory feed instead (default: false)
     * @return array Array of generation results for each currency
     */
    public function generateLangFileList($id_lang, $id_shop, $local_inventory = false)
    {
        $ret = [];

        // Get all shop languages
        $languages = GLangAndCurrency::getLangCurrencies($id_lang, $id_shop);
        foreach ($languages as $i => $lang) {
            $currencies = explode(';', $lang['id_currency']);
            foreach ($currencies as $id_curr) {
                $ret[] = $this->generateFile($lang, $id_curr, $id_shop, $local_inventory);
            }
        }

        return $ret;
    }

    /**
     * Generate single XML product feed file
     *
     * Main method to generate a single XML feed file for a specific language-currency-shop combination.
     * Handles:
     * - XML structure and header generation
     * - Product filtering and sorting
     * - Attribute combination expansion (if enabled)
     * - Local inventory data (if local_inventory flag set)
     * - UTF-8 BOM addition
     * - File permission setting
     *
     * Iterates through all products and generates item XML using getItemXML() or getLocalInventoryItemXML().
     *
     * @param array $lang Language configuration array with id_lang and iso_code
     * @param int $id_curr Currency ID for pricing conversion
     * @param int $id_shop Shop ID for feed scope
     * @param bool $local_inventory Generate local inventory format instead (default: false)
     * @return array Generation statistics:
     *              - nb_products: Total products exported
     *              - nb_combinations: Total attribute combinations exported
     *              - nb_prod_w_attr: Products with attributes
     *              - non_exported_products: Skipped products (unavailable, etc)
     */

    /**
     * Build the RSS <channel> header (shop title/description/link/image/author)
     * shared by every <item> in the standard and local inventory feeds.
     */
    private function buildFeedHeaderXml($id_lang, $id_shop)
    {
        $xml = '<?xml version="1.0" encoding="' . self::CHARSET . '" ?>' . "\n";
        $xml .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n\n";
        $xml .= '<channel>' . "\n";
        // Shop name
        $xml .= '<title><![CDATA[' . $this->cdataSafe($this->shop->name) . ']]></title>' . "\n";
        // Shop description
        $xml .= '<description><![CDATA[' . $this->cdataSafe($this->getShopDescription($id_lang, $id_shop)) . ']]></description>' . "\n";
        // Header links and logo are those of the exported shop, not of the
        // shop the current (back office or CRON) request started in.
        $shop_url = $this->getShopDomainUrl();
        $shop_url = $shop_url !== '' ? $shop_url . $this->shop->physical_uri . $this->shop->virtual_uri : $this->uri;
        $logo = Configuration::get('PS_LOGO', null, (int) $this->shop->id_shop_group, (int) $id_shop);
        $xml .= '<link href="' . htmlspecialchars($shop_url, self::REPLACE_FLAGS, self::CHARSET, false) . '" rel="alternate" type="text/html"/>' . "\n";
        $xml .= '<image>' . "\n";
        $xml .= '<url>' . htmlspecialchars($this->rebaseMediaUrl($this->context->link->getMediaLink(_PS_IMG_ . $logo)), self::REPLACE_FLAGS, self::CHARSET, false) . '</url>' . "\n";
        $xml .= '<link>' . htmlspecialchars($shop_url, self::REPLACE_FLAGS, self::CHARSET, false) . '</link>' . "\n";
        $xml .= '</image>' . "\n";
        $xml .= '<modified>' . gmdate('Y-m-d\TH:i:s\Z') . '</modified>' . "\n";
        $xml .= '<author>' . "\n" . '<name>' . htmlspecialchars((string) Configuration::get('PS_SHOP_NAME', null, (int) $this->shop->id_shop_group, (int) $id_shop), self::REPLACE_FLAGS, self::CHARSET, false) . '</name>' . "\n" . '</author>' . "\n\n";

        return $xml;
    }

    private function generateFile($lang, $id_curr, $id_shop, $local_inventory = false)
    {
        $this->carriersByZoneCache = [];
        $this->carriersCache = [];
        $this->categoryNamesCache = [];
        // PrestaShop caches delivery prices and range checks per request
        // without the shop in the cache key, while the prices themselves can
        // be shop specific: start every file from a clean cache.
        $this->resetCarrierCache();

        $id_lang = (int) $lang['id_lang'];
        // Built once here and threaded through getItemXML()/
        // getLocalInventoryItemXML() below instead of each rebuilding its
        // own copy per item (they're identical for the whole file).
        $currency = new Currency($id_curr);
        $languages = Language::getLanguages();
        $tailleTabLang = count($languages);
        $this->shop = new Shop($id_shop);
        $root = Category::getRootCategory($id_lang, $this->shop);
        $this->id_root = $root->id_category;

        // Get module configuration for this shop
        $this->module_conf = array_merge($this->getConfigFieldsValues($id_shop), $this->getConfigLocalInventoryFieldsValues($id_shop));

        // Init categories special attributes :
        // Google's matching category, gender, age_group, color_group, material, pattern, size...
        $this->getGCategValues($id_lang, $id_shop);

        // Init file_path value
        if ($this->module_conf['gen_file_in_root']) {
            $generate_file_path = _PS_ROOT_DIR_ . '/' . $this->_getOutputFileName($lang['iso_code'], $currency->iso_code, $id_shop, $local_inventory);
        } else {
            $generate_file_path = _PS_MODULE_DIR_ . $this->name . '/export/' . $this->_getOutputFileName($lang['iso_code'], $currency->iso_code, $id_shop, $local_inventory);
        }

        if ($this->shop->name == 'Prestashop') {
            $this->shop->name = Configuration::get('PS_SHOP_NAME');
        }

        $xml = $this->buildFeedHeaderXml($id_lang, $id_shop);

        $googleshoppingfile = fopen($generate_file_path, 'w');
        if ($googleshoppingfile === false) {
            throw new RuntimeException('gshoppingflux: unable to open "' . $generate_file_path . '" for writing.');
        }

        // Add UTF-8 byte order mark
        fwrite($googleshoppingfile, pack('CCC', 0xEF, 0xBB, 0xBF));

        // File header
        fwrite($googleshoppingfile, $xml);

        // Shop specific product values (product_shop) override the product
        // table ones. The "tax included" flag is the one of the language/
        // currency pair being generated for this shop ($lang).
        $sql = 'SELECT DISTINCT p.*, ps.`available_for_order`, ps.`available_date`, ps.`on_sale`, ps.`condition`, ps.`wholesale_price`, '
            . 'pl.*, ps.id_category_default as category_default, gc.export, gl.* '
            . 'FROM ' . _DB_PREFIX_ . 'product p '
            . 'INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl ON pl.id_product = p.id_product '
            . 'INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON ps.id_product = p.id_product '
            . 'INNER JOIN ' . _DB_PREFIX_ . 'category c ON c.id_category = p.id_category_default '
            . 'INNER JOIN ' . _DB_PREFIX_ . 'gshoppingflux gc ON gc.id_gcategory = ps.id_category_default '
            . 'INNER JOIN ' . _DB_PREFIX_ . 'gshoppingflux_lang gl ON gl.id_gcategory = ps.id_category_default '
            . 'WHERE `p`.`price` >= 0 AND `c`.`active` = 1 AND `gc`.`export` = 1 '
            . 'AND `pl`.`id_lang` = ' . $id_lang . ' AND `gl`.`id_lang` = ' . $id_lang;

        // Multishops filter
        if (Configuration::get('PS_MULTISHOP_FEATURE_ACTIVE') && count(Shop::getShops(true, null, true)) > 1) {
            $sql .= ' AND `ps`.`active` = 1 AND `gc`.`id_shop` = ' . $id_shop . ' AND `pl`.`id_shop` = ' . $id_shop . ' AND `ps`.`id_shop` = ' . $id_shop . ' AND `gl`.`id_shop` = ' . $id_shop;
        } else {
            $sql .= ' AND `p`.`active` = 1';
        }

        // Check EAN13/UPC
        if ($this->module_conf['no_gtin'] != 1) {
            // The isbn column only exists since PrestaShop 1.7
            $gtin_isbn = !empty($this->module_conf['gtin_isbn']) && version_compare(_PS_VERSION_, '1.7.0.0', '>=');
            $sql .= ' AND ( (`p`.`ean13` != "" AND `p`.`ean13` != 0) OR (`p`.`upc` != "" AND `p`.`upc` != 0)'
                . ($gtin_isbn ? ' OR (`p`.`isbn` IS NOT NULL AND `p`.`isbn` != "")' : '')
                . ' )';
        }

        // Check BRAND
        if ($this->module_conf['no_brand'] != 1) {
            $sql .= ' AND `p`.`id_manufacturer` != "" AND `p`.`id_manufacturer` != 0';
        }

        $sql .= ' GROUP BY `p`.`id_product`;';
        $products = Db::getInstance()->executeS($sql);
        $this->nb_total_products = 0;
        $this->nb_not_exported_products = 0;
        $this->nb_combinations = 0;
        $this->nb_prd_w_attr = [];

        foreach ($products as $product) {
            $product['tax_included'] = isset($lang['tax_included']) ? (int) $lang['tax_included'] : 1;
            $p = new Product($product['id_product'], true, $id_lang, $id_shop, $this->context);

            $attributesResume = null;
            if ($this->module_conf['export_attributes'] == 1) {
                $attributesResume = $p->getAttributesResume($id_lang);
            }
            $product['gid'] = $product['id_product'];
            $product['color'] = '';
            $product['material'] = '';
            $product['pattern'] = '';
            $product['size'] = '';
            $product['variant_options'] = [];
            if ($attributesResume && $this->module_conf['export_attributes'] == 1) {
                $original_product = $product;
                $categories_value = $this->categories_values[$product['id_gcategory']];
                $combinum = 0;

                foreach ($attributesResume as $productCombination) {
                    $product = $original_product;
                    $attributes = $p->getAttributeCombinationsById($productCombination['id_product_attribute'], $id_lang);
                    // Reset before the loop: if $attributes comes back empty
                    // for this combination, $a must not keep the previous
                    // combination's row (it's read again below).
                    $a = [];
                    foreach ($attributes as $a) {
                        if (in_array($a['id_attribute_group'], $categories_value['gcat_color'])) {
                            $product['color'] = $a['attribute_name'];
                        }
                        if (in_array($a['id_attribute_group'], $categories_value['gcat_material'])) {
                            $product['material'] = $a['attribute_name'];
                        }
                        if (in_array($a['id_attribute_group'], $categories_value['gcat_pattern'])) {
                            $product['pattern'] = $a['attribute_name'];
                        }
                        if (in_array($a['id_attribute_group'], $categories_value['gcat_size'])) {
                            $product['size'] = $a['attribute_name'];
                        }
                        if (isset($a['group_name'], $a['attribute_name'])) {
                            $product['variant_options'][] = ['name' => $a['group_name'], 'value' => $a['attribute_name']];
                        }
                    }
                    ++$combinum;
                    $product['reference'] = (!empty($a['reference']) ? $a['reference'] : $product['reference']);
                    $product['ean13'] = (!empty($a['ean13']) ? $a['ean13'] : $product['ean13']);
                    $product['upc'] = (!empty($a['upc']) ? $a['upc'] : $product['upc']);
                    $product['supplier_reference'] = (!empty($a['supplier_reference']) ? $a['supplier_reference'] : $product['supplier_reference']);
                    // isbn (PS 1.7+) and mpn (PS 1.7.7+) may not exist at all on older versions
                    $product['isbn'] = (!empty($a['isbn']) ? $a['isbn'] : (isset($product['isbn']) ? $product['isbn'] : ''));
                    $product['mpn'] = (!empty($a['mpn']) ? $a['mpn'] : (isset($product['mpn']) ? $product['mpn'] : ''));
                    $product['wholesale_price'] = (!empty($a['wholesale_price']) && (float) $a['wholesale_price'] > 0 ? $a['wholesale_price'] : (isset($product['wholesale_price']) ? $product['wholesale_price'] : 0));
                    $product['available_date'] = (!empty($a['available_date']) && !$this->isEmptyDate($a['available_date']) ? $a['available_date'] : (isset($product['available_date']) ? $product['available_date'] : ''));
                    $product['weight'] += $a['weight'];
                    $product['item_group_id'] = $product['id_product'];
                    $product['gid'] = $product['id_product'] . '-' . $productCombination['id_product_attribute'];
                    if ($local_inventory) {
                        $xml_googleshopping = $this->getLocalInventoryItemXML($product, $lang, $p, $currency, $id_shop, $productCombination['id_product_attribute']);
                    } else {
                        $xml_googleshopping = $this->getItemXML($product, $lang, $p, $currency, $id_shop, $languages, $tailleTabLang, $productCombination['id_product_attribute']);
                    }
                    fwrite($googleshoppingfile, $xml_googleshopping);
                }
                unset($original_product);
            } else {
                if ($local_inventory) {
                    $xml_googleshopping = $this->getLocalInventoryItemXML($product, $lang, $p, $currency, $id_shop);
                } else {
                    $xml_googleshopping = $this->getItemXML($product, $lang, $p, $currency, $id_shop, $languages, $tailleTabLang);
                }
                fwrite($googleshoppingfile, $xml_googleshopping);
            }
        }

        $xml = '</channel>' . "\n" . '</rss>';
        fwrite($googleshoppingfile, $xml);
        fclose($googleshoppingfile);

        @chmod($generate_file_path, 0777);

        return [
            'nb_products' => $this->nb_total_products,
            'nb_combinations' => $this->nb_combinations,
            'nb_prod_w_attr' => count($this->nb_prd_w_attr),
            'non_exported_products' => $this->nb_not_exported_products,
        ];
    }
    /**
     * Build the <g:quantity>/<g:availability> XML for a product.
     *
     * Shared between the standard and local inventory feeds: uses the
     * mapped category's Google availability override when set, otherwise
     * derives it from PrestaShop's own stock/availability status.
     */
    private function buildAvailabilityXml($product, Product $p, $with_availability_date = false)
    {
        $xml = '';
        $category_override = !empty($this->categories_values[$product['category_default']]['gcat_avail']);

        if ($this->module_conf['quantity'] == 1 && $this->ps_stock_management && (!$category_override || $product['quantity'] > 0)) {
            $xml .= '<g:quantity>' . $product['quantity'] . '</g:quantity>' . "\n";
        }
        $availability = $this->getProductAvailability($product, $p);
        $xml .= '<g:availability>' . $availability . '</g:availability>' . "\n";

        // Google asks for an availability_date with preorder/backorder
        if ($with_availability_date && !empty($this->module_conf['availability_date']) && in_array($availability, ['preorder', 'backorder'], true)) {
            $availability_date = $this->getFutureAvailabilityDate($product);
            if ($availability_date !== '') {
                $xml .= '<g:availability_date>' . $availability_date . '</g:availability_date>' . "\n";
            }
        }

        return $xml;
    }

    /**
     * <g:availability> value of a product (or combination): the mapped
     * category's availability override when set, otherwise derived from
     * PrestaShop's stock and "available for order" settings.
     *
     * @param array $product Product data (quantity, available_for_order, available_date, category_default)
     * @param Product $p Product object
     * @return string
     */
    private function getProductAvailability(array $product, Product $p)
    {
        if (!empty($this->categories_values[$product['category_default']]['gcat_avail'])) {
            return $this->categories_values[$product['category_default']]['gcat_avail'];
        }
        if (!$this->ps_stock_management) {
            return $product['available_for_order'] ? 'in stock' : 'out of stock';
        }
        if ($product['quantity'] > 0 && $product['available_for_order']) {
            return 'in stock';
        }
        if ($product['available_for_order'] && $p->isAvailableWhenOutOfStock((int) $p->out_of_stock)) {
            return $this->getOutOfStockAvailability($product);
        }

        return 'out of stock';
    }

    /**
     * <g:availability> value for an out-of-stock product that can still be
     * ordered: "preorder" (historical behavior, the default), "backorder",
     * or "auto": "preorder" for a product with a future availability date
     * (not released yet), "backorder" otherwise (being restocked).
     *
     * @param array $product Product data (available_date)
     * @return string
     */
    private function getOutOfStockAvailability(array $product = [])
    {
        $mode = isset($this->module_conf['oos_availability']) ? $this->module_conf['oos_availability'] : 'preorder';
        if ($mode === 'auto') {
            return $this->getFutureAvailabilityDate($product) !== '' ? 'preorder' : 'backorder';
        }

        return $mode === 'backorder' ? 'backorder' : 'preorder';
    }

    /**
     * The product (or combination) availability date formatted for Google,
     * or '' when it is unset or already past.
     *
     * @param array $product
     * @return string
     */
    private function getFutureAvailabilityDate(array $product)
    {
        return $this->formatAvailabilityDate(isset($product['available_date']) ? $product['available_date'] : '', time());
    }

    /**
     * Whether the export filters leave a product (or combination) out of
     * the standard feed.
     *
     * @param array $product Product data (quantity, available_for_order, available_date, category_default)
     * @param Product $p Product object
     * @return bool
     */
    private function isExcludedByAvailability(array $product, Product $p)
    {
        // "Export out of stock products"
        if (empty($this->module_conf['export_nap']) && $product['quantity'] < 1) {
            return true;
        }
        // "Export products not available for order"
        if (empty($this->module_conf['export_not_orderable']) && empty($product['available_for_order'])) {
            return true;
        }
        // "Exclude preorder/backorder products without availability date":
        // without a date in the feed, whether the product has none or the
        // "Export availability date" option is disabled.
        if (!empty($this->module_conf['exclude_oos_without_date'])
            && in_array($this->getProductAvailability($product, $p), ['preorder', 'backorder'], true)
            && (empty($this->module_conf['availability_date']) || $this->getFutureAvailabilityDate($product) === '')
        ) {
            return true;
        }

        return false;
    }

    /**
     * Build the <g:price>/<g:sale_price> XML for a product.
     *
     * Shared between the standard and local inventory feeds. Also updates
     * $product['price']/$product['price_without_reduct'] in place, since
     * getItemXML() reuses those computed values for shipping costs.
     */
    private function buildPriceXml(array &$product, Product $p, Currency $currency, $combination)
    {
        $use_tax = ($product['tax_included'] ? true : false);
        $no_tax = (!$use_tax ? true : false);
        // Product::getPriceStatic() returns prices in the context currency:
        // bring them back to the default currency before converting them to
        // the currency of the feed.
        $product['price'] = $this->toDefaultCurrency((float) $p->getPriceStatic($product['id_product'], $use_tax, $combination)) * $currency->conversion_rate;
        $product['price_without_reduct'] = $this->toDefaultCurrency((float) $p->getPriceWithoutReduct($no_tax, $combination)) * $currency->conversion_rate;
        $product['price'] = Tools::ps_round($product['price'], $this->getPriceDisplayPrecision());
        $product['price_without_reduct'] = Tools::ps_round($product['price_without_reduct'], $this->getPriceDisplayPrecision());

        $xml = '';
        if ((float) $product['price'] < (float) $product['price_without_reduct']) {
            $xml .= '<g:price>' . $product['price_without_reduct'] . ' ' . $currency->iso_code . '</g:price>' . "\n";
            $xml .= '<g:sale_price>' . $product['price'] . ' ' . $currency->iso_code . '</g:sale_price>' . "\n";
            if (!empty($this->module_conf['sale_price_dates'])) {
                $effective_date = $this->getSalePriceEffectiveDate($product['id_product'], $use_tax, $combination);
                if ($effective_date !== '') {
                    $xml .= '<g:sale_price_effective_date>' . $effective_date . '</g:sale_price_effective_date>' . "\n";
                }
            }
        } else {
            $xml .= '<g:price>' . $product['price'] . ' ' . $currency->iso_code . '</g:price>' . "\n";
        }

        return $xml;
    }

    /**
     * Build the <g:sale_price_effective_date> value from the specific price
     * PrestaShop applies to this product/combination, or '' when it has no
     * end date (an open-ended sale doesn't need one: Google then always
     * applies sale_price).
     */
    private function getSalePriceEffectiveDate($id_product, $use_tax, $combination)
    {
        $specific_price = null;
        Product::getPriceStatic((int) $id_product, $use_tax, $combination, 6, null, false, true, 1, false, null, null, null, $specific_price);
        if (!is_array($specific_price)) {
            return '';
        }

        return $this->buildSalePriceEffectiveDate(
            isset($specific_price['from']) ? $specific_price['from'] : '',
            isset($specific_price['to']) ? $specific_price['to'] : '',
            time()
        );
    }

    /**
     * Generate local inventory item XML
     *
     * Generates single item XML element in local inventory format.
     * Local inventory feeds are used by Google for store-specific inventory data.
     * Includes:
     * - Store code identifier
     * - Product ID/SKU
     * - Quantity in stock
     * - Availability status
     * - Price with currency
     *
     * @param array $product Product data array
     * @param array $lang Language configuration with id_lang
     * @param Product $p Already-hydrated Product object for this row (built once by generateFile())
     * @param Currency $currency Currency for this file (built once by generateFile())
     * @param int $id_shop Shop ID for context
     * @param int|bool $combination Product attribute combination ID (false if simple product)
     * @return string Generated XML item element or empty string if skipped
     */
    private function getLocalInventoryItemXML($product, $lang, Product $p, Currency $currency, $id_shop, $combination = false)
    {
        $xml_googleshopping = '';
        $id_lang = (int) $lang['id_lang'];
        if (!$combination) {
            $product['quantity'] = StockAvailable::getQuantityAvailableByProduct($product['id_product'], 0, $id_shop);
        } else {
            $product['quantity'] = StockAvailable::getQuantityAvailableByProduct($product['id_product'], $combination, $id_shop);
        }
        $xml_googleshopping .= '<item>' . "\n";
        $xml_googleshopping .= '<g:store_code><![CDATA[' . $this->cdataSafe($this->module_conf['store_code']) . ']]></g:store_code>' . "\n";
        $xml_googleshopping .= '<g:id>' . $product['gid'] . '</g:id>' . "\n";
        // Product quantity & availability
        $xml_googleshopping .= $this->buildAvailabilityXml($product, $p);

        // Price(s)
        $xml_googleshopping .= $this->buildPriceXml($product, $p, $currency, $combination);

        $xml_googleshopping .= '</item>' . "\n\n";

        if ($combination) {
            ++$this->nb_combinations;
            $this->nb_prd_w_attr[$product['id_product']] = 1;
        }
        ++$this->nb_total_products;

        return $xml_googleshopping;
    }

    /**
     * Generate product item XML
     *
     * Generates single complete product item XML element for Google Shopping feed.
     * Handles all Google Shopping product attributes including:
     * - Product identification (ID, GTIN, MPN, brand)
     * - Description and images
     * - Pricing (regular and sale price)
     * - Availability and quantity
     * - Shipping information and costs
     * - Product attributes (gender, age_group, color, material, pattern, size)
     * - Condition and category mapping
     * - Product variants and combinations
     *
     * Applies product filtering based on configuration (minimum price, stock, availability).
     * Handles attribute combinations if export_attributes is enabled.
     * Supports multi-language description sources (short, long, short+long, meta).
     * Calculates shipping costs based on carrier configuration.
     *
     * @param array $product Product data from database query
     * @param array $lang Language configuration with id_lang and iso_code
     * @param Product $p Already-hydrated Product object for this row (built once by generateFile())
     * @param Currency $currency Currency for this file (built once by generateFile())
     * @param int $id_shop Shop ID for product scope
     * @param array $languages All shop languages (built once by generateFile(), used for the image-fallback lookup below)
     * @param int $tailleTabLang count($languages), passed alongside it to avoid recomputing per item
     * @param int|bool $combination Product attribute combination ID (false if simple product)
     * @return string Generated XML item element or empty string if product is filtered out
     */
    private function getItemXML($product, $lang, Product $p, Currency $currency, $id_shop, array $languages, $tailleTabLang, $combination = false)
    {
        $xml_googleshopping = '';
        $id_lang = (int) $lang['id_lang'];
        $title_limit = self::TITLE_MAX_LENGTH;
        $short_title_limit = self::SHORT_TITLE_MAX_LENGTH;
        $description_limit = self::DESCRIPTION_MAX_LENGTH;
        $this->context->language->id = $id_lang;
        $this->context->shop->id = $id_shop;

        // Get module configuration for this shop
        if (!$combination) {
            $product['quantity'] = StockAvailable::getQuantityAvailableByProduct($product['id_product'], 0, $id_shop);
        } else {
            $product['quantity'] = StockAvailable::getQuantityAvailableByProduct($product['id_product'], $combination, $id_shop);
        }

        // Exclude out of stock / not orderable products, as configured
        if ($this->isExcludedByAvailability($product, $p)) {
            ++$this->nb_not_exported_products;

            return '';
        }

        // "Export products with no GTIN code" disabled: the SQL filter only
        // checks that a code is typed in, an invalid ISBN gives no GTIN.
        if ($this->module_conf['no_gtin'] != 1 && $this->getProductGtin($product) === '') {
            ++$this->nb_not_exported_products;

            return '';
        }

        // Check minimum product price
        $price = Product::getPriceStatic((int) $product['id_product'], true);
        if ((float) $this->module_conf['export_min_price'] > 0 && (float) $this->module_conf['export_min_price'] > (float) $price) {
            return '';
        }

        $cat_link_rew = Category::getLinkRewrite($product['id_gcategory'], $id_lang);
        $product_link = $this->context->link->getProductLink((int) $product['id_product'], $product['link_rewrite'], $cat_link_rew, $product['ean13'], (int) $product['id_lang'], $id_shop, $combination, null, null, true);

        // Product name
        $title_crop = $product['name'];
        $short_title_crop = $product['name'];

        //  Product color attribute, if any
        if (!empty($product['color'])) {
            $title_crop .= ' ' . $product['color'];
        }
        if (!empty($product['material'])) {
            $title_crop .= ' ' . $product['material'];
        }
        if (!empty($product['pattern'])) {
            $title_crop .= ' ' . $product['pattern'];
        }
        if (!empty($product['size'])) {
            $title_crop .= ' ' . $product['size'];
        }

        // Append Brand if configured
        if (!empty($product['id_manufacturer']) && $this->module_conf['title'] == 'name+attributes+brand') {
            // The title is written in a CDATA section: no HTML entity encoding here
            $title_crop .= ' - ' . Manufacturer::getNameById((int) $product['id_manufacturer']);
        }

        $title_crop = $this->truncateAtWordBoundary($title_crop, $title_limit);
        $short_title_crop = $this->truncateAtWordBoundary($short_title_crop, $short_title_limit);

        // Description type (the short description when the setting is missing or invalid)
        if ($this->module_conf['description'] == 'long') {
            $description_crop = $product['description'];
        } elseif ($this->module_conf['description'] == 'short+long') {
            $description_crop = '';
            if (!empty($product['description_short'])) {
                $description_crop = $product['description_short'];
            }
            if (!empty($product['description'])) {
                $description_crop .= (!empty($product['description_short']) ? ' ' : '') . $product['description'];
            }
        } elseif ($this->module_conf['description'] == 'meta') {
            $description_crop = $product['meta_description'];
        } else {
            $description_crop = $product['description_short'];
        }

        $description_crop = $this->rip_tags($description_crop);

        if (Tools::strlen($description_crop) > $description_limit) {
            $description_crop = $this->truncateAtWordBoundary($description_crop, $description_limit) . ' ...';
        }

        $xml_googleshopping .= '<item>' . "\n";
        $xml_googleshopping .= '<g:id>' . $product['gid'] . '</g:id>' . "\n";
        $xml_googleshopping .= '<g:title><![CDATA[' . $this->cdataSafe($this->prettifyTitle($title_crop)) . ']]></g:title>' . "\n";
        $xml_googleshopping .= '<g:short_title><![CDATA[' . $this->cdataSafe($this->prettifyTitle($short_title_crop)) . ']]></g:short_title>' . "\n";
        $xml_googleshopping .= '<g:description><![CDATA[' . $this->cdataSafe($description_crop) . ']]></g:description>' . "\n";
        $xml_googleshopping .= '<g:link><![CDATA[' . $this->linkencode($product_link) . ']]></g:link>' . "\n";

        // Image links
        $images = Image::getImages($lang['id_lang'], $product['id_product'], $combination, $id_shop);
        if (count($images) == 0 && $combination != false) {
            $images = Image::getImages($lang['id_lang'], $product['id_product'], null, $id_shop);
        }
        $indexTabLang = 0;
        if ($tailleTabLang > 1) {
            while (count($images) < 1 && $indexTabLang < $tailleTabLang) {
                if ($languages[$indexTabLang]['id_lang'] != $lang['id_lang']) {
                    $images = Image::getImages($languages[$indexTabLang]['id_lang'], $product['id_product']);
                }

                ++$indexTabLang;
            }
        }
        $image_type = $this->module_conf['img_type'];

        if ($image_type == '') {
            $image_type = 'large_default';
        }
        foreach ($this->sortImagesForFeed($images) as $position => $im) {
            $image = $this->getShopImageLink($product['link_rewrite'], $product['id_product'] . '-' . $im['id_image'], $image_type);
            if ($position === 0) {
                $xml_googleshopping .= '<g:image_link><![CDATA[' . $this->cdataSafe($image) . ']]></g:image_link>' . "\n";
            } else {
                $xml_googleshopping .= '<g:additional_image_link><![CDATA[' . $this->cdataSafe($image) . ']]></g:additional_image_link>' . "\n";
            }
        }

        // Product condition, or category's condition attribute, or its parent one...
        // Product condition = new, used, refurbished
        if (empty($product['condition'])) {
            $product['condition'] = $this->categories_values[$product['id_gcategory']]['gcat_condition'];
        }

        if (!empty($product['condition'])) {
            $xml_googleshopping .= '<g:condition><![CDATA[' . $this->cdataSafe($product['condition']) . ']]></g:condition>' . "\n";
        }

        // Shop category
        $breadcrumb = GCategories::getPath($product['id_gcategory'], '', $id_lang, $id_shop, $this->id_root);
        $product_type = '';

        if (!empty($this->module_conf['product_type[]'][$id_lang])) {
            $product_type = $this->module_conf['product_type[]'][$id_lang];

            if (!empty($breadcrumb)) {
                $product_type .= ' > ';
            }
        }

        $product_type .= $breadcrumb;
        $xml_googleshopping .= '<g:product_type><![CDATA[' . $this->cdataSafe($product_type) . ']]></g:product_type>' . "\n";

        // Matching Google category, or parent categories' one
        $product['gcategory'] = $this->categories_values[$product['category_default']]['gcategory'];
        $xml_googleshopping .= '<g:google_product_category><![CDATA[' . $this->cdataSafe($product['gcategory']) . ']]></g:google_product_category>' . "\n";

        // Product quantity & availability
        $xml_googleshopping .= $this->buildAvailabilityXml($product, $p, true);

        // Price(s)
        $xml_googleshopping .= $this->buildPriceXml($product, $p, $currency, $combination);

        // Unique product identifiers: gtin, brand, mpn and identifier_exists
        if (empty($product['supplier_reference']) && $this->module_conf['mpn_type'] == 'supplier_reference') {
            $product['supplier_reference'] = ProductSupplier::getProductSupplierReference($product['id_product'], 0, $product['id_supplier']);
        }
        $brand = !empty($product['id_manufacturer']) ? (string) Manufacturer::getNameById((int) $product['id_manufacturer']) : '';
        $xml_googleshopping .= $this->buildIdentifiersXml($product, $brand);

        // Product gender and age_group attributes association
        $product_features = $this->getProductFeatures($product['id_product'], $id_lang, $id_shop);
        $product['gender'] = $this->categories_values[$product['category_default']]['gcat_gender'];
        $product['age_group'] = $this->categories_values[$product['category_default']]['gcat_age_group'];
        foreach ($product_features as $feature) {
            switch ($feature['id_feature']) {
                case $this->module_conf['gender']:
                    $product['gender'] = $feature['value'];
                    continue 2;
                case $this->module_conf['age_group']:
                    $product['age_group'] = $feature['value'];
                    continue 2;
            }

            if (!$product['color']) {
                foreach ($this->module_conf['color[]'] as $id => $v) {
                    if ($v == $feature['id_feature']) {
                        $product['color'] = $feature['value'];
                    }
                }
            }
            if (!$product['material']) {
                foreach ($this->module_conf['material[]'] as $id => $v) {
                    if ($v == $feature['id_feature']) {
                        $product['material'] = $feature['value'];
                    }
                }
            }
            if (!$product['pattern']) {
                foreach ($this->module_conf['pattern[]'] as $id => $v) {
                    if ($v == $feature['id_feature']) {
                        $product['pattern'] = $feature['value'];
                    }
                }
            }
            if (!$product['size']) {
                foreach ($this->module_conf['size[]'] as $id => $v) {
                    if ($v == $feature['id_feature']) {
                        $product['size'] = $feature['value'];
                    }
                }
            }
        }

        //  Product gender attribute, or category gender attribute, or parent's one
        if (!empty($product['gender'])) {
            $xml_googleshopping .= '<g:gender><![CDATA[' . $this->cdataSafe($product['gender']) . ']]></g:gender>' . "\n";
        }

        // Product age_group attribute, or category age_group attribute, or parent's one
        if (!empty($product['age_group'])) {
            $xml_googleshopping .= '<g:age_group><![CDATA[' . $this->cdataSafe($product['age_group']) . ']]></g:age_group>' . "\n";
        }

        // Product attributes combination groups
        if ($combination && !empty($product['item_group_id'])) {
            $xml_googleshopping .= '<g:item_group_id>' . $product['item_group_id'] . '</g:item_group_id>' . "\n";
        }

        // Product color attribute, or category color attribute, or parent's one
        if (!empty($product['color'])) {
            $xml_googleshopping .= '<g:color><![CDATA[' . $this->cdataSafe($product['color']) . ']]></g:color>' . "\n";
        }

        // Product material attribute, or category material attribute, or parent's one
        if (!empty($product['material'])) {
            $xml_googleshopping .= '<g:material><![CDATA[' . $this->cdataSafe($product['material']) . ']]></g:material>' . "\n";
        }

        // Product pattern attribute, or category pattern attribute, or parent's one
        if (!empty($product['pattern'])) {
            $xml_googleshopping .= '<g:pattern><![CDATA[' . $this->cdataSafe($product['pattern']) . ']]></g:pattern>' . "\n";
        }

        // Product size attribute, or category size attribute, or parent's one
        if (!empty($product['size'])) {
            $xml_googleshopping .= '<g:size><![CDATA[' . $this->cdataSafe($product['size']) . ']]></g:size>' . "\n";
        }

        // Additional Google attributes (variants, labels, energy, details...)
        $xml_googleshopping .= $this->buildAdditionalAttributesXml($product, $currency, $id_lang, $id_shop, $combination, $product_features);

        // Featured products
        if ($this->module_conf['featured_products'] == 1 && $product['on_sale'] != '0') {
            $xml_googleshopping .= '<g:featured_product>true</g:featured_product>' . "\n";
        }

        // Shipping
        if ($product['is_virtual']) {
            $xml_googleshopping .= '<g:shipping>' . "\n";
            $xml_googleshopping .= "\t" . '<g:country><![CDATA[' . $this->cdataSafe($this->module_conf['shipping_country']) . ']]></g:country>' . "\n";
            $xml_googleshopping .= "\t" . '<g:service>Standard</g:service>' . "\n";
            $xml_googleshopping .= "\t" . '<g:price>' . Tools::convertPriceFull(0, null, $currency) . ' ' . $currency->iso_code . '</g:price>' . "\n";
            $xml_googleshopping .= '</g:shipping>' . "\n";
        } elseif ($this->module_conf['shipping_mode'] == 'fixed') {
            $xml_googleshopping .= '<g:shipping>' . "\n";
            $xml_googleshopping .= "\t" . '<g:country><![CDATA[' . $this->cdataSafe($this->module_conf['shipping_country']) . ']]></g:country>' . "\n";
            $xml_googleshopping .= "\t" . '<g:service>Standard</g:service>' . "\n";
            $xml_googleshopping .= "\t" . '<g:price>' . Tools::convertPriceFull($this->module_conf['shipping_price'], null, $currency) . ' ' . $currency->iso_code . '</g:price>' . "\n";
            $xml_googleshopping .= '</g:shipping>' . "\n";
        } elseif ($this->module_conf['shipping_mode'] == 'full' && !empty($this->module_conf['shipping_countries[]'])) {
            $xml_googleshopping .= $this->buildFullShippingXml($product, $p, $currency, $id_shop, $id_lang, $combination);
        }

        // Shipping weight
        if ($product['weight'] != '0') {
            $xml_googleshopping .= '<g:shipping_weight>' . number_format($product['weight'], 2, '.', '') . ' ' . strtolower(Configuration::get('PS_WEIGHT_UNIT')) . '</g:shipping_weight>' . "\n";
        }
        if ($this->module_conf['shipping_dimension'] == 1 && ($product['width'] != 0 && $product['height'] != 0 && $product['depth'] != 0)) {
            $xml_googleshopping .= '<g:shipping_length>' . number_format($product['depth'], 2, '.', '') . ' ' . Configuration::get('PS_DIMENSION_UNIT') . '</g:shipping_length>' . "\n";
            $xml_googleshopping .= '<g:shipping_width>' . number_format($product['width'], 2, '.', '') . ' ' . Configuration::get('PS_DIMENSION_UNIT') . '</g:shipping_width>' . "\n";
            $xml_googleshopping .= '<g:shipping_height>' . number_format($product['height'], 2, '.', '') . ' ' . Configuration::get('PS_DIMENSION_UNIT') . '</g:shipping_height>' . "\n";
        }
        if ($this->module_conf['unit_pricing_measure'] == 1) {
            $xml_googleshopping .= '<g:unit_pricing_measure>1 ct</g:unit_pricing_measure>' . "\n";
        }
        $xml_googleshopping .= '</item>' . "\n\n";

        if ($combination) {
            ++$this->nb_combinations;
            $this->nb_prd_w_attr[$product['id_product']] = 1;
        }
        ++$this->nb_total_products;

        return $xml_googleshopping;
    }

    /**
     * Build the <g:shipping> entries of the "Generate shipping costs in
     * several countries" mode: for every selected country, the cheapest
     * carrier that can actually deliver this product there, with its
     * price taxed for that country.
     *
     * Carrier, country, configuration and tax lookups run in the context of
     * the exported shop (restored afterwards), not in the context of the
     * back office or CRON request.
     *
     * @param array $product Product data, as completed by getItemXML()
     * @param Product $p Product object
     * @param Currency $currency Currency of the feed
     * @param int $id_shop Exported shop
     * @param int $id_lang Language of the feed
     * @param int|bool $combination Product attribute combination ID (false if simple product)
     * @return string
     */
    private function buildFullShippingXml(array $product, Product $p, Currency $currency, $id_shop, $id_lang, $combination = false)
    {
        $previous_shop = $this->context->shop;
        $previous_context = Shop::getContext();
        $previous_id = $previous_context == Shop::CONTEXT_GROUP ? Shop::getContextShopGroupID() : Shop::getContextShopID();
        $changed = $previous_context != Shop::CONTEXT_SHOP || (int) $previous_id !== (int) $id_shop;

        if ($changed) {
            Shop::setContext(Shop::CONTEXT_SHOP, (int) $id_shop);
            $this->context->shop = $this->shop;
            $this->resetCarrierCache();
        }

        try {
            $xml = $this->buildFullShippingXmlInShop($product, $p, $currency, (int) $id_shop, (int) $id_lang, $combination);
        } catch (Exception $e) {
            $this->restoreShopContext($changed, $previous_shop, $previous_context, $previous_id);
            throw $e;
        }
        $this->restoreShopContext($changed, $previous_shop, $previous_context, $previous_id);

        return $xml;
    }

    /**
     * Put back the shop context changed by buildFullShippingXml().
     */
    private function restoreShopContext($changed, $previous_shop, $previous_context, $previous_id)
    {
        if (!$changed) {
            return;
        }
        $this->context->shop = $previous_shop;
        if ($previous_context === null) {
            Shop::resetContext();
        } else {
            Shop::setContext($previous_context, $previous_id);
        }
        $this->resetCarrierCache();
    }

    /**
     * @see buildFullShippingXml()
     */
    private function buildFullShippingXmlInShop(array $product, Product $p, Currency $currency, $id_shop, $id_lang, $combination)
    {
        $id_shop_group = (int) $this->shop->id_shop_group;
        $free_price = (float) Configuration::get('PS_SHIPPING_FREE_PRICE', null, $id_shop_group, $id_shop);
        $free_weight = (float) Configuration::get('PS_SHIPPING_FREE_WEIGHT', null, $id_shop_group, $id_shop);
        $handling = (float) Configuration::get('PS_SHIPPING_HANDLING', null, $id_shop_group, $id_shop);
        $id_default_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, $id_shop_group, $id_shop);
        $taxes_enabled = !Tax::excludeTaxeOption() && !empty($product['tax_included']);

        // Product price as PrestaShop compares it to the free shipping
        // threshold and to the "by price" ranges: tax included, in the shop
        // default currency.
        $order_total = $this->toDefaultCurrency((float) Product::getPriceStatic((int) $product['id_product'], true, $combination ? (int) $combination : null));
        $product_costs = [
            'weight' => (float) $product['weight'],
            'width' => (float) $product['width'],
            'height' => (float) $product['height'],
            'depth' => (float) $product['depth'],
            'order_total' => $order_total,
            'additional_shipping_cost' => (float) $p->additional_shipping_cost,
        ];

        $excluded = isset($this->module_conf['carriers_excluded[]']) ? (array) $this->module_conf['carriers_excluded[]'] : [];
        if (in_array('no', $excluded)) {
            $excluded = [];
        }
        // An empty product carrier list means "every carrier", as in PrestaShop.
        $allowed = ArrayHelper::getColumn((array) $p->getCarriers(), 'id_carrier');

        $xml = '';
        foreach ($this->getShippingCountriesByZone($id_lang) as $id_zone => $countries) {
            if (!array_key_exists($id_zone, $this->carriersByZoneCache)) {
                $this->carriersByZoneCache[$id_zone] = Carrier::getCarriers($id_lang, true, false, $id_zone, null, Carrier::ALL_CARRIERS);
            }

            $candidates = [];
            foreach ($this->carriersByZoneCache[$id_zone] as $carrier_row) {
                $id_carrier = (int) $carrier_row['id_carrier'];
                if ((!empty($allowed) && !in_array($id_carrier, $allowed)) || in_array($id_carrier, $excluded)) {
                    continue;
                }
                $carrier = $this->getCarrierInstance($id_carrier);
                if ($carrier === null) {
                    continue;
                }
                $cost = $this->getCarrierShippingCost(
                    $this->getCarrierRules($carrier, $id_zone, $id_default_currency, $product_costs),
                    $product_costs,
                    $free_price,
                    $free_weight,
                    $handling
                );
                if ($cost !== null) {
                    $candidates[] = [
                        'carrier' => $carrier,
                        'price' => $cost,
                        'service' => (string) $carrier_row['delay'],
                        'transit' => $this->getCarrierTransitTime((int) $carrier->id_reference),
                    ];
                }
            }

            // The net price is the same for the whole zone, but the carrier
            // tax (and so the cheapest carrier) may differ for each country.
            foreach ($countries as $country) {
                $shipping = $this->selectCheapestShipping($candidates, $taxes_enabled ? $this->getCarrierTaxRates($candidates, (int) $country['id_country']) : []);
                if ($shipping === null) {
                    continue;
                }
                $price = Tools::convertPriceFull($shipping['price'], null, $currency);
                $xml .= '<g:shipping>' . "\n";
                $xml .= "\t" . '<g:country>' . $country['iso_code'] . '</g:country>' . "\n";
                $xml .= "\t" . '<g:service><![CDATA[' . $this->cdataSafe($shipping['service']) . ']]></g:service>' . "\n";
                $xml .= "\t" . '<g:price>' . number_format((float) $price, $this->getPriceDisplayPrecision(), '.', '') . ' ' . $currency->iso_code . '</g:price>' . "\n";
                if ($shipping['transit'] !== null) {
                    $xml .= "\t" . '<g:min_transit_time>' . $shipping['transit'][0] . '</g:min_transit_time>' . "\n";
                    $xml .= "\t" . '<g:max_transit_time>' . $shipping['transit'][1] . '</g:max_transit_time>' . "\n";
                }
                $xml .= '</g:shipping>' . "\n";
            }
        }

        return $xml;
    }

    /**
     * Active countries of the exported shop selected in "Shipping countries",
     * grouped by zone. Countries without a zone are skipped.
     *
     * @param int $id_lang
     * @return array id_zone => list of country rows
     */
    private function getShippingCountriesByZone($id_lang)
    {
        $selected = (array) $this->module_conf['shipping_countries[]'];
        $all = in_array('all', $selected);
        $zones = [];
        foreach (Country::getCountries((int) $id_lang, true) as $country) {
            if ((int) $country['id_zone'] > 0 && ($all || in_array($country['id_country'], $selected))) {
                $zones[(int) $country['id_zone']][] = $country;
            }
        }

        return $zones;
    }

    /**
     * @param int $id_carrier
     * @return Carrier|null
     */
    private function getCarrierInstance($id_carrier)
    {
        if (!array_key_exists($id_carrier, $this->carriersCache)) {
            $carrier = new Carrier((int) $id_carrier);
            $this->carriersCache[$id_carrier] = Validate::isLoadedObject($carrier) ? $carrier : null;
        }

        return $this->carriersCache[$id_carrier];
    }

    /**
     * Read from a carrier everything getCarrierShippingCost() needs for a
     * product in a zone, through PrestaShop's own price/range methods.
     *
     * @param Carrier $carrier
     * @param int $id_zone
     * @param int $id_default_currency
     * @param array $product_costs See buildFullShippingXmlInShop()
     * @return array
     */
    private function getCarrierRules(Carrier $carrier, $id_zone, $id_default_currency, array $product_costs)
    {
        $rules = [
            'max_width' => (float) $carrier->max_width,
            'max_height' => (float) $carrier->max_height,
            'max_depth' => (float) $carrier->max_depth,
            'max_weight' => (float) $carrier->max_weight,
            'is_free' => (bool) $carrier->is_free,
            'shipping_handling' => (bool) $carrier->shipping_handling,
            // A carrier module which doesn't use PrestaShop ranges computes
            // its price from a real cart: it can't be priced here.
            'external_without_ranges' => $carrier->shipping_external && !$carrier->need_range,
            'in_range' => true,
            'price' => null,
        ];
        if ($rules['is_free'] || $rules['external_without_ranges']) {
            return $rules;
        }

        $method = $carrier->getShippingMethod();
        if ($method == Carrier::SHIPPING_METHOD_FREE) {
            $rules['is_free'] = true;
        } elseif ($method == Carrier::SHIPPING_METHOD_WEIGHT) {
            if ($carrier->range_behavior) {
                $rules['in_range'] = $this->isValidShippingRange(Carrier::checkDeliveryPriceByWeight((int) $carrier->id, $product_costs['weight'], (int) $id_zone));
            }
            $rules['price'] = $carrier->getDeliveryPriceByWeight($product_costs['weight'], (int) $id_zone);
        } elseif ($method == Carrier::SHIPPING_METHOD_PRICE) {
            if ($carrier->range_behavior) {
                $rules['in_range'] = $this->isValidShippingRange(Carrier::checkDeliveryPriceByPrice((int) $carrier->id, $product_costs['order_total'], (int) $id_zone, (int) $id_default_currency));
            }
            $rules['price'] = $carrier->getDeliveryPriceByPrice($product_costs['order_total'], (int) $id_zone, (int) $id_default_currency);
        } else {
            $rules['in_range'] = false;
        }

        return $rules;
    }

    /**
     * Shipping cost of one carrier for one product, tax excluded, in the
     * shop default currency, the way PrestaShop computes it for a cart
     * holding only this product.
     *
     * @param array $rules From getCarrierRules()
     * @param array $product_costs See buildFullShippingXmlInShop()
     * @param float $free_price "Free shipping starts at" amount (0 = none)
     * @param float $free_weight "Free shipping starts at" weight (0 = none)
     * @param float $handling Handling charges
     * @return float|null null when the carrier can't deliver this product
     *                    (too big, too heavy, out of range, no price); 0.0
     *                    is a valid, free shipping
     */
    private function getCarrierShippingCost(array $rules, array $product_costs, $free_price, $free_weight, $handling)
    {
        // Same checks, axis by axis, as Carrier::getAvailableCarrierList()
        foreach (['width', 'height', 'depth', 'weight'] as $dimension) {
            if ($rules['max_' . $dimension] > 0 && $product_costs[$dimension] > $rules['max_' . $dimension]) {
                return null;
            }
        }
        if ($rules['external_without_ranges']) {
            return null;
        }
        if ($rules['is_free']) {
            return 0.0;
        }
        if (!$rules['in_range'] || !$this->isValidShippingPrice($rules['price'])) {
            return null;
        }
        if (($free_price > 0 && $product_costs['order_total'] >= $free_price)
            || ($free_weight > 0 && $product_costs['weight'] >= $free_weight)
        ) {
            return 0.0;
        }

        $cost = (float) $rules['price'] + $product_costs['additional_shipping_cost'];
        if ($rules['shipping_handling']) {
            $cost += (float) $handling;
        }

        return $this->isValidShippingPrice($cost) ? $cost : null;
    }

    /**
     * Carrier tax rate of each candidate for a country (country level: no
     * state or postcode is known in a feed).
     *
     * @param array $candidates
     * @param int $id_country
     * @return array id_carrier => rate (%)
     */
    private function getCarrierTaxRates(array $candidates, $id_country)
    {
        $address = new Address();
        $address->id_country = (int) $id_country;
        $address->id_state = 0;
        $address->postcode = '';

        $rates = [];
        foreach ($candidates as $candidate) {
            $rates[(int) $candidate['carrier']->id] = (float) $candidate['carrier']->getTaxesRate($address);
        }

        return $rates;
    }

    /**
     * Cheapest candidate once taxed with $tax_rates.
     *
     * @param array $candidates [carrier, price, service, transit] rows
     * @param array $tax_rates id_carrier => rate (%), empty when taxes don't apply
     * @return array|null [price, service, transit], null when there is no candidate
     */
    private function selectCheapestShipping(array $candidates, array $tax_rates)
    {
        $selected = null;
        foreach ($candidates as $candidate) {
            $id_carrier = (int) $candidate['carrier']->id;
            $price = (float) $candidate['price'];
            if (isset($tax_rates[$id_carrier])) {
                $price *= 1 + ($tax_rates[$id_carrier] / 100);
            }
            if ($selected === null || $price < $selected['price']) {
                $selected = ['price' => $price, 'service' => $candidate['service'], 'transit' => $candidate['transit']];
            }
        }

        return $selected;
    }

    /**
     * Result of Carrier::checkDeliveryPriceByWeight()/ByPrice(): true when
     * the product is in one of the carrier's ranges. Before PrestaShop 8, a
     * delivery price hook could make it return that price instead, and a
     * price of 0 still means "in range".
     *
     * @param mixed $value
     * @return bool
     */
    private function isValidShippingRange($value)
    {
        return $value === true || $this->isValidShippingPrice($value);
    }

    /**
     * Empty PrestaShop's per-request carrier price caches (PrestaShop 1.7+).
     */
    private function resetCarrierCache()
    {
        if (is_callable(['Carrier', 'resetStaticCache'])) {
            Carrier::resetStaticCache();
        }
    }

    /**
     * Convert an amount returned by PrestaShop in the context currency
     * (product prices) to the shop default currency.
     *
     * @param float $amount
     * @return float
     */
    private function toDefaultCurrency($amount)
    {
        $context_currency = isset($this->context->currency) ? $this->context->currency : null;
        if (!is_object($context_currency) || empty($context_currency->id)
            || (int) $context_currency->id === (int) Configuration::get('PS_CURRENCY_DEFAULT')
            || (float) $context_currency->conversion_rate <= 0
        ) {
            return (float) $amount;
        }

        return (float) $amount / (float) $context_currency->conversion_rate;
    }

    /**
     * Whether a carrier price read from PrestaShop is usable: native getters
     * may return false or null when there is no price at all, which must not
     * become a free shipping.
     *
     * @param mixed $value
     * @return bool
     */
    private function isValidShippingPrice($value)
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0;
    }

    /**
     * Transit time set for a carrier in the module settings.
     *
     * @param int $id_reference Carrier id_reference (stable across carrier edits)
     * @return array|null [min, max] business days, or null when not set
     */
    private function getCarrierTransitTime($id_reference)
    {
        $times = isset($this->module_conf['carrier_transit_times']) ? $this->module_conf['carrier_transit_times'] : [];

        return isset($times[$id_reference]) ? $times[$id_reference] : null;
    }

    /**
     * Build <g:gtin>, <g:brand>, <g:mpn> and, when needed, <g:identifier_exists>.
     *
     * The brand is exported whenever the product has one, whatever the
     * "Export products with no brand" filter says (that setting only decides
     * which products are exported).
     *
     * @param array $product Product data, as completed by getItemXML()
     * @param string $brand Manufacturer name ('' when the product has none)
     * @return string
     */
    private function buildIdentifiersXml(array $product, $brand)
    {
        $xml = '';

        $gtin = $this->getProductGtin($product);
        if ($gtin !== '') {
            $xml .= '<g:gtin><![CDATA[' . $this->cdataSafe($gtin) . ']]></g:gtin>' . "\n";
        }

        $brand = trim((string) $brand);
        if ($brand !== '') {
            $xml .= '<g:brand><![CDATA[' . $this->cdataSafe($brand) . ']]></g:brand>' . "\n";
        }

        $mpn = $this->getProductMpn($product);
        if ($mpn !== '') {
            $xml .= '<g:mpn><![CDATA[' . $this->cdataSafe($mpn) . ']]></g:mpn>' . "\n";
        }

        if (!empty($this->module_conf['id_exists_tag']) && !$this->hasUniqueProductIdentifier($gtin, $brand, $mpn)) {
            $xml .= '<g:identifier_exists>no</g:identifier_exists>' . "\n";
        }

        return $xml;
    }

    /**
     * GTIN to export: EAN13, then UPC, then (when enabled) the ISBN.
     *
     * @param array $product
     * @return string '' when the product has none
     */
    private function getProductGtin(array $product)
    {
        foreach (['ean13', 'upc'] as $field) {
            $value = isset($product[$field]) ? trim((string) $product[$field]) : '';
            if ($value !== '' && $value !== '0') {
                return $value;
            }
        }
        if (!empty($this->module_conf['gtin_isbn'])) {
            return $this->normalizeIsbn(isset($product['isbn']) ? $product['isbn'] : '');
        }

        return '';
    }

    /**
     * MPN to export, read from the field chosen in "Manufacturers References type".
     *
     * @param array $product
     * @return string '' when the product has none
     */
    private function getProductMpn(array $product)
    {
        $fields = ['reference' => 'reference', 'supplier_reference' => 'supplier_reference', 'mpn' => 'mpn'];
        $type = isset($this->module_conf['mpn_type']) ? $this->module_conf['mpn_type'] : '';
        if (!isset($fields[$type]) || !isset($product[$fields[$type]])) {
            return '';
        }

        return trim((string) $product[$fields[$type]]);
    }

    /**
     * Whether a product has a unique product identifier in Google's sense:
     * a GTIN, or a brand along with an MPN. Only products with neither may
     * be declared with identifier_exists = no.
     *
     * @see https://support.google.com/merchants/answer/6324478
     *
     * @param string $gtin
     * @param string $brand
     * @param string $mpn
     * @return bool
     */
    private function hasUniqueProductIdentifier($gtin, $brand, $mpn)
    {
        return $gtin !== '' || ($brand !== '' && $mpn !== '');
    }

    /**
     * Order a product's images for the feed: the cover first (or the first
     * image when there is no cover), then the other images in their
     * position order, capped to MAX_PRODUCT_IMAGES. The cover is always
     * kept, wherever it is in the position order.
     *
     * @param array $images Rows from Image::getImages(), in position order
     * @return array The first one is the <g:image_link>, the others are <g:additional_image_link>
     */
    private function sortImagesForFeed(array $images)
    {
        $images = array_values($images);
        if (!$images) {
            return [];
        }

        $main_key = 0;
        foreach ($images as $key => $image) {
            if (!empty($image['cover'])) {
                $main_key = $key;
                break;
            }
        }

        $sorted = [$images[$main_key]];
        unset($images[$main_key]);

        return array_merge($sorted, array_slice(array_values($images), 0, self::MAX_PRODUCT_IMAGES - 1));
    }

    /**
     * Image URL on the domain of the shop being exported.
     *
     * Link::getImageLink() takes its host from Tools::getMediaServer(),
     * i.e. from the main domain of the shop the current request started
     * in (cached by ShopUrl for the whole request), not from the shop the
     * feed is generated for. Media servers, when configured, are kept.
     *
     * @param string $link_rewrite
     * @param string $ids "id_product-id_image"
     * @param string $image_type
     * @return string
     */
    private function getShopImageLink($link_rewrite, $ids, $image_type)
    {
        return $this->rebaseMediaUrl($this->context->link->getImageLink($link_rewrite, $ids, $image_type));
    }

    /**
     * Put a media URL (image, logo) built by Link on the exported shop's domain.
     *
     * @param string $url
     * @return string
     */
    private function rebaseMediaUrl($url)
    {
        if ($this->hasMediaServers()) {
            return (string) $url;
        }

        return $this->replaceUrlBase($url, $this->getShopDomainUrl());
    }

    /**
     * Whether media servers (Advanced parameters > Performance) are set:
     * their URLs are shared by every shop and must not be rewritten.
     *
     * @return bool
     */
    private function hasMediaServers()
    {
        // PrestaShop defines it from Configuration::get(), so false or '' when unset
        return defined('_MEDIA_SERVER_1_') && (string) constant('_MEDIA_SERVER_1_') !== '';
    }

    /**
     * Scheme and domain ("https://www.example.com") of the shop being exported.
     *
     * @return string
     */
    private function getShopDomainUrl()
    {
        $ssl = (bool) Configuration::get('PS_SSL_ENABLED', null, (int) $this->shop->id_shop_group, (int) $this->shop->id);
        $domain = ($ssl && !empty($this->shop->domain_ssl)) ? $this->shop->domain_ssl : $this->shop->domain;
        if (empty($domain)) {
            return '';
        }

        return ($ssl ? 'https://' : 'http://') . $domain;
    }

    /**
     * Replace the scheme and host of an absolute URL (or of a host-less
     * "http:///path" URL) with $base.
     *
     * @param string $url
     * @param string $base Scheme and domain, without trailing slash
     * @return string
     */
    private function replaceUrlBase($url, $base)
    {
        $url = (string) $url;
        if ($base === '' || !preg_match('#^(?:https?:)?//[^/]*#i', $url)) {
            return $url;
        }

        return preg_replace('#^(?:https?:)?//[^/]*#i', rtrim($base, '/'), $url, 1);
    }

    /**
     * Capitalize each word of a title when the "capitalize title" option is enabled
     *
     * @param string $text Title to transform
     * @return string
     */
    private function prettifyTitle($text)
    {
        if (empty($this->module_conf['capitalize_title'])) {
            return $text;
        }

        return $this->capitalizeWords($text);
    }

    /**
     * Uppercase the first letter of each word (multibyte-safe)
     *
     * Casing choice: the rest of each word is never lowercased, and a word that
     * already holds an uppercase letter after its first one is left untouched,
     * so sizes, acronyms and mixed-case brand names keep their original casing.
     * Lowercasing the rest would turn "XL" into "Xl" and "iPhone" into "Iphone".
     * The trade-off is that a title typed entirely in capitals stays in capitals.
     *
     * Examples:
     *   "T-SHIRT coton bio - Taille XL" => "T-SHIRT Coton Bio - Taille XL"
     *   "iPhone 15 coque"               => "iPhone 15 Coque"
     *   "écran plat ÉNORME"             => "Écran Plat ÉNORME"
     *   "crème à l'huile d'olive 50ml"  => "Crème À L'Huile D'Olive 50ml"
     *
     * @param string $text
     * @return string
     */
    private function capitalizeWords($text)
    {
        return preg_replace_callback('/\b\w+\b/u', function ($matches) {
            $rest = Tools::substr($matches[0], 1);

            // Word already holding uppercase letters after the first one ("XL", "iPhone"): keep it as-is
            if ($rest !== Tools::strtolower($rest)) {
                return $matches[0];
            }

            return Tools::strtoupper(Tools::substr($matches[0], 0, 1)) . $rest;
        }, (string) $text);
    }

    /**
     * Build the optional Google attributes enabled in the "Additional Google
     * attributes" panel. Each one is off (or empty) by default, so this
     * returns '' for a shop that didn't configure any of them.
     *
     * @param array $product Product data, as completed by getItemXML()
     * @param Currency $currency Currency for this file
     * @param int $id_lang Language ID
     * @param int $id_shop Shop ID
     * @param int|bool $combination Product attribute combination ID (false if simple product)
     * @param array $product_features Product features (getProductFeatures())
     * @return string
     */
    private function buildAdditionalAttributesXml(array $product, Currency $currency, $id_lang, $id_shop, $combination, array $product_features)
    {
        $conf = $this->module_conf;
        $features_by_id = $this->indexFeatureValues($product_features);
        $xml = '';

        // Variants
        if ($combination && !empty($product['item_group_id'])) {
            if (!empty($conf['item_group_title'])) {
                $group_title = $this->truncateAtWordBoundary((string) $product['name'], self::TITLE_MAX_LENGTH);
                $xml .= '<g:item_group_title><![CDATA[' . $this->cdataSafe($this->prettifyTitle($group_title)) . ']]></g:item_group_title>' . "\n";
            }
            if (!empty($conf['variant_option'])) {
                $xml .= $this->buildVariantOptionXml(isset($product['variant_options']) ? $product['variant_options'] : []);
            }
        }

        // Size system and type only make sense along with a size
        if (!empty($product['size'])) {
            if (!empty($conf['size_system'])) {
                $xml .= '<g:size_system>' . $conf['size_system'] . '</g:size_system>' . "\n";
            }
            if (!empty($conf['size_type'])) {
                $xml .= '<g:size_type>' . $conf['size_type'] . '</g:size_type>' . "\n";
            }
        }

        if (!empty($conf['adult'])) {
            $xml .= '<g:adult>yes</g:adult>' . "\n";
        }

        if (!empty($conf['is_bundle']) && $this->isPackProduct($product)) {
            $xml .= '<g:is_bundle>yes</g:is_bundle>' . "\n";
        }

        // Cost of goods sold: wholesale price, tax excluded
        if (!empty($conf['cost_of_goods'])) {
            $cost = (float) (isset($product['wholesale_price']) ? $product['wholesale_price'] : 0) * $currency->conversion_rate;
            if ($cost > 0) {
                $xml .= '<g:cost_of_goods_sold>' . number_format($cost, $this->getPriceDisplayPrecision(), '.', '') . ' ' . $currency->iso_code . '</g:cost_of_goods_sold>' . "\n";
            }
        }

        // Product dimensions (the product itself, unlike shipping_* which is the parcel)
        if (!empty($conf['product_dimensions'])) {
            $dimension_unit = Configuration::get('PS_DIMENSION_UNIT');
            foreach (['product_length' => 'depth', 'product_width' => 'width', 'product_height' => 'height'] as $tag => $field) {
                $dimension = $this->formatProductDimension(isset($product[$field]) ? $product[$field] : 0, $dimension_unit);
                if ($dimension !== '') {
                    $xml .= '<g:' . $tag . '>' . $dimension . '</g:' . $tag . '>' . "\n";
                }
            }
            $weight = $this->formatProductWeight(isset($product['weight']) ? $product['weight'] : 0, Configuration::get('PS_WEIGHT_UNIT'));
            if ($weight !== '') {
                $xml .= '<g:product_weight>' . $weight . '</g:product_weight>' . "\n";
            }
        }

        // Energy efficiency classes, read from the mapped features
        foreach (['energy_class' => 'energy_efficiency_class', 'min_energy_class' => 'min_energy_efficiency_class', 'max_energy_class' => 'max_energy_efficiency_class'] as $field => $tag) {
            if (!empty($conf[$field]) && isset($features_by_id[$conf[$field]])) {
                $energy_class = $this->normalizeEnergyClass($features_by_id[$conf[$field]], self::VALID_ENERGY_CLASSES);
                if ($energy_class !== '') {
                    $xml .= '<g:' . $tag . '>' . $energy_class . '</g:' . $tag . '>' . "\n";
                }
            }
        }

        // EU energy label: EPREL registration number
        if (!empty($conf['eprel_code']) && isset($features_by_id[$conf['eprel_code']])) {
            $eprel_code = preg_replace('/[^0-9]/', '', (string) $features_by_id[$conf['eprel_code']]);
            if ($eprel_code !== '') {
                $xml .= '<g:certification>' . "\n";
                $xml .= "\t" . '<g:certification_authority>EC</g:certification_authority>' . "\n";
                $xml .= "\t" . '<g:certification_name>EPREL</g:certification_name>' . "\n";
                $xml .= "\t" . '<g:certification_code>' . $eprel_code . '</g:certification_code>' . "\n";
                $xml .= '</g:certification>' . "\n";
            }
        }

        // Product details: every feature not already sent through another attribute
        if (!empty($conf['product_detail'])) {
            $xml .= $this->buildProductDetailXml($product_features, $this->getMappedFeatureIds($conf));
        }

        // PDF attachments
        if (!empty($conf['document_link'])) {
            $xml .= $this->buildDocumentLinksXml((int) $product['id_product'], $id_lang, $id_shop);
        }

        // Shipping related attributes
        if (!empty($conf['ships_from_country'])) {
            $xml .= '<g:ships_from_country>' . $conf['ships_from_country'] . '</g:ships_from_country>' . "\n";
        }
        if (isset($conf['min_handling_time']) && $conf['min_handling_time'] !== '') {
            $xml .= '<g:min_handling_time>' . (int) $conf['min_handling_time'] . '</g:min_handling_time>' . "\n";
        }
        if (isset($conf['max_handling_time']) && $conf['max_handling_time'] !== '') {
            $xml .= '<g:max_handling_time>' . (int) $conf['max_handling_time'] . '</g:max_handling_time>' . "\n";
        }
        if (!empty($conf['free_shipping_threshold']) && !empty($conf['shipping_country']) && (float) $this->free_shipping['PS_SHIPPING_FREE_PRICE'] > 0) {
            $xml .= '<g:free_shipping_threshold>' . "\n";
            $xml .= "\t" . '<g:country><![CDATA[' . $this->cdataSafe($conf['shipping_country']) . ']]></g:country>' . "\n";
            $xml .= "\t" . '<g:price_threshold>' . $this->formatShopAmount($this->free_shipping['PS_SHIPPING_FREE_PRICE'], $currency) . '</g:price_threshold>' . "\n";
            $xml .= '</g:free_shipping_threshold>' . "\n";
        }
        if (!empty($conf['minimum_order_value']) && !empty($conf['shipping_country']) && (float) Configuration::get('PS_PURCHASE_MINIMUM') > 0) {
            $xml .= '<g:minimum_order_value>' . "\n";
            $xml .= "\t" . '<g:country><![CDATA[' . $this->cdataSafe($conf['shipping_country']) . ']]></g:country>' . "\n";
            $xml .= "\t" . '<g:price>' . $this->formatShopAmount(Configuration::get('PS_PURCHASE_MINIMUM'), $currency) . '</g:price>' . "\n";
            $xml .= '</g:minimum_order_value>' . "\n";
        }

        // Destinations
        if (!empty($conf['excluded_destinations[]'])) {
            foreach ($conf['excluded_destinations[]'] as $destination) {
                if (in_array($destination, self::VALID_EXCLUDED_DESTINATIONS, true)) {
                    $xml .= '<g:excluded_destination>' . $destination . '</g:excluded_destination>' . "\n";
                }
            }
        }

        // Custom labels, shipping label and return policy label
        $labels = [];
        for ($i = 0; $i < self::CUSTOM_LABELS_COUNT; ++$i) {
            $labels['custom_label_' . $i] = isset($conf['custom_label_' . $i]) ? $conf['custom_label_' . $i] : '';
        }
        $labels['shipping_label'] = isset($conf['shipping_label']) ? $conf['shipping_label'] : '';
        $labels['return_policy_label'] = isset($conf['return_policy_label']) ? $conf['return_policy_label'] : '';
        // A return policy label set on the product's category (or inherited
        // from a parent category) takes precedence over the global source.
        $category_return_label = isset($product['category_default'], $this->categories_values[$product['category_default']]['gcat_return_policy_label'])
            ? (string) $this->categories_values[$product['category_default']]['gcat_return_policy_label']
            : '';
        $label_data = null;
        foreach ($labels as $tag => $source) {
            if ($tag === 'return_policy_label' && $category_return_label !== '') {
                $xml .= '<g:return_policy_label><![CDATA[' . $this->cdataSafe($category_return_label) . ']]></g:return_policy_label>' . "\n";
                continue;
            }
            if ($source === '') {
                continue;
            }
            if ($label_data === null) {
                $label_data = $this->getLabelData($product, $id_lang, $features_by_id);
            }
            $value = $this->resolveLabelValue($source, $label_data);
            if ($value !== '') {
                $xml .= '<g:' . $tag . '><![CDATA[' . $this->cdataSafe($value) . ']]></g:' . $tag . '>' . "\n";
            }
        }

        return $xml;
    }

    /**
     * Convert an amount in the shop default currency to $currency, formatted
     * as Google expects it ("12.50 EUR").
     */
    private function formatShopAmount($amount, Currency $currency)
    {
        return number_format((float) Tools::convertPriceFull((float) $amount, null, $currency), $this->getPriceDisplayPrecision(), '.', '') . ' ' . $currency->iso_code;
    }

    /**
     * Ids of the features already exported through a dedicated Google
     * attribute, which must not be repeated as <g:product_detail>.
     *
     * @param array $conf Module configuration
     * @return array
     */
    private function getMappedFeatureIds(array $conf)
    {
        $ids = [];
        foreach (['gender', 'age_group', 'energy_class', 'min_energy_class', 'max_energy_class', 'eprel_code'] as $field) {
            if (!empty($conf[$field])) {
                $ids[] = $conf[$field];
            }
        }
        foreach (['color[]', 'material[]', 'pattern[]', 'size[]'] as $field) {
            if (!empty($conf[$field])) {
                $ids = array_merge($ids, (array) $conf[$field]);
            }
        }
        foreach ($conf as $field => $source) {
            if ((strpos($field, 'custom_label_') === 0 || $field === 'shipping_label' || $field === 'return_policy_label')
                && preg_match('/^feature_([0-9]+)$/', (string) $source, $matches)
            ) {
                $ids[] = $matches[1];
            }
        }

        return $ids;
    }

    /**
     * Product data the custom labels / shipping label / return policy label
     * can be filled from (see GShoppingFlux::VALID_LABEL_SOURCES).
     */
    private function getLabelData(array $product, $id_lang, array $features_by_id)
    {
        return [
            'manufacturer' => !empty($product['id_manufacturer']) ? (string) Manufacturer::getNameById((int) $product['id_manufacturer']) : '',
            'supplier' => !empty($product['id_supplier']) ? (string) Supplier::getNameById((int) $product['id_supplier']) : '',
            'category_default' => $this->getCategoryName($product['category_default'], $id_lang),
            'on_sale' => !empty($product['on_sale']) ? 'on_sale' : 'not_on_sale',
            'condition' => isset($product['condition']) ? (string) $product['condition'] : '',
            'reference' => isset($product['reference']) ? (string) $product['reference'] : '',
            'features' => $features_by_id,
        ];
    }

    /**
     * Name of a category in $id_lang, cached for the current generateFile() run.
     */
    private function getCategoryName($id_category, $id_lang)
    {
        $id_category = (int) $id_category;
        if (!array_key_exists($id_category, $this->categoryNamesCache)) {
            $category = new Category($id_category, (int) $id_lang);
            $this->categoryNamesCache[$id_category] = is_string($category->name) ? $category->name : '';
        }

        return $this->categoryNamesCache[$id_category];
    }

    /**
     * Build up to 5 <g:document_link> from the product PDF attachments.
     */
    private function buildDocumentLinksXml($id_product, $id_lang, $id_shop)
    {
        $xml = '';
        $count = 0;
        $attachments = Product::getAttachmentsStatic((int) $id_lang, (int) $id_product);
        foreach ((array) $attachments as $attachment) {
            if (!isset($attachment['mime']) || Tools::strtolower($attachment['mime']) !== 'application/pdf') {
                continue;
            }
            $link = $this->context->link->getPageLink('attachment', true, (int) $id_lang, 'id_attachment=' . (int) $attachment['id_attachment'], false, (int) $id_shop);
            $xml .= '<g:document_link><![CDATA[' . $this->cdataSafe($link) . ']]></g:document_link>' . "\n";
            if (++$count == 5) {
                break;
            }
        }

        return $xml;
    }

    /**
     * Whether a product row is a PrestaShop pack.
     *
     * @param array $product Product row (p.* columns)
     * @return bool
     */
    private function isPackProduct(array $product)
    {
        return !empty($product['cache_is_pack']) || (isset($product['product_type']) && $product['product_type'] === 'pack');
    }

    /**
     * Index product feature values by id_feature, keeping the first
     * non-empty value of a feature that has several.
     *
     * @param array $features Rows with id_feature and value
     * @return array id_feature => value
     */
    private function indexFeatureValues(array $features)
    {
        $by_id = [];
        foreach ($features as $feature) {
            $id = isset($feature['id_feature']) ? (int) $feature['id_feature'] : 0;
            $value = isset($feature['value']) ? trim((string) $feature['value']) : '';
            if ($id > 0 && $value !== '' && !isset($by_id[$id])) {
                $by_id[$id] = $value;
            }
        }

        return $by_id;
    }

    /**
     * Build <g:product_detail> elements from product features.
     *
     * Google accepts up to 100 details, with a 140 characters name and a
     * 1000 characters value.
     *
     * @param array $features Rows with id_feature, name and value
     * @param array $excluded_ids Feature ids already sent through another attribute
     * @return string
     */
    private function buildProductDetailXml(array $features, array $excluded_ids)
    {
        $excluded_ids = array_map('intval', $excluded_ids);
        $xml = '';
        $count = 0;
        foreach ($features as $feature) {
            if (in_array((int) $feature['id_feature'], $excluded_ids, true)) {
                continue;
            }
            $name = trim((string) (isset($feature['name']) ? $feature['name'] : ''));
            $value = trim((string) (isset($feature['value']) ? $feature['value'] : ''));
            if ($name === '' || $value === '') {
                continue;
            }
            $xml .= '<g:product_detail>' . "\n";
            $xml .= "\t" . '<g:attribute_name><![CDATA[' . $this->cdataSafe(Tools::substr($name, 0, 140)) . ']]></g:attribute_name>' . "\n";
            $xml .= "\t" . '<g:attribute_value><![CDATA[' . $this->cdataSafe(Tools::substr($value, 0, 1000)) . ']]></g:attribute_value>' . "\n";
            $xml .= '</g:product_detail>' . "\n";
            if (++$count == 100) {
                break;
            }
        }

        return $xml;
    }

    /**
     * Build <g:variant_option> elements (attribute group name/value pairs of
     * a combination). Google accepts up to 30, 250 characters each.
     *
     * @param array $options List of ['name' => ..., 'value' => ...]
     * @return string
     */
    private function buildVariantOptionXml(array $options)
    {
        $xml = '';
        $count = 0;
        foreach ($options as $option) {
            $name = trim((string) (isset($option['name']) ? $option['name'] : ''));
            $value = trim((string) (isset($option['value']) ? $option['value'] : ''));
            if ($name === '' || $value === '') {
                continue;
            }
            $xml .= '<g:variant_option>' . "\n";
            $xml .= "\t" . '<g:name><![CDATA[' . $this->cdataSafe(Tools::substr($name, 0, 250)) . ']]></g:name>' . "\n";
            $xml .= "\t" . '<g:value><![CDATA[' . $this->cdataSafe(Tools::substr($value, 0, 250)) . ']]></g:value>' . "\n";
            $xml .= '</g:variant_option>' . "\n";
            if (++$count == 30) {
                break;
            }
        }

        return $xml;
    }

    /**
     * Resolve a label source (see GShoppingFlux::VALID_LABEL_SOURCES, or
     * "feature_<id>") against the data built by getLabelData().
     *
     * @param string $source Label source
     * @param array $data Label data
     * @param int $max_length Google limit for labels
     * @return string The label, or '' when the product has no such value
     */
    private function resolveLabelValue($source, array $data, $max_length = 100)
    {
        $source = (string) $source;
        $value = '';
        if (preg_match('/^feature_([0-9]+)$/', $source, $matches)) {
            $value = isset($data['features'][(int) $matches[1]]) ? $data['features'][(int) $matches[1]] : '';
        } elseif ($source !== 'features' && isset($data[$source]) && is_scalar($data[$source])) {
            $value = $data[$source];
        }
        $value = trim((string) $value);

        return $value === '' ? '' : Tools::substr($value, 0, $max_length);
    }

    /**
     * Normalize an energy efficiency class ("a+ +" => "A++"), or '' when it
     * isn't one of $valid_classes.
     */
    private function normalizeEnergyClass($value, array $valid_classes)
    {
        $value = Tools::strtoupper(preg_replace('/\s+/', '', (string) $value));

        return in_array($value, $valid_classes, true) ? $value : '';
    }

    /**
     * Normalize an ISBN for <g:gtin>: dashes/spaces removed, and ISBN-10
     * converted to ISBN-13 (Google no longer accepts ISBN-10). The check
     * digit must be valid.
     *
     * @param string $isbn
     * @return string ISBN-13, or '' when the value isn't a valid ISBN
     */
    private function normalizeIsbn($isbn)
    {
        $isbn = Tools::strtoupper(preg_replace('/[^0-9Xx]/', '', (string) $isbn));
        if (preg_match('/^97[89][0-9]{10}$/', $isbn)) {
            return $this->getIsbn13CheckDigit(substr($isbn, 0, 12)) === (int) $isbn[12] ? $isbn : '';
        }
        if (!preg_match('/^[0-9]{9}[0-9X]$/', $isbn)) {
            return '';
        }

        // ISBN-10 check digit: weights 10 to 1, modulo 11 ("X" is 10)
        $sum = 0;
        for ($i = 0; $i < 10; ++$i) {
            $sum += ($isbn[$i] === 'X' ? 10 : (int) $isbn[$i]) * (10 - $i);
        }
        if ($sum % 11 !== 0) {
            return '';
        }

        $isbn13 = '978' . substr($isbn, 0, 9);

        return $isbn13 . $this->getIsbn13CheckDigit($isbn13);
    }

    /**
     * EAN-13 / ISBN-13 check digit of the first 12 digits.
     *
     * @param string $digits
     * @return int
     */
    private function getIsbn13CheckDigit($digits)
    {
        $sum = 0;
        for ($i = 0; $i < 12; ++$i) {
            $sum += (int) $digits[$i] * ($i % 2 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    /**
     * Whether a PrestaShop date/datetime value is unset ('', NULL or 0000-00-00...).
     */
    private function isEmptyDate($date)
    {
        $date = trim((string) $date);

        return $date === '' || strpos($date, '0000-00-00') === 0;
    }

    /**
     * Format a PrestaShop date/datetime as ISO 8601 the way Google expects
     * it (YYYY-MM-DDThh:mm+hhmm), or '' when unset or unparsable.
     */
    private function formatGoogleDate($date)
    {
        if ($this->isEmptyDate($date)) {
            return '';
        }
        // strtotime() silently turns 2027-02-30 into 2027-03-02
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim((string) $date), $parts) && !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return '';
        }
        $timestamp = strtotime((string) $date);

        return $timestamp === false ? '' : date('Y-m-d\TH:iO', $timestamp);
    }

    /**
     * <g:availability_date> value: the product availability date, only when
     * it is still to come, and at most one year ahead as Google asks.
     *
     * @param string $date PrestaShop available_date
     * @param int $now Current timestamp
     * @return string
     */
    private function formatAvailabilityDate($date, $now)
    {
        $formatted = $this->formatGoogleDate($date);
        $timestamp = strtotime((string) $date);
        if ($formatted === '' || $timestamp <= (int) $now || $timestamp > strtotime('+1 year', (int) $now)) {
            return '';
        }

        return $formatted;
    }

    /**
     * <g:sale_price_effective_date> value ("start/end") from a specific
     * price from/to dates.
     *
     * A specific price with no end date is applied indefinitely, which is
     * already what Google does with a sale_price sent without effective
     * date: '' is returned. A missing start date means "already started".
     *
     * @param string $from Specific price start ('0000-00-00 00:00:00' when unset)
     * @param string $to Specific price end ('0000-00-00 00:00:00' when unset)
     * @param int $now Current timestamp
     * @return string
     */
    private function buildSalePriceEffectiveDate($from, $to, $now)
    {
        if ($this->isEmptyDate($to)) {
            return '';
        }
        $start = $this->isEmptyDate($from) ? date('Y-m-d H:i:s', (int) $now) : (string) $from;
        $start_formatted = $this->formatGoogleDate($start);
        $end_formatted = $this->formatGoogleDate($to);
        if ($start_formatted === '' || $end_formatted === '' || strtotime($start) >= strtotime((string) $to)) {
            return '';
        }

        return $start_formatted . '/' . $end_formatted;
    }

    /**
     * Format a product dimension for <g:product_length|width|height>:
     * Google accepts cm or in, between 1 and 3000.
     *
     * @param float $value Value in the shop dimension unit
     * @param string $unit PS_DIMENSION_UNIT
     * @return string "20.00 cm", or '' when it can't be expressed
     */
    private function formatProductDimension($value, $unit)
    {
        return $this->formatMeasure($value, $unit, [
            'cm' => ['cm', 1],
            'mm' => ['cm', 0.1],
            'm' => ['cm', 100],
            'in' => ['in', 1],
            'inch' => ['in', 1],
            'inches' => ['in', 1],
        ], 1, 3000);
    }

    /**
     * Format a product weight for <g:product_weight>: Google accepts lb,
     * oz, g or kg, between 0 and 2000.
     *
     * @param float $value Value in the shop weight unit
     * @param string $unit PS_WEIGHT_UNIT
     * @return string "1.50 kg", or '' when it can't be expressed
     */
    private function formatProductWeight($value, $unit)
    {
        return $this->formatMeasure($value, $unit, [
            'kg' => ['kg', 1],
            'kgs' => ['kg', 1],
            'g' => ['g', 1],
            'gr' => ['g', 1],
            'mg' => ['g', 0.001],
            'lb' => ['lb', 1],
            'lbs' => ['lb', 1],
            'oz' => ['oz', 1],
        ], 0, 2000);
    }

    /**
     * Convert $value from $unit with $units (unit => [google unit, factor])
     * and format it, or '' when the unit is unknown, the value is not
     * positive or out of [$min, $max].
     */
    private function formatMeasure($value, $unit, array $units, $min, $max)
    {
        $unit = Tools::strtolower(trim((string) $unit));
        if (!isset($units[$unit])) {
            return '';
        }
        $value = (float) $value * $units[$unit][1];
        if ($value <= 0 || $value < $min || $value > $max) {
            return '';
        }

        return number_format($value, 2, '.', '') . ' ' . $units[$unit][0];
    }
}
