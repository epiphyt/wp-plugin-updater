<?php

/**
 * Runs inside WordPress via `wp eval-file` and performs a real plugin update.
 *
 * Results are written to a mounted directory so the host-side runner can assert
 * on them; relying on captured stdout proved unreliable.
 *
 * No strict_types declaration here: `wp eval-file` evaluates the contents
 * behind a closing tag, where the declaration is no longer the first statement
 * and therefore a fatal error.
 */

$result = [
    'errors' => [],
    'steps' => [],
];

/**
 * Record a named value.
 */
$record = static function (string $key, $value) use (&$result): void {
    $result['steps'][$key] = $value;
};

/**
 * Record an error.
 */
$fail = static function (string $message) use (&$result): void {
    $result['errors'][] = $message;
};

if (!function_exists('get_plugin_data')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

$basename = 'fake-plugin/fake-plugin.php';
$pluginFile = WP_PLUGIN_DIR . '/' . $basename;

$record('is_multisite', is_multisite());
$record('version_before', get_plugin_data($pluginFile, false, false)['Version']);

// without credentials the update is displayed, but cannot be installed; the
// check WordPress ran before the plugin was active does not know about it
delete_site_transient('update_plugins');
wp_update_plugins();

$unlicensed = get_site_transient('update_plugins')->response[$basename] ?? null;

$record('unlicensed_version', $unlicensed->new_version ?? null);
$record('unlicensed_package', $unlicensed->package ?? null);

// both WP-CLI commands have to find the update although the caches, filled
// moments ago, do not know about it yet
$metadataTransient = (string) \epiphyt\Plugin_Updater\Registry::get($basename)
    ?->get_config()
    ->get_update_transient_name();
$runWithStaleCaches = static function (string $command) use ($basename, $metadataTransient) {
    $setTransient = is_multisite() ? 'set_site_transient' : 'set_transient';
    $setTransient($metadataTransient, ['version' => '1.0.0'], HOUR_IN_SECONDS);

    // runs through the filter of the package, which adds the stale metadata
    $updates = get_site_transient('update_plugins');
    $updates->last_checked = time();
    set_site_transient('update_plugins', $updates);

    $isStale = !isset(get_site_transient('update_plugins')->response[$basename]);
    $output = WP_CLI::runcommand($command . ' --format=json', [
        'exit_error' => false,
        'launch' => false,
        'return' => 'all',
    ]);

    return ['is_stale' => $isStale, 'stderr' => $output->stderr, 'stdout' => $output->stdout];
};

$record('cli_check_update', $runWithStaleCaches('plugin check-update fake-plugin'));
$record('cli_list', $runWithStaleCaches('plugin list --name=fake-plugin --fields=name,update_version'));

// an automatic update has to fail, so that WordPress informs the admin by email
$mails = [];

add_filter('pre_wp_mail', static function ($return, array $mail) use (&$mails): bool {
    $mails[] = $mail['subject'] . "\n" . $mail['message'];

    return true;
}, 10, 2);

foreach (['core', 'theme', 'translation'] as $type) {
    add_filter('auto_update_' . $type, '__return_false');
}

// WordPress checks the site for fatal errors afterward; this site cannot reach
// itself, which would be reported as the failure instead of the missing package
add_filter('pre_http_request', static function ($response, array $args, string $url) {
    return str_contains($url, 'wp_scrape_key=')
        ? ['body' => '', 'cookies' => [], 'headers' => [], 'response' => ['code' => 200, 'message' => 'OK']]
        : $response;
}, 10, 3);

update_site_option('auto_update_plugins', [$basename]);

require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';

(new WP_Automatic_Updater())->run();

update_site_option('auto_update_plugins', []);
$record('unlicensed_autoupdate_mails', $mails);
$record('unlicensed_autoupdate_version', get_plugin_data($pluginFile, false, false)['Version']);
$record('unlicensed_offer_cached', isset(get_site_transient('update_plugins')->response[$basename]));

// store credentials the way the host plugin's settings form would
$option = [
    'license_email' => 'licensee@example.com',
    'license_key' => 'VALID-LICENSE-KEY',
];

if (is_multisite()) {
    update_site_option('fake_plugin_license_options', $option);
} else {
    update_option('fake_plugin_license_options', $option);
}

$updater = \epiphyt\Plugin_Updater\Registry::get($basename);

if ($updater === null) {
    $fail('The updater was not registered. Is the plugin active and did "init" run?');

    file_put_contents('/results/result.json', json_encode($result, JSON_PRETTY_PRINT));

    return;
}

// the canonical identity, asserted on the wire by the runner as well
$record('instance_id', $updater->get_config()->get_instance_id());
$record('platform', $updater->get_config()->get_platform());

$updater->check_license(true);

$record('license_activated', $updater->is_license_activated());
$record('license_response', $updater->get_license()->get_response());

// prove the injected strings are in use rather than the package defaults
$record('injected_unknown_error', $updater->get_config()->get_string(
    \epiphyt\Plugin_Updater\Strings::UNKNOWN_ERROR
));

// entering the credentials has to discard the offer without a package
$record('unlicensed_offer_discarded', get_site_transient('update_plugins') === false);

wp_update_plugins();

$updates = get_site_transient('update_plugins');
$offered = $updates->response[$basename] ?? null;

$record('update_offered', $offered !== null);

if ($offered !== null) {
    $record('offered_version', $offered->new_version);
    $record('offered_slug', $offered->slug);
    $record('offered_plugin', $offered->plugin);
    $record('offered_package', $offered->package);
    $record('upgrade_notice', $offered->upgrade_notice ?? null);
} else {
    $record('no_update_entry', isset($updates->no_update[$basename]));
}

if ($offered !== null) {
    if (!WP_Filesystem()) {
        $fail('Could not initialize the filesystem.');
    }

    $skin = new Automatic_Upgrader_Skin();
    $upgrader = new Plugin_Upgrader($skin);
    $outcome = $upgrader->upgrade($basename);

    $record('upgrade_outcome', $outcome === true ? 'success' : var_export($outcome, true));
    $record('upgrade_messages', $skin->get_upgrade_messages());

    if (is_wp_error($outcome)) {
        $fail('Upgrade failed: ' . $outcome->get_error_message());
    }
}

clearstatcache();
wp_clean_plugins_cache();

$record('version_after', file_exists($pluginFile)
    ? get_plugin_data($pluginFile, false, false)['Version']
    : null);
$record('installed_in_correct_directory', is_dir(WP_PLUGIN_DIR . '/fake-plugin'));

// without credentials the user is reminded to enter them, but only after a delay
if (is_multisite()) {
    delete_site_option('fake_plugin_license_options');
} else {
    delete_option('fake_plugin_license_options');
}

wp_set_current_user(1);
$GLOBALS['pagenow'] = 'plugins.php';

$render = static function () use ($basename): string {
    ob_start();
    do_action(is_multisite() ? 'network_admin_notices' : 'admin_notices');
    do_action('all_admin_notices');
    do_action('after_plugin_row_' . $basename, $basename, [], 'all');

    return (string) ob_get_clean();
};
$sinceOption = $updater->get_config()->get_missing_credentials_since_option_name();

$updater->get_license()->track_missing_credentials();
$record('reminder_immediately', $render());

if (is_multisite()) {
    update_site_option($sinceOption, time() - HOUR_IN_SECONDS);
} else {
    update_option($sinceOption, time() - HOUR_IN_SECONDS);
}

$updater->get_license()->track_missing_credentials();
$record('reminder_after_delay', $render());

// any other screen, on a multisite in the admin of another site
if (is_multisite()) {
    switch_to_blog(wp_insert_site(['domain' => 'playground.test', 'path' => '/second/']));
}

$GLOBALS['pagenow'] = 'index.php';

ob_start();
do_action('admin_notices');
do_action('all_admin_notices');
$record('reminder_elsewhere', (string) ob_get_clean());

file_put_contents('/results/result.json', json_encode($result, JSON_PRETTY_PRINT));
