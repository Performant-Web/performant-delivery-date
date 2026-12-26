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

Performant Delivery Date for WooCommerce lets shoppers choose a delivery date, or a pickup date when they pick local pickup, at checkout. Your rules decide which dates are offered: lead time in business days, a cut-off hour, the weekdays you are open, closed dates and date ranges (optionally every year), and a maximum number of days ahead.

What it does:

* Works in the classic checkout and the block checkout.
* Delivery or pickup rules are separate. The longest lead time wins in a mixed cart.
* The chosen date is checked again on the server when the order is placed, in your store's time zone.
* Shoppers can choose a time window (time slot) after the date, in the classic and block checkout. Delivery and pickup each have their own list of windows, a window can be limited to some weekdays, windows that have already started today are not offered, and the window is checked again when the order is placed.
* The date and the time window show on the order screen, in a sortable "Delivery date" column of the orders list, on the customer's order page and in WooCommerce's order emails.
* You can change a date or a time window on the order screen. Each change adds a private order note and keeps the shopper's original date.
* Orders whose date is now closed or past are flagged "Date no longer open". Nothing changes the date.
* A status header, a WP-CLI command (`wp performant-dd check`) and Site Health → Info help you check the setup.

Everything here is free: no account, no card, no key.

What it does not do (yet): limits on deliveries per day or slot, pickup locations, and dates on product, shop or cart pages.

== Installation ==

1. Upload the plugin or install it from the Plugins screen, then activate it.
2. Go to WooCommerce → Delivery Date, choose "Ask for a date" and save.

Nothing changes at checkout until you save the settings once.

== Frequently Asked Questions ==

= Does it work with the block checkout? =

Yes. The date is a field in the block checkout, and the offered dates follow the cart's shipping method.

= Why does a shopper see "That date is no longer available. Please choose another date."? =

The date was checked again when the order was placed, and it was closed, past or outside the rules by then. The shopper chooses another date and the order is not stored with the old one.

= Why does a shopper see "Please choose a delivery date." or "Please choose a pickup date."? =

"Required" is on and dates are offered, so a date must be chosen. Turn off "Required" if you do not want to refuse orders without a date.

= Why does an order have no date: "No delivery date was available at checkout."? =

No date was open within the maximum days ahead, so the field was not required and the order went through. The plugin never blocks an order for this. A private order note records it, and the status header shows a warning.

= Why does the block checkout say "No delivery date can be offered right now. You can still place your order."? =

Same as above: no date is open at the moment. The shopper can still place the order.

= Where is "The date field is not in the block checkout." coming from? =

The status header shows this when the date field is not registered in the block checkout. Update WooCommerce to the version the plugin needs, then check the status header again.

= What does "Please type the delivery date you want in the order notes." mean? =

With "Fall back to the order notes" on, the classic checkout asks for the date in the order notes when its date field could not be shown. An order placed this way starts its note with "Delivery date wanted:".

= Why is a holiday offered? =

You have no closed dates in the next 12 months, so every open weekday is offered, holidays included. Add the holidays under closed dates. The status header says "No closed dates in the next 12 months: every open weekday is offered, holidays included."

= What is "Date no longer open" on an order? =

The date was closed or is now in the past, after the shopper chose it. The plugin keeps the date and only flags the order. Change it on the order screen if you need to.

= Why does a shopper see "That time is no longer available. Please choose another time."? =

The time window was checked again when the order was placed, and it was no longer offered for the chosen date: it had already started that day, or it was removed from the settings. The shopper chooses another window and the order is not stored with the old one.

= Why does a shopper see "Please choose a time."? =

"Ask for a time window" is set to required, a date is chosen, windows are offered for that date, and none was chosen. The shopper chooses a window. To stop refusing orders without one, set "Ask for a time window" to optional.

= Why does an order say "The time field did not load."? =

The time field could not load at checkout, so the order went through with the date only. A private order note records it, and the status header counts such orders for the last 30 days. Check the checkout page for errors, and check the status header again after you fix them.

= Why does the settings screen say "Add at least one time window to ask for a time."? =

"Ask for a time window" is on, but no window is saved for that choice. Add a window, one per line, such as `09:00-12:00`, and save. Until you do, no time field is shown for that choice and orders go through with the date only.

= Why does the status header say "Time windows are on but delivery has none."? =

