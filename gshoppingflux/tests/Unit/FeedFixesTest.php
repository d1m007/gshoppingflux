<?php

namespace GShoppingFlux\Tests\Unit;

use Configuration;
use Currency;
use GShoppingFlux\Tests\ModuleTestCase;
use Product;
use stdClass;

/**
 * Regression tests for the 1.10.0 fixes: product identifiers
 * (d1m007/gshoppingflux#151), cover image (#155), image domain (#152),
 * full shipping mode (#156, #158), availability and export filters
 * (#153, #154, #159) and category return policy label (#157).
 */
class FeedFixesTest extends ModuleTestCase
{
    private function moduleConf(array $overrides = [])
    {
        return array_merge($this->makeModule()->getConfigFieldsValues(1), $overrides);
    }

    private function makeFeedModule(array $conf, array $properties = [])
    {
        return $this->makeModule(array_merge([
            'module_conf' => $conf,
            'free_shipping' => ['PS_SHIPPING_FREE_PRICE' => '0', 'PS_SHIPPING_FREE_WEIGHT' => '0'],
            'categories_values' => [],
            'ps_stock_management' => '1',
        ], $properties));
    }

    // ---- identifiers (#151) ---------------------------------------------

    private function identifiers(array $conf, array $product, $brand = '')
    {
        $module = $this->makeFeedModule($this->moduleConf($conf));

        return $this->callPrivate($module, 'buildIdentifiersXml', [array_merge(['ean13' => '', 'upc' => '', 'isbn' => '', 'reference' => '', 'supplier_reference' => '', 'mpn' => ''], $product), $brand]);
    }

    public function testGtinAloneIsAUniqueProductIdentifier()
    {
        $xml = $this->identifiers(['id_exists_tag' => 1, 'mpn_type' => 'mpn'], ['ean13' => '3017620422003']);

        $this->assertSame('<g:gtin><![CDATA[3017620422003]]></g:gtin>' . "\n", $xml);
    }

    public function testBrandWithMpnIsAUniqueProductIdentifier()
    {
        $xml = $this->identifiers(['id_exists_tag' => 1, 'mpn_type' => 'reference'], ['reference' => 'REF-1'], 'Acme');

        $this->assertStringNotContainsString('identifier_exists', $xml);
        $this->assertStringContainsString('<g:brand><![CDATA[Acme]]></g:brand>', $xml);
        $this->assertStringContainsString('<g:mpn><![CDATA[REF-1]]></g:mpn>', $xml);
    }

    public function testIdentifierExistsIsNoOnlyWithoutGtinNorBrandAndMpn()
    {
        $this->assertStringContainsString('<g:identifier_exists>no</g:identifier_exists>', $this->identifiers(['id_exists_tag' => 1, 'mpn_type' => 'mpn'], [], 'Acme'));
        $this->assertStringContainsString('<g:identifier_exists>no</g:identifier_exists>', $this->identifiers(['id_exists_tag' => 1, 'mpn_type' => 'reference'], ['reference' => 'REF-1']));
        $this->assertSame('', $this->identifiers(['id_exists_tag' => 0, 'mpn_type' => 'mpn'], []));
    }

    public function testUpcAndZeroGtinValues()
    {
        $this->assertStringContainsString('<g:gtin><![CDATA[012345678905]]></g:gtin>', $this->identifiers(['id_exists_tag' => 1], ['ean13' => '0', 'upc' => '012345678905']));
        $this->assertStringContainsString('<g:identifier_exists>no</g:identifier_exists>', $this->identifiers(['id_exists_tag' => 1, 'mpn_type' => 'mpn'], ['ean13' => '0']));
    }

    public function testBrandIsExportedWhateverTheNoBrandFilterAndIsNotHtmlEncoded()
    {
        $xml = $this->identifiers(['no_brand' => 0, 'id_exists_tag' => 0], [], 'H&M');

        $this->assertSame('<g:brand><![CDATA[H&M]]></g:brand>' . "\n", $xml);
    }

    public function testIsbnIsUsedAsGtinOnlyWhenEnabled()
    {
        $this->assertStringNotContainsString('<g:gtin>', $this->identifiers(['gtin_isbn' => 0, 'id_exists_tag' => 0], ['isbn' => '2-07-036822-X']));
        $this->assertStringContainsString('<g:gtin><![CDATA[9782070368228]]></g:gtin>', $this->identifiers(['gtin_isbn' => 1, 'id_exists_tag' => 0], ['isbn' => '978-2-07-036822-8']));
    }

