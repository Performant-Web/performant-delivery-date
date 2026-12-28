# Rolling back Performant Delivery Date for WooCommerce

For site owners and the people who run the store. Each step is checked against `uninstall.php`, `src/Lifecycle.php` and the plugin's hooks (there is no deactivation hook and no scheduled event).

## Going back to a previous version

- **Version 0.1.0 is the first release.** There is no earlier zip to go back to. To undo 0.1.0, deactivate the plugin (below), or delete it (the next section), or restore your site from a backup taken before the install.
- **Later releases:** install the previous version's zip from the Plugins screen (Add New → Upload Plugin, then replace), then activate it. Read that release's changelog first. A release that changes stored data says so there. Going back past such a release may not read data it wrote.

## What deactivating does

Deactivating stops the plugin's work and removes nothing:

- The date and time fields disappear from the classic and block checkouts.
- The date and time window no longer show on the order screen, the orders list, the customer's order page or the emails.
- "Date no longer open" flags, the status header, WP-CLI and Site Health → Info stop.
- Saved settings, closed dates, order dates and order notes are kept. Reactivating shows the same dates again.

## What deleting the plugin removes

Deleting the plugin runs `uninstall.php`, on each site of a multisite network separately. Unless **Keep data when the plugin is deleted** is ticked on the plugin's screen for that site:

| What | Where | Removed |
| --- | --- | --- |
| Settings | option `perfdd_settings` | yes |
| Closed dates | option `perfdd_closed_dates` | yes |
| Failure counters (the order numbers for the status header) | option `perfdd_status` | yes |
| Saved form errors | transients `perfdd_err_<user id>` and other `perfdd_` transients | yes |
| Date of each order | order meta `_perfdd_date`, `_perfdd_choice`, `_perfdd_lead_days`, `_perfdd_original_date` | yes, on the order's storage (posts or HPOS) |
| Time window of each order | order meta `_perfdd_slot`, `_perfdd_original_slot` | yes |
| Private order notes, such as "Delivery date changed from …" | WooCommerce's order notes | **no**: they are the store's order history |

With **Keep data** ticked, nothing in the table is removed, so a reinstall shows the same dates and settings.

Deleting the plugin does not change an order's status, stock, price or shipping.

## Before you roll back

1. Take a backup of the database, or at least of the orders, before deleting the plugin on a live store.
2. Deactivate first and check the checkout and an order. Then delete, or install the previous version.
3. To keep the dates for a later reinstall, tick **Keep data** before deleting.
