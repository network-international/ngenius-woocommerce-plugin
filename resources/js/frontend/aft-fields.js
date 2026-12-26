/**
 * External dependencies
 */
import { useState, useEffect } from '@wordpress/element';
import { TextControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { getNgeniusServerData } from './ngenius-utils';

const AftFields = ({ onAfterChange }) => {
	const data = getNgeniusServerData?.() || {};
	const aftEnabled = data.aft_enabled === 'yes';

	const [recipientName, setRecipientName] = useState('');
	const [aftPurpose, setAftPurpose] = useState('');

	// Notify parent when values change so they can be included in form submission
	useEffect(() => {
		if (onAfterChange) {
			onAfterChange({
				ngenius_aft_recipient_name: recipientName,
				ngenius_aft_purpose: aftPurpose,
			});
		}
	}, [recipientName, aftPurpose, onAfterChange]);

	if (!aftEnabled) {
		return null;
	}

	return (
		<fieldset style={{ marginTop: '1em', marginBottom: '1em' }}>
			<legend style={{ fontWeight: '600', marginBottom: '0.5em' }}>
				Beneficiary Details
			</legend>
			<p style={{ marginBottom: '0.75em' }}>
				Provide the recipient details required for AFT cross-border payments.
			</p>

			<TextControl
				label="Recipient Name"
				value={recipientName}
				onChange={setRecipientName}
				maxLength={30}
				placeholder="Enter recipient name"
				required={true}
				help="Required for this payment method"
				__next40pxDefaultSize={true}
			/>

			<TextControl
				label="Purpose of Payment (optional)"
				value={aftPurpose}
				onChange={setAftPurpose}
				maxLength={12}
				placeholder="e.g. GIFT"
				__next40pxDefaultSize={true}
			/>
		</fieldset>
	);
};

export default AftFields;


