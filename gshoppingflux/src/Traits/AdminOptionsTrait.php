<?php

namespace GShoppingFlux\Traits;

use Carrier;
use Category;
use Configuration;
use Country;
use GShoppingFlux\ArrayHelper;
use GShoppingFlux\GCategories;
use GShoppingFlux\GLangAndCurrency;
use HelperForm;
use ImageType;
use Language;
use Shop;
use Tools;

/**
 * GShoppingFlux admin configuration screen: the dispatcher, the
 * save*() handlers, and the main options / local inventory / reviews
 * forms.
 *
 * @package GShoppingFlux
 * @copyright 2014-2026 Google Shopping Flux Contributors
 * @license Apache License 2.0
 */
trait AdminOptionsTrait
{
    public function getContent()
    {
        $id_lang = $this->context->language->id;
        $languages = $this->context->controller->getLanguages();
        $shops = Shop::getShops(true, null, true);
        $shop_id = $this->context->shop->id;
        $shop_group_id = Shop::getGroupFromShop($shop_id);

        // Check for multishop restrictions
        if (count($shops) > 1 && Shop::getContext() != 1) {
            $this->_html .= $this->getWarningMultishopHtml();
            return $this->_html;
        }

        // Display current shop info
        if (Shop::isFeatureActive()) {
            $this->_html .= $this->getCurrentShopInfoMsg();
        }

        // Handle form submissions
        $this->processFormSubmissions($languages, $shop_id, $shop_group_id);

        // Render forms and lists
        $this->renderAdminContent();

        return $this->_html;
    }

    /**
     * Process admin form submissions
     *
     * @param array $languages Array of available languages
     * @param int $shop_id Current shop ID
     * @param int $shop_group_id Current shop group ID
     * @return void
     */
    private function processFormSubmissions($languages, $shop_id, $shop_group_id)
    {
        // Process main flux options
        if (Tools::isSubmit('submitFluxOptions')) {
            $this->saveFluxOptions($languages, $shop_id, $shop_group_id);
        }
        // Process local inventory options
        elseif (Tools::isSubmit('submitLocalInventoryFluxOptions')) {
            $this->saveLocalInventoryOptions($shop_id, $shop_group_id);
        }
        // Process reviews export
        elseif (Tools::isSubmit('submitReviewsFluxOptions')) {
            $this->confirm = $this->l('The settings have been updated.');
            $this->generateXMLFiles(0, $shop_id, $shop_group_id, false, true);
        }
        // Process category update
        elseif (Tools::isSubmit('updateCategory')) {
            $this->saveCategory($shop_group_id, $shop_id);
        }
        // Process language update
        elseif (Tools::isSubmit('updateLanguage')) {
            $this->saveLanguage($shop_id, $shop_group_id);
        }
    }

    /**
     * Save flux (main export) options
     *
     * @param array $languages Available languages
     * @param int $shop_id Shop ID
     * @param int $shop_group_id Shop group ID
     * @return void
     */

    /**
     * Report the outcome of a Configuration::updateValue() batch: an error
     * message on failure, or a confirmation plus a feed regeneration on
     * success. Shared by saveFluxOptions() and saveLocalInventoryOptions().
     */
    private function reportSaveResult($updated, $shop_id, $shop_group_id, $local_inventory = false)
    {
        if (!$updated) {
            $shop = new Shop($shop_id);
            $this->_html .= $this->displayError(sprintf($this->l('Unable to update settings for shop: %s'), $shop->name));

            return;
        }

        $this->confirm = $this->l('The settings have been updated.');
        $this->generateXMLFiles(0, $shop_id, $shop_group_id, $local_inventory);
        $this->_html .= $this->displayConfirmation($this->confirm);
    }

