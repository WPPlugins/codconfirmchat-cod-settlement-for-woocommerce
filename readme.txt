=== CodConfirmChat COD Settlement for WooCommerce ===
Contributors: codconfirmchat
Tags: cash on delivery, cod, courier, settlement, egypt
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import your courier's cash-on-delivery payout report and see what was collected, what they kept, what came back, and the real profit.

== Description ==

A cash-on-delivery store does not get paid when the order is placed. It gets paid when the courier sends the payout, usually a file listing every parcel: what was delivered, what was collected, what the courier kept, and what came back. WooCommerce knows none of that. This plugin reads that file and puts the money back on the orders.

What you get:

* Import the report your courier gives you, as CSV or tab separated. You do not need an account with us and the plugin does not connect to any courier.
* A column mapper that reads English and Arabic headers, numbers written with Arabic digits or with commas and dots in either order, and dates in the common formats. It guesses the columns and shows you the first rows so you can correct it before anything is written.
* Every line is matched to an order by the order number, or by the tracking number when the report has one. Lines that match nothing are kept in a list of their own, with the reason, and you can link them to an order by hand.
* The amount collected is compared with the order total. A difference beyond the tolerance you set is flagged instead of being quietly accepted.
* Each matched order gets the courier, the status, the amount collected, the fee and the net written on it, plus an order note, and a box on the order screen shows the same numbers.
* A report for any date range: net cash, delivered and returned counts, the return rate, the difference between what the courier collected and what the orders said, and profit once you have set a cost per item.
* The same numbers grouped by governorate and by courier, which is where a cash-on-delivery store usually finds its losses.
* Importing the same file twice does not double count. Any import can be removed in one click.

= Where the numbers come from =

Nothing is estimated. Every figure is read from the report you imported, and the order totals come from WooCommerce. Profit is shown only for the lines whose products have a cost set, and the report says how many lines that was.

= What this plugin does not do =

* It does not connect to a courier's API and it does not book shipments. You export the payout report from your courier and import it here.
* It does not change order statuses. It writes the settlement on the order and leaves the status alone.
* It does not send any data anywhere. There is no external service and no call to the plugin author.

= Built for cash on delivery stores =

Right to left is supported throughout the admin. The delivered and returned labels can be edited in English or Arabic, because couriers word them differently, and every string is translatable.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/codconfirmchat-cod-settlement-for-woocommerce` directory, or install the plugin through the Plugins screen.
2. Activate the plugin. It works with WooCommerce 8.2 or newer and PHP 7.4 or newer.
3. Open WooCommerce > COD Settlement.
4. Upload a payout report, check the columns the plugin guessed, look at the preview, then import.

== Frequently Asked Questions ==

= Which couriers does it work with? =

Any courier whose report you can export as a table, which in practice is all of them. Bosta and Mylerz reports, for example, import the same way as any other: export, upload, map the columns. There is no integration to configure and nothing to connect.

= What if my report has no order number, only a tracking number? =

Map the tracking column instead. The plugin looks the tracking number up in the order meta keys listed in the settings, and you can add the key your tracking plugin uses.

= What happens to lines that match no order? =

They are saved and listed under "Needs a match" with the reason. Nothing is dropped and nothing is guessed.

= Is my report file kept? =

No. The file is read once, the lines are kept in your own database, and the file itself is deleted straight away. The folder it passes through refuses direct requests, and any file left behind by an interrupted import is removed the next day.

= Does it work with high-performance order storage? =

Yes. The plugin declares compatibility with WooCommerce's custom order tables and uses the WooCommerce order API throughout.

== Screenshots ==

1. The column mapper, after uploading a payout report.
2. The preview: matched, amount differs, and order not found.
3. The report by governorate and courier.
4. The settlement box on the order screen.

== Changelog ==

= 1.0.1 =
* The imported report file is now deleted as soon as it has been read, instead of being kept until the import finishes.
* The working folder in uploads now refuses direct requests, and files left behind by an interrupted import are swept daily.
* Fixed a grammatical error in a readme heading and tidied two readme sentences.

= 1.0.0 =
* First version: report import with a forgiving column mapper, automatic matching, a list of lines that need a match, the settlement written on the order, and reports by governorate and courier with profit once costs are set.

== Upgrade Notice ==

= 1.0.1 =
The uploaded report is deleted as soon as it is read, and the working folder now refuses direct requests.

= 1.0.0 =
First release.
