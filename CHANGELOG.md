# Changelog

## [1.4.0](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.4.0)

### Added

- **KSA onboarding**: Added a dedicated KSA self-onboarding link to the gateway settings.
- **KSA wallet metadata**: Extracted and stored Saudi payment, Samsung Pay v2, and masked virtual PAN details on N-Genius transactions for initial payment, callback, and capture flows, without errors when those fields are absent.
- **KSA void**: Enabled void of authorised SAR orders, sending the full authorised amount in the request body, while UAE voids continue to send an empty body.
- **AFT (Account Funding Transaction) support** for cross-border payments:
  - New admin settings (Enable AFT, Purpose of Payment fallback up to 12 characters, PayFac Name up to 25 characters) in the classic settings form.
  - Checkout fields (Recipient Name required, Purpose of Payment optional) on classic checkout and WooCommerce Blocks checkout.
  - Client-side and server-side validation for Recipient Name.
  - Persistence of AFT fields as order meta (`_ngenius_aft_recipient_name`, `_ngenius_aft_purpose`).
  - `AFT_Helper` utility that builds the `aftInternationalData` payload (sender/recipient details, purpose, PayFac name, account-owner name segments) with correct field length limits and name parsing.
  - Automatic injection of `aftInternationalData` into Authorize, Purchase, and Sale request bodies when AFT is enabled.
  - Requires the `ext-mbstring` PHP extension.
  - Shows "Transaction was declined due to missing additional information required for a crossborder transaction" to the shopper, and records it on the order, when the gateway declines an AFT for missing cross-border data.

### Changed

- **UAE onboarding**: Pointed the UAE "get started" link in the gateway settings to the new Network International self-onboarding production URL.
- Raised the minimum PHP version to 8.3 and confirmed compatibility with PHP 8.4. On older PHP versions the plugin now shows an admin notice and does not load, instead of stopping the whole site.
- Updated the bundled N-Genius common library to v1.4.2. Requests to the payment gateway now stop after 10 seconds if no connection can be made and after 30 seconds in total, and a failed capture shows its reason in the admin notice.
- When a refund, capture or void request gets no readable reply from the payment gateway, the merchant is now told that it may still have been applied and to check the transaction in the N-Genius portal before retrying.
- Blocks payment method registration now surfaces `aft_enabled` and renders the AFT fields + payment-processing validation when enabled.
- Classic checkout enqueues a dedicated JS helper only when AFT is enabled and the page is not using the Blocks checkout.

### Fixed

- The database migration is only recorded as complete once all columns exist, so it is retried if it fails. The original N-Genius order URL is now stored (new `order_url` column) so refunds use the endpoint the order was created on.
- Resolved KSA refund URL construction for captured orders and purchase refunds, including nested refund payloads, without regressing UAE refunds.
- Prevented duplicate void API calls and displayed an admin notice when an authorisation has already been voided.
- Mapped successful voids to the reversed authorisation order state.
- **Duplicate order completion**: Prevented concurrent return-callback and cron requests from completing the same WooCommerce order twice by taking a per-order database lock and skipping processing when the payment outcome has already been recorded.
- **Purchase refunds**: Fixed refunds for purchase transactions failing with "Failed! Method Not Allowed".
- **Outlet override on return**: The return callback and the pending-order check now read the order currency correctly, so orders paid through the override outlet are fetched from that outlet and their status is updated. A gateway fetch error on return now shows a notice instead of an error page.
- **Pending-order cron**: The scheduled check now claims each order before processing it and checks the least recently checked orders first, so orders that keep failing no longer stop newer pending orders from being checked. Orders deleted in WooCommerce are retired without calling the gateway, and an order whose reference the gateway reports as invalid is retired after five checks and left Pending with an order note for manual review.
- **Pending-order cron retries**: On sites with a persistent object cache (Redis or Memcached), the scheduled check now always reads a fresh list of pending orders, and an order whose check fails (for example, no reply from the gateway or an access token failure) is returned to the queue and checked again on a later run instead of staying pending indefinitely.
- **Partial order updates**: If updating an order fails after the payment has been checked, the order is no longer processed again by the cron or a reloaded return page. It gets an order note asking the merchant to check the payment in the N-Genius portal, and the shopper sees a notice.
- **Late returns after cancellation**: A return callback with a confirmed payment (captured, purchased or authorised) now completes an order that the 60-minute abandoned-order check had already cancelled.
- **Cart after a cancelled payment**: Shoppers, including guests, who cancel on the N-Genius payment page now get their cart back.
- **Gateway connection errors**: Capture, void and refund now show a clear message when the gateway cannot issue an access token, instead of stopping with an error.
- Important security updates. We recommend that all merchants update.
- **API Key field**: The API Key on the settings page is now a password field and the saved key is no longer sent back to the page. Leaving the field empty keeps the saved key; entering a new key replaces it.
- **Outlet Reference ID**: Saving the settings with an empty Outlet Reference ID now keeps the saved outlet and shows "Invalid Reference ID", instead of leaving the store without an outlet.
- **Order screen**: The N-Genius Online box with the payment ID is now shown on the order screen of stores that use High-Performance Order Storage.
- **Authorised orders**: An order that is only authorised no longer carries a paid date. The paid date is set when the authorisation is captured.

