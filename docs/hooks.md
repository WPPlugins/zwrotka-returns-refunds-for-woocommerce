# Zwrotka hooks, REST API and templates

Every hook name is built from the plugin prefix (`WebAsedi\Zwrotka\Prefix`). At the current prefix the names start with `wa_zwrotka_`.
All hooks below exist since **1.0.0**. Hook names are public API: a rename goes through `do_action_deprecated()` / `apply_filters_deprecated()`.

`Request` is `WebAsedi\Zwrotka\Requests\Request` (value object: `id()`, `number()`, `type()`, `status()`, `order_id()`, `items()`, ...).
Request types: `withdrawal`, `complaint`, `cancellation`, `repair`, `exchange` (filterable).

## Actions

### `wa_zwrotka_loaded`
Fires after all modules are registered (plugins_loaded, priority 20). No parameters.
```php
add_action( 'wa_zwrotka_loaded', function () { /* safe to use the plugin classes */ } );
```

### `wa_zwrotka_request_created`
After a request is saved. `Request $request`.
```php
add_action( 'wa_zwrotka_request_created', function ( $request ) {
	update_option( 'my_last_request', $request->number() );
} );
```

### `wa_zwrotka_request_status_changed`
After a status change. `Request $request`, `string $from`, `string $to` (status keys).
```php
add_action( 'wa_zwrotka_request_status_changed', function ( $request, $from, $to ) {}, 10, 3 );
```

### `wa_zwrotka_request_status_{from}_to_{to}`
Same as above for one specific transition, for example `wa_zwrotka_request_status_new_to_accepted`. `Request $request`, `string $from`, `string $to`.

### `wa_zwrotka_withdrawal_confirmed`
Once per new withdrawal, after it is stored; the durable-medium confirmation e-mail is sent from this hook. `Request $request`.

### `wa_zwrotka_refund_issued`
After a refund through the payment gateway. `Request $request`, `\WC_Order_Refund $refund`.

### `wa_zwrotka_coupon_issued`
After a store coupon is issued instead of a refund. `Request $request`, `\WC_Coupon $coupon`.

### `wa_zwrotka_wallet_credited`
After store credit is added to the customer's wallet. `Request $request`, `int $ledger_id`, `float $amount`.

### `wa_zwrotka_wallet_returned`
After the store-credit part of a wallet-paid order is returned to the wallet with a withdrawal refund (counted as paid out for the request). `Request $request`, `int $ledger_id`, `float $amount`.

### `wa_zwrotka_exchange_created`
After the replacement order of an exchange is created (the value given free counts as paid out for the request). `\WC_Order $order` (replacement), `Request $request`.

### `wa_zwrotka_message_added`
After a message or internal note is stored. `int $message_id`, `int $request_id`, `string $author_type` (`customer`, `shop`, `internal`), `string $text`.
```php
add_action( 'wa_zwrotka_message_added', function ( $id, $request_id, $author, $text ) {}, 10, 4 );
```

### `wa_zwrotka_form_before_fields`, `wa_zwrotka_form_after_fields`, `wa_zwrotka_form_before_submit`
Inside the request form template (`form/form.php`). `\WC_Order $order`. Print extra markup; submitted extra fields need the `wa_zwrotka_validate_request` filter to be checked.
```php
add_action( 'wa_zwrotka_form_before_submit', function ( $order ) { echo '<p>Note for order #' . esc_html( $order->get_order_number() ) . '</p>'; } );
```

### `wa_zwrotka_render_section`, `wa_zwrotka_save_section`
Draw and save a settings section you added with `wa_zwrotka_settings_sections`. `string $section` (section id).

## Filters

### Eligibility and deadlines

