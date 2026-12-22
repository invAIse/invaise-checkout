<?php
if (!defined('ABSPATH')) exit;

// 1.5.0 (invAIse card #837): the real invAIse is the default. Before, new installs pointed at invAIse's test server.
define('INVAISE_CHECKOUT_DEFAULT_BASE_URL', 'https://app.invaise.com');
define('INVAISE_CHECKOUT_OLD_DEFAULT_BASE_URL', 'https://acc.invaise.com');

// The address in use: the saved one, or the default when nothing (or an empty field) is saved.
function invaise_checkout_base_url() {
    $v = rtrim(trim((string) get_option('invaise_checkout_base_url', '')), '/');
    return preg_match('#^https?://#', $v) ? $v : INVAISE_CHECKOUT_DEFAULT_BASE_URL;
}

// Once per site, on the first load of 1.5.0 or later: a site that already has an API key but never saved an address
// was using the old default. Save that address, so an update never moves a working site to another server.
function invaise_checkout_upgrade() {
    if (get_option('invaise_checkout_db_version')) return;
    if (get_option('invaise_checkout_api_key', '') !== '' && get_option('invaise_checkout_base_url', null) === null) {
        update_option('invaise_checkout_base_url', INVAISE_CHECKOUT_OLD_DEFAULT_BASE_URL);
    }
    update_option('invaise_checkout_db_version', '1.5.0');
}
add_action('plugins_loaded', 'invaise_checkout_upgrade');

add_action('admin_menu', function () {
    add_options_page(
        'invAIse Checkout',
        'invAIse Checkout',
        'manage_options',
        'invaise-checkout',
        'invaise_checkout_render_settings_page'
    );
});

add_action('admin_init', function () {
    register_setting('invaise_checkout_settings', 'invaise_checkout_api_key');
    register_setting('invaise_checkout_settings', 'invaise_checkout_api_secret');
    // No 'default' here: invaise_checkout_upgrade() must be able to tell "never saved" from "saved".
    register_setting('invaise_checkout_settings', 'invaise_checkout_base_url', [
        'sanitize_callback' => function ($v) {
            $v = rtrim(esc_url_raw(trim((string) $v), ['https', 'http']), '/');
            return $v === INVAISE_CHECKOUT_DEFAULT_BASE_URL ? '' : $v; // the default stays the default
        },
    ]);
    // Card #391: only names the GA4 session cookie; empty or malformed is stored as ''.
    register_setting('invaise_checkout_settings', 'invaise_checkout_ga4_measurement_id', [
        'default' => '',
        'sanitize_callback' => function ($v) {
            $v = strtoupper(trim((string) $v));
            return preg_match('/^G-[A-Z0-9]{4,20}$/', $v) ? $v : '';
        },
    ]);
});

