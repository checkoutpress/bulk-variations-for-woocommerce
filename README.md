# Bulk Variations for WooCommerce — Developer Reference

Internal code reference for developers working on or extending this plugin.
Not intended for end users — see the User Guide for that.

---

## File Structure

```
bulk-variations-for-woocommerce/
├── bulk-variations-for-woocommerce.php   Main plugin file — all PHP logic
├── readme.txt                            WordPress.org plugin readme
├── README.md                             This file
└── assets/
    ├── css/
    │   └── admin.css                     Admin page styles (scoped to .wcbv-wrap)
    └── js/
        └── main.js                       Frontend JS — cookie-based variation pre-selection
```

---

## Naming Conventions

All functions, hooks, CSS classes, and JS variables use the `wcbv_` / `wcbv-` prefix
to avoid collisions with WordPress core, WooCommerce, and other plugins.

| Context    | Prefix   | Example                        |
|------------|----------|-------------------------------|
| PHP functions | `wcbv_` | `wcbv_create_product_variation()` |
| WordPress hooks | `wcbv_` | `add_action('wcbv_...')` |
| CSS classes | `wcbv-` | `.wcbv-card`, `.wcbv-topbar` |
| Cookie name | `wcbv` | `setcookie('wcbv', ...)` |
| Nonce action | `wcbv_` | `wcbv_save_action` |
| Option keys | `wcbv_` | `get_option('wcbv_variation')` |

Do **not** use generic class names like `.card`, `.wrap`, `.notice` — always prefix.

---

## Brand & Design System

This plugin shares the same design language as Checkout Press but uses a
**distinct blue palette** to keep the two products visually separate.

| Token          | Value     | Usage                                      |
|----------------|-----------|--------------------------------------------|
| Primary        | `#2563EB` | Buttons, icons, links, focus rings         |
| Hover          | `#1D4ED8` | Button hover, active states                |
| Deep/active    | `#1E40AF` | Button active press, deep text             |
| Tint background| `#EFF6FF` | Notice backgrounds, callout fills          |
| Tint border    | `#BFDBFE` | Callout borders, code tag borders          |

Checkout Press uses orange (`#F35E33`). Never use orange in this plugin.

---

## PHP Functions

### `wcbv_create_product_variation( int $product_id, array $variation_data )`

Creates a single product variation on a given variable product.

**Parameters:**

| Key | Type | Description |
|-----|------|-------------|
| `$product_id` | `int` | Post ID of the parent variable product |
| `$variation_data['attributes']` | `array` | Associative array of `attribute_slug => term_name` |
| `$variation_data['pricing_adjustment']` | `string\|int\|float` | Percentage adjustment (e.g. `10`, `-20`). Empty string = no adjustment |
| `$variation_data['sku']` | `string` | Optional. SKU for the new variation |

**What it does:**
1. Inserts a new `product_variation` post under the parent
2. Registers the attribute taxonomy if it doesn't exist
3. Creates the term if it doesn't exist
4. Links the term to the parent product
5. Sets price (with optional % adjustment), stock, and SKU
6. Saves via `WC_Product_Variation::save()`

**Price calculation:**
```php
$newPrice = (float) $product->get_price() * (1 + $ppa / 100);
```
`get_price()` returns a string — always cast to `(float)` before arithmetic (PHP 8 fatal otherwise).

---

### `wcbv_get_numeric( mixed $val ) : int|float`

Safe helper to convert a value to a number. Returns `0` for non-numeric input.
Used to sanitise the pricing adjustment field before multiplication.

---

### `wcbv_build_admin_page()`

Renders the full admin settings page. Called by `add_submenu_page()` via `wcbv_menu_links()`.

**Form handling:**
- Checks `isset($_POST['wcbv_save'])` and verifies nonce via `check_admin_referer('wcbv_save_action', 'wcbv_nonce')`
- All `$_POST` values are run through `wp_unslash()` before sanitisation
- On success, sets `$saved = true` which triggers the dismissible notice