| Filter | Parameters | Returns |
|---|---|---|
| `wa_zwrotka_is_order_eligible` | `EligibilityResult $result`, `\WC_Order $order`, `string $type`, `string $basis` | `EligibilityResult` |
| `wa_zwrotka_is_item_eligible` | `EligibilityResult $result`, `\WC_Order_Item_Product $item`, `string $type`, `string $basis` | `EligibilityResult` |
| `wa_zwrotka_available_qty` | `int $qty`, `\WC_Order_Item_Product $item` | `int` (never below 0) |
| `wa_zwrotka_window_start_date` | `\DateTimeImmutable\|null $date`, `\WC_Order $order` | `\DateTimeInterface\|null` (start of the period; null = the clock does not run). Also applied to the goods date of the minimum period in "order date" mode |
| `wa_zwrotka_{type}_days` (dynamic: `withdrawal`, `complaint`, `repair`, ...) | `int $days`, `\WC_Order $order`, `\WC_Order_Item_Product\|null $item` | `int` (withdrawal: at least 1) |
| `wa_zwrotka_complaint_min_days` | `int $days` (730), `\WC_Order $order` | `int` (the complaint period never ends before this) |
| `wa_zwrotka_complaint_response_days` | `int $days` | `int` (14 when 0) |

```php
// 30 days for every order over 500.
add_filter( 'wa_zwrotka_withdrawal_days', function ( $days, $order ) {
	return $order->get_total() > 500 ? 30 : $days;
}, 10, 2 );
```

### Requests, forms and validation

| Filter | Parameters | Returns |
|---|---|---|
| `wa_zwrotka_request_types` | `string[] $types` | `string[]` |
| `wa_zwrotka_request_number` | `string $number`, `int $request_id`, `int $timestamp` | `string` |
| `wa_zwrotka_statuses` | `array<string,string[]> $map` (status => allowed next statuses) | `array` |
| `wa_zwrotka_auto_accept` | `bool $accept`, `array $data` (request data) | `bool` (new complaints only) |
| `wa_zwrotka_return_reasons` | `string[] $reasons` | `string[]` |
| `wa_zwrotka_form_fields` | `array $flags` (`items`, `reason`, `comment`, `refund`, `bank`, `uploads` => bool) | `array` |
| `wa_zwrotka_form_config` | `array $config`, `string $type` | `array` |
| `wa_zwrotka_validate_request` | `\WP_Error $errors`, `string $type`, `array $data`, `\WC_Order $order` | `\WP_Error` (ignored for withdrawals) |
| `wa_zwrotka_allowed_upload_types` | `string[] $extensions` | `string[]` (php, html, svg and similar are always refused) |
| `wa_zwrotka_upload_action` | `string $function` (`wp_handle_upload`) | `string` (tests only: `wp_handle_sideload`) |

```php
add_filter( 'wa_zwrotka_validate_request', function ( $errors, $type, $data, $order ) {
	if ( 'complaint' === $type && empty( $data['reason'] ) ) {
		$errors->add( 'reason', 'Please say what is wrong.' );
	}
	return $errors;
}, 10, 4 );
```

### Refunds

| Filter | Parameters | Returns |
|---|---|---|
| `wa_zwrotka_refund_amount` | `float $amount`, `Request $request` | `float` (suggested amount, capped at the refundable rest) |
| `wa_zwrotka_refund_shipping_amount` | `float $amount` (with tax), `Request $request` | `float` |
| `wa_zwrotka_refund_allowed_statuses` | `string[] $statuses`, `Request $request` | `string[]` (statuses in which money may be paid out) |
| `wa_zwrotka_allow_alternative_reimbursement` | `bool $allow` (false), `Request $request`, `string $method` (`coupon` or `wallet`) | `bool` (reimburse a withdrawal by a method the customer did not choose; CRD art. 13(1) requires their express agreement) |

### Access, e-mails and output

