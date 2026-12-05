<?php
/**
 * Upgrade Assistant for Zen Cart
 *
 * @requires    PHP 8.3+
 * @author      Marcopolo
 * @copyright   2026
 * @license     GNU General Public License (GPL) - https://www.zen-cart.com/license/2_0.txt
 * @version     1.0.0
 * @updated     12-05-2026
 * @github      https://github.com/CcMarc/UpgradeAssistant
 */
if (!defined('UA_RUN')) {
    http_response_code(404);
    exit;
}

const UA_VERSION = '1.0.0';
const UA_REPO = 'https://github.com/CcMarc/UpgradeAssistant';
