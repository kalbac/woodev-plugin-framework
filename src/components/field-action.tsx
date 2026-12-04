/**
 * Woodev UI-kit — a button beside one field (`Settings_Section::with_field_actions()`).
 *
 * The control keeps its place and the button sits to its right; the run's answer is a line under the row.
 * The component only runs and reports: what the answer changes (new select options) is the caller's job.
 *
 * @package woodev-plugin-framework
 */

import type { ReactNode } from 'react';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

/** `Shipping_Tool::to_array()` of a field's button. */
export interface FieldActionSchema {
	id: string;
	button: string;
	desc?: string;
	disabled: boolean;
	status_text: string;
}

export interface FieldActionResult {
	success: boolean;
	message: string;
}

interface Props {
	action: FieldActionSchema;
	/** Runs the tool; a rejection is reported like a failed run. */
	run: () => Promise< FieldActionResult >;
	/** Whether the field itself is disabled: its button is too. */
	disabled?: boolean;
	children: ReactNode;
}

function failureOf( error: unknown ): FieldActionResult {
	const message = ( error as { message?: string } | null )?.message;

	return { success: false, message: message || __( 'Ошибка выполнения.', 'woodev-plugin-framework' ) };
}

export default function FieldAction( { action, run, disabled = false, children }: Props ) {
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState< FieldActionResult | null >( null );

	const onClick = () => {
		// Busy and the cleared answer come before the request: a live carrier call takes seconds.
		setBusy( true );
		setResult( null );

		run()
			.then( setResult )
			.catch( ( error ) => setResult( failureOf( error ) ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="woodev-field-action">
			<div className="woodev-field-action__row">
				<div className="woodev-field-action__control">{ children }</div>
				<Button
					variant="secondary"
					__next40pxDefaultSize
					isBusy={ busy }
					disabled={ busy || disabled || action.disabled }
					describedBy={ action.desc || undefined }
					onClick={ onClick }
				>
					{ action.button }
				</Button>
			</div>
			{ action.disabled && action.status_text && (
				<p className="woodev-field-action__note">{ action.status_text }</p>
			) }
			{ result && result.message && (
				<div className={ `woodev-field-action__result is-${ result.success ? 'ok' : 'error' }` } role="status">
					{ result.message }
				</div>
			) }
		</div>
	);
}