function invaise_checkout_render_settings_page() {
    if (!current_user_can('manage_options')) return;
    $api_key    = get_option('invaise_checkout_api_key', '');
    $has_secret = (bool) get_option('invaise_checkout_api_secret', '');
    $base_url   = invaise_checkout_base_url();
    $is_default = $base_url === INVAISE_CHECKOUT_DEFAULT_BASE_URL;
    $ga4_id     = invaise_checkout_ga4_measurement_id();
    ?>
    <div class="wrap">
        <h1>invAIse Checkout</h1>
        <p>Connect this website to your brand in invAIse. In invAIse, go to <strong>Brands</strong>, open the brand and press
        <strong>Generate checkout API credentials</strong>. Copy the key and the secret to the fields below. invAIse shows the
        secret only once; if you do not have it any more, generate new credentials there.</p>
        <form method="post" action="options.php">
            <?php settings_fields('invaise_checkout_settings'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="invaise_checkout_api_key">Checkout API key</label></th>
                    <td><input type="text" id="invaise_checkout_api_key" name="invaise_checkout_api_key" autocomplete="off"
                               value="<?php echo esc_attr($api_key); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="invaise_checkout_api_secret">Checkout API secret</label></th>
                    <td>
                        <input type="password" id="invaise_checkout_api_secret" name="invaise_checkout_api_secret" autocomplete="new-password"
                               value="" class="regular-text" placeholder="<?php echo $has_secret ? 'Saved' : 'Not set'; ?>" />
                        <?php if ($has_secret): ?><p class="description">A secret is saved. Leave this empty to keep it.</p><?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="invaise_checkout_ga4_measurement_id">GA4 Measurement ID</label></th>
                    <td>
                        <input type="text" id="invaise_checkout_ga4_measurement_id" name="invaise_checkout_ga4_measurement_id"
                               value="<?php echo esc_attr($ga4_id); ?>" class="regular-text" placeholder="G-XXXXXXXXXX" />
                        <p class="description">Optional. Only if you use Google Analytics: when the visitor has agreed to analytics cookies,
                        invAIse can link the purchase to their visit. Fill in the same ID at the brand in invAIse.</p>
                    </td>
                </tr>
            </table>
            <details<?php echo $is_default ? '' : ' open'; ?>>
                <summary style="cursor:pointer;font-weight:600">Advanced</summary>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="invaise_checkout_base_url">invAIse address</label></th>
                        <td>
                            <input type="url" id="invaise_checkout_base_url" name="invaise_checkout_base_url"
                                   value="<?php echo esc_attr($base_url); ?>" class="regular-text" />
                            <p class="description">Leave this as it is, unless invAIse support asks you to change it.
                            <?php if (!$is_default): ?><br /><strong>This site does not use the normal address
                            (<?php echo esc_html(INVAISE_CHECKOUT_DEFAULT_BASE_URL); ?>).</strong> To go back to it, empty this field and save.<?php endif; ?></p>
                        </td>
                    </tr>
                </table>
            </details>
            <?php submit_button(); ?>
        </form>
        <?php if ($api_key !== '' && $has_secret): ?>
        <h2>Test the connection</h2>
        <p>Checks the saved key and secret with invAIse. Nothing is ordered.</p>
        <p><button type="button" class="button" id="invaise-checkout-test">Test the connection</button>
           <span id="invaise-checkout-test-result" role="status" style="margin-left:10px;font-weight:600"></span></p>
        <script>
        (function () {
            var b = document.getElementById('invaise-checkout-test'), r = document.getElementById('invaise-checkout-test-result');
            b.addEventListener('click', function () {
                b.disabled = true; r.style.color = ''; r.textContent = 'One moment…';
                var d = new FormData(); d.append('action', 'invaise_checkout_test'); d.append('nonce', <?php echo wp_json_encode(wp_create_nonce('invaise_checkout_test')); ?>);
                fetch(ajaxurl, { method: 'POST', body: d, credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
                    r.style.color = j.success ? '#007017' : '#b32d2e'; r.textContent = j.data && j.data.message ? j.data.message : 'The test did not work. Reload the page and try again.';
                }).catch(function () { r.style.color = '#b32d2e'; r.textContent = 'The test did not work. Reload the page and try again.'; })
                .then(function () { b.disabled = false; });
            });
        })();
        </script>
        <?php endif; ?>
        <h2>Add an Order button</h2>
        <p>In invAIse, go to <strong>Products</strong>, open the product and copy the text under <strong>Shortcode</strong>. Paste it into any page or post, for example:</p>
        <p><code>[invaise_checkout activity_id="1" label="Order now"]</code></p>
        <p>With a field for the number of users, for products with a price per user:</p>
        <p><code>[invaise_checkout activity_id="1" label="Order now" quantity_field="true" quantity_label="Number of users" quantity_default="2"]</code></p>
        <p><a href="https://invaise.com/help/checkout/selling-from-your-website/" target="_blank" rel="noopener">Help: selling from your website</a></p>
    </div>
    <?php
}

// "Test the connection": an empty checkout request. invAIse checks the key and secret first (401 when they are wrong)
// and then refuses the empty request (400), so nothing is ever created.
function invaise_checkout_test_result($code, $error = '') {
    if ($error !== '') return [false, 'invAIse could not be reached: ' . $error];
    if ($code === 400) return [true, 'Connected. The key and secret are correct.'];
    if ($code === 401) return [false, 'invAIse does not know this key and secret. Check them, or generate new ones at the brand in invAIse.'];
    return [false, 'invAIse gave an unexpected answer (' . (int) $code . '). Try again later.'];
}
add_action('wp_ajax_invaise_checkout_test', function () {
    if (!current_user_can('manage_options') || !check_ajax_referer('invaise_checkout_test', 'nonce', false)) {
        wp_send_json_error(['message' => 'Your session expired. Reload the page and try again.'], 403);
    }
    $response = wp_remote_post(invaise_checkout_base_url() . '/api/v1/checkout/start', [
        'timeout' => 15,
        'headers' => [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . get_option('invaise_checkout_api_key', '') . ':' . get_option('invaise_checkout_api_secret', ''),
        ],
        'body' => '{}',
    ]);
    [$ok, $message] = is_wp_error($response)
        ? invaise_checkout_test_result(0, $response->get_error_message())
        : invaise_checkout_test_result((int) wp_remote_retrieve_response_code($response));
    $ok ? wp_send_json_success(['message' => $message]) : wp_send_json_error(['message' => $message]);
});

add_filter('plugin_action_links_' . plugin_basename(INVAISE_CHECKOUT_PLUGIN_DIR . 'invaise-checkout.php'), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=invaise-checkout')) . '">Settings</a>');
    return $links;
});

function invaise_checkout_ga4_measurement_id() {
    $v = (string) get_option('invaise_checkout_ga4_measurement_id', '');
    return preg_match('/^G-[A-Z0-9]{4,20}$/', $v) ? $v : '';
}

// Don't overwrite a saved secret with a blank resubmit of the settings form.
add_filter('pre_update_option_invaise_checkout_api_secret', function ($new_value, $old_value) {
    if ($new_value === '' || $new_value === null) return $old_value;
    return $new_value;
}, 10, 2);