    private function saveFluxOptions($languages, $shop_id, $shop_group_id)
    {
        $updated = true;

        // Build product type array
        $product_type = [];
        $product_type_lang = Tools::getValue('product_type');
        foreach ($languages as $k => $lang) {
            $product_type[$lang['id_lang']] = $product_type_lang[$k];
        }

        // Whitelist incoming values backed by a fixed option list
        $title = Tools::getValue('title');
        if (!in_array($title, self::VALID_TITLES, true)) {
            $title = 'name+attributes';
        }
        $description = Tools::getValue('description');
        if (!in_array($description, self::VALID_DESCRIPTIONS, true)) {
            $description = 'short';
        }
        $shipping_mode = Tools::getValue('shipping_mode');
        if (!in_array($shipping_mode, self::VALID_SHIPPING_MODES, true)) {
            $shipping_mode = 'none';
        }
        $mpn_type = Tools::getValue('mpn_type');
        if (!in_array($mpn_type, self::VALID_MPN_TYPES, true)) {
            $mpn_type = 'reference';
        }
        $gender = Tools::getValue('gender');
        if (!in_array($gender, self::VALID_GENDERS, true)) {
            $gender = '';
        }
        $age_group = Tools::getValue('age_group');
        if (!in_array($age_group, self::VALID_AGE_GROUPS, true)) {
            $age_group = '';
        }

        // Update all configuration values
        $updated &= Configuration::updateValue('GS_PRODUCT_TYPE', $product_type, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_TITLE', $title, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_CAPITALIZE_TITLE', (int) (bool) Tools::getValue('capitalize_title'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_DESCRIPTION', $description, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_SHIPPING_MODE', $shipping_mode, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_SHIPPING_PRICE', (float) Tools::getValue('shipping_price'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_SHIPPING_COUNTRY', Tools::getValue('shipping_country'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_SHIPPING_COUNTRIES', ArrayHelper::safeImplode((array) Tools::getValue('shipping_countries')), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_CARRIERS_EXCLUDED', ArrayHelper::safeImplode((array) Tools::getValue('carriers_excluded')), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_IMG_TYPE', Tools::getValue('img_type'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_MPN_TYPE', $mpn_type, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_GENDER', $gender, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_AGE_GROUP', $age_group, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_ATTRIBUTES', Tools::getValue('export_attributes'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_COLOR', ArrayHelper::safeImplode((array) Tools::getValue('color')), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_MATERIAL', ArrayHelper::safeImplode((array) Tools::getValue('material')), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_PATTERN', ArrayHelper::safeImplode((array) Tools::getValue('pattern')), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_SIZE', ArrayHelper::safeImplode((array) Tools::getValue('size')), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_EXPORT_MIN_PRICE', (float) Tools::getValue('export_min_price'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_NO_GTIN', (int) (bool) Tools::getValue('no_gtin'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_SHIPPING_DIMENSION', (int) (bool) Tools::getValue('shipping_dimension'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_NO_BRAND', (int) (bool) Tools::getValue('no_brand'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_ID_EXISTS_TAG', (int) (bool) Tools::getValue('id_exists_tag'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_EXPORT_NAP', (int) (bool) Tools::getValue('export_nap'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_EXPORT_NOT_ORDERABLE', (int) (bool) Tools::getValue('export_not_orderable'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_EXCLUDE_OOS_WITHOUT_DATE', (int) (bool) Tools::getValue('exclude_oos_without_date'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_CARRIER_TRANSIT_TIMES', $this->formatTransitTimes($this->getSubmittedTransitTimes()), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_QUANTITY', (int) (bool) Tools::getValue('quantity'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_FEATURED_PRODUCTS', (int) (bool) Tools::getValue('featured_products'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_GEN_FILE_IN_ROOT', (int) (bool) Tools::getValue('gen_file_in_root'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_FILE_PREFIX', trim(Tools::getValue('file_prefix')), false, (int) $shop_group_id, (int) $shop_id);
        $cron_token = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) Tools::getValue('cron_token')));
        $updated &= Configuration::updateValue('GS_CRON_TOKEN', $cron_token, false, (int) $shop_group_id, (int) $shop_id);
        $updated &= Configuration::updateValue('GS_AUTOEXPORT_ON_SAVE', (int) (bool) Tools::getValue('autoexport_on_save'), false, (int) $shop_group_id, (int) $shop_id);
        $updated &= $this->saveAdditionalAttributesOptions($shop_id, $shop_group_id);

        $this->reportSaveResult($updated, $shop_id, $shop_group_id);
    }

    /**
     * Save the "Additional Google attributes" panel of the main form
     * (same submit as saveFluxOptions(), split out to keep it readable).
     *
     * @param int $shop_id Shop ID
     * @param int $shop_group_id Shop group ID
     * @return bool True when every value was saved
     */
    private function saveAdditionalAttributesOptions($shop_id, $shop_group_id)
    {
        $oos_availability = Tools::getValue('oos_availability');
        if (!in_array($oos_availability, self::VALID_OOS_AVAILABILITY, true)) {
            $oos_availability = 'preorder';
        }
        $size_system = Tools::getValue('size_system');
        if (!in_array($size_system, self::VALID_SIZE_SYSTEMS, true)) {
            $size_system = '';
        }
        $size_type = Tools::getValue('size_type');
        if (!in_array($size_type, self::VALID_SIZE_TYPES, true)) {
            $size_type = '';
        }
        $excluded_destinations = array_intersect((array) Tools::getValue('excluded_destinations'), self::VALID_EXCLUDED_DESTINATIONS);
        list($min_handling_time, $max_handling_time) = $this->sanitizeHandlingTimes(Tools::getValue('min_handling_time'), Tools::getValue('max_handling_time'));

        $values = [
            'GS_GTIN_ISBN' => (int) (bool) Tools::getValue('gtin_isbn'),
            'GS_OOS_AVAILABILITY' => $oos_availability,
            'GS_AVAILABILITY_DATE' => (int) (bool) Tools::getValue('availability_date'),
            'GS_SALE_PRICE_DATES' => (int) (bool) Tools::getValue('sale_price_dates'),
            'GS_COST_OF_GOODS' => (int) (bool) Tools::getValue('cost_of_goods'),
            'GS_UNIT_PRICING_MEASURE' => (int) (bool) Tools::getValue('unit_pricing_measure'),
            'GS_IS_BUNDLE' => (int) (bool) Tools::getValue('is_bundle'),
            'GS_ITEM_GROUP_TITLE' => (int) (bool) Tools::getValue('item_group_title'),
            'GS_VARIANT_OPTION' => (int) (bool) Tools::getValue('variant_option'),
            'GS_PRODUCT_DETAIL' => (int) (bool) Tools::getValue('product_detail'),
            'GS_PRODUCT_DIMENSIONS' => (int) (bool) Tools::getValue('product_dimensions'),
            'GS_DOCUMENT_LINK' => (int) (bool) Tools::getValue('document_link'),
            'GS_ADULT' => (int) (bool) Tools::getValue('adult'),
            'GS_ENERGY_CLASS' => $this->sanitizeFeatureId(Tools::getValue('energy_class')),
            'GS_MIN_ENERGY_CLASS' => $this->sanitizeFeatureId(Tools::getValue('min_energy_class')),
            'GS_MAX_ENERGY_CLASS' => $this->sanitizeFeatureId(Tools::getValue('max_energy_class')),
            'GS_EPREL_CODE' => $this->sanitizeFeatureId(Tools::getValue('eprel_code')),
            'GS_SIZE_SYSTEM' => $size_system,
            'GS_SIZE_TYPE' => $size_type,
            'GS_SHIPS_FROM_COUNTRY' => $this->sanitizeCountryCode(Tools::getValue('ships_from_country')),
            'GS_MIN_HANDLING_TIME' => $min_handling_time,
            'GS_MAX_HANDLING_TIME' => $max_handling_time,
            'GS_FREE_SHIPPING_THRESHOLD' => (int) (bool) Tools::getValue('free_shipping_threshold'),
            'GS_MINIMUM_ORDER_VALUE' => (int) (bool) Tools::getValue('minimum_order_value'),
            'GS_EXCLUDED_DESTINATIONS' => ArrayHelper::safeImplode(array_values($excluded_destinations)),
            'GS_SHIPPING_LABEL' => $this->sanitizeLabelSource(Tools::getValue('shipping_label'), self::VALID_LABEL_SOURCES),
            'GS_RETURN_POLICY_LABEL' => $this->sanitizeLabelSource(Tools::getValue('return_policy_label'), self::VALID_LABEL_SOURCES),
        ];
        for ($i = 0; $i < self::CUSTOM_LABELS_COUNT; ++$i) {
            $values['GS_CUSTOM_LABEL_' . $i] = $this->sanitizeLabelSource(Tools::getValue('custom_label_' . $i), self::VALID_LABEL_SOURCES);
        }

        $updated = true;
        foreach ($values as $key => $value) {
            $updated &= Configuration::updateValue($key, $value, false, (int) $shop_group_id, (int) $shop_id);
        }

        return (bool) $updated;
    }

    /**
     * Whitelist a custom label / shipping label / return policy label
     * source: one of $valid_sources, or "feature_<id_feature>".
     *
     * @param mixed $source Submitted value
     * @param array $valid_sources Accepted fixed sources (GShoppingFlux::VALID_LABEL_SOURCES)
     * @return string The source, or '' (no label) when not accepted
     */
    private function sanitizeLabelSource($source, array $valid_sources)
    {
        $source = (string) $source;
        if (in_array($source, $valid_sources, true) || preg_match('/^feature_[1-9][0-9]*$/', $source)) {
            return $source;
        }

        return '';
    }

    /**
     * Normalize a feature <select> value: a positive id_feature, or ''.
     *
     * @param mixed $id_feature Submitted value
     * @return string
     */
    private function sanitizeFeatureId($id_feature)
    {
        return ctype_digit((string) $id_feature) && (int) $id_feature > 0 ? (string) (int) $id_feature : '';
    }

    /**
     * Normalize an ISO 3166-1 alpha-2 country code, or '' when invalid.
     *
     * @param mixed $code Submitted value
     * @return string
     */
    private function sanitizeCountryCode($code)
    {
        $code = Tools::strtoupper(trim((string) $code));

        return preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
    }

    /**
     * Normalize the min/max handling times (whole business days, >= 0).
     *
     * An empty or non-numeric value means "not exported". When both are
     * set but swapped, they are put back in order since Google rejects a
     * min_handling_time greater than max_handling_time.
     *
     * @param mixed $min Submitted min_handling_time
     * @param mixed $max Submitted max_handling_time
     * @return array [min, max], each a numeric string or ''
     */
    private function sanitizeHandlingTimes($min, $max)
    {
        $min = trim((string) $min);
        $max = trim((string) $max);
        $min = ctype_digit($min) ? (string) (int) $min : '';
        $max = ctype_digit($max) ? (string) (int) $max : '';

        if ($min !== '' && $max !== '' && (int) $min > (int) $max) {
            return [$max, $min];
        }

        return [$min, $max];
    }

    /**
     * Normalize a category return policy label: plain text, at most 50
     * characters (Google's limit for <g:return_policy_label>), '' to inherit.
     *
     * @param mixed $label Submitted value
     * @return string
     */
    private function sanitizeReturnPolicyLabel($label)
    {
        $label = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $label)));

        return Tools::substr($label, 0, 50);
    }

    /**
     * Transit times submitted in the main form, one "transit_time_<id_reference>"
     * field per carrier.
     *
     * @return array id_reference => [min, max]
     */
    private function getSubmittedTransitTimes()
    {
        $times = [];
        foreach (Carrier::getCarriers($this->context->language->id, false, false, null, null, Carrier::ALL_CARRIERS) as $carrier) {
            $id_reference = (int) $carrier['id_reference'];
            $time = $this->sanitizeTransitTime(Tools::getValue('transit_time_' . $id_reference));
            if ($time !== null) {
                $times[$id_reference] = $time;
            }
        }

        return $times;
    }

    /**
     * Parse a transit time typed as "min-max" business days (e.g. "1-3"),
     * or a single number for min = max.
     *
     * @param mixed $value
     * @return array|null [min, max], null when empty or invalid
     */
    private function sanitizeTransitTime($value)
    {
        if (!preg_match('/^\s*(\d{1,3})\s*(?:-\s*(\d{1,3})\s*)?$/', (string) $value, $matches)) {
            return null;
        }
        $min = (int) $matches[1];
        $max = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : $min;

        return $min <= $max ? [$min, $max] : [$max, $min];
    }

    /**
     * Serialize transit times for GS_CARRIER_TRANSIT_TIMES: "ref:min-max;ref:min-max".
     *
     * @param array $times id_reference => [min, max]
     * @return string
     */
    private function formatTransitTimes(array $times)
    {
        $parts = [];
        foreach ($times as $id_reference => $time) {
            $parts[] = (int) $id_reference . ':' . (int) $time[0] . '-' . (int) $time[1];
        }

        return implode(';', $parts);
    }

    /**
     * Read GS_CARRIER_TRANSIT_TIMES back.
     *
     * @param string $value
     * @return array id_reference => [min, max]
     */
    private function parseTransitTimes($value)
    {
        $times = [];
        foreach (ArrayHelper::safeExplode((string) $value) as $part) {
            if (preg_match('/^(\d+):(\d+)-(\d+)$/', trim($part), $matches) && (int) $matches[2] <= (int) $matches[3]) {
                $times[(int) $matches[1]] = [(int) $matches[2], (int) $matches[3]];
            }
        }

        return $times;
    }

    /**
     * Save local inventory options
     *
     * @param int $shop_id Shop ID
     * @param int $shop_group_id Shop group ID
     * @return void
     */
    private function saveLocalInventoryOptions($shop_id, $shop_group_id)
    {
        $updated = Configuration::updateValue('GS_LOCAL_SHOP_CODE', Tools::getValue('store_code'), false, (int) $shop_group_id, (int) $shop_id);

        $this->reportSaveResult($updated, $shop_id, $shop_group_id, true);
    }

    /**
     * Save category mapping update
     *
     * @param int $shop_group_id Shop group ID
     * @param int $shop_id Shop ID
     * @return void
     */
    private function saveCategory($shop_group_id, $shop_id)
    {
        $id_gcategory = (int) Tools::getValue('id_gcategory', 0);
        $export = (int) Tools::getValue('export', 0);
        $condition = Tools::getValue('condition');
        if (!in_array($condition, self::VALID_CONDITIONS, true)) {
            $condition = '';
        }
        $availability = Tools::getValue('availability');
        if (!in_array($availability, self::VALID_AVAILABILITY, true)) {
            $availability = '';
        }
        $gender = Tools::getValue('gender');
        if (!in_array($gender, self::VALID_GENDERS, true)) {
            $gender = '';
        }
        $age_group = Tools::getValue('age_group');
        if (!in_array($age_group, self::VALID_AGE_GROUPS, true)) {
            $age_group = '';
        }
        $color = ArrayHelper::safeImplode((array) Tools::getValue('color'));
        $material = ArrayHelper::safeImplode((array) Tools::getValue('material'));
        $pattern = ArrayHelper::safeImplode((array) Tools::getValue('pattern'));
        $size = ArrayHelper::safeImplode((array) Tools::getValue('size'));
        $return_policy_label = $this->sanitizeReturnPolicyLabel(Tools::getValue('return_policy_label'));

        if (Tools::isSubmit('updatecateg')) {
            $gcateg = [];
            foreach (Language::getLanguages(false) as $lang) {
                $gcateg[$lang['id_lang']] = Tools::getValue('gcategory_' . (int) $lang['id_lang']);
            }

            GCategories::update($id_gcategory, $gcateg, $export, $condition, $availability, $gender, $age_group, $color, $material, $pattern, $size, $shop_id, $return_policy_label);
            $this->confirm = $this->l('Google category has been updated.');
        }

        // Auto-export if enabled
        if (Configuration::get('GS_AUTOEXPORT_ON_SAVE', 0, $shop_group_id, $shop_id) == 1) {
            $this->generateXMLFiles(0, $shop_id, $shop_group_id);
        }

        $this->_html .= $this->displayConfirmation($this->confirm);
    }

    /**
     * Save language-currency configuration
     *
     * @param int $shop_id Shop ID
     * @param int $shop_group_id Shop group ID
     * @return void
     */
    private function saveLanguage($shop_id, $shop_group_id)
    {
        $id_glang = (int) Tools::getValue('id_glang', 0);
        $currencies = ArrayHelper::safeImplode((array) Tools::getValue('currencies'));
        $tax_included = (int) Tools::getValue('tax_included', 0);
        $export = (int) Tools::getValue('active', 0);

        if (Tools::isSubmit('updatelang')) {
            GLangAndCurrency::update($id_glang, $currencies, $tax_included, (int) Shop::getContextShopID());
            $this->confirm = $this->l('Language configuration has been saved.');
        }

        if ($export && Configuration::get('GS_AUTOEXPORT_ON_SAVE', 0, $shop_group_id, $shop_id) == 1) {
            $this->generateXMLFiles($id_glang, $shop_id, $shop_group_id);
        } else {
            $this->_html .= $this->displayConfirmation($this->confirm);
        }
    }

    /**
     * Render admin panel content
     *
     * @return void
     */
    private function renderAdminContent()
    {
        $id_lang = $this->context->language->id;
        $shop_id = $this->context->shop->id;

        // Check if categories exist
        $categories = GCategories::gets((int) $id_lang, null, (int) $shop_id);
        if (!count($categories)) {
            return;
        }

        // Determine which forms/lists to display
        if ((Tools::getIsset('updategshoppingflux') || Tools::getIsset('statusgshoppingflux')) && !Tools::getValue('updategshoppingflux')) {
            $this->_html .= $this->renderCategForm();
            $this->_html .= $this->renderCategList();
        } elseif ((Tools::getIsset('updategshoppingflux_lc') || Tools::getIsset('statusgshoppingflux_lc')) && !Tools::getValue('updategshoppingflux_lc')) {
            $this->_html .= $this->renderLangForm();
            $this->_html .= $this->renderLangList();
        } else {
            $this->_html .= $this->getRootAvailabilityWarningHtml((int) $shop_id);
            $this->_html .= $this->renderForm();
            $this->_html .= $this->renderLocalInventoryForm();
            $this->_html .= $this->renderReviewsForm();
            $this->_html .= $this->renderCategList();
            $this->_html .= $this->renderLangList();
            $this->_html .= $this->renderInfo();
        }
    }

    // ============================================================
    // HELPER METHODS - FORM RENDERING
    // ============================================================

    /**
     * Display warning for multishop context
     *
     * @return string HTML warning message
     */
    private function getWarningMultishopHtml()
    {
        return '<p class="alert alert-warning">' . $this->l('You cannot manage Google categories from a "All Shops" or a "Group Shop" context, select directly the shop you want to edit') . '</p>';
    }

    /**
     * Warn when the shop's root category forces a Google availability:
     * every category inherits it, so products are never exported with the
     * availability computed from their stock. Versions before 1.10.0 set
     * "in stock" there on install.
     *
     * @param int $shop_id
     * @return string HTML warning message, or '' when there is no override
     */
    private function getRootAvailabilityWarningHtml($shop_id)
    {
        $root = Category::getRootCategory((int) $this->context->language->id, new Shop((int) $shop_id));
        $availability = '';
        foreach ((array) GCategories::get((int) $root->id, (int) $this->context->language->id, (int) $shop_id) as $mapping) {
            if (!empty($mapping['availability']) && (int) $mapping['id_shop'] === (int) $shop_id) {
                $availability = $mapping['availability'];
            }
        }
        if ($availability === '') {
            return '';
        }

        return '<p class="alert alert-warning">' . sprintf(
            $this->l('The root category "%1$s" forces the "%2$s" availability, inherited by every category without its own value: all the products are exported as "%2$s", whatever their stock. Edit this category in the list below and empty its "Products\' availability" to export the availability of each product.'),
            Tools::safeOutput($root->name),
            Tools::safeOutput($availability)
        ) . '</p>';
    }

    /**
     * Display current shop info message
     *
     * @return string HTML info message
     */
    private function getCurrentShopInfoMsg()
    {
        $shop_info = null;

        if (Shop::getContext() == Shop::CONTEXT_SHOP) {
            $shop_info = sprintf($this->l('The modifications will be applied to shop: %s'), $this->context->shop->name);
        } elseif (Shop::getContext() == Shop::CONTEXT_GROUP) {
            $shop_info = sprintf($this->l('The modifications will be applied to this group: %s'), Shop::getContextShopGroup()->name);
        } else {
            $shop_info = $this->l('The modifications will be applied to all shops');
        }

        return '<div class="alert alert-info">' . $shop_info . '</div>';
    }
    /**
     * Build a HelperForm 'switch' (Enabled/Disabled) field definition.
     *
     * Collapses the boilerplate repeated across every boolean option in
     * renderForm()/renderCategForm()/renderLangForm() into one place.
     *
     * @param string $name Field name
     * @param string $label Field label
     * @param string|null $desc Optional field description
     * @param array $options Optional overrides: 'on_id'/'off_id' for the
     *                       'values' ids (default active_on/active_off),
     *                       'disabled' => true to render it read-only
     * @return array HelperForm field definition
     */
    private function boolSwitchField($name, $label, $desc = null, array $options = [])
    {
        $onId = isset($options['on_id']) ? $options['on_id'] : 'active_on';
        $offId = isset($options['off_id']) ? $options['off_id'] : 'active_off';

        $field = [
            'type' => 'switch',
            'label' => $label,
            'name' => $name,
            'is_bool' => true,
            'values' => [
                [
                    'id' => $onId,
                    'value' => 1,
                    'label' => $this->l('Enabled'),
                ],
                [
                    'id' => $offId,
                    'value' => 0,
                    'label' => $this->l('Disabled'),
                ],
            ],
        ];

        if ($desc !== null) {
            $field['desc'] = $desc;
        }

        if (!empty($options['disabled'])) {
            $field['disabled'] = true;
        }

        return $field;
    }

    /**
     * Render main configuration form
     *
     * Generates the main admin panel form with all module configuration options
     * including product type, shipping, image type, attributes, and export settings.
     *
     * @return string Generated HTML form
     */
    public function renderForm()
    {
        // Initialize form helper
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;

        $lang = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        $this->fields_form = [];
        $helper->module = $this;
        $helper->identifier = $this->identifier;
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFieldsValues($this->context->shop->id),
            'id_language' => $this->context->language->id,
            'languages' => $this->context->controller->getLanguages(),
        ];

        // Get shop data for form options
        $id_lang = $this->context->language->id;
        $id_shop = $this->context->shop->id;
        $img_types = ImageType::getImagesTypes('products');

        // Build feature selection options
        $features = [
            [
                'id_feature' => '',
                'name' => $this->l('Product feature doesn\'t exist'),
            ],
        ];
        $features = array_merge($features, $this->getShopFeatures($id_lang, $id_shop));

        // Build title type options
        $titles = [
            [
                'id_title' => 'name+attributes',
                'name' => $this->l('Name and attributes')
            ],
            [
                'id_title' => 'name+attributes+brand',
                'name' => $this->l('Name and attributes and brand')
            ]
        ];

        // Build description type options
        $descriptions = [
            [
                'id_desc' => 'short',
                'name' => $this->l('Short description'),
            ],
            [
                'id_desc' => 'long',
                'name' => $this->l('Long description'),
            ],
            [
                'id_desc' => 'short+long',
                'name' => $this->l('Short and long description'),
            ],
            [
                'id_desc' => 'meta',
                'name' => $this->l('Meta description'),
            ],
        ];

        // Build MPN type options
        $mpn_types = [
            [
                'id_mpn' => 'reference',
                'name' => $this->l('Reference'),
            ],
            [
                'id_mpn' => 'supplier_reference',
                'name' => $this->l('Supplier reference'),
            ],
            [
                'id_mpn' => 'mpn',
                'name' => $this->l('MPN field (PrestaShop 1.7.7+)'),
            ],
        ];

        // Form description with helpful links and instructions
        $form_desc = html_entity_decode($this->l('Please visit and read the <a href="http://support.google.com/merchants/answer/188494" target="_blank">Google Shopping Products Feed Specification</a> if you don\'t know how to configure these options. <br/> If all your shop products match the same Google Shopping category, you can attach it to your home category in the table below, sub-categories will automatically get the same setting. No need to fill each Google category field. <br/> Products in categories with no Google category specified are exported in the Google Shopping category linked to the nearest parent.'));


        // Build form fields array
        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('Parameters'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    // Product type field
                    [
                        'type' => 'text',
                        'label' => $this->l('Default product type'),
                        'name' => 'product_type[]',
                        // 'class' => 'fixed-width-xl',
                        'lang' => true,
                        'desc' => $this->l('Your shop\'s default product type, ie: if you sell pants and shirts, and your main categories are "Men", "Women", "Kids", enter "Clothing" here. That will be exported as your shop main category. This setting is optional and can be left empty. Besides the module requires that at least main category of your shop is correctly linked to a Google product category.'),
                    ],
                    // Title type selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Title type'),
                        'name' => 'title',
                        'default_value' => $helper->tpl_vars['fields_value']['title'],
                        'options' => [
                            'query' => $titles,
                            'id' => 'id_title',
                            'name' => 'name',
                        ]
                    ],
                    // Option to capitalize each words of title and short title
                    $this->boolSwitchField(
                        'capitalize_title',
                        $this->l('Capitalize words of title and short title'),
                        $this->l('Uppercases the first letter of each word. Words that already contain capitals after their first letter (sizes, acronyms, brands) are kept as-is, e.g. "iPhone case size XL" becomes "iPhone Case Size XL".')
                    ),
                    // Description type selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Description type'),
                        'name' => 'description',
                        'default_value' => $helper->tpl_vars['fields_value']['description'],
                        'options' => [
                            // 'default' => array('value' => 0, 'label' => $this->l('Choose description type')),
                            'query' => $descriptions,
                            'id' => 'id_desc',
                            'name' => 'name',
                        ],
                    ],
                    // Shipping method selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Shipping Methods'),
                        'name' => 'shipping_mode',
                        'options' => [
                            'query' => [
                                [
                                    'id_mode' => 'none',
                                    'name' => $this->l('No shipping method'),
                                ],
                                [
                                    'id_mode' => 'fixed',
                                    'name' => $this->l('Price fixed'),
                                ],
                                [
                                    'id_mode' => 'full',
                                    'name' => $this->l('Generate shipping costs in several countries [EXPERIMENTAL]'),
                                ],
                            ],
                            'id' => 'id_mode',
                            'name' => 'name',
                        ],
                    ],
                    // Fixed shipping price
                    [
                        'type' => 'text',
                        'label' => $this->l('Shipping price'),
                        'name' => 'shipping_price',
                        'class' => 'fixed-width-xs',
                        'prefix' => $this->context->currency->sign,
                        'desc' => $this->l('This field is used for "Price fixed".'),
                    ],
                    // Shipping country field
                    [
                        'type' => 'text',
                        'label' => $this->l('Shipping country'),
                        'name' => 'shipping_country',
                        'class' => 'fixed-width-xs',
                        'desc' => $this->l('This field is used for "Price fixed".'),
                    ],
                    // Multi-country shipping selection
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Shipping countries'),
                        'name' => 'shipping_countries[]',
                        'options' => [
                            'query' => array_merge([
                                [
                                    'id_country' => 'all',
                                    'name' => $this->l('All'),
                                ],
                            ], Country::getCountries($this->context->language->id, true)),
                            'id' => 'id_country',
                            'name' => 'name',
                        ],
                        'desc' => $this->l('This field is used for "Generate shipping costs in several countries". Hold [Ctrl] key pressed to select multiple country.'),
                    ],
                    // Carrier exclusion selector
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Carriers to exclude'),
                        'name' => 'carriers_excluded[]',
                        'options' => [
                            'query' => array_merge([
                                [
                                    'id_carrier' => 'no',
                                    'name' => $this->l('No'),
                                ],
                            ], Carrier::getCarriers($this->context->language->id, false, false, null, null, Carrier::ALL_CARRIERS)),
                            'id' => 'id_carrier',
                            'name' => 'name',
                        ],
                        'desc' => $this->l('This field is used for "Generate shipping costs in several countries". Hold [Ctrl] key pressed to select multiple carriers.'),
                    ],
                    // Image type selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Images type'),
                        'name' => 'img_type',
                        'default_value' => $helper->tpl_vars['fields_value']['img_type'],
                        'options' => [
                            // 'default' => array('value' => 0, 'label' => $this->l('Choose image type')),
                            'query' => $img_types,
                            'id' => 'name',
                            'name' => 'name',
                        ],
                    ],
                    // MPN type selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Manufacturers References type (MPN)'),
                        'name' => 'mpn_type',
                        'default_value' => $helper->tpl_vars['fields_value']['mpn_type'],
                        'options' => [
                            'query' => $mpn_types,
                            'id' => 'id_mpn',
                            'name' => 'name',
                        ],
                    ],
                    // Minimum price filter
                    [
                        'type' => 'text',
                        'label' => $this->l('Minimum product price'),
                        'name' => 'export_min_price',
                        'class' => 'fixed-width-xs',
                        'prefix' => $this->context->currency->sign,
                        'desc' => $this->l('Products at lower price are not exported. Enter 0.00 for no use.'),
                        'required' => true,
                    ],
                    // Gender feature selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Products gender feature'),
                        'name' => 'gender',
                        'default_value' => $helper->tpl_vars['fields_value']['gender'],
                        'options' => [
                            'query' => $features,
                            'id' => 'id_feature',
                            'name' => 'name',
                        ],
                    ],
                    // Age group feature selector
                    [
                        'type' => 'select',
                        'label' => $this->l('Products age group feature'),
                        'name' => 'age_group',
                        'default_value' => $helper->tpl_vars['fields_value']['age_group'],
                        'options' => [
                            'query' => $features,
                            'id' => 'id_feature',
                            'name' => 'name',
                        ],
                    ],
                    // Color feature multi-selector
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Products color feature'),
                        'name' => 'color[]',
                        'default_value' => $helper->tpl_vars['fields_value']['color[]'],
                        'options' => [
                            'query' => $features,
                            'id' => 'id_feature',
                            'name' => 'name',
                        ],
                        'desc' => $this->l('Hold [Ctrl] key pressed to select multiple color features.'),
                    ],
                    // Material feature multi-selector
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Products material feature'),
                        'name' => 'material[]',
                        'default_value' => $helper->tpl_vars['fields_value']['material[]'],
                        'options' => [
                            'query' => $features,
                            'id' => 'id_feature',
                            'name' => 'name',
                        ],
                        'desc' => $this->l('Hold [Ctrl] key pressed to select multiple material features.'),
                    ],
                    // Pattern feature multi-selector
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Products pattern feature'),
                        'name' => 'pattern[]',
                        'default_value' => $helper->tpl_vars['fields_value']['pattern[]'],
                        'options' => [
                            'query' => $features,
                            'id' => 'id_feature',
                            'name' => 'name',
                        ],
                        'desc' => $this->l('Hold [Ctrl] key pressed to select multiple pattern features.'),
                    ],
                    // Size feature multi-selector
                    [
                        'type' => 'select',
                        'multiple' => true,
                        'label' => $this->l('Products size feature'),
                        'name' => 'size[]',
                        'default_value' => $helper->tpl_vars['fields_value']['size[]'],
                        'options' => [
                            'query' => $features,
                            'id' => 'id_feature',
                            'name' => 'name',
                        ],
                        'desc' => $this->l('Hold [Ctrl] key pressed to select multiple size features.'),
                    ],
                    // Export attributes toggle
                    $this->boolSwitchField(
                        'export_attributes',
                        $this->l('Export attributes combinations'),
                        $this->l('If checked, one product is exported for each attributes combination. Products should have at least one attribute filled in order to be exported as combinations.')
                    ),
                    // GTIN export toggle
                    $this->boolSwitchField(
                        'no_gtin',
                        $this->l('Export products with no GTIN code'),
                        $this->l('Allow export of products, that no not have a GTIN code (EAN13/UPC)')
                    ),
                    // Shipping dimensions export toggle
                    $this->boolSwitchField(
                        'shipping_dimension',
                        $this->l('Export products shipping dimensions'),
                        $this->l('Allow export of dimension for each products, if typed in product details')
                    ),
                    // No brand products toggle
                    $this->boolSwitchField(
                        'no_brand',
                        $this->l('Export products with no brand'),
                        $this->l('Allow export of products, that no not have a brand (Manufacturer)')
                    ),
                    // Identifier exists tag toggle
                    $this->boolSwitchField(
                        'id_exists_tag',
                        $this->l('Set <identifier_exists> tag to "no"'),
                        $this->l('Exports <g:identifier_exists>no</g:identifier_exists> for products that have neither a GTIN nor a brand along with an MPN.') . ' <a href="https://support.google.com/merchants/answer/6324478?hl=en" target="_blank">' . $this->l('identifier_exists: Definition') . '</a>'
                    ),
                    // Non-available products export toggle
                    $this->boolSwitchField(
                        'export_nap',
                        $this->l('Export out of stock products'),
                        $this->l('Allow export of products with no stock left (including the ones that can still be ordered, exported as preorder/backorder).')
                    ),
                    // Not orderable products export toggle
                    $this->boolSwitchField(
                        'export_not_orderable',
                        $this->l('Export products not available for order'),
                        $this->l('Allow export of products whose "Available for order" option is disabled, whatever their stock. They are exported as out of stock.')
                    ),
                    // Quantity export toggle
                    $this->boolSwitchField('quantity', $this->l('Export product quantity')),
                    // On sale indicator export toggle
                    $this->boolSwitchField('featured_products', $this->l('Export "On Sale" indication')),
                    // File generation location toggle
                    $this->boolSwitchField('gen_file_in_root', $this->l('Generate the files to the root of the site')),
                    // File prefix field
                    [
                        'type' => 'text',
                        'label' => $this->l('prefix for output filename'),
                        'name' => 'file_prefix',
                        'class' => 'fixed-width-lg',
                        'desc' => $this->l('Allows you to prefix feed filename. Makes it a little harder for other to guess your feed names'),
                    ],
                    // CRON security token field
                    [
                        'type' => 'text',
                        'label' => $this->l('CRON security token'),
                        'name' => 'cron_token',
                        'class' => 'fixed-width-lg',
                        'desc' => $this->l('Optional. When set, cron.php requires "&token=<this value>" to run, preventing anyone from triggering a feed regeneration. Leave empty to keep cron.php open as before.'),
                    ],
                    // Auto-export toggle
                    $this->boolSwitchField(
                        'autoexport_on_save',
                        $this->l('Automatic export on saves?'),
                        $this->l('When disabled, you have to "Save & Export" manually or run the CRON job, to generate new files.')
                    ),
                ],
                'description' => $form_desc,
                'submit' => [
                    'name' => 'submitFluxOptions',
                    'title' => $this->l('Save & Export'),
                ],
            ],
        ];

        // Every panel is rendered inside the same <form>, so the other ones
        // are posted (and saved by saveFluxOptions()) along with the first.
        $transit_form = $this->getTransitTimesFieldsForm();
        foreach ($transit_form['form']['input'] as $input) {
            if (!isset($helper->tpl_vars['fields_value'][$input['name']])) {
                $helper->tpl_vars['fields_value'][$input['name']] = '';
            }
        }

        return $helper->generateForm([$fields_form, $this->getAdditionalAttributesFieldsForm($features), $transit_form]);
    }

    /**
     * Build the "Carriers transit times" panel of the main form: one field
     * per carrier, keyed by its id_reference so it survives carrier edits
     * (PrestaShop creates a new id_carrier each time a carrier is saved).
     *
     * @return array
     */
    private function getTransitTimesFieldsForm()
    {
        $inputs = [];
        foreach (Carrier::getCarriers($this->context->language->id, false, false, null, null, Carrier::ALL_CARRIERS) as $carrier) {
            $inputs[] = [
                'type' => 'text',
                'label' => $carrier['name'],
                'name' => 'transit_time_' . (int) $carrier['id_reference'],
                'class' => 'fixed-width-sm',
                'suffix' => $this->l('days'),
            ];
        }

        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Carriers transit times'),
                    'icon' => 'icon-truck',
                ],
                'description' => $this->l('Used by "Generate shipping costs in several countries": the transit time of the carrier selected for each country is exported as <g:min_transit_time>/<g:max_transit_time> in its <g:shipping>. Business days, as "min-max" (e.g. 1-3) or a single number. Leave empty for no use.'),
                'input' => $inputs,
                'submit' => [
                    'name' => 'submitFluxOptions',
                    'title' => $this->l('Save & Export'),
                ],
            ],
        ];
    }

    /**
     * Build the "Additional Google attributes" panel of the main form.
     *
     * @param array $features Feature options (with the leading "doesn't exist" entry) built by renderForm()
     * @return array HelperForm fieldset definition
     */
    private function getAdditionalAttributesFieldsForm(array $features)
    {
        $label_sources = [
            ['id_source' => '', 'name' => $this->l('Not exported')],
            ['id_source' => 'manufacturer', 'name' => $this->l('Brand (manufacturer)')],
            ['id_source' => 'supplier', 'name' => $this->l('Supplier')],
            ['id_source' => 'category_default', 'name' => $this->l('Default category')],
            ['id_source' => 'on_sale', 'name' => $this->l('"On sale" flag (on_sale / not_on_sale)')],
            ['id_source' => 'condition', 'name' => $this->l('Condition')],
            ['id_source' => 'reference', 'name' => $this->l('Reference')],
        ];
        foreach ($features as $feature) {
            if (!empty($feature['id_feature'])) {
                $label_sources[] = [
                    'id_source' => 'feature_' . (int) $feature['id_feature'],
                    'name' => $this->l('Feature:') . ' ' . $feature['name'],
                ];
            }
        }

        $label_select = function ($name, $label, $desc = null) use ($label_sources) {
            $field = [
                'type' => 'select',
                'label' => $label,
                'name' => $name,
                'options' => [
                    'query' => $label_sources,
                    'id' => 'id_source',
                    'name' => 'name',
                ],
            ];
            if ($desc !== null) {
                $field['desc'] = $desc;
            }

            return $field;
        };
        $feature_select = function ($name, $label, $desc) use ($features) {
            return [
                'type' => 'select',
                'label' => $label,
                'name' => $name,
                'desc' => $desc,
                'options' => [
                    'query' => $features,
                    'id' => 'id_feature',
                    'name' => 'name',
                ],
            ];
        };
        $value_list = function (array $values, $empty_label) {
            $options = [];
            foreach ($values as $value) {
                $options[] = ['id' => $value, 'name' => $value === '' ? $empty_label : $value];
            }

            return $options;
        };

        $inputs = [
            $this->boolSwitchField(
                'gtin_isbn',
                $this->l('Use ISBN as GTIN'),
                $this->l('Exports the ISBN as <g:gtin> for products with no EAN13/UPC (books). PrestaShop 1.7+.')
            ),
            [
                'type' => 'select',
                'label' => $this->l('Out of stock but orderable products'),
                'name' => 'oos_availability',
                'desc' => $this->l('Availability sent for products that are out of stock but can still be ordered. Google expects "backorder" for products being restocked, and "preorder" for products not released yet.'),
                'options' => [
                    'query' => [
                        ['id' => 'preorder', 'name' => 'preorder'],
                        ['id' => 'backorder', 'name' => 'backorder'],
                        ['id' => 'auto', 'name' => $this->l('Automatic: preorder with a future availability date, backorder otherwise')],
                    ],
                    'id' => 'id',
                    'name' => 'name',
                ],
            ],
            $this->boolSwitchField(
                'exclude_oos_without_date',
                $this->l('Exclude preorder/backorder products without availability date'),
                $this->l('Products that are out of stock but can still be ordered are left out of the feed while they have no future "Availability date", since Google requires one for preorder and backorder. Their PrestaShop settings are not changed: they come back in the feed as soon as they are in stock or get a date.')
            ),
            $this->boolSwitchField(
                'availability_date',
                $this->l('Export availability date'),
                $this->l('Exports the product (or combination) "Availability date" as <g:availability_date> for preorder/backorder products, when it is in the future.')
            ),
            $this->boolSwitchField(
                'sale_price_dates',
                $this->l('Export sale price effective dates'),
                $this->l('Exports the start/end dates of the specific price as <g:sale_price_effective_date>, for discounts that have an end date.')
            ),
            $this->boolSwitchField(
                'cost_of_goods',
                $this->l('Export cost of goods sold'),
                $this->l('Exports the wholesale price (tax excluded) as <g:cost_of_goods_sold>. Not visible to customers, used by Google for gross profit reporting.')
            ),
            $this->boolSwitchField(
                'unit_pricing_measure',
                $this->l('Export <unit_pricing_measure> tag (1 ct)'),
                $this->l('Historical behavior: every product is sent with <g:unit_pricing_measure>1 ct</g:unit_pricing_measure>. Disable it to stop sending this tag.')
            ),
            $this->boolSwitchField(
                'is_bundle',
                $this->l('Flag packs as bundles'),
                $this->l('Exports <g:is_bundle>yes</g:is_bundle> for PrestaShop packs.')
            ),
            $this->boolSwitchField(
                'item_group_title',
                $this->l('Export item group title'),
                $this->l('For attributes combinations, exports the parent product name as <g:item_group_title>.')
            ),
            $this->boolSwitchField(
                'variant_option',
                $this->l('Export variant options'),
                $this->l('For attributes combinations, exports every attribute group and value of the combination as <g:variant_option>.')
            ),
            $this->boolSwitchField(
                'product_detail',
                $this->l('Export features as product details'),
                $this->l('Exports the product features as <g:product_detail>, except the ones already mapped to another Google attribute (gender, age group, color, material, pattern, size, energy classes, EPREL code, labels).')
            ),
            $this->boolSwitchField(
                'product_dimensions',
                $this->l('Export product dimensions and weight'),
                $this->l('Exports <g:product_length>, <g:product_width>, <g:product_height> and <g:product_weight> (product without packaging), converted to units accepted by Google.')
            ),
            $this->boolSwitchField(
                'document_link',
                $this->l('Export PDF attachments'),
                $this->l('Exports up to 5 PDF attachments of the product as <g:document_link>.')
            ),
            $this->boolSwitchField(
                'adult',
                $this->l('Adult content'),
                $this->l('Exports <g:adult>yes</g:adult> for every product. Only enable it if your whole catalog is adult content.')
            ),
            $feature_select('energy_class', $this->l('Energy efficiency class feature'), $this->l('Feature holding the energy class (A+++ to G), exported as <g:energy_efficiency_class>. Only for products targeting Norway, Switzerland or the UK.')),
            $feature_select('min_energy_class', $this->l('Minimum energy efficiency class feature'), $this->l('Exported as <g:min_energy_efficiency_class>.')),
            $feature_select('max_energy_class', $this->l('Maximum energy efficiency class feature'), $this->l('Exported as <g:max_energy_efficiency_class>.')),
            $feature_select('eprel_code', $this->l('EPREL registration number feature'), $this->l('Feature holding the EPREL code of the product, exported as a <g:certification> (EC / EPREL) for EU energy labels.')),
            [
                'type' => 'select',
                'label' => $this->l('Size system'),
                'name' => 'size_system',
                'desc' => $this->l('Exported as <g:size_system> for products having a size.'),
                'options' => [
                    'query' => $value_list(self::VALID_SIZE_SYSTEMS, $this->l('Not exported')),
                    'id' => 'id',
                    'name' => 'name',
                ],
            ],
            [
                'type' => 'select',
                'label' => $this->l('Size type'),
                'name' => 'size_type',
                'desc' => $this->l('Exported as <g:size_type> for products having a size.'),
                'options' => [
                    'query' => $value_list(self::VALID_SIZE_TYPES, $this->l('Not exported')),
                    'id' => 'id',
                    'name' => 'name',
                ],
            ],
            [
                'type' => 'text',
                'label' => $this->l('Ships from country'),
                'name' => 'ships_from_country',
                'class' => 'fixed-width-xs',
                'desc' => $this->l('ISO 3166-1 alpha-2 code (e.g. FR) exported as <g:ships_from_country>. Leave empty for no use.'),
            ],
            [
                'type' => 'text',
                'label' => $this->l('Minimum handling time'),
                'name' => 'min_handling_time',
                'class' => 'fixed-width-xs',
                'suffix' => $this->l('days'),
                'desc' => $this->l('Business days between order and shipment, exported as <g:min_handling_time>. Leave empty for no use.'),
            ],
            [
                'type' => 'text',
                'label' => $this->l('Maximum handling time'),
                'name' => 'max_handling_time',
                'class' => 'fixed-width-xs',
                'suffix' => $this->l('days'),
                'desc' => $this->l('Exported as <g:max_handling_time>. Leave empty for no use.'),
            ],
            $this->boolSwitchField(
                'free_shipping_threshold',
                $this->l('Export free shipping threshold'),
                $this->l('Exports the "Free shipping starts at" amount of the shipping preferences as <g:free_shipping_threshold>, for the shipping country above.')
            ),
            $this->boolSwitchField(
                'minimum_order_value',
                $this->l('Export minimum order value'),
                $this->l('Exports the "Minimum purchase total required in order to validate the order" amount as <g:minimum_order_value>, for the shipping country above.')
            ),
            [
                'type' => 'select',
                'multiple' => true,
                'label' => $this->l('Excluded destinations'),
                'name' => 'excluded_destinations[]',
                'desc' => $this->l('Exported as <g:excluded_destination> for every product. Hold [Ctrl] key pressed to select multiple destinations.'),
                'options' => [
                    'query' => $value_list(self::VALID_EXCLUDED_DESTINATIONS, ''),
                    'id' => 'id',
                    'name' => 'name',
                ],
            ],
        ];

        for ($i = 0; $i < self::CUSTOM_LABELS_COUNT; ++$i) {
            $inputs[] = $label_select(
                'custom_label_' . $i,
                sprintf($this->l('Custom label %d'), $i),
                $i === 0 ? $this->l('Value exported as <g:custom_label_N>, to organize your Shopping campaigns bidding and reporting (max 100 characters).') : null
            );
        }
        $inputs[] = $label_select('shipping_label', $this->l('Shipping label'), $this->l('Exported as <g:shipping_label>, to match the shipping settings of your Merchant Center account.'));
        $inputs[] = $label_select('return_policy_label', $this->l('Return policy label'), $this->l('Exported as <g:return_policy_label>, to match the return policies of your Merchant Center account.'));

        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Additional Google attributes'),
                    'icon' => 'icon-tags',
                ],
                'input' => $inputs,
                'submit' => [
                    'name' => 'submitFluxOptions',
                    'title' => $this->l('Save & Export'),
                ],
            ],
        ];
    }

    /**
     * Render local inventory form
     *
     * Generates admin form for local inventory feed configuration.
     * Allows setting the store code for local inventory exports.
     *
     * @return string Generated HTML form
     */
    public function renderLocalInventoryForm()
    {
        // Initialize form helper
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;

        $lang = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        $this->fields_form = [];
        $helper->module = $this;
        $helper->identifier = $this->identifier;
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => $this->getConfigLocalInventoryFieldsValues($this->context->shop->id),
            'id_language' => $this->context->language->id,
            'languages' => $this->context->controller->getLanguages(),
        ];

        // Build form fields
        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('Local Inventory Parameters'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->l('Your store code'),
                        'name' => 'store_code',
                        'desc' => $this->l('Your store code'),
                    ]
                ],
                'submit' => [
                    'name' => 'submitLocalInventoryFluxOptions',
                    'title' => $this->l('Save & Export'),
                ],
            ],
        ];

        return $helper->generateForm([$fields_form]);
    }

    /**
     * Render reviews export form
     *
     * Generates admin form for customer reviews export configuration.
     * Provides option to export product reviews to Google Shopping.
     *
     * @return string Generated HTML form
     */
    public function renderReviewsForm()
    {
        // Initialize form helper
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;

        $lang = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        $this->fields_form = [];
        $helper->module = $this;
        $helper->identifier = $this->identifier;
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => [],
            'id_language' => $this->context->language->id,
            'languages' => $this->context->controller->getLanguages(),
        ];

        // Build form fields - simple form with just export button
        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('Reviews'),
                    'icon' => 'icon-cogs',
                ],
                'submit' => [
                    'name' => 'submitReviewsFluxOptions',
                    'title' => $this->l('Save & Export'),
                ],
            ],
        ];

        return $helper->generateForm([$fields_form]);
    }

    /**
     * Get configuration field values for main flux form
     *
     * Retrieves all stored configuration values for the module and formats them
     * for display in admin forms. Handles multi-language values and arrays.
     *
     * @param int $shop_id Shop ID to retrieve config for
     * @return array Associative array of configuration field values
     */
    public function getConfigFieldsValues($shop_id)
    {
        $shop_group_id = Shop::getGroupFromShop($shop_id);

        // Initialize all variables with default values
        $product_type = [];
        $title = 'name+attributes';
        $capitalize_title = true;
        $description = 'short';
        $shipping_price_fixed = true;
        $shipping_mode = 'fixed';
        $shipping_price = 0;
        $shipping_country = 'UK';
        $shipping_countries = 'all';
        $img_type = 'large_default';
        $mpn_type = '';
        $gender = '';
        $age_group = '';
        $export_attributes = '';
        $color = [];
        $material = [];
        $pattern = [];
        $size = [];
        $export_min_price = 0;
        $no_gtin = true;
        $shipping_dimension = true;
        $no_brand = true;
        $id_exists_tag = true;
        $export_nap = true;
        $quantity = true;
        $featured_products = true;
        $gen_file_in_root = true;
        $autoexport_on_save = true;
        $file_prefix = '';

        // Retrieve multi-language product types
        foreach (Language::getLanguages(false) as $lang) {
            $product_type[$lang['id_lang']] = Configuration::get('GS_PRODUCT_TYPE', $lang['id_lang'], $shop_group_id, $shop_id);
        }

        // Retrieve all configuration values
        $title = Configuration::get('GS_TITLE', 0, $shop_group_id, $shop_id);
        $capitalize_title &= (bool) Configuration::get('GS_CAPITALIZE_TITLE', 0, $shop_group_id, $shop_id);
        $description = Configuration::get('GS_DESCRIPTION', 0, $shop_group_id, $shop_id);
        $shipping_mode = Configuration::get('GS_SHIPPING_MODE', 0, $shop_group_id, $shop_id);
        $shipping_price_fixed &= (bool) Configuration::get('GS_SHIPPING_PRICE_FIXED', 0, $shop_group_id, $shop_id);
        $shipping_price = (float) Configuration::get('GS_SHIPPING_PRICE', 0, $shop_group_id, $shop_id);
        $shipping_country = Configuration::get('GS_SHIPPING_COUNTRY', 0, $shop_group_id, $shop_id);
        $shipping_countries = ArrayHelper::safeExplode(Configuration::get('GS_SHIPPING_COUNTRIES', 0, $shop_group_id, $shop_id));
        $carriers_excluded = ArrayHelper::safeExplode(Configuration::get('GS_CARRIERS_EXCLUDED', 0, $shop_group_id, $shop_id));
        $img_type = Configuration::get('GS_IMG_TYPE', 0, $shop_group_id, $shop_id);
        $mpn_type = Configuration::get('GS_MPN_TYPE', 0, $shop_group_id, $shop_id);
        $gender = Configuration::get('GS_GENDER', 0, $shop_group_id, $shop_id);
        $age_group = Configuration::get('GS_AGE_GROUP', 0, $shop_group_id, $shop_id);
        $export_attributes = Configuration::get('GS_ATTRIBUTES', 0, $shop_group_id, $shop_id);
        $color = ArrayHelper::safeExplode(Configuration::get('GS_COLOR', 0, $shop_group_id, $shop_id));
        $material = ArrayHelper::safeExplode(Configuration::get('GS_MATERIAL', 0, $shop_group_id, $shop_id));
        $pattern = ArrayHelper::safeExplode(Configuration::get('GS_PATTERN', 0, $shop_group_id, $shop_id));
        $size = ArrayHelper::safeExplode(Configuration::get('GS_SIZE', 0, $shop_group_id, $shop_id));
        $export_min_price = (float) Configuration::get('GS_EXPORT_MIN_PRICE', 0, $shop_group_id, $shop_id);
        $no_gtin &= (bool) Configuration::get('GS_NO_GTIN', 0, $shop_group_id, $shop_id);
        $shipping_dimension &= (bool) Configuration::get('GS_SHIPPING_DIMENSION', 0, $shop_group_id, $shop_id);
        $no_brand &= (bool) Configuration::get('GS_NO_BRAND', 0, $shop_group_id, $shop_id);
        $id_exists_tag &= (bool) Configuration::get('GS_ID_EXISTS_TAG', 0, $shop_group_id, $shop_id);
        $export_nap &= (bool) Configuration::get('GS_EXPORT_NAP', 0, $shop_group_id, $shop_id);
        $quantity &= (bool) Configuration::get('GS_QUANTITY', 0, $shop_group_id, $shop_id);
        $featured_products &= (bool) Configuration::get('GS_FEATURED_PRODUCTS', 0, $shop_group_id, $shop_id);
        $gen_file_in_root &= (bool) Configuration::get('GS_GEN_FILE_IN_ROOT', 0, $shop_group_id, $shop_id);
        $autoexport_on_save &= (bool) Configuration::get('GS_AUTOEXPORT_ON_SAVE', 0, $shop_group_id, $shop_id);
        $file_prefix = Configuration::get('GS_FILE_PREFIX', 0, $shop_group_id, $shop_id);
        $cron_token = Configuration::get('GS_CRON_TOKEN', 0, $shop_group_id, $shop_id);

        // Additional Google attributes: read through getConfigOrDefault(),
        // since a shop upgraded from an older version has none of these keys.
        $additional = [];
        foreach (['gtin_isbn', 'availability_date', 'sale_price_dates', 'cost_of_goods', 'unit_pricing_measure', 'is_bundle', 'item_group_title', 'variant_option', 'product_detail', 'product_dimensions', 'document_link', 'adult', 'free_shipping_threshold', 'minimum_order_value'] as $field) {
            $additional[$field] = (int) (bool) $this->getConfigOrDefault('GS_' . Tools::strtoupper($field), $shop_group_id, $shop_id);
        }
        foreach (['oos_availability', 'energy_class', 'min_energy_class', 'max_energy_class', 'eprel_code', 'size_system', 'size_type', 'ships_from_country', 'min_handling_time', 'max_handling_time', 'shipping_label', 'return_policy_label'] as $field) {
            $additional[$field] = (string) $this->getConfigOrDefault('GS_' . Tools::strtoupper($field), $shop_group_id, $shop_id);
        }
        for ($i = 0; $i < self::CUSTOM_LABELS_COUNT; ++$i) {
            $additional['custom_label_' . $i] = (string) $this->getConfigOrDefault('GS_CUSTOM_LABEL_' . $i, $shop_group_id, $shop_id);
        }
        $additional['excluded_destinations[]'] = ArrayHelper::safeExplode((string) $this->getConfigOrDefault('GS_EXCLUDED_DESTINATIONS', $shop_group_id, $shop_id));

        // 1.10.0 settings. "Export products not available for order" used to
        // be part of "Export out of stock products" (GS_EXPORT_NAP): a shop
        // upgraded without the new key keeps that behavior.
        $export_not_orderable = Configuration::get('GS_EXPORT_NOT_ORDERABLE', 0, $shop_group_id, $shop_id);
        $additional['export_not_orderable'] = ($export_not_orderable === false || $export_not_orderable === null || $export_not_orderable === '')
            ? (int) $export_nap
            : (int) (bool) $export_not_orderable;
        $additional['exclude_oos_without_date'] = (int) (bool) $this->getConfigOrDefault('GS_EXCLUDE_OOS_WITHOUT_DATE', $shop_group_id, $shop_id);
        $additional['carrier_transit_times'] = $this->parseTransitTimes((string) $this->getConfigOrDefault('GS_CARRIER_TRANSIT_TIMES', $shop_group_id, $shop_id));
        foreach ($additional['carrier_transit_times'] as $id_reference => $time) {
            $additional['transit_time_' . $id_reference] = $time[0] === $time[1] ? (string) $time[0] : $time[0] . '-' . $time[1];
        }

        // Return formatted array for form display
        return [
            'product_type[]' => $product_type,
            'title' => $title,
            'capitalize_title' => (int) $capitalize_title,
            'description' => $description,
            'shipping_mode' => $shipping_mode,
            'shipping_price_fixed' => (int) $shipping_price_fixed,
            'shipping_price' => (float) $shipping_price,
            'shipping_country' => $shipping_country,
            'shipping_countries[]' => $shipping_countries,
            'carriers_excluded[]' => $carriers_excluded,
            'img_type' => $img_type,
            'mpn_type' => $mpn_type,
            'gender' => $gender,
            'age_group' => $age_group,
            'export_attributes' => (int) $export_attributes,
            'color[]' => $color,
            'material[]' => $material,
            'pattern[]' => $pattern,
            'size[]' => $size,
            'export_min_price' => (float) $export_min_price,
            'no_gtin' => (int) $no_gtin,
            'shipping_dimension' => (int) $shipping_dimension,
            'no_brand' => (int) $no_brand,
            'id_exists_tag' => (int) $id_exists_tag,
            'export_nap' => (int) $export_nap,
            'quantity' => (int) $quantity,
            'featured_products' => (int) $featured_products,
            'gen_file_in_root' => (int) $gen_file_in_root,
            'file_prefix' => $file_prefix,
            'cron_token' => $cron_token,
            'autoexport_on_save' => (int) $autoexport_on_save,
        ] + $additional;
    }

    /**
     * Read a GS_* setting, falling back to its CONFIG_DEFAULTS value when
     * the key was never stored (a shop upgraded from a version that didn't
     * have it yet), so new options keep the previous feed output.
     *
     * @param string $key Configuration key
     * @param int $shop_group_id Shop group ID
     * @param int $shop_id Shop ID
     * @return mixed
     */
    private function getConfigOrDefault($key, $shop_group_id, $shop_id)
    {
        $value = Configuration::get($key, 0, $shop_group_id, $shop_id);
        if (($value === false || $value === null) && array_key_exists($key, self::CONFIG_DEFAULTS)) {
            return self::CONFIG_DEFAULTS[$key];
        }

        return $value;
    }

    /**
     * Get local inventory configuration field values
     *
     * Retrieves stored local inventory configuration values for form display.
     *
     * @param int $shop_id Shop ID
     * @return array Array with store_code configuration value
     */
    public function getConfigLocalInventoryFieldsValues($shop_id)
    {
        $shop_group_id = Shop::getGroupFromShop($shop_id);
        $store_code = Configuration::get('GS_LOCAL_SHOP_CODE', 0, $shop_group_id, $shop_id);

        return [
            'store_code' => $store_code,
        ];
    }
}