"Ask for a time window" is on, and delivery has no window. Add a delivery window on the settings screen, or turn the setting off. The same message says "pickup" when pickup has none.

= Why does the status header say "1 order in the last 30 days was placed without a time because the time field did not load."? =

An order in the last 30 days went through without a time window because the time field did not load. The header links to the list of those orders. When there are more, the header says "orders ... were placed without a time".

= Does the plugin send emails? =

No. The date and the time window appear in WooCommerce's own order emails. To tell a customer about a date, use "Copy to customer note" on the order screen and send it with WooCommerce.

= Where do I get help? =

Ask on the plugin's support forum on WordPress.org. Include the versions and settings shown under Site Health → Info, which hold no information about your customers.

== Privacy ==

This plugin makes no outside requests, has no tracking and sets no cookies. It stores the chosen date, the time window when one is asked for, and whether it was delivery or pickup on each order, in your own database.

== Changelog ==

= 0.1.0 =
* In development.
* Settings screen: ask for a time window (off, optional, required) and the delivery and pickup time windows, one per line, with the errors named by line.
* Readme: description, FAQ and privacy.
* Classic checkout: a delivery or pickup date list in the order summary, which follows a shipping method or cart change, and the chosen date is checked again when the order is placed.
* Classic checkout: a delivery or pickup time row after the date, listing the windows offered on the chosen date, checked again when the order is placed.
* Block checkout (server side): the date field is registered with WooCommerce's additional checkout fields, the cart's offered dates are in the Store API cart (extensions.perfdd), and the chosen date is checked again when the order is placed.
* Block checkout: a small script (checkout page only) shows only the cart's dates, the delivery or pickup label, the help text and the first date preselected, and follows shipping method and cart changes.
* Block checkout: the time field lists only the windows offered on the chosen date, keeps the chosen window while it is still offered, and is hidden until a date is chosen.
* The chosen date is shown on the order screen, in a sortable "Delivery date" column of the orders list, on the customer's order page and in WooCommerce's order emails (the customer's and the admin's).
* The chosen time window is saved on the order with the date. A time field that did not load is noted on the order and counted with the missing dates.
* The chosen time window is shown with the date on the order screen, in the orders list, on the customer's order page and in the emails, in the site's time format (filter: perfdd_slot_label).
* Uninstall removes the saved time window and the original window on orders, as it removes the dates, unless "Keep data" is ticked.
* On the order screen the shop can set or clear the time window next to the date; the shopper's first window is kept and a private note records each change. No email is sent.
* A shop manager can change the date on the order screen (any date, open or closed). Each change adds a private order note and keeps the shopper's original date. "Copy to customer note" fills WooCommerce's note box for the owner to send; the plugin sends no email.
* "Fall back to the order notes" (off by default): when the classic checkout could not print the date field, shoppers are asked to type the date in the order notes, and the note starts with "Delivery date wanted:".
* Orders that are Processing or On hold and whose date is now closed or past are flagged "Date no longer open" in the orders list, and the first 20 are listed on the plugin's screen. Nothing changes the date.
* WP-CLI: `wp performant-dd check --choice=delivery --lead=2 --at="2027-03-01 10:00"` prints what "Check a date" shows on the plugin's screen and records nothing.
* "Check a date" and the WP-CLI check list the time windows on the earliest date (for example "Time windows on Monday, 2027-03-01: 13:00-16:00"), and say which have already started. Shown only when "Ask for a time window" is on.
* Needs WooCommerce 10.7 or newer. When WooCommerce is missing or older, the plugin does nothing and shows a notice on the Plugins screen.
* WooCommerce → Delivery Date ends with a "Copy diagnostics" block and a copy button (the block can also be selected by hand when JavaScript is off).
* Site Health → Info lists the plugin's versions, settings and status, with no shopper data, for support.
* Suggested privacy-policy text in Settings → Privacy → Policy Guide: the delivery or pickup date is stored on the order and removed when the order is erased. No exporter or eraser of its own.
* Deleting the plugin removes its settings, closed dates, saved form errors and every order's delivery date, on each site, unless "Keep data when the plugin is deleted" is ticked. Private order notes stay. Deactivating never removes anything.
* Multisite: each site keeps its own settings, closed dates and time zone; a date answer never carries over from one site to another in the same request.