| Filter | Parameters | Returns |
|---|---|---|
| `wa_zwrotka_email_recipients` | `string $recipient`, `string $email_id`, `Request $request` | `string` (comma separated) |
| `wa_zwrotka_email_placeholders` | `array $placeholders` (`{key}` => value), `Request $request`, `RequestEmail $email` | `array` (escape values for HTML mails) |
| `wa_zwrotka_template_path` | `string $path`, `string $name` (e.g. `form/form.php`) | `string` |
| `wa_zwrotka_trader_email` | `string $email` | `string` (printed on the model withdrawal form) |
| `wa_zwrotka_return_address` | `string[] $lines` | `string[]` |
| `wa_zwrotka_endpoint` | `string $slug` (`zwrotka`) | `string` (My Account endpoint) |
| `wa_zwrotka_find_order_by_number` | `\WC_Order\|null $order`, `string $number` | `\WC_Order\|null` (order-number plugins) |
| `wa_zwrotka_client_ip` | `string $ip` | `string` (behind a trusted proxy) |
| `wa_zwrotka_guest_rate_limit` | `int $limit` (5 per 15 minutes) | `int` |
| `wa_zwrotka_csv_delimiter` | `string $delimiter` (`;`) | `string` |
| `wa_zwrotka_return_rate` | `float $rate` (0-100), `string $email` | `float` (shop-only abuse signal) |
| `wa_zwrotka_wallet_lock_timeout` | `int $seconds` (5) | `int` |
| `wa_zwrotka_lock_timeout` | `int $seconds` (5), `string $key` (e.g. `refund:12`, `submit:34`, `wallet:5`) | `int` (how long a payout, submit or wallet write waits for a parallel one before answering "busy") |
| `wa_zwrotka_woocommerce_active` | `bool $active` (`class_exists( 'WooCommerce' )`) | `bool` (internal, for the test suite; do not use) |
| `wa_zwrotka_rest_request_response` | `array $data`, `Request $request`, `\WP_REST_Request $req` | `array` |

### Settings and bootstrap

| Filter | Parameters | Returns |
|---|---|---|
| `wa_zwrotka_option_defaults` | `array $defaults` | `array` (add a sanitizer with `wa_zwrotka_option_sanitizers`) |
| `wa_zwrotka_option_sanitizers` | `array $sanitizers` (key => `callable( $value, $default )`) | `array` |
| `wa_zwrotka_settings_sections` | `array $sections` (id => label) | `array` |
| `wa_zwrotka_woocommerce_active` | `bool $active` | `bool` |

## REST API

Namespace `wa-zwrotka/v1` (all routes need the `manage_wa_zwrotka` capability; the bank account, the customer comment and uploads are never returned).

| Method and route | Parameters |
|---|---|
| `GET /wp-json/wa-zwrotka/v1/requests` | `page`, `per_page` (1-100, default 20), `type`, `status` |
| `GET /wp-json/wa-zwrotka/v1/requests/{id}` | - |
| `POST /wp-json/wa-zwrotka/v1/requests/{id}/status` | `status` (required), `reason` (`late`, `excluded_art38`, `not_found` to reject a withdrawal; `customer_request` to cancel a withdrawal the customer revoked), `text` (required with a reason) |
| `POST /wp-json/wa-zwrotka/v1/requests/{id}/messages` | `text` (required), `visibility` (`customer` or `internal`) |

## Shortcodes

`[wa_zwrotka_form]`, `[wa_zwrotka_button]`, `[wa_zwrotka_requests]`, `[wa_zwrotka_status]`. The names are built from the prefix; there are no aliases.

## Template overrides

Copy a file from `wp-content/plugins/zwrotka/templates/` to `{your-theme}/zwrotka/` keeping the sub-folder:

| Template | Purpose |
|---|---|
| `form/form.php`, `form/field.php`, `form/lookup.php`, `form/summary.php`, `form/success.php` | request form, field, guest order lookup, confirmation step, success page |
| `myaccount/requests.php`, `myaccount/wallet.php` | My Account lists |
| `print/return-slip.php`, `print/withdrawal-model-form.php` | printable return slip and model withdrawal form |

E-mail templates (`emails/*.php` and `emails/plain/*.php`) are WooCommerce e-mails: override them in `{your-theme}/woocommerce/emails/`.

Overrides written before 1.0 need the `cancel_action` variables: `myaccount/requests.php` and the status page rows now carry `cancel_action`, `cancel_nonce` and `cancel_extra` for the cancel form.