---

### `wcbv_variation_landing( array $atts ) : string`

Shortcode handler for `[variations attribute="slug"]`.

Outputs a `div.wcbv-grid` containing one `div.wcbv-grid--cell` per term in the
given attribute taxonomy. Each cell links to `/?v=term-slug`.

**Style hook:** The grid has no built-in CSS. Consumers style `.wcbv-grid` and
`.wcbv-grid--cell` in their theme or via Additional CSS.

---

### `wcbv_cookie_redirect()`

Hooked to `parse_request` at priority `0` (very early).

Reads `$_GET['v']`, sanitises with `sanitize_title(wp_unslash(...))`, and sets
a `wcbv` cookie for 30 days scoped to the site's root domain.

The nonce suppression comment (`phpcs:disable`) is intentional — this is a
read-only GET parameter with no write side effects; a nonce is not applicable.

---

## Assets

### `assets/css/admin.css`

Scoped entirely to `.wcbv-wrap` — no styles leak outside the plugin's admin page.

Loaded only on `woocommerce_page_wcbv` via `wcbv_enqueue_admin_styles()`.
Responsive breakpoint at `700px` collapses the two-column layout to a single
column and stacks form table `th`/`td` pairs vertically.

### `assets/js/main.js`

Loaded on all **frontend** pages via `wp_enqueue_scripts`.

On `DOMContentLoaded`, reads the `wcbv` cookie and sets the value of
`#pa_shows` if a `.attributes` container is present on the page.

> ⚠️ **Known limitation:** The element ID `#pa_shows` is hardcoded. If the
> attribute slug is not `shows`, the auto-selection will silently do nothing.
> This should be made dynamic in a future release by outputting the attribute
> slug from PHP via `wp_localize_script()`.

---

## Security Checklist

| Concern | Handled by |
|---|---|
| Direct file access | `defined('ABSPATH') \|\| exit` at top of file |
| CSRF on admin form | `wp_nonce_field` + `check_admin_referer` |
| `$_POST` sanitisation | `wp_unslash()` + `sanitize_text_field()` / `sanitize_title()` |
| `$_GET` sanitisation | `wp_unslash()` + `sanitize_title()` |
| Output escaping | `esc_attr()`, `esc_url()` on all dynamic output |
| Capability check | Admin page registered with `manage_options` capability |

---

## WooCommerce Compatibility

### HPOS (High-Performance Order Storage)
Declared compatible via `FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true)`
on the `before_woocommerce_init` hook. This removes the incompatibility warning
from the WooCommerce dashboard.

### Tested up to
WooCommerce `10.7.0`. Update the `WC tested up to` header in the plugin file
**and** the `Stable tag` in `readme.txt` together whenever bumping the version —
a mismatch causes a WordPress.org validation error.

---

## Adding a New Feature — Checklist

1. Prefix all new functions with `wcbv_`
2. Prefix all new CSS classes with `wcbv-`
3. Use `wp_unslash()` before any `sanitize_*` call on user input
4. Escape all output with the appropriate `esc_*` function
5. Bump `Version` in the plugin header
6. Bump `Stable tag` in `readme.txt` to match
7. Add an entry to the `== Changelog ==` section in `readme.txt`
8. Update `wcbv_enqueue_scripts` and `wcbv_enqueue_admin_styles` version strings

---

## Known Issues / Future Improvements

- ~~`#pa_shows` is hardcoded in `main.js`~~ — Fixed in 1.1.8. Attribute slug is now passed dynamically from PHP via `wp_localize_script()` as `wcbvData.attribute`
- The bulk query uses `posts_per_page => -1` — on very large catalogues this
  could timeout; consider chunked processing via Action Scheduler
- No duplicate variation check before inserting — running the same attribute +
  term twice creates duplicate variations on all products
- `get_option('wcbv_variation')` etc. persist last-used values in the form but
  are never explicitly saved via `update_option()` — the persistence is accidental
