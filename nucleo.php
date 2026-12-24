<?php

/**
 * Plugin Name:       Nucleo – AI Page Builder & MCP Server
 * Plugin URI:        https://nucleowp.dev/en/
 * Description:       AI-first block builder: JSON documents compiled at save time, zero runtime cost.
 * Version:           0.8.25
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Nucleo
 * Author URI:        https://nucleowp.dev/
 * License:           GPL-2.0-or-later
 * Text Domain:       nucleo
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('NUCLEO_VERSION', '0.8.25');
define('NUCLEO_FILE', __FILE__);
define('NUCLEO_DIR', __DIR__ . '/');
define('NUCLEO_MIN_PHP', '8.2');
define('NUCLEO_MIN_WP', '6.9');

if (version_compare(PHP_VERSION, NUCLEO_MIN_PHP, '<')) {
    return;
}

require __DIR__ . '/src/autoload.php';
// Third-party libraries load on demand through Nucleo\Support\Vendor::load().

// Activation happens in admin or WP-CLI only: no callback on frontend requests.
if (is_admin() || (defined('WP_CLI') && WP_CLI)) {
    register_activation_hook(__FILE__, [\Nucleo\Support\Activation::class, 'activate']);
    // Registro delle email di sviluppo: niente codici né dati dei moduli restano dopo la disattivazione.
    register_deactivation_hook(__FILE__, [\Nucleo\Forms\DevMail::class, 'deactivate']);
    register_deactivation_hook(__FILE__, [\Nucleo\Forms\FormFiles::class, 'deactivate']);
    register_deactivation_hook(__FILE__, [\Nucleo\Content\Csv\CsvJobs::class, 'deactivate']);
}
\Nucleo\Plugin::boot();
