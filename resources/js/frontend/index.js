/**
 * External dependencies
 */
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { useState, useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { PAYMENT_METHOD_NAME, DEFAULT_LOGO_URL, DEFAULT_TITLE, DEFAULT_DESCRIPTION, DEFAULT_SUPPORTS } from './constants';
import { getNgeniusServerData } from './ngenius-utils';
import AftFields from './aft-fields';

const EMPTY_AFT_DATA = {
	ngenius_aft_recipient_name: '',
	ngenius_aft_purpose: '',
};

const Content = ( { eventRegistration, emitResponse } ) => {
	const data = getNgeniusServerData?.() || {};
	const aftEnabled = data.aft_enabled === 'yes';
	const [ aftData, setAftData ] = useState( EMPTY_AFT_DATA );

	useEffect( () => {
		if ( ! eventRegistration?.onPaymentProcessing || ! emitResponse?.responseTypes ) {
			return undefined;
		}

		const unsubscribe = eventRegistration.onPaymentProcessing( () => {
			const paymentMethodData = {
				ngenius_aft_recipient_name: aftData.ngenius_aft_recipient_name.trim(),
				ngenius_aft_purpose: aftData.ngenius_aft_purpose.trim(),
			};

			if ( aftEnabled && ! paymentMethodData.ngenius_aft_recipient_name ) {
				const errorResponse = {
					type: emitResponse.responseTypes.ERROR,
					message: __( 'Recipient Name is required for this payment method.', 'ngenius' ),
				};

				if ( emitResponse?.noticeContexts?.PAYMENTS ) {
					errorResponse.messageContext = emitResponse.noticeContexts.PAYMENTS;
				}

				return errorResponse;
			}

			return {
				type: emitResponse.responseTypes.SUCCESS,
				meta: {
					paymentMethodData,
				},
			};
		} );

		return unsubscribe;
	}, [ aftData, aftEnabled, emitResponse, eventRegistration ] );

	return (
		<>
			<p>{decodeEntities(data.description || DEFAULT_DESCRIPTION)}</p>
			<AftFields onAfterChange={setAftData} />
		</>
	);
};

const Label = () => {
	const data = getNgeniusServerData?.() || {};
	if (!data.logo_url) {
		return <span>{data.title || DEFAULT_TITLE}</span>;
	}
	return (
		<img
			src={data.logo_url || DEFAULT_LOGO_URL}
			alt={data.title || DEFAULT_TITLE}
		/>
	);
};

registerPaymentMethod({
	name: PAYMENT_METHOD_NAME,
	label: <Label />,
	ariaLabel: __('N-Genius payment method', 'woocommerce-gateway-ngenius'),
	canMakePayment: () => true,
	content: <Content />,
	edit: <Content />,
	supports: {
		features: (getNgeniusServerData?.()?.supports ?? DEFAULT_SUPPORTS),
	},
});
