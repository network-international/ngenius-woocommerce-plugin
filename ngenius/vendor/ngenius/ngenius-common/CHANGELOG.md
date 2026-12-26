# Changelog

All notable changes to this project will be documented in this file.

## [[v1.4.2]](https://github.com/network-international/ngenius-common/releases/tag/v1.4.2)

#### Fixed

- **Fixed** `NgeniusHTTPCommon::placeRequest()` waiting indefinitely when the gateway does not answer; every request now
  has a 10-second connection time limit and a 30-second overall time limit, exposed as
  `NgeniusHTTPCommon::CONNECT_TIMEOUT_SECONDS` and `NgeniusHTTPCommon::REQUEST_TIMEOUT_SECONDS`.
- **Fixed** connection failures and timeouts escaping `NgeniusHTTPCommon::placeRequest()` as an uncaught exception; the
  error message is now returned, as it already was for other request errors.

## [[v1.4.1]](https://github.com/network-international/ngenius-common/releases/tag/v1.4.1)

#### Fixed

- **Fixed** `RefundProcessor::extractUrl()` raising an undefined property error for payments without a `state`; a
  missing state now falls through to the `cnp:refund` link lookups, so the refund URL can still be resolved.

## [[v1.4.0]](https://github.com/network-international/ngenius-common/releases/tag/v1.4.0)

#### Added

- **Added** support for additional wallet pathways.
- **Added** `PARTIALLY_CAPTURED` to shared success state definitions.

#### Changed

- **Prioritised** `cnp:refund` action over `cnp:cancel` for KSA card capture states.

#### Fixed

- **Fixed** KSA region handling for full/partial captures, voids, and refunds.

## [[v1.3.0]](https://github.com/network-international/ngenius-common/releases/tag/v1.3.0)

- Added invoice API compatibility.

## [[v1.2.1]](https://github.com/network-international/ngenius-common/releases/tag/v1.2.1)

- Improved error handling for order status queries with missing values.

## [[v1.2.0]](https://github.com/network-international/ngenius-common/releases/tag/v1.2.0)

- Upgraded the request handler to GuzzleHTTP.

## [[v1.1.0]](https://github.com/network-international/ngenius-common/releases/tag/v1.1.0)

- Allow customisable order statuses.

## [[v1.0.12]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.12)

- Fix Value Formatter amount conversions with comma separators.

## [[v1.0.11]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.11)

- Add Transaction Processor class.

## [[v1.0.10]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.10)

- Introduce new floating-point number formatting.
- Fix computational errors involved in floating-point arithmetic.
- Add `isPaymentAbandoned` method for `ApiProcessor` class.

## [[v1.0.9]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.9)

- Add `isPaymentConfirmed` method for `ApiProcessor` class.
- Improve speed of `placeRequest` method for `NgeniusHTTPCommon` class.

## [[v1.0.8]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.8)

- Add `processPaymentAction` method to the `ApiProcessor` class, which sets a SALE action as a PURCHASE action for CUP
  payments.

## [[v1.0.7]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.7)

- Add the ability to get a country telephone prefix using a country code.

## [[v1.0.6]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.6)

- Add amount formatter for currency decimal places.
- Improve refund processor support.

## [[v1.0.5]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.5)

- Add `Array` to the last transaction return type.

## [[v1.0.4]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.4)

- Add API and Refund processor.

## [[v1.0.3]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.3)

- Add `formatOrderStatusAmount` and `formatCurrencyAmount`.

## [[v1.0.2]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.2)

- Add `__construct` method.

## [[v1.0.1]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.1)

- Amend `build` method.

## [[v1.0.0]](https://github.com/network-international/ngenius-common/releases/tag/v1.0.0)

- Initial commit.