## [1.3.7](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.7)

### Technical

- Important security updates.

## [1.3.6](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.6)

### Fixed

- **Cache Key Fix**: Fixed cache key collision issue in order recovery flow that was causing declined payment
  re-attempts to fail on some servers with longer cache timeouts. Orders now properly update from failed to successful
  status after recovery transactions.

## [1.3.5](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.5)

### Fixed

- **Fatal Memory Error**: Fixed an infinite loop in the WC logger affecting some sites.

## [1.3.4](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.4)

### Added

- Added PHP 7.4 support.

### Changed

- Refactored `add_settings_error` to use WordPress Settings API; removed direct `$wp_settings_errors` manipulation.
- JS block registration now handles missing/undefined server data in `index.js`.
- Synced `package.json` version with PHP plugin version.
- Improved logging handling (`?WC_Logger`).
- Improved `save_data()` to handle missing/incomplete session data gracefully.
- Code quality improvements.

## [1.3.3](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.3)

### Fixed

- **Composer Version Issue**: This is a fix for an issue identified in automated testing, as it corrects a problem with
  the Composer version to ensure compatibility.

### Added

- **WooCommerce Active Check**: The addition of programmatic checks to verify WooCommerce is active and admin-side
  notifications are new features or functionalities introduced to the plugin.

### Changed

- **Logging Configuration**: Disabling logging by default modifies an existing behavior to align with data privacy best
  practices.

## [1.3.2](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.2)

### Added

- Onboarding Link in Plugin Interface: Added an accessible link within the WooCommerce plugin interface that redirects
  merchants to the onboarding site for e-commerce payment solutions. The link is prominently placed in the plugin's
  settings panel, ensuring easy access for merchants to initiate the onboarding process.

## [1.3.1](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.1)

### Changed

- **CSS Improvements**: Adjusted payment icon styling for better compatibility with classic checkout themes.

## [1.3.0](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.3.0)

### Added

- **Manual Payment Links**: Added functionality to generate and manage manual payment links for enhanced flexibility in
  transaction processing.
- **Updated Branding**: Replaced outdated Network logo with the latest version for consistent branding across the
  plugin.
- **Dependency Validation**: Implemented automatic checks for international dependencies to ensure seamless
  compatibility and installation.

### Fixed

- **Transaction Handling**: Resolved an issue where N-Genius transactions were occasionally missing from orders,
  improving reliability.
- **Minor Bug Fixes**: Addressed various small bugs to enhance overall stability and user experience.

## [1.2.0](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.2.0)

### Added

- Introduced a Continue Shopping button for improved user navigation.
- Added info display when the cron debugging tool is enabled.

### Changed

- Updated the payment method name to “N-Genius Online by Network” for better brand consistency.
- Tested on WooCommerce 9.6.0, and WordPress 6.7.1.

## [1.1.0](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.1.0)

### Added

- Cron debugging/testing tool.

### Changed

- Improved process flow for abandoned orders.
- Tested on WooCommerce 9.3.3, and WordPress 6.6.2.

### Fixed

- Bug fixes and improvements.

## [1.0.5](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.0.5)

### Added

- VISA additional mandatory fields to the Order API Request Body.
- Support for HPOS.
- Support for sending custom order meta to N-Genius merchant defined data.

### Changed

- Tested on WooCommerce 8.8.3, and WordPress 6.5.2.
- Improved support for China Union Pay and Samsung Pay.
- Improved support for OMR, BHD, and KWD currency decimals.
- Updated to N-Genius Common Class 1.0.8.

### Fixed

- Bug fixes and improvements.

## [1.0.4](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.0.4)

### Added

- WooCommerce Blocks Support.
- "Set successful orders to 'Processing'" setting.
- Support for the XOF currency.

### Changed

- Tested on WooCommerce 7.9.0, and WordPress 6.2.2.
- Improved API handling and added "HTTP Version" setting.
- Improved support for China Union Pay.
- Switched to the N-Genius common class.

### Fixed

- Bug fixes and improvements.

## [1.0.3](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.0.3)

### Changed

- Forced cURL HTTP Version 1.1.

### Fixed

- Bug fixes and code quality improvements.

## [1.0.2](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.0.2)

### Changed

- Tested on WooCommerce 7.2.2, and WordPress 6.1.1.

### Fixed

- Bug fixes and code quality improvements.

## [1.0.1](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.0.1)

### Added

- Outlet 2 Reference ID and Currencies override feature.

### Changed

- Tested on WooCommerce 6.8.0, PHP 8.0, and WordPress 6.0.1.

### Fixed

- Bug fixes and code quality improvements.

## [1.0.0](https://github.com/network-international/ngenius-woocommerce-plugin/releases/tag/1.0.0)

### Added

- Initial release.