    // ---- images (#155, #152) ----------------------------------------------

    private function images($count, $cover_position)
    {
        $images = [];
        for ($i = 1; $i <= $count; ++$i) {
            $images[] = ['id_image' => $i, 'cover' => $i === $cover_position ? '1' : null];
        }

        return $images;
    }

    public function testCoverBeyondTheImageLimitIsTheMainImage()
    {
        $sorted = $this->callPrivate($this->makeModule(), 'sortImagesForFeed', [$this->images(11, 11)]);

        $this->assertSame([11, 1, 2, 3, 4, 5, 6, 7, 8, 9], array_column($sorted, 'id_image'));
    }

    public function testFirstImageIsTheMainImageWithoutCover()
    {
        $sorted = $this->callPrivate($this->makeModule(), 'sortImagesForFeed', [$this->images(3, 0)]);

        $this->assertSame([1, 2, 3], array_column($sorted, 'id_image'));
        $this->assertSame([], $this->callPrivate($this->makeModule(), 'sortImagesForFeed', [[]]));
    }

    public function testCoverKeepsTheOtherImagesInPositionOrder()
    {
        $sorted = $this->callPrivate($this->makeModule(), 'sortImagesForFeed', [$this->images(4, 3)]);

        $this->assertSame([3, 1, 2, 4], array_column($sorted, 'id_image'));
    }

    public function testReplaceUrlBase()
    {
        $module = $this->makeModule();

        $this->assertSame('https://shop-a.test/12-large_default/a.jpg', $this->callPrivate($module, 'replaceUrlBase', ['http://shop-b.test/12-large_default/a.jpg', 'https://shop-a.test']));
        $this->assertSame('https://shop-a.test/img/logo.png', $this->callPrivate($module, 'replaceUrlBase', ['http:///img/logo.png', 'https://shop-a.test']));
        $this->assertSame('http://shop-b.test/a.jpg', $this->callPrivate($module, 'replaceUrlBase', ['http://shop-b.test/a.jpg', '']));
    }

    public function testShopDomainUrlFollowsTheExportedShop()
    {
        $shop = new stdClass();
        $shop->id = 2;
        $shop->id_shop_group = 1;
        $shop->domain = 'shop-a.test';
        $shop->domain_ssl = 'secure.shop-a.test';
        $module = $this->makeModule(['shop' => $shop]);

        $this->assertSame('http://shop-a.test', $this->callPrivate($module, 'getShopDomainUrl'));
        Configuration::$values['PS_SSL_ENABLED'] = '1';
        $this->assertSame('https://secure.shop-a.test', $this->callPrivate($module, 'getShopDomainUrl'));
    }

    // ---- full shipping (#156, #158) -----------------------------------------

    private function rules(array $overrides = [])
    {
        return array_merge([
            'max_width' => 0.0, 'max_height' => 0.0, 'max_depth' => 0.0, 'max_weight' => 0.0,
            'is_free' => false, 'shipping_handling' => false, 'external_without_ranges' => false,
            'in_range' => true, 'price' => 10.0,
        ], $overrides);
    }

    private function costs(array $overrides = [])
    {
        return array_merge(['weight' => 0.3, 'width' => 12.5, 'height' => 10.0, 'depth' => 2.0, 'order_total' => 25.0, 'additional_shipping_cost' => 0.0], $overrides);
    }

    private function cost(array $rules, array $costs = [], $free_price = 0.0, $free_weight = 0.0, $handling = 0.0)
    {
        return $this->callPrivate($this->makeModule(), 'getCarrierShippingCost', [$this->rules($rules), $this->costs($costs), $free_price, $free_weight, $handling]);
    }

    public function testCarrierLimitsAreCheckedAxisByAxisWithoutTruncation()
    {
        $this->assertNull($this->cost(['max_width' => 12.0]), '12.5 cm wide does not fit in 12 cm');
        $this->assertNull($this->cost(['max_weight' => 0.2]));
        $this->assertSame(10.0, $this->cost(['max_width' => 13.0, 'max_height' => 10.0]));
    }

    public function testMissingPriceOrRangeIsNotFreeShipping()
    {
        $this->assertNull($this->cost(['price' => false]));
        $this->assertNull($this->cost(['price' => null]));
        $this->assertNull($this->cost(['in_range' => false]));
        $this->assertNull($this->cost(['external_without_ranges' => true]));
        $this->assertNull($this->cost(['price' => false], [], 20.0), 'free shipping threshold must not invent a price');
    }

