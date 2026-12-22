<?php
/**
 * Plugin Name: GitHub Plugin Installer
 * Description: Install or update WordPress plugins and themes directly from GitHub repositories with multi-project support and modern Material Design 3 UI
 * Version: 2.3.0
 * Author: Christian Wedel
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AGPI_FILE', __FILE__);
define('AGPI_DIR', __DIR__);

// Alle Klassen sofort laden: Bei der Selbstaktualisierung werden die Dateien
// während der laufenden Anfrage ausgetauscht.
require_once AGPI_DIR . '/includes/class-agpi-git.php';
require_once AGPI_DIR . '/includes/class-agpi-project.php';
require_once AGPI_DIR . '/includes/class-agpi-project-store.php';
require_once AGPI_DIR . '/includes/class-agpi-token-store.php';
require_once AGPI_DIR . '/includes/class-agpi-deployer.php';
require_once AGPI_DIR . '/includes/class-agpi-admin.php';

$agpi_admin = new AGPI_Admin(new AGPI_Project_Store(), new AGPI_Token_Store());
$agpi_admin->register();
