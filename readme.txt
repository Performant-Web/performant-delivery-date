=== Performant Delivery Date for WooCommerce ===
Contributors: performantweb
Tags: delivery date, pickup date, local pickup, checkout, woocommerce
Requires at least: 6.8
Tested up to: 7.2
WC requires at least: 10.7
WC tested up to: 11.4.1
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let shoppers pick a delivery or pickup date at checkout, limited by lead time, cut-off hour and closed days. Classic and block checkout.

== Description ==

Performant Delivery Date for WooCommerce lets shoppers choose a delivery date, or a pickup date when they pick local pickup, at checkout. Your rules decide which dates are offered: lead time in business days, a cut-off hour, the weekdays you are open, closed dates and date ranges (optionally every year), and a maximum number of days ahead.

Limit orders per date, for delivery and pickup apart, and per time window. A full date or time is no longer offered at checkout and is refused if sent anyway. You can still move an order to a full date yourself.

What it does:

* Works in the classic checkout and the block checkout.
* Delivery and pickup have their own rules. A cart's lead time is the longest of the lead times that apply to it.
* The chosen date is checked again on the server when the order is placed, in your store's time zone.
* Shoppers can choose a time window (time slot) after the date, in the classic and block checkout. Delivery and pickup each have their own list of windows, a window can be limited to some weekdays, windows that have already started today are not offered, and the window is checked again when the order is placed.
* The date and the time window show on the order screen, in a sortable "Delivery date" column of the orders list, on the customer's order page and in WooCommerce's order emails.
* You can change a date or a time window on the order screen. Each change adds a private order note and keeps the shopper's original date.
* Orders that are Processing or On hold and whose date is now closed or past are flagged "Date no longer open". Nothing changes the date.
* A status header, a WP-CLI command (`wp performant-dd check`) and Site Health → Info help you check the setup.

Everything here is free: no account, no card, no key.

What it does not do (yet): limits per product, zone or weekday, a waiting list, separate rules for each pickup location, and dates on product, shop or cart pages.

== Installation ==

1. Upload the plugin or install it from the Plugins screen, then activate it.
2. Go to WooCommerce → Delivery Date, choose delivery, pickup or both under "Ask for a date" and save.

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

The order is Processing or On hold, and its date was closed or is now in the past, after the shopper chose it. The plugin keeps the date and only flags the order. Change it on the order screen if you need to.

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

= What does a shopper see when a date is full? =

"That date is full. Please choose another." For a time window it is "That time is full. Please choose another." The full date or window is not offered at checkout, so a shopper only sees this if the limit was reached after the page loaded. The order is not stored with the full date.

= What if two shoppers want the last place? =

Only one order is placed and the other shopper is asked to choose again. If the store is very busy, the order goes through without the limit check and gets a private note, "The order limit was not checked because the store was busy." The status header then says "1 order in the last 30 days was placed without the order limit check because the store was busy." When there are more, it says "orders ... were placed without the order limit check because the store was busy."

= How do I set a limit on a time window? =

On the settings screen, add a number at the end of the window's line, such as `09:00-12:00 Mon,Tue 5`, which allows five orders in that window on Mondays and Tuesdays. Leave the number off for no limit. For a whole date, set "Orders per date" for delivery or pickup, and leave it empty for no limit.

= Does the plugin send emails? =

No. The date and the time window appear in WooCommerce's own order emails. To tell a customer about a date, use "Copy to customer note" on the order screen and send it with WooCommerce.

= Where do I get help? =

Ask on the plugin's support forum on WordPress.org. Include the versions and settings shown under Site Health → Info, which hold no information about your customers.

== Privacy ==

This plugin makes no outside requests, has no tracking and sets no cookies. On each order it stores, in your own database, the chosen date, whether it was delivery or pickup, the lead time that applied, and the time window when one is asked for. If a shop manager changes the date or the time window, it also keeps the shopper's original. For the status header it keeps, for 30 days, the order numbers of orders placed without a date or without a time. For the order limits it keeps one count of orders per date and time window, with no order or shopper details; deleting the plugin removes it unless "Keep data" is ticked.

== Changelog ==

= 0.3.0 (unreleased) =
* Order limits: "Orders per date" for delivery and pickup apart, and an optional limit on each time window (add a number to the window's line). A full date or window is not offered at checkout.
* The limit is checked again when the order is placed, under a lock, so two shoppers cannot take the last place. A full date or time is refused.
* The status header shows two new rows: orders placed without the limit check because the store was busy, and order counts that were rebuilt after they could not be read.
* "Check a date" and the WP-CLI check leave full dates and full time windows out of the dates and windows they say are offered, and list them as full, with the orders taken and the limit.
* Deleting the plugin also removes the order counts, unless "Keep data when the plugin is deleted" is ticked.

= 0.1.0 =
* First release.
* Ask shoppers for a delivery or pickup date at checkout, in the classic and block checkout. Choose delivery, pickup or both.
* Your rules: lead time in business days, a cut-off hour, open weekdays, closed dates and date ranges (optionally every year), and a maximum number of days ahead.
* The date is checked again when the order is placed. A date that is no longer open is refused and the shopper chooses another.
* Optional time windows for delivery and pickup, set on the settings screen, one per line. Windows are offered for the chosen date only, not once they have started that day, and are checked again when the order is placed.
* Order limits: a full date or time is refused when the order is placed, checked again under a lock so two shoppers cannot take the last place. If the store is busy the order goes through and gets a private note.
* The date and the time window show on the order screen, in a sortable "Delivery date" column of the orders list, on the customer's order page and in WooCommerce's order emails.
* A shop manager can change the date or the time window on the order screen, to any date. Each change adds a private order note and keeps the shopper's original. "Copy to customer note" fills WooCommerce's note box for you to send; the plugin sends no email.
* Orders that are Processing or On hold and whose date is now closed or past are flagged "Date no longer open" in the orders list. The plugin's screen lists the first 20. Nothing changes the date.
* "Fall back to the order notes" (off by default): when the classic checkout cannot show the date field, shoppers type the date in the order notes.
* A status header, "Check a date" on the plugin's screen, and the WP-CLI command `wp performant-dd check`, which shows the same answer and records nothing. The "Check a date" answer and the WP-CLI command also list the time windows on the earliest date and which have already started.
* Site Health → Info lists the plugin's versions, settings and status, with no shopper data, and a "Copy diagnostics" block on the plugin's screen gives the same for support.
* Needs WooCommerce 10.7 or newer. When WooCommerce is missing or older, the plugin stays inactive and shows a notice on the Plugins screen.
* Suggested privacy-policy text in Settings → Privacy → Policy Guide. The plugin has no data exporter or eraser of its own: the date is removed when WooCommerce erases the order.
* Deleting the plugin removes its settings, closed dates and saved errors, and every order's date and time window, on each site, unless "Keep data when the plugin is deleted" is ticked. Private order notes stay. Deactivating removes nothing.
* Multisite: each site keeps its own settings, closed dates and time zone.