    public function testFreeCarriersAndThresholds()
    {
        $this->assertSame(0.0, $this->cost(['is_free' => true, 'price' => null]));
        $this->assertSame(0.0, $this->cost(['price' => '0.000000']));
        $this->assertSame(0.0, $this->cost([], [], 20.0));
        $this->assertSame(0.0, $this->cost([], ['weight' => 3.0], 0.0, 2.0));
        $this->assertNull($this->cost(['max_weight' => 0.2], [], 20.0), 'thresholds apply only to eligible carriers');
    }

    public function testHandlingAndAdditionalShippingCost()
    {
        $this->assertSame(13.0, $this->cost(['shipping_handling' => true], ['additional_shipping_cost' => 1.0], 0.0, 0.0, 2.0));
        $this->assertSame(11.0, $this->cost([], ['additional_shipping_cost' => 1.0], 0.0, 0.0, 2.0));
    }

    private function candidate($id, $price, $service)
    {
        $carrier = new stdClass();
        $carrier->id = $id;

        return ['carrier' => $carrier, 'price' => $price, 'service' => $service, 'transit' => null];
    }

    public function testCheapestCarrierIsSelectedPerCountryWithItsTax()
    {
        $module = $this->makeModule();
        $candidates = [$this->candidate(1, 10.0, 'Taxed'), $this->candidate(2, 11.0, 'Untaxed')];

        $fr = $this->callPrivate($module, 'selectCheapestShipping', [$candidates, [1 => 20.0, 2 => 0.0]]);
        $be = $this->callPrivate($module, 'selectCheapestShipping', [$candidates, [1 => 0.0, 2 => 0.0]]);

        $this->assertSame('Untaxed', $fr['service']);
        $this->assertSame(11.0, $fr['price']);
        $this->assertSame('Taxed', $be['service']);
        $this->assertSame(10.0, $be['price']);
        $this->assertNull($this->callPrivate($module, 'selectCheapestShipping', [[], []]));
    }

    public function testShippingPriceValidation()
    {
        $module = $this->makeModule();
        foreach ([false, true, null, '', 'not a price', -1, INF, NAN] as $value) {
            $this->assertFalse($this->callPrivate($module, 'isValidShippingPrice', [$value]), var_export($value, true));
        }
        foreach ([0, '0', '0.000000', 4.10, '10.90'] as $value) {
            $this->assertTrue($this->callPrivate($module, 'isValidShippingPrice', [$value]), var_export($value, true));
        }
    }

    public function testTransitTimes()
    {
        $module = $this->makeModule();

        $this->assertSame([1, 3], $this->callPrivate($module, 'sanitizeTransitTime', ['1-3']));
        $this->assertSame([2, 2], $this->callPrivate($module, 'sanitizeTransitTime', [' 2 ']));
        $this->assertSame([1, 4], $this->callPrivate($module, 'sanitizeTransitTime', ['4 - 1']));
        $this->assertNull($this->callPrivate($module, 'sanitizeTransitTime', ['']));
        $this->assertNull($this->callPrivate($module, 'sanitizeTransitTime', ['-1']));
        $this->assertNull($this->callPrivate($module, 'sanitizeTransitTime', ['two days']));

        $stored = $this->callPrivate($module, 'formatTransitTimes', [[7 => [1, 3], 9 => [2, 2]]]);
        $this->assertSame('7:1-3;9:2-2', $stored);
        $this->assertSame([7 => [1, 3], 9 => [2, 2]], $this->callPrivate($module, 'parseTransitTimes', [$stored]));
        $this->assertSame([], $this->callPrivate($module, 'parseTransitTimes', ['']));
    }

    public function testTransitTimesAreReadFromTheSettings()
    {
        Configuration::$values['GS_CARRIER_TRANSIT_TIMES'] = '7:1-3';
        $conf = $this->moduleConf();
        $module = $this->makeFeedModule($conf);

        $this->assertSame('1-3', $conf['transit_time_7']);
        $this->assertSame([1, 3], $this->callPrivate($module, 'getCarrierTransitTime', [7]));
        $this->assertNull($this->callPrivate($module, 'getCarrierTransitTime', [8]));
    }

    // ---- availability and export filters (#153, #154, #159) -------------------

    private function stockProduct(array $overrides = [])
    {
        return array_merge(['category_default' => 3, 'quantity' => 0, 'available_for_order' => 1, 'available_date' => '0000-00-00'], $overrides);
    }

    private function orderableProduct()
    {
        $p = new Product();
        $p->orderableWhenOutOfStock = true;

        return $p;
    }

