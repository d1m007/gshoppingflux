<?php

/**
 * Upgrade to 1.10.0: per-category return policy label.
 *
 * The new GS_* settings need no migration: they are read with a fallback
 * that keeps the previous feed (see GShoppingFlux::getConfigFieldsValues()).
 *
 * @package GShoppingFlux
 * @copyright 2014-2026 Google Shopping Flux Contributors
 * @license Apache License 2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param GShoppingFlux $module
 * @return bool
 */
function upgrade_module_1_10_0($module)
{
    $table = _DB_PREFIX_ . 'gshoppingflux';
    $column = Db::getInstance()->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'return_policy_label\'');
    if (!empty($column)) {
        return true;
    }

    return (bool) Db::getInstance()->execute(
        'ALTER TABLE `' . $table . '` ADD `return_policy_label` VARCHAR( 50 ) NOT NULL DEFAULT \'\' AFTER `size`'
    );
}
