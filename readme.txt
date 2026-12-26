=== Performant Delivery Date for WooCommerce ===
Tags: delivery date, pickup date, local pickup, checkout, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let shoppers pick a delivery or pickup date at checkout, limited by lead time, cut-off hour and closed days. Classic and block checkout.

== Description ==

Performant Delivery Date for WooCommerce is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* Classic checkout: a delivery or pickup date list in the order summary, which follows a shipping method or cart change, and the chosen date is checked again when the order is placed.
* Block checkout (server side): the date field is registered with WooCommerce's additional checkout fields, the cart's offered dates are in the Store API cart (extensions.perfdd), and the chosen date is checked again when the order is placed.
* Block checkout: a small script (checkout page only) shows only the cart's dates, the delivery or pickup label, the help text and the first date preselected, and follows shipping method and cart changes.
* The chosen date is shown on the order screen, in a sortable "Delivery date" column of the orders list, on the customer's order page and in WooCommerce's order emails (the customer's and the admin's).
* A shop manager can change the date on the order screen (any date, open or closed). Each change adds a private order note and keeps the shopper's original date. "Copy to customer note" fills WooCommerce's note box for the owner to send; the plugin sends no email.
* "Fall back to the order notes" (off by default): when the classic checkout could not print the date field, shoppers are asked to type the date in the order notes, and the note starts with "Delivery date wanted:".
* Orders that are Processing or On hold and whose date is now closed or past are flagged "Date no longer open" in the orders list, and the first 20 are listed on the plugin's screen. Nothing changes the date.
* WP-CLI: `wp performant-dd check --choice=delivery --lead=2 --at="2027-03-01 10:00"` prints what "Check a date" shows on the plugin's screen and records nothing.
* Needs WooCommerce 10.7 or newer. When WooCommerce is missing or older, the plugin does nothing and shows a notice on the Plugins screen.
* Site Health → Info lists the plugin's versions, settings and status, with no shopper data, for support.
* Suggested privacy-policy text in Settings → Privacy → Policy Guide: the delivery or pickup date is stored on the order and removed when the order is erased. No exporter or eraser of its own.
* Deleting the plugin removes its settings, closed dates, saved form errors and every order's delivery date, on each site, unless "Keep data when the plugin is deleted" is ticked. Private order notes stay. Deactivating never removes anything.
* Multisite: each site keeps its own settings, closed dates and time zone; a date answer never carries over from one site to another in the same request.
