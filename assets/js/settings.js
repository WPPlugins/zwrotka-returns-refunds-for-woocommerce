/* Keeps the settings previews in step with the inputs. */
( function () {
	const input = ( key ) => document.querySelector( '[name$="_settings' + key + '"]' );
	const out = ( key ) => document.querySelector( '[data-zw="' + key + '"]' );
	const watch = ( key, target, update ) => {
		const field = input( key );
		const node = out( target );
		if ( field && node ) {
			field.addEventListener( 'input', () => update( field, node ) );
		}
	};

	document.querySelectorAll( 'tr[data-zw-if]' ).forEach( ( row ) => {
		const key = '[' + row.dataset.zwIf + ']';
		const wanted = row.dataset.zwValue;
		const boxes = [ ...document.querySelectorAll( '[name$="_settings' + key + ( wanted ? '[]' : '' ) + '"]' ) ];
		const box = boxes.find( ( field ) => ! wanted || field.value === wanted );
		if ( box ) {
			box.addEventListener( 'change', () => {
				row.hidden = ! box.checked;
			} );
		}
	} );

	watch( '[withdrawal_days]', 'deadline', ( field, node ) => {
		const date = new Date();
		date.setDate( date.getDate() + Math.max( 1, parseInt( field.value, 10 ) || 14 ) );
		node.textContent = date.toLocaleDateString( 'pl-PL', { day: '2-digit', month: '2-digit', year: 'numeric' } );
	} );
	const label = out( 'button' ) ? out( 'button' ).textContent : '';
	watch( '[withdrawal_button_label]', 'button', ( field, node ) => {
		node.textContent = field.value || label;
	} );
	watch( '[style][primary]', 'button', ( field, node ) => {
		node.style.background = field.value;
	} );
	watch( '[style][radius]', 'button', ( field, node ) => {
		node.style.borderRadius = field.value;
	} );
	watch( '[allow_item_selection]', 'items', ( field, node ) => {
		node.hidden = ! field.checked;
	} );
	watch( '[uploads_enabled]', 'uploads', ( field, node ) => {
		node.hidden = ! field.checked;
	} );
	watch( '[reasons]', 'reasons', ( field, node ) => {
		node.replaceChildren( ...field.value.split( '\n' ).filter( Boolean ).map( ( text ) => new Option( text ) ) );
	} );
}() );