    public function testAutomaticOutOfStockAvailability()
    {
        $module = $this->makeFeedModule($this->moduleConf(['oos_availability' => 'auto']));
        $p = $this->orderableProduct();

        $this->assertSame('preorder', $this->callPrivate($module, 'getProductAvailability', [$this->stockProduct(['available_date' => date('Y-m-d', strtotime('+30 days'))]), $p]));
        $this->assertSame('backorder', $this->callPrivate($module, 'getProductAvailability', [$this->stockProduct(), $p]));
        $this->assertSame('backorder', $this->callPrivate($module, 'getProductAvailability', [$this->stockProduct(['available_date' => '2001-01-01']), $p]));
        $this->assertSame('in stock', $this->callPrivate($module, 'getProductAvailability', [$this->stockProduct(['quantity' => 3]), $p]));
    }

    public function testUpgradedShopKeepsTheOldExportFilters()
    {
        $this->assertSame(0, $this->moduleConf()['export_not_orderable'], 'follows GS_EXPORT_NAP (0)');
        $this->assertSame(0, $this->moduleConf()['exclude_oos_without_date']);
        $this->assertSame('preorder', $this->moduleConf()['oos_availability']);

        Configuration::$values['GS_EXPORT_NAP'] = '1';
        $this->assertSame(1, $this->moduleConf()['export_not_orderable'], 'follows GS_EXPORT_NAP (1)');

        Configuration::$values['GS_EXPORT_NOT_ORDERABLE'] = '0';
        $this->assertSame(0, $this->moduleConf()['export_not_orderable'], 'its own value once saved');
    }

