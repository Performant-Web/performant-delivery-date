# SPEC: Performant Delivery Date for WooCommerce

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-delivery-date-for-woocommerce` (free on WordPress.org when the research checked it, 2026-12-25; recheck before submission). The repository is `performant-delivery-date` |
| Status | approved 2026-12-25 |
| Category | store-operations |
| Last updated | 2026-12-30 (§10: two v0.3 budget rows for the order-limit lock, issue #150; release gate: readme, rollback note and privacy text checked against the code; v0.2 added 2026-12-26) |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce: the current release and the one before it (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-delivery-date.md` (figures of 2026-12-25) |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfdd_` (options, hooks, meta, transients); PHP namespace `Performant\DeliveryDate`; CLI `wp performant-dd`; no REST routes of its own in v0.1 |

## 1. One-liner

Let shoppers pick a delivery or pickup date at checkout, limited by lead time, cut-off hour and closed days. Classic and block checkout.

(129 characters.)

## 2. The problem and who has it

Stores that deliver or hand over goods on a day the shopper chooses (bakeries, florists, grocers, local retailers, building-supply yards) need the date at checkout, on the order and in the emails. The plugins that do this are small, and their reviews say they break after updates, in the block checkout, and that support is slow; a date that cannot be chosen, or a wrong one accepted, costs a delivery.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Shop owner | "Customers pick a day I can actually deliver" | The picker offers only open days; the order shows the date; it keeps working after updates |
| Shop manager | "See which day each order is for" | The date is in the order screen and the orders list |
| Shopper | "Choose when it arrives, or when I collect it" | A date field that works on a phone, in either checkout, and never stops the order |

## 3. Evidence: the pains we fix

Counts and titles of 1–2★ reviews read on 2026-12-25 (`https://wordpress.org/support/plugin/<slug>/reviews/?filter=1` and `filter=2`); no names. They are review titles, not a measured sample.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Does not work with Gutenberg checkout block" | [woo-delivery reviews](https://wordpress.org/support/plugin/woo-delivery/reviews/?filter=1) | The block checkout is a first-class target: F3, tested in the block checkout on every release |
| P2 | "No longer works", "sometimes works with 5.9", "Calendar never worked", "Doesn't work" | [order-delivery-date-for-woocommerce reviews](https://wordpress.org/support/plugin/order-delivery-date-for-woocommerce/reviews/?filter=1) | One small, tested date function (F2); the checkout is exercised by browser tests against the current and previous WooCommerce (§12) |
| P3 | "Fatal error caused by this plug-in", "Caused critical error", "Breaks WordPress Editor" | [woo-delivery](https://wordpress.org/support/plugin/woo-delivery/reviews/?filter=1), [byconsole-woo-order-delivery-time](https://wordpress.org/support/plugin/byconsole-woo-order-delivery-time/reviews/?filter=1), [order-delivery-date-for-woocommerce](https://wordpress.org/support/plugin/order-delivery-date-for-woocommerce/reviews/?filter=1) | Requirement check and clean disable (CORE C1); no error reaches checkout: F1 and §6 rule 1 |
| P4 | "Slow website" | [byconsole-woo-order-delivery-time](https://wordpress.org/support/plugin/byconsole-woo-order-delivery-time/reviews/?filter=1) | No work and no assets outside checkout and our screens (§10) |
| P5 | "NO response at all to my emails", "No customer service", "No tech support and no refund" | [woo-delivery](https://wordpress.org/support/plugin/woo-delivery/reviews/?filter=1), [order-delivery-date-for-woocommerce](https://wordpress.org/support/plugin/order-delivery-date-for-woocommerce/reviews/?filter=1) | Copy diagnostics (CORE C8) so a forum post carries what support needs; the readme says where to ask |
| P6 | "Don't get the premium version", "DO NOT BUY PRO – BUGGY" | [order-delivery-date-for-woocommerce](https://wordpress.org/support/plugin/order-delivery-date-for-woocommerce/reviews/?filter=1), [byconsole-woo-order-delivery-time](https://wordpress.org/support/plugin/byconsole-woo-order-delivery-time/reviews/?filter=1) | Everything in §7 is free and complete: dates, rules, pickup, emails |

## 4. Competitors and our angle

Public facts, from each plugin's wordpress.org listing and the WordPress.org plugin API, read 2026-12-25.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Order Delivery Date for WooCommerce](https://wordpress.org/plugins/order-delivery-date-for-woocommerce/) | 10,000+ | 2026-12-24 (5.0.1) | 4.3/5 (61); 18% are 1–2★ | Free: date picker in classic and block checkout, mandatory option, first date preselected, preparation time, weekdays, holiday blocking, daily delivery limit, time slots, date and time on orders, editing a date in the admin and notifying the customer, HPOS | Reviews: breaks, "Calendar never worked", support |
| [Delivery & Pickup Date Time for WooCommerce](https://wordpress.org/plugins/woo-delivery/) | 4,000+ | 2026-11-18 (1.3.92) | 4.9/5 (283); 1% are 1–2★ | Free: basic delivery and pickup date and time; edit dates from the order page and notify the customer | Its page lists block checkout compatibility and pickup locations as Pro; reviews: block checkout, support |
| [Advanced Local Pickup for WooCommerce](https://wordpress.org/plugins/advanced-local-pickup-for-woocommerce/) | 3,000+ | 2026-12-17 | 4.7/5 (55) | Local pickup | Page not read for its date features |
| [Order Delivery Date And Time](https://wordpress.org/plugins/order-delivery-date-and-time/) | 1,000+ | 2026-12-09 | 4.6/5 (19) | Date and time at checkout | Page not read |
| [Product Delivery Date for WooCommerce – Lite](https://wordpress.org/plugins/product-delivery-date-for-woocommerce-lite/) | 1,000+ | 2026-12-16 | 4.1/5 (13) | A date on the product page | Page not read; 23% 1–2★ |
| [Delivery Date Time & Pickup](https://wordpress.org/plugins/byconsole-woo-order-delivery-time/) | 400+ | 2026-06-23 | 4.2/5 (113) | Date, time and pickup | 19% 1–2★; "Slow website" |
| [WPC Estimated Delivery Date](https://wordpress.org/plugins/wpc-estimated-delivery-date/) | 6,000+ | 2026-12-16 | 4.0/5 (9) | Shows an estimate; the shopper does not choose | Not a picker |

**Our angle in one sentence:** the delivery and pickup date that keeps working: classic and block checkout, one tested date function, the store's time zone, the date checked again on the server, and all of it free.

**Parity with the closest competitor's free version** (Order Delivery Date for WooCommerce, listing read 2026-12-25; the description only, the plugin was not installed).

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Date picker in classic checkout and in block checkout | v0.1 | F3 |
| Mandatory option | v0.1 | F1 |
| First available date preselected | v0.1 | F3 |
| Preparation time (lead time) | v0.1, in business days | F1, F2 |
| Delivery weekdays | v0.1 (open weekdays) | F1, F2 |
| Block holidays and non-delivery dates | v0.1: closed dates and ranges | F1, F2 |
| Custom label for the field | v0.1 | F1 |
| Skip the picker for virtual products | v0.1: no date asked when no item needs delivery or pickup | F4 |
| Skip the picker for featured products | not doing: "featured" is a catalogue label, not a shipping fact | §7 |
| Limit on deliveries per day | **v0.3**: see the v0.3 row below | F11 |
| Time slots (single and bulk) and blocking slots | later | §7 |
| Date and time shown on orders | v0.1 (date) | F6 |
| Editing a date in the admin and notifying the customer | v0.1 for editing (the order keeps a record); the notification is the owner's own order note or WooCommerce's customer note | F7 |
| HPOS | v0.1 | §11 |
| Pickup (Delivery & Pickup Date Time's free version) | v0.1: delivery or pickup chosen by the shipping method | F4 |

**v0.2 additions to the parity table** (the rows above marked "later" that fit §6; v0.1 rows are unchanged).

| Their free version | Ours | Where |
| --- | --- | --- |
| Time slots (single and bulk) | **v0.2**: a list of time windows for delivery and for pickup; one window per line in a text box, so one or many are entered the same way | F9, F10 |
| Blocking slots | **v0.2**: a window can be limited to some weekdays, so it is not offered on the others | F9 |
| Time shown on orders | **v0.2**: the window is shown with the date | F10 |
| Limit on deliveries per day, and per slot | **v0.3** (decided on issue #142, 2026-12-30): free; an order limit per date and per window, delivery and pickup apart; a full date or window is not offered | F11 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Delivery Date |
| Tags (up to 5) | delivery date, pickup date, local pickup, checkout, woocommerce |
| Other phrases for the readme | order delivery date; delivery date picker; pickup date; checkout date; block checkout; lead time; cut-off time |

How these were chosen: "delivery date" is in the names of the three largest plugins in §4; "pickup" is in two. `woocommerce` names the product we work with (NAMING rule 4). "Time slot" is left out of v0.1's words because v0.1 has none. Search volumes were not measured.

## 6. Must never

On top of STANDARDS §1. Checked against §4: every plugin in §4 offers dates at checkout and weekdays and holidays, so rules 1 to 3 hold us to what shoppers expect; rule 5 (a shopper's chosen date never silently changes) is stricter than the category's habit of editing dates and notifying.

1. **Block checkout.** The date field never stops an order that could otherwise be placed: if no date is open within the maximum days ahead, the field says so, is not required, and the order goes through without a date (F5). If our field cannot load, the checkout still works and the owner sees a warning (F5, F8).
2. **Trust the browser.** Every chosen date is checked again on the server when the order is placed, against the same rules and the same moment (F5). A date that fails is refused with a message; it is never stored.
3. **Use the visitor's clock or the server's UTC date.** Every date is worked out on the server, in the site's time zone, from one moment per request (F2).
4. **Change a date the shopper chose.** If a date later becomes closed or past, the order keeps it and is flagged; nothing rewrites it (F7). Only a person with the capability edits it, and the edit is recorded (F7).
5. **Change an order's status, stock, price or shipping.** The plugin writes only its own order meta and private order notes (F6, F7).
6. **Email anyone of its own.** The plugin never calls `wp_mail()`. Its line appears in WooCommerce's own order emails (F6).
7. **Contact another host.** No HTTP request from the server, nothing loaded from another host in the browser.
8. **Keep anything about a shopper.** No cookie, session value or visitor record; the date lives only on an order the shopper placed, and in WooCommerce's own cart session while they choose it.
9. **Do unbounded work** (STANDARDS N8). Closed dates are capped at 100 entries; a date count stops after 1,830 days; the picker offers at most 120 days ahead.
10. **Add scripts or styles outside checkout and our own screens.** (§10)

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| A delivery date, or a pickup date when the chosen shipping method is local pickup, at checkout, in classic and block checkout | yes |
| Rules: lead time in business days, a cut-off hour, closed weekdays, closed dates and ranges (optionally every year), a maximum number of days ahead; separate settings for delivery and pickup | yes |
| Longest lead time wins in a mixed cart | yes |
| The date checked again on the server; the store's time zone and daylight saving | yes |
| The date saved on the order (HPOS and posts storage), shown on the order screen, the orders list column, WooCommerce's order emails and the customer's order page | yes |
| Editing a date in the admin, with a record; orders whose date has become closed flagged | yes |
| Required or optional, field label, wording, first date preselected | yes |
| Status header, WP-CLI "check a date", Copy diagnostics, Site Health info | yes |

The plugin does the whole job for one store, and all of it is free: no account, no card, no key.

**Not doing (v1), and why:**
- **Time slots, and limits on deliveries per day or slot.** Counting orders per slot needs a safe reservation at order time (two shoppers, one last place). v0.1 asks for a date only; slots are v0.2 and the limits are v0.3 (F11).
- **Dates per shipping zone, product, category or customer role.** v0.1 has one rule set for delivery and one for pickup, plus the lead time each product may add through a filter (F2).
- **Pickup locations.** v0.1 has one pickup setting; locations are separate data with their own hours.
- **Changing the shipping method or hiding the shipping address when pickup is chosen.** Those belong to WooCommerce's own shipping settings.
- **A date on product, shop or cart pages.** A page cache may keep them (§6 rule 3 and F3 only show dates where the cart is not cached).
- **Emails of our own, SMS or reminders.** The owner uses WooCommerce's customer note.
- **Orders created in the admin, by the REST API or by renewals.** Only checkout asks for a date; the admin can add or edit one (F7).
- **Changing the date from the shopper's side after checkout.** The owner edits it.

**v0.2 scope** (free, in the same plugin). Time slots only; a slot is a window of the day on the chosen date, with no limit on how many orders take it.

| Capability | In v0.2 |
| --- | --- |
| Time windows per choice (delivery, pickup), entered one per line, each optionally limited to some weekdays | **v0.2** |
| The shopper picks a window after the date, in classic and block checkout; the window is checked again on the server | **v0.2** |
| On the day the earliest date falls on today, windows that have already started are not offered | **v0.2** |
| The window saved on the order and shown with the date on the order screen, orders list, emails and the customer's order page; editable with a record | **v0.2** |
| "Check a date" and WP-CLI list the windows for the date | **v0.2** |

**Not in v0.2:** a limit on orders per day or per slot (decided: v0.3, below); slot prices, slots that depend on the product or zone; anything on the "Not doing (v1)" list above. They stay out of this file until decided.

**v0.3 scope** (free, in the same plugin; decided on issue #142 by Mike, 2026-12-30). A limit on orders per date and per time window.

| Capability | In v0.3 |
| --- | --- |
| `delivery_limit` and `pickup_limit`: orders per date, empty means no limit; an optional limit per window | **v0.3** |
| A full date or window is not offered at checkout, and is refused on the server | **v0.3** |
| The count kept in one option, checked again under a named database lock | **v0.3** |

**Not in v0.3:** limits per product, zone or weekday; a waiting list; slot prices. An admin edit (F7, F10) may go over a limit: the owner can agree an exception.

## 8. User flows and acceptance criteria

Code lives under `src/` in namespace `Performant\DeliveryDate`. Capability for our screen and its actions: `manage_woocommerce` (filter `perfdd_capability`). v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle`, `Settings`, `ClosedDates`, `Calendar`, `Rules`, the screen with its settings form and "Check a date", the lab clock and the worked examples W1 to W12 (F1, F2, F8); §15 question 1 is settled with a spike. Milestone 2: `Checkout\Classic`, `Checkout\Blocks`, `Checkout\Validator` (F3, F5); §15 questions 1 and 2. Milestone 3: `Order\Recorder`, `Order\Display`, `Order\Editor` (F6, F7); question 3. Milestone 4: the status header, WP-CLI, diagnostics, `Flagger`, the multisite and uninstall suites (F7, F8, §14).

**Words used below.**
- *Store time* is the date and time in the site's time zone (`wp_timezone()`).
- An *open day* is a date whose weekday is ticked as open and that is not a closed date. A *business day* is the same thing: the count and the picker use one definition.
- The *lead time* is a whole number of business days, 0 to 60. With a lead time of *n*, the *earliest date* is the *n*-th open day after *day zero*, or day zero itself when *n* is 0 and day zero is open.
- *Day zero* is the store date, or the next calendar date when a cut-off is set and the store time is at or after it.
- The *latest date* is day zero plus the maximum days ahead (1 to 120, default 60), counted in calendar days.
- A *choice* is "delivery" or "pickup": pickup when the selected shipping method is WooCommerce's local pickup (`local_pickup`, or the block checkout's pickup method), delivery otherwise.

**F1 Settings and rules.** Code: `Settings`, `Rules`, `Admin\Screen`.

| Setting | Stored in `perfdd_settings` | Default | Check |
| --- | --- | --- | --- |
| Ask for a date: off, delivery only, pickup only, both | `ask` | off until the owner saves settings once (§14) | one of four |
| Required | `required` | false | boolean |
| Fall back to the order notes | `notes_fallback` | off | boolean |
| Open weekdays, delivery and pickup | `delivery_days`, `pickup_days` | Monday to Friday | at least one |
| Lead time in business days | `delivery_lead`, `pickup_lead` | 1 and 0 | 0 to 60 |
| Cut-off time | `cutoff` | none | 00:00 to 23:45 in 15-minute steps |
| Maximum days ahead | `max_days` | 60 | 1 to 120 |
| Closed dates | `perfdd_closed_dates` option | none | up to 100 entries: *from*, optional *to*, "Every year"; a range is 366 days at most, counting both ends |
| Field label, help text | `label`, `help` | "Delivery date" / "Pickup date"; none | text, 100 characters |
| Preselect the first date | `preselect` | true | boolean |

An "Every year" entry closes every date from its *from* month and day to its *to* month and day, in every year; when the *to* comes before the *from*, the span crosses the new year. An "Every year" single date of 29 February closes only in leap years; as an endpoint of a span it is read as 28 February in other years. The settings form shows an error under the field and does not save a value that breaks its check, and the earlier value stays.

- [ ] Given lead time 3, open weekdays Monday to Friday and the moment Monday 2027-03-01 10:00 (no cut-off), then the earliest date is Thursday 2027-03-04.
- [ ] Given a cut-off of 14:00 and the moment Monday 15:00, then day zero is Tuesday and a lead time of 1 gives Wednesday.
- [ ] Given a closed range 2027-12-24 to 2028-01-02 "Every year" saved, then 2028-12-25 is closed; given a range of 367 days, then it is refused with an error and nothing changes.
- [ ] Given the owner saves no open weekdays, then the form shows "Pick at least one open weekday." and keeps the earlier days.

**F2 Working out the dates.** Code: `Calendar` (pure functions: no WordPress call inside, so it is tested on its own), `ClosedDates`, `Rules`. `Calendar` follows the same contract as the calendar in the sibling Made to Order spec (open weekdays, closed dates and ranges, cut-off, store time zone), so the two can later share one component (§15 question 4).

Steps for a choice and one moment (the request's time, from the filter `perfdd_now`, a `DateTimeImmutable`, default now):
1. Convert the moment to store time. Daylight saving never changes the date: dates are calendar dates with no time of day, counted by adding days to a date, never by adding 24 hours.
2. Find day zero (above).
3. The lead time for the cart is the largest of: the setting for the choice, and the value the filter `perfdd_item_lead_days( int $days, WC_Product $product, int $quantity )` returns for each item that needs the choice (default: the setting). The longest lead time wins.
4. The earliest date is the *n*-th open day after day zero (or day zero for 0 on an open day). The offered dates are the open days from the earliest date to the latest date.
5. If there are none within 1,830 calendar days, or none before the latest date, `Calendar` reports `no_date`, and the checkout behaves as in F5's "no date" lines.

Worked examples W1 to W12 live in `tests/fixtures/calendar.json` with a lab clock, and each is a test: three lead times, a cut-off at and just before the limit, a closed range crossing the new year, an every-year 29 February in a leap and a normal year, the spring and autumn daylight-saving changes in `America/Toronto` (2027-03-14 and 2027-11-07), a store time zone behind and ahead of UTC at the moment UTC midnight passes, and no open day.

- [ ] Given each line W1 to W12, then `Calendar` returns exactly those dates.
- [ ] Given a cart of an item with lead time 2 and an item whose filter returns 5, then the lead time is 5.
- [ ] Given `perfdd_now` at 2027-03-13 23:30 in `America/Toronto` (the night the clocks go forward), all weekdays open, no cut-off and a lead time of 1, then the earliest date is 2027-03-14, and the next offered date is 2027-03-15 (no date skipped or counted twice).

**F3 The date field at checkout.** Code: `Checkout\Classic`, `Checkout\Blocks`, `Rules`, `Calendar`.

- Classic checkout: a `select` of the offered dates (§15 question 2), in a row of the order review table printed on `woocommerce_review_order_before_order_total`, which WooCommerce re-renders on every `update_checkout`, so no script or style of ours is needed; the date list is cached for the request only. It refreshes when the shipping method or the cart changes (the classic `update_checkout` event).
- Block checkout: the field is registered through WooCommerce's additional checkout fields API (`woocommerce_register_additional_checkout_field`, on `woocommerce_init`; §15 question 1). It is a `select` of the offered dates (up to 120) in the order location, because the oldest WooCommerce we support has no date type and the date type cannot close single dates. The select's options are fixed at registration, so it lists every date that could be offered; the dates offered for this cart come from the Store API extension data (`woocommerce_store_api_register_endpoint_data` on the cart, namespace `perfdd`) so that a lead time from a mixed cart is right, and the field is hidden for a cart that needs no date with a `hidden` cart rule where the installed WooCommerce supports one. The chosen date is checked on the `woocommerce_validate_additional_field` action (with the same cart and rules as F5), which puts our message in the error.
- Both show the label, the help text, the first available date preselected (when set) and, when the field is optional, an empty choice.
- When no item in the cart needs a delivery or pickup (all virtual or downloadable), no field is shown (F4).
- The page loads no script or style of ours unless the checkout page is shown.

- [ ] Given a cart of one physical product, classic checkout, then the field shows with the first open date preselected and no date before it offered.
- [ ] Given the same cart in the block checkout, then the same field and dates appear, and a placed order stores the chosen date.
- [ ] Given a virtual-only cart, then no field appears and the order is placed.
- [ ] Given the shopper changes the shipping method to local pickup, then the dates and label change to the pickup settings.
- [ ] Given a cart of an item with lead time 2 plus an item with lead time 5, then the earliest date offered is the fifth open day.

**F4 Delivery or pickup.** Code: `Rules`, `Checkout\Classic`, `Checkout\Blocks`.
A cart needs a choice when at least one item `needs_shipping()` or the chosen method is local pickup. The choice is pickup when the selected shipping method (classic: `WC()->session->get( 'chosen_shipping_methods' )`; block: the cart's selected rate) is a local pickup method, delivery otherwise. When "Ask for a date" is set to one choice only, the field shows only for that choice.

- [ ] Given "delivery only" and a pickup order, then no field is shown and the order is placed.
- [ ] Given "both" and local pickup chosen, then the pickup label and rules apply and the order's choice is `pickup`.

**F5 Placing the order, and checking again.** Code: `Checkout\Validator`, `Calendar`, `Order\Recorder`.

1. On `woocommerce_after_checkout_validation` (classic) and the block checkout's validation hook for our field, the chosen date is checked at one moment, with the same cart and the same rules: it is a real calendar date (`Y-m-d`), is on or after the earliest date, is not after the latest date, and is an open day. Pass → saved by F6.
2. A date that fails refuses the order with "That date is no longer available. Please choose another date." and the field is refilled with the offered dates.
3. **No date** (`no_date`, or the field absent from the request): when "Required" is on and dates exist, the order is refused with "Please choose a delivery date." (pickup: "pickup date"). When dates do not exist, the field is not required for that order: the order goes through with no date, a private order note says "No delivery date was available at checkout." and the status header shows a warning (F8).
4. When our field did not load (the script or its data failed, or the Store API field is missing while the cart needs a date), the order is not blocked: it goes through without a date, with the private note "The delivery date field did not load." and the warning, never a fatal error. A "Delivery date wanted" line is added to the customer note only when the owner switches "Fall back to the order notes" on; the field then asks the shopper to type a date in the notes box (§15 question 3).
5. A posted date that is not a plain `Y-m-d` string is treated as missing; nothing from the request is stored unchecked.

- [ ] Given a date posted that is open but before the earliest, then the order is refused with the message of step 2 and nothing is stored.
- [ ] Given a date posted that is a Sunday and Sunday is closed, then it is refused (the browser's picker is bypassed).
- [ ] Given "Required" and a cart with no valid date in 120 days, then the order is placed with no date and the note of step 3.
- [ ] Given the field's script blocked in the browser (classic checkout), then the order is placed and the note of step 4 is added.
- [ ] Given a date valid when the page loaded but the cut-off has passed when the order is placed, then the server's check uses the new moment, and the order is refused only if the date is now before the earliest date.
- [ ] Given `2027-02-30` or `"abc"` posted, then it is treated as no date.

**F6 Saving and showing the date.** Code: `Order\Recorder`, `Order\Display`.

- Saved through the order object (`$order->update_meta_data()`, then `save()`), so HPOS and posts storage both work, in the keys `_perfdd_date` (`Y-m-d`), `_perfdd_choice` (`delivery` or `pickup`) and `_perfdd_lead_days` (the lead time that applied). Never a direct query on the posts table.
- Shown: a line "Delivery date: Friday, 5 March 2027" (site date format) on the order screen under the shipping address; a sortable column "Delivery date" in the orders list (HPOS and posts list); in WooCommerce's order emails and the customer's order page (the order details table) through `woocommerce_get_order_item_totals`-style rows or `woocommerce_email_order_meta`; all of them read the order meta, and never work out a date again.
- The line is in the emails sent to the customer and the admin new-order email, always on (it is order data the shopper chose).
- The orders list column is empty for orders without a date.

- [ ] Given an order placed with a date in the block checkout with HPOS on, then `_perfdd_date` is on the order and appears in the order screen, the orders list, the "processing order" email and the customer's order page.
- [ ] Given the same on posts storage, then the same.
- [ ] Given an order with no date, then no line or empty line appears and no error is logged.
- [ ] Given the plugin's own scan for direct queries on the posts table for orders, then it finds none.

**F7 Editing a date, and dates that become closed.** Code: `Order\Editor`, `Flagger`, `Order\Display`.

- On the order screen the date is editable by a user with `edit_shop_orders` through a small field and a save: any open or closed date may be set, since the owner may agree an exception. Each change adds a private order note "Delivery date changed from … to … by <user>" and keeps the shopper's original in `_perfdd_original_date`.
- *Flagging.* An order is *flagged* when its status is Processing or On hold and its date is a closed date today (the owner added a closure later) or is before today's store date. The orders list shows "Date no longer open" on those rows; the status header shows the count. The list reads at most 20 orders (Must never 9). Nothing changes the date.
- No email is sent. The screen offers a "Copy to customer note" button that prefills WooCommerce's own customer note with the new date; the owner sends it.

- [ ] Given a user without `edit_shop_orders`, then the date field is read-only and the save is refused.
- [ ] Given an order with date 2027-03-05 and the owner adds 2027-03-05 as a closed date, then the order stays at 2027-03-05, is flagged and the status header counts it.
- [ ] Given the date is edited, then a private note and `_perfdd_original_date` are written once (the first change only).

**F8 Our screen, status and tools.** Code: `Admin\Screen`, `Status`, `Cli`, `Diagnostics`.

Menu WooCommerce → Delivery Date (one submenu). The screen has the settings form (F1), "Check a date" (pick a choice, a lead time and a moment, and see the earliest date, the next five offered dates and why: the cut-off, the closed days it passed; a full date or window is left out and listed as full, F11), the flagged orders (F7) and "Copy diagnostics". The status header (CORE C3):

| Colour | When | Text |
| --- | --- | --- |
| green | asking for a date and nothing below | "Shoppers choose a date at checkout." |
| amber | no closed date falls in the next 365 days | "No closed dates in the next 12 months: every open weekday is offered, holidays included." |
| amber | an order in the last 30 days was placed with no date because none was available or the field did not load (F5 steps 3 and 4) | the count and a link to those orders |
| amber | flagged orders exist (F7) | "n orders have a date that is no longer open." |
| red | the block checkout is in use and the field is not registered | "The date field is not in the block checkout." with the cause and fix |
| grey | "Ask for a date" is off | "Not asking for a date yet." |

`wp performant-dd check --choice=delivery --lead=2 --at="2027-03-01 10:00"` prints the same as "Check a date" and records nothing. Site Health → Info lists the settings values and the status, without any shopper data.

- [ ] Given a fresh install, then the status header is grey and nothing is shown at checkout.
- [ ] Given the settings saved with closed dates in the next 365 days, then the amber closed-date line is not shown.
- [ ] Given a failure in F5 step 4, then the header is amber with the count and the link.

## 8b. Version 0.2: time slots

v0.2 continues §8 and changes nothing in F1 to F8. It is done when every v0.2 box is ticked. Words: a *slot* is a time window `HH:MM` to `HH:MM` on one calendar date, in store time, with its start before its end and both on the 15-minute grid; a slot is *offered* for a date when the date's weekday is in the slot's weekdays (all open weekdays when none are named) and, when the date is today's store date, the slot has not started. The *slot setting* is `ask_slot`.

**F9 Slot settings and working out slots.** Code: `Slots` (pure: no WordPress call inside, tested on its own), `Settings`, `Admin\Screen`.

| Setting | Stored in `perfdd_settings` | Default | Check |
| --- | --- | --- | --- |
| Ask for a time window: off, optional, required | `ask_slot` | off | one of three |
| Delivery slots, pickup slots | `delivery_slots`, `pickup_slots` | none | up to 12 each; the form is one text box per choice, one slot per line: `09:00-12:00` or `09:00-12:00 Mon,Tue` (weekdays are `Mon` to `Sun`); stored as a list of `from`, `to`, `days` |

The form refuses and keeps the earlier value (as F1) for: a line that does not match, a start at or after its end, an end past 24:00, a time off the 15-minute grid, the same window twice, a 13th line, or a weekday that is not open for that choice in F1 ("Sunday is closed for delivery."). It says which line. Overlapping windows are allowed. An unused weekday in a slot line never errors at checkout.

*Empty state:* with `ask_slot` on and no slot for a choice, no slot field is shown for that choice, the order is not blocked and the screen says "Add at least one time window to ask for a time." *Error state:* a slot value that fails its check is not saved (above); an unreadable stored list is treated as none and the status header says so. *Permission:* the same as F1 (`manage_woocommerce`, a nonce).

`Slots::offered( choice, date, now )` returns the slots for a date. A slot started when the date equals the store date and its `from` is at or before store time. "Check a date" (F8) adds a line "Time windows on <earliest date>: …" with each offered window, and the note "09:00-12:00 has started" for those taken out; the WP-CLI `check` prints the same.

Worked examples W13 to W16 (in `tests/fixtures/calendar.json`, with the lab clock): a window offered on every open day; a window limited to `Sat` not offered on a Friday date; on a store date of today at 10:00 a `09:00-12:00` window is not offered and `13:00-16:00` is; the same on a later date, both are offered.

- [ ] Given a slot line `09:00-12:00 Mon,Tue` and the date Tuesday 2027-03-02, then it is offered; on Wednesday 2027-03-03 it is not.
- [ ] Given the earliest date is today (lead 0, open, before the cut-off) and the store time is 10:00, then a `09:00-12:00` window is not offered and `13:00-16:00` is.
- [ ] Given the line `12:00-09:00`, then the form shows an error naming the line and keeps the earlier slots.
- [ ] Given `ask_slot` on with no delivery slots, then a delivery checkout shows no slot field and the order is placed.
- [ ] Given 13 lines, then the 13th is refused.

**F10 The window at checkout, on the order and in the admin.** Code: `Checkout\Classic`, `Checkout\Blocks`, `Checkout\Validator`, `Order\Recorder`, `Order\Display`, `Order\Editor`, `Slots`.

- *Checkout.* Classic: a second `select` row after the date row, printed on the same hook, refilled with the slots offered on the chosen date when the checkout refreshes. Block: a second registered field (id `perfdd/slot`, a `select`, location `order`) whose options are all configured windows for both choices (options are fixed at registration, §15 question 1.4); the windows offered for the chosen date and cart come from the Store API extension data under `perfdd`, and the field is hidden when no date is chosen or no window is offered. When the field is optional it has an empty choice. No new script or style: the budget in §10 is unchanged.
- *Store API shape (v0.2).* `extensions.perfdd` gains `slot_ask` (off, optional or required; `off` is the only new key when slots are off or none is saved) and, otherwise, `slot_windows` (every window of both choices, once, `{value,label}`), `slot_sets` (lists of indexes into `slot_windows`) and `slots` (offered date `Y-m-d` → number of its set in `slot_sets`). Windows are shared by index so 12 windows over 60 dates add under 2 KB (§10). Registration failures of the field are kept under `slot_field` in `perfdd_status`.
- *Checking again (F5 continued).* On the same hooks as the date check: the slot value is read as a string and matched to the configured windows for the order's choice, exactly (`HH:MM-HH:MM`); it must be offered for the chosen date at the same moment. A slot that fails is refused with "That time is no longer available. Please choose another time." A slot posted with no date is ignored. With `ask_slot` required, a date chosen and slots offered but none posted, the order is refused with "Please choose a time." When no slot is offered for the chosen date, the field is not required for that order and the order goes through with the date only (the same rule as F5 step 3: the field never stops an order that could otherwise be placed). When the slot field did not load, the order goes through with the date and the private note "The time field did not load." Nothing about slots changes a date the shopper chose.
- *Saving and showing.* The window is saved with the date through the order object in `_perfdd_slot` (`HH:MM-HH:MM`), by `Order\Recorder`; the action `perfdd_slot_saved( WC_Order $order, string $slot )` follows `perfdd_date_saved`. The stored window is the text itself, so editing the slot list later never changes an old order. `Order\Display` shows "Delivery date: Friday, 5 March 2027, 09:00 to 12:00" (times in the site's time format) in the same places as F6, the orders list column included; an order with no window shows the date alone.
- *Editing.* `Order\Editor` lets a user with `edit_shop_orders` set or clear the window with the date; any `HH:MM-HH:MM` on the grid may be set, since the owner may agree an exception. A change adds the private note "Delivery time changed from … to … by <user>" and keeps the shopper's first value in `_perfdd_original_slot`, written once. A user without the capability sees it read-only and the save is refused. The "Copy to customer note" button includes the window. No email is sent.
- *Flagging.* A window never flags an order; only the date does (F7). A window removed from the list later stays on the orders that have it.
- *Status.* Added to the F8 header table as **v0.2** rows: amber, when `ask_slot` is on and a choice that is being asked for a date has no slot: "Time windows are on but delivery has none." (or pickup); amber, an order in the last 30 days went through without a window because the field did not load (the count and a link).

- [ ] Given one physical product, classic checkout, slots on and `09:00-12:00` set, then the date and the window show; the order stores both and the "processing order" email shows "5 March 2027, 09:00 to 12:00".
- [ ] Given the same in block checkout with HPOS on and with posts storage, then `_perfdd_slot` is on the order and the window appears on the order screen, the orders list and the customer's order page.
- [ ] Given a posted window not in the list, or in the list but started today, then the order is refused with "That time is no longer available. Please choose another time." and nothing is stored.
- [ ] Given "required", the date chosen and no window posted, then the order is refused; given the same with no window offered on that date, then the order is placed with the date only.
- [ ] Given the delivery windows differ from the pickup windows and local pickup is chosen, then the pickup windows are offered and a delivery window posted is refused.
- [ ] Given the owner changes a window, then a note and `_perfdd_original_slot` (first change only) are written; given a user without `edit_shop_orders`, then the save is refused.
- [ ] Given a window later deleted from the settings, then the old order still shows it and is not flagged.
- [ ] Given slots off, then the checkout, the order and the screen are as in v0.1 and no `_perfdd_slot` is written.

## 8c. Version 0.3: order limits

v0.3 continues §8 and §8b and changes nothing in F1 to F10. It is done when every v0.3 box is ticked. Words: an order *takes a place* on its date and, when it has one, its window, for its choice (delivery or pickup); a date or window is *full* when its places taken reach its limit.

**F11 Limits, counting and the second check.** Code: `Limits` (pure: the count arithmetic and the full test, tested on its own), `Settings`, `Admin\Screen`, `Checkout\Validator`, `Order\Recorder`, `Calendar`.

| Setting | Stored in `perfdd_settings` | Default | Check |
| --- | --- | --- | --- |
| Orders per date, delivery and pickup | `delivery_limit`, `pickup_limit` | empty (no limit) | whole number 1 to 9999, or empty |
| Orders per window | an optional number after the window on its slot line, e.g. `09:00-12:00 Mon,Tue 5` | none | whole number 1 to 9999 |

The form refuses and keeps the earlier value (as F1) for a limit that is not a whole number in range, and says which field or line.

- *Counting.* The counts are kept in one option `perfdd_counts` (autoload off), keyed by choice, date and window. It holds only dates from today on; older dates are pruned each time it is written, and the option never holds more than 1,830 dates (§6 rule 9). It holds no order or shopper detail. An order takes its place when `Order\Recorder` saves its date; a cancelled, failed or refunded order frees its place, and takes it again when it leaves those statuses (read from the order status; the plugin never changes the status, §6 rule 5). A trashed order frees its place and a restored one takes it again; a permanent delete of an order that still counted frees it. The same date saved twice on one order takes one place. An admin edit of the date or window moves the place and may go over a limit.
- *Offering.* Classic and block checkout leave a full date out of the offered dates (F2, F3) and a full window out of the windows (F9, F10); no new query on the checkout page (the counts are read once with the settings, §10).
- *Checking again (F5 continued).* In `Checkout\Validator`, when a limit applies, the count is checked again under a named database lock (`GET_LOCK('perfdd_<blog id>', 3)`, released in the same request, also on failure), so two shoppers cannot both take the last place. A date or window found full is refused with "That date is full. Please choose another." or "That time is full. Please choose another.". If the lock cannot be had in 3 seconds, the limit is not applied to that order, the order goes through and the status header counts it (§6 rule 1: the limit never blocks an order that could be placed otherwise).
- *Status.* Added to the F8 header as **v0.3** rows: amber, when an order in the last 30 days went through unchecked because the lock was busy (the count); amber, when `perfdd_counts` could not be read and was rebuilt.
- *Uninstall.* `perfdd_counts` is removed unless "Keep data" is ticked.

- [ ] Given `delivery_limit` 2 and two delivery orders on 2027-03-05, then that date is not offered and a posted 2027-03-05 is refused with "That date is full. Please choose another.".
- [ ] Given a window limit of 1 taken on a date, then that window is not offered on it, and the other windows and dates are.
- [ ] Given two shoppers posting the last place at the same moment, then one order is placed and the other refused.
- [ ] Given a cancelled or refunded order, then its place is free again.
- [ ] Given the owner edits an order to a full date, then the edit is saved and the count goes over the limit.
- [ ] Given the lock is busy for 3 seconds, then the order is placed and the status header shows it.
- [ ] Given a date before today in `perfdd_counts`, then it is gone after the next write.
- [ ] Given no limit set, then checkout, the order and the screen are as in v0.2 and `perfdd_counts` is never written.

## 9. Design

- **Components** (13, one job each; CORE components excluded): `Lifecycle` (activation, requirement check, feature declarations, uninstall, privacy text), `Settings` (the settings option, its schema and checks), `ClosedDates` (store, check and expand closed dates), `Calendar` (the count of F2; pure), `Rules` (which choice, which lead time, what a cart needs), `Checkout\Classic` (the classic field and its refresh), `Checkout\Blocks` (the registered block checkout field and the Store API data), `Checkout\Validator` (F5), `Order\Recorder` (F6, saving), `Order\Display` (the order screen line, the orders list column, the emails and customer page), `Order\Editor` (F7's edit and note), `Flagger` (F7's query and list), `Admin\Screen` with `Status`, `Cli` and `Diagnostics` (F8; counted as one admin component, three small classes).
- **v0.2 component** (added in this version; the 13 above are v0.1): `Slots` (F9's windows: parse, check, and which are offered for a date; pure), the 14th.
- **v0.3 component:** `Limits` (F11's counts and the full test; pure), the 15th. The rest extends `Settings`, `Checkout\Validator`, `Order\Recorder`, `Status` and `Admin\Screen`. The v0.2 code otherwise extends `Settings`, `Checkout\*`, `Order\*`, `Status`, `Cli` and `Admin\Screen`, each in the place its own flow names.
- **Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Settings | option `perfdd_settings` (autoload off) | see F1 | yes, unless "Keep data" |
| Closed dates | option `perfdd_closed_dates` (autoload off) | none | yes, unless "Keep data" |
| Order meta `_perfdd_date`, `_perfdd_choice`, `_perfdd_lead_days`, `_perfdd_original_date` | the order (HPOS and posts) | none | yes, unless "Keep data" |
| Private order notes | WooCommerce's order notes | none | no: they are the store's order history |
| Failure counters | option `perfdd_status` (autoload off) | none | yes |
| Form errors | transient `perfdd_err_<user id>` (60 seconds) | none | yes |
| **v0.2** Slot lists | inside `perfdd_settings` (`delivery_slots`, `pickup_slots`, `ask_slot`) | none; off | yes, with the settings, unless "Keep data" |
| **v0.3** Order counts | option `perfdd_counts` (autoload off), pruned for dates before today | none | yes, unless "Keep data" |
| **v0.2** Order meta `_perfdd_slot`, `_perfdd_original_slot` | the order (HPOS and posts) | none | yes, unless "Keep data": added to the same list as the v0.1 keys |

- **Hooks and REST.** No routes. Filters: `perfdd_now`, `perfdd_item_lead_days`, `perfdd_capability`, `perfdd_date_format`. Action: `perfdd_date_saved( WC_Order $order, string $date, string $choice )`. The field uses WooCommerce's checkout field API and Store API extension data only.
- **Admin UI.** WooCommerce → Delivery Date; empty, loading and error states from CORE C3; no notices outside our screen.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Calendar.php`, `src/ClosedDates.php` | F1, F2, F5, F8 (Check a date) | administrator, shop_manager |
| `src/Settings.php`, `src/Rules.php` | F1, F3, F4 | administrator, shop_manager |
| `src/Checkout/Classic.php` | F3, F4, F5 | customer, guest |
| `src/Checkout/Blocks.php` | F3, F4, F5 | customer, guest |
| `src/Checkout/Validator.php` | F5 | customer, guest |
| `src/Order/Recorder.php`, `src/Order/Display.php` | F5, F6 | customer, shop_manager |
| `src/Order/Editor.php`, `src/Flagger.php` | F7 | shop_manager, administrator |
| `src/Admin/*`, `src/Status.php`, `src/Cli.php`, `src/Diagnostics.php` | F1, F8 | administrator, shop_manager |
| `src/Lifecycle.php` | §14 | administrator |
| **v0.2** `src/Slots.php` | F9, F10 | administrator, shop_manager |
| **v0.3** `src/Limits.php` | F11 | administrator, shop_manager, customer, guest |
| **v0.2** `src/Checkout/*`, `src/Order/*` (slot parts) | F10 | customer, guest, shop_manager |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page other than checkout (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Checkout page load | at most 1 extra query (the settings options, read once and cached) and one script and style of ≤ 15 KB together; time recorded, judged nightly | a test on the checkout page with the query counter and a size check |
| The request where an order is placed | at most 2 extra queries and the validation in ≤ 10 ms of our code on the fixture | a test on that request |
| Our admin screen | ≤ 15 queries, ≤ 300 ms on the large fixture (10,000 orders, 100 closed dates) | nightly, QUALITY.md §5 |
| Orders list column | +0 queries beyond WooCommerce's own order meta load | a test on the list |
| Background work | none; the flagged list reads at most 20 orders by meta query | — |
| **v0.2** Checkout page load with slots on | no extra query (the slot lists are in the settings option already read) and no extra script or style; the Store API data adds ≤ 2 KB | the checkout test with the query counter and a size check |
| **v0.2** The request where an order is placed, slots on | still at most 2 extra queries; the slot check in ≤ 2 ms of our code | a test on that request |
| **v0.3** Checkout page load with a limit set | no extra query (the counts are primed with the settings in the same `wp_prime_option_caches()` call) and no extra script or style | the checkout test with the query counter and a size check |
| **v0.3** The request where an order is placed, a limit applying | at most 6 extra queries: the 2 above, plus `GET_LOCK`, a fresh read of `perfdd_counts`, its write and `RELEASE_LOCK`; with no limit applying, still at most 2. The count check in ≤ 2 ms of our code, not counting the lock wait | a test on that request, with and without a limit |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: the conflict set plus page caches (the checkout is not cached by WooCommerce's own guidance; §16), checkout-field plugins, local pickup plugins and shipping plugins; Made to Order, through `perfdd_item_lead_days`.
- Multisite: supported per site; network activation uses each site's own settings and time zone.
- Block editor, classic editor, shortcodes: not used; the checkout may be the classic shortcode or the block.
- WooCommerce: HPOS (`custom_order_tables`) and block checkout (`cart_checkout_blocks`) declared and tested.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F3 | Playwright, `tests/e2e/block-checkout.spec.ts` | The block checkout shows the field and a placed order stores the date |
| P2, F2 | PHPUnit, `tests/unit/CalendarTest.php` | W1 to W12 return their dates |
| P2, F3 | Playwright, `tests/e2e/classic-checkout.spec.ts`, against WooCommerce current and previous | The classic field offers the dates and refreshes on a method change |
| P3, F5 | PHPUnit + Playwright | A missing field or script never causes a fatal error or blocks the order |
| P4, §10 | PHPUnit, `tests/perf/budget.php` | The budgets hold |
| P5 | PHPUnit, `tests/unit/DiagnosticsTest.php` | The block has the versions, settings and status, and no shopper data |
| P6, §7 | the scope table | Everything in the table works with no key |
| Must never 2, F5 | PHPUnit (the validator) | Dates before the earliest, on a closed day or malformed are refused; nothing is stored |
| Must never 3, F2 | PHPUnit | Store time zone and daylight-saving cases give the right date |
| Must never 4, F7 | PHPUnit | A date that becomes closed is flagged and unchanged |
| Must never 5 and 6 | PHPUnit | No order status, stock or price changes; `wp_mail` is never called |
| Must never 7 and 8 | the outbound request logger and the leftover scanner (CORE C14) | No request; no cookie or visitor record |
| F6 | PHPUnit single site and multisite, HPOS and posts | The meta, line, column and email row appear |
| F1, F8, §14 | PHPUnit | Settings checks, header colours, uninstall list |
| **v0.2** F9 | PHPUnit, `tests/unit/SlotsTest.php` | W13 to W16 return their windows; the form refuses each bad line and keeps the earlier list |
| **v0.2** F10 | Playwright, `tests/e2e/slots-checkout.spec.ts` (classic and block) | The window is offered, saved and shown; a window outside the list or already started is refused |
| **v0.2** F10, Must never 2 and 4 | PHPUnit (the validator and editor) | A bad or started window is refused and nothing stored; no date is changed; the original slot is written once |
| **v0.2** F10, §14 | PHPUnit single site and multisite, HPOS and posts | The meta, line, column and email show the window; uninstall removes `_perfdd_slot` and `_perfdd_original_slot` unless "Keep data" |
| P5, P6 | Playwright, `tests/e2e/accuracy.spec.ts` | Each claim on our screens (status header counts, the date and window on the order screen and list, the versions in Copy diagnostics) equals the value read from the orders and options in the same run |

Edge cases to test (v0.2 adds: a window starting at the exact store time, a window ending at 24:00, a window posted for the other choice, a slot line with a closed weekday, and slots on with the date optional and none chosen): a cart that is all virtual; a mixed cart with different lead times; guest and logged-in shoppers; a zero lead time before and after the cut-off; a closed range crossing the new year; a leap day; a store time zone behind and ahead of UTC at UTC midnight; the daylight-saving change dates; no open day in 120 days; 100 closed dates saved and the 101st refused; the browser date manipulated; two plugins adding checkout fields; an order with no date; a shopper changing the shipping method several times; multisite with different time zones.

## 13. Privacy, security and outside connections

- **External requests:** none. No telemetry.
- **Personal data:** a chosen date and a choice on an order the shopper placed. A date on its own does not identify anyone, and it sits with the order, in the shop's own database, for as long as the order exists. The failure counters in `perfdd_status` keep, for 30 days, the order numbers and dates of orders placed without a date or without a time (F8's status header links to them); they hold no shopper details. The plugin registers no exporter or eraser of its own; its suggested privacy-policy text says what is stored, and WooCommerce's order erasure removes the order. (§15 question 5 confirms with the factory's legal check.)
- **Security.** The date is read from the request as a string, matched to `Y-m-d`, checked by `Calendar` and only then stored; output is escaped (`esc_html`); our screen actions check `manage_woocommerce` and a nonce; the order edit checks `edit_shop_orders` and a nonce.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** activation checks PHP, WordPress and WooCommerce versions and disables itself with a Plugins-screen message when one is too old. It declares HPOS and block checkout compatibility. It asks for no date until the owner saves the settings once, so installing never changes a live checkout.
- **Upgrade:** versioned, idempotent migrations (CORE C12). v0.1 is the first release; later releases migrate settings and keep every order's meta.
- **Deactivate:** removes the field from checkout and stops showing the date; every setting and every order's date stays. Nothing is deleted and no scheduled event is left behind (the plugin has no deactivation hook and no cron). The rollback steps for a release are in [`docs/ROLLBACK.md`](docs/ROLLBACK.md).
- **Uninstall:** removes the options, transients and the order meta in the table above, unless "Keep data" is ticked on our screen (which keeps all of it, so a reinstall shows the same dates). Private order notes stay: they are WooCommerce's order history. A multisite uninstall does this per site.

## 15. Open questions

1. **The block checkout field API.** **Settled** (#14, WooCommerce 10.7.1 and 11.3.2; proved by `tests/phpunit/BlockFieldApiTest.php`, read from `src/Blocks/Domain/Services/CheckoutFields.php` in the installed WooCommerce, P5):
   1. Date type: `type => 'date'` is registered from WooCommerce 11.2.0 (`CheckoutFields::register_checkout_field`, `CheckoutFieldTypes/DateFieldType.php`); before it the field is refused with a `_doing_it_wrong` notice and not registered (`validate_options`). It has only `min` and `max`, so it cannot close single dates.
   2. Types: `text`, `select`, `checkbox`, plus `date` from 11.2.0 (`CheckoutFields::$field_types`).
   3. Location: `order` is accepted; `additional` is a deprecated alias of it (`validate_options`).
   4. Select and timing: a `select` with 120 options is accepted. Register on `woocommerce_init` or later; earlier than `after_setup_theme` raises `_doing_it_wrong` (`register_checkout_field`). Options are fixed at registration: registering the same id again is refused and there is no public way to change them, so the select holds every date that could be offered and the server check (6) refuses the rest.
   5. Storage: order meta under `_wc_other/<id>` (`CheckoutFieldsStorage::persist_field_for_order`, which the Store API checkout route calls), read with `$order->get_meta()` on HPOS and on posts storage.
   6. Validation: a `validate_callback` option and the `woocommerce_validate_additional_field` action both put our message in the `WP_Error` that `CheckoutFields::validate_field` returns.
   7. Conditions: `hidden` and `required` accept a JSON-schema rule on the cart (`needs_shipping`, `shipping_rates`, `items_type`: `CheckoutFieldsSchema/checkout-document-schema.json`), not only booleans, where the installed version has `is_conditional_field`; otherwise they are booleans only.
   8. Store API extension data: `woocommerce_store_api_register_endpoint_data()` with `CartSchema::IDENTIFIER` and namespace `perfdd` adds our data under `extensions.perfdd` of `GET /wc/store/v1/cart` (`StoreApi/functions.php`).
2. **A date input or a list of dates.** **Settled** (#31): a `select` of the offered dates, in the order review table.
3. **The fallback when the field cannot load.** **Settled** (#37): in the block checkout the field is WooCommerce's own registered field (F3), so it "did not load" only when it is not registered, and then nothing of ours can show a prompt without a script: the block checkout gets only the note and the warning. In the classic checkout the server prints the prompt "Please type the delivery date you want in the order notes." ("pickup date" for pickup) after the order review when "Fall back to the order notes" is on, the cart needs a date and our row was not printed; an order placed so, with a customer note, gets "Delivery date wanted:" (or "Pickup date wanted:") as the note's first line.
4. **A shared calendar.** Whether `Calendar` and `ClosedDates` here and in Made to Order are one component. Decided outside this spec; this plugin's v0.1 carries its own copy with the same contract.
5. **Privacy text.** **Settled** (#109, Mike): the suggested text says the date and, when the store asks for one, the time window are saved on the order, with whether it is a delivery or a pickup; they are removed when the order is erased. Decided with the project's legal check.
6. **(v0.2) Slot field in the block checkout.** **Settled** (#86): WooCommerce's `hidden` conditions read only the cart, not another field, so they are not used. `assets/checkout-blocks.js` refills `#order-perfdd-slot` from `extensions.perfdd.slots[date]` when the date changes, keeps the chosen window if it is still offered, and hides the field's wrapper while no date is chosen or no window is offered. Without the script the field stays visible with every window and the server check refuses the wrong ones.
7. **(v0.2) Window text.** **Settled** (#88): the window is shown in the site's `time_format`, so a store set to `g:i a` sees "9:00 am to 12:00 pm"; a window ending at `24:00` is shown as midnight. The filter `perfdd_slot_label( string $label, string $slot )` lets a store change the text.

## 16. Sources

- Competitors: WordPress.org listings and the plugin API for the seven plugins in §4, 2026-12-25; the two listings' descriptions read for the parity table the same day.
- Reviews: `https://wordpress.org/support/plugin/<slug>/reviews/?filter=1` and `filter=2`, 2026-12-25.
- Slug checks through `plugin_information` ("Plugin not found"), 2026-12-25 (factory research).
- WooCommerce developer docs, to read at milestone 1: the Checkout block's additional checkout fields (`woocommerce_register_additional_checkout_field`), the Store API extension data, HPOS compatibility (`FeaturesUtil::declare_compatibility`), and the caching guide listing cart, checkout and My Account as pages to keep out of caches. This draft was written without fetching them; question 1 checks each.
