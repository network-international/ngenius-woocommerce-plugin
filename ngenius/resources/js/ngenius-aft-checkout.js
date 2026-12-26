(function ($) {
    'use strict';

    var settings = window.ngeniusAftCheckout || {};
    var gatewayId = settings.gatewayId || '';
    var requiredMessage = settings.requiredMessage || 'Recipient Name is required for this payment method.';
    var eventNamespace = '.ngeniusAft';

    function getRecipientField() {
        return document.getElementById('ngenius_aft_recipient_name');
    }

    function isGatewayActive() {
        return $('input[name="payment_method"]:checked').val() === gatewayId;
    }

    function validateRecipientField(recipientField) {
        if (!recipientField || !recipientField.required) {
            if (recipientField) {
                recipientField.setCustomValidity('');
            }

            return true;
        }

        if ($.trim(recipientField.value) !== '') {
            recipientField.setCustomValidity('');

            return true;
        }

        recipientField.setCustomValidity(requiredMessage);

        return false;
    }

    function toggleNgeniusAftRequirements() {
        var recipientField = getRecipientField();

        if (!recipientField) {
            return;
        }

        var isActive = isGatewayActive();

        recipientField.required = isActive;
        recipientField.setAttribute('aria-required', isActive ? 'true' : 'false');

        if (!isActive) {
            recipientField.setCustomValidity('');
        }
    }

    function bindNgeniusAftHandlers() {
        // Namespace + off/on prevents duplicate handlers after checkout fragment refreshes.
        $(document.body)
            .off('updated_checkout' + eventNamespace)
            .on('updated_checkout' + eventNamespace, toggleNgeniusAftRequirements);

        $(document)
            .off('change' + eventNamespace, 'input[name="payment_method"]')
            .on('change' + eventNamespace, 'input[name="payment_method"]', toggleNgeniusAftRequirements)
            .off('input' + eventNamespace, '#ngenius_aft_recipient_name')
            .on('input' + eventNamespace, '#ngenius_aft_recipient_name', function () {
                validateRecipientField(this);
            });

        var placeOrderEvent = 'checkout_place_order_' + gatewayId + eventNamespace;

        $('form.checkout')
            .off(placeOrderEvent)
            .on(placeOrderEvent, function () {
                var recipientField = getRecipientField();

                if (!recipientField) {
                    return true;
                }

                if (!validateRecipientField(recipientField)) {
                    recipientField.reportValidity();
                    recipientField.focus();

                    return false;
                }

                return true;
            });
    }

    $(function () {
        if (!gatewayId) {
            return;
        }

        bindNgeniusAftHandlers();
        toggleNgeniusAftRequirements();
    });
}(jQuery));