    public function testOutOfStockAndNotOrderableFiltersAreIndependent()
    {
        $p = $this->orderableProduct();
        $module = $this->makeFeedModule($this->moduleConf(['export_nap' => 1, 'export_not_orderable' => 0]));

        $this->assertFalse($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(), $p]), 'out of stock but orderable stays');
        $this->assertTrue($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(['quantity' => 5, 'available_for_order' => 0]), $p]), 'catalog-only product leaves');

        $module = $this->makeFeedModule($this->moduleConf(['export_nap' => 0, 'export_not_orderable' => 1]));
        $this->assertTrue($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(), $p]));
        $this->assertFalse($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(['quantity' => 5, 'available_for_order' => 0]), $p]));
    }

    public function testOrderableOutOfStockProductsWithoutDateCanBeExcluded()
    {
        $p = $this->orderableProduct();
        $conf = ['export_nap' => 1, 'export_not_orderable' => 1, 'exclude_oos_without_date' => 1, 'availability_date' => 1];
        $module = $this->makeFeedModule($this->moduleConf($conf));

        $this->assertTrue($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(), $p]));
        $this->assertFalse($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(['available_date' => date('Y-m-d', strtotime('+30 days'))]), $p]));
        $this->assertFalse($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(['quantity' => 2]), $p]));
        $this->assertFalse($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(), new Product()]), 'plain out of stock is not concerned');

        $module = $this->makeFeedModule($this->moduleConf(['exclude_oos_without_date' => 0] + $conf));
        $this->assertFalse($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(), $p]));
    }

    // ---- return policy label (#157) -------------------------------------------

    public function testCategoryReturnPolicyLabelTakesPrecedence()
    {
        $product = ['id_product' => 7, 'name' => 'Magazine', 'category_default' => 3, 'id_manufacturer' => 0, 'id_supplier' => 0, 'reference' => 'REF-7', 'size' => ''];
        $conf = $this->moduleConf(['return_policy_label' => 'reference']);

        $module = $this->makeFeedModule($conf, ['categories_values' => [3 => ['gcat_return_policy_label' => 'magazines']]]);
        $xml = $this->callPrivate($module, 'buildAdditionalAttributesXml', [$product, new Currency(), 1, 1, false, []]);
        $this->assertSame('<g:return_policy_label><![CDATA[magazines]]></g:return_policy_label>' . "\n", $xml);

        $module = $this->makeFeedModule($this->moduleConf(), ['categories_values' => [3 => ['gcat_return_policy_label' => 'magazines']]]);
        $xml = $this->callPrivate($module, 'buildAdditionalAttributesXml', [$product, new Currency(), 1, 1, false, []]);
        $this->assertSame('<g:return_policy_label><![CDATA[magazines]]></g:return_policy_label>' . "\n", $xml, 'without a global source too');

        $module = $this->makeFeedModule($this->moduleConf(), ['categories_values' => [3 => ['gcat_return_policy_label' => '']]]);
        $this->assertSame('', $this->callPrivate($module, 'buildAdditionalAttributesXml', [$product, new Currency(), 1, 1, false, []]));
    }

    public function testSanitizeReturnPolicyLabel()
    {
        $module = $this->makeModule();

        $this->assertSame('magazines', $this->callPrivate($module, 'sanitizeReturnPolicyLabel', ['  <b>magazines</b> ']));
        $this->assertSame(50, mb_strlen($this->callPrivate($module, 'sanitizeReturnPolicyLabel', [str_repeat('a', 80)])));
        $this->assertSame('', $this->callPrivate($module, 'sanitizeReturnPolicyLabel', [null]));
    }

    // ---- follow-up review of #160 ----------------------------------------------

    public function testIsbnCheckDigitIsValidated()
    {
        $module = $this->makeModule();

        $this->assertSame('9782070368228', $this->callPrivate($module, 'normalizeIsbn', ['978-2-07-036822-8']));
        $this->assertSame('', $this->callPrivate($module, 'normalizeIsbn', ['978-2-07-036822-9']), 'wrong ISBN-13 check digit');
        $this->assertSame('9780306406157', $this->callPrivate($module, 'normalizeIsbn', ['0-306-40615-2']));
        $this->assertSame('', $this->callPrivate($module, 'normalizeIsbn', ['0-306-40615-3']), 'wrong ISBN-10 check digit');
        $this->assertSame('9780804429573', $this->callPrivate($module, 'normalizeIsbn', ['080442957X']));
    }

    public function testProductWithAnInvalidIsbnHasNoGtin()
    {
        $xml = $this->identifiers(['gtin_isbn' => 1, 'id_exists_tag' => 1, 'mpn_type' => 'mpn'], ['isbn' => '978-2-07-036822-9']);

        $this->assertSame('<g:identifier_exists>no</g:identifier_exists>' . "\n", $xml);
    }

    public function testAvailabilityDateMustBeAValidDateWithinOneYear()
    {
        $module = $this->makeModule();
        $now = strtotime('2026-06-01 12:00:00');

        $this->assertSame('', $this->callPrivate($module, 'formatGoogleDate', ['2027-02-30']), 'not normalized to March 2');
        $this->assertSame('', $this->callPrivate($module, 'formatAvailabilityDate', ['2027-02-30', $now]));
        $this->assertSame('2027-05-31T00:00+0200', $this->callPrivate($module, 'formatAvailabilityDate', ['2027-05-31', $now]));
        $this->assertSame('', $this->callPrivate($module, 'formatAvailabilityDate', ['2027-12-01', $now]), 'more than one year ahead');
    }

    public function testDatedPreorderIsExcludedWhenItsDateIsNotExported()
    {
        $conf = ['export_nap' => 1, 'export_not_orderable' => 1, 'exclude_oos_without_date' => 1, 'availability_date' => 0];
        $module = $this->makeFeedModule($this->moduleConf($conf));

        $this->assertTrue($this->callPrivate($module, 'isExcludedByAvailability', [$this->stockProduct(['available_date' => date('Y-m-d', strtotime('+30 days'))]), $this->orderableProduct()]));
    }

    public function testRangeChecksAcceptOldPrestaShopHookPrices()
    {
        $module = $this->makeModule();

        $this->assertTrue($this->callPrivate($module, 'isValidShippingRange', [true]));
        $this->assertTrue($this->callPrivate($module, 'isValidShippingRange', [0]), 'a hook price of 0 means "in range"');
        $this->assertTrue($this->callPrivate($module, 'isValidShippingRange', ['4.10']));
        $this->assertFalse($this->callPrivate($module, 'isValidShippingRange', [false]));
        $this->assertFalse($this->callPrivate($module, 'isValidShippingRange', [null]));
    }

    public function testPricesAreBroughtBackToTheDefaultCurrency()
    {
        Configuration::$values['PS_CURRENCY_DEFAULT'] = '1';
        $module = $this->makeModule();
        $usd = new stdClass();
        $usd->id = 2;
        $usd->conversion_rate = 1.5;
        $module->context = (object) ['currency' => $usd];

        $this->assertSame(80.0, $this->callPrivate($module, 'toDefaultCurrency', [120.0]));

        $eur = new stdClass();
        $eur->id = 1;
        $eur->conversion_rate = 1.0;
        $module->context = (object) ['currency' => $eur];
        $this->assertSame(120.0, $this->callPrivate($module, 'toDefaultCurrency', [120.0]));
    }
}
