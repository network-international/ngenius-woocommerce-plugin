=== N-Genius Online by Network ===
Contributors: appinlet, bruceanetwork
Tags: ecommerce, e-commerce, woocommerce, N-Genius, N-Genius by Network
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.4.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

This is the official N-Genius extension to receive payments for WooCommerce.

== Description ==

The N-Genius extension for WooCommerce enables you to accept payments via the N-Genius payment gateway.

= Why choose N-Genius? =

We provide a secure checkout experience for your shoppers, knowing that intelligent fraud protection engines monitor your transactions around the clock.

= Publicly documented resources for generated/compressed content =
Should you wish to, you may compile the WooCommerce Blocks Support <a href="https://github.com/network-international/ngenius-woocommerce-plugin?tab=readme-ov-file#compile-woocommerce-blocks-support-from-source">directly from source</a>.

== Changelog ==
= 1.4.0 - 2026-12-26 =
 * Added a KSA onboarding link alongside the updated UAE onboarding URL.
 * Stored KSA wallet payment details (Saudi payment, Samsung Pay v2 and masked virtual PAN) on order records for initial payment, callback and capture flows, without errors when those fields are absent.
 * Enabled void of authorised SAR orders, sending the full authorised amount; UAE voids are unchanged.
 * Added Account Funding Transaction (AFT) support for cross-border payments:
   * New settings: Enable AFT, Purpose of Payment fallback (max 12 characters) and PayFac Name (max 25 characters).
   * Recipient Name (required) and Purpose of Payment (optional) fields on classic and WooCommerce Blocks checkout, with client-side and server-side validation.
   * AFT fields are saved as order meta and the AFT payload is sent automatically with Authorize, Purchase and Sale requests when AFT is enabled.
   * Requires the mbstring PHP extension.
   * Shows a clear message to the shopper, and records it on the order, when a cross-border payment is declined for missing information.
 * Raised the minimum PHP version to 8.3 and confirmed compatibility with PHP 8.4. On older PHP versions the plugin now shows an admin notice and does not load, instead of stopping the whole site.
 * Updated the bundled N-Genius common library to v1.4.2. Requests to the payment gateway now stop after 10 seconds if no connection can be made and after 30 seconds in total, and a failed capture shows its reason in the admin notice.
 * When a refund, capture or void request gets no readable reply from the payment gateway, the merchant is now told that it may still have been applied and to check the transaction in the N-Genius portal before retrying.
 * The AFT checkout fields are only loaded when AFT is enabled.
 * The database migration is only recorded as complete once all columns exist, so it is retried if it fails. The original order URL is now stored so refunds use the endpoint the order was created on.
 * Fixed KSA refund URL resolution for captured and purchase orders, including nested refund payloads, without affecting UAE refunds.
 * Fixed duplicate void API calls and showed an admin notice when an authorisation has already been voided.
 * Mapped successful voids to the reversed authorisation order state.
 * Fixed an issue where an order could be completed twice when the return callback and a scheduled check ran at the same time.
 * Fixed refunds for purchase transactions.
 * Fixed an error shown after payment on stores that use a separate outlet for selected currencies.
 * Fixed scheduled pending-order checks being held up by orders that could not be verified.
 * Orders that fail part-way through an update are no longer processed again; they get an order note for manual review.
 * Fixed paid orders staying cancelled when the customer returned after the abandoned-order check had run.
 * Fixed the cart not being restored for shoppers, including guests, who cancel on the N-Genius payment page.
 * Capture, void and refund now show a clear message when the gateway cannot issue an access token.
 * The API Key on the settings page is now a password field and the saved key is no longer sent back to the page. Leave the field empty to keep the saved key, or enter a new key to replace it.
 * Saving the settings with an empty Outlet Reference ID now keeps the saved outlet and shows "Invalid Reference ID".
 * Fixed the N-Genius Online box missing from the order screen on stores that use High-Performance Order Storage.
 * Fixed authorised orders being given a paid date before capture; the paid date is now set when the authorisation is captured.
 * Important security updates. We recommend that all merchants update.

= 1.3.7 - 2026-09-09 =
 * Important security updates.

= 1.3.6 - 2026-02-04 =
 * Cache Key Fix: Fixed cache key collision issue in order recovery flow that was causing declined payment re-attempts to fail on some servers with longer cache timeouts. Orders now properly update from failed to successful status after recovery transactions.
