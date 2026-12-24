/* Form builder: ordering, adding fields, showing only the settings a type needs, and the live preview. */
jQuery( function ( $ ) {
	const list = document.querySelector( '[data-sortable]' );
	const preview = document.querySelector( '[data-zw-preview]' );
	if ( ! list || ! preview ) {
		return;
	}
	const value = ( row, key ) => {
		const field = row.querySelector( '[name$="[' + key + ']"]' );
		if ( ! field ) {
			return '';
		}
		return 'checkbox' === field.type ? field.checked : field.value;
	};
	const setting = ( key ) => document.querySelector( '[name="forms[' + key + ']"]' );
	const lines = ( text ) => text.split( '\n' ).map( ( line ) => line.trim() ).filter( Boolean );
	const el = ( tag, text, className ) => {
		const node = document.createElement( tag );
		if ( text ) {
			node.textContent = text;
		}
		if ( className ) {
			node.className = className;
		}
		return node;
	};

	const control = ( row, type ) => {
		let options = lines( value( row, 'options' ) );
		if ( 'reason' === value( row, 'id' ) ) {
			const own = lines( setting( 'reasons' ).value );
			options = own.length ? own : lines( preview.dataset.reasons );
		}
		if ( 'select' === type || 'multiselect' === type ) {
			const select = el( 'select' );
			select.multiple = 'multiselect' === type;
			options.forEach( ( option ) => select.append( new Option( option ) ) );
			return select;
		}
		if ( 'textarea' === type ) {
			return el( 'textarea' );
		}
		if ( 'radio' === type ) {
			const wrap = el( 'span' );
			options.forEach( ( option ) => {
				const label = el( 'label' );
				const radio = el( 'input' );
				radio.type = 'radio';
				radio.disabled = true;
				label.append( radio, ' ' + option );
				wrap.append( label, el( 'br' ) );
			} );
			return wrap;
		}
		const input = el( 'input' );
		input.type = 'upload' === type ? 'file' : 'text';
		input.disabled = 'upload' === type;
		return input;
	};

	const draw = () => {
		const target = preview.querySelector( '[data-zw="fields"]' );
		target.replaceChildren();
		[ ...list.children ].forEach( ( row ) => {
			const type = value( row, 'type' );
			const label = value( row, 'label' ) + ( value( row, 'required' ) ? ' *' : '' );
			row.querySelector( '[data-zw-name]' ).textContent = value( row, 'label' ) || row.querySelector( '[data-zw-name]' ).textContent;
			const select = row.querySelector( 'select[name$="[type]"]' );
			row.querySelector( '[data-zw-kind]' ).textContent = select.options[ select.selectedIndex ].text;
			row.querySelectorAll( '[data-zw-types]' ).forEach( ( line ) => {
				line.hidden = ! line.dataset.zwTypes.split( ',' ).includes( type );
			} );
			if ( ! value( row, 'label' ) && 'html' !== type ) {
				return;
			}
			if ( value( row, 'remove' ) ) {
				return;
			}
			const block = el( 'p' );
			if ( 'html' === type ) {
				block.textContent = value( row, 'description' ).replace( /<[^>]*>/g, '' );
			} else if ( 'checkbox' === type || 'consent' === type ) {
				const wrap = el( 'label' );
				const box = el( 'input' );
				box.type = 'checkbox';
				box.disabled = true;
				wrap.append( box, ' ' + label );
				block.append( wrap );
			} else {
				block.append( el( 'label', label ), control( row, type ) );
			}
			if ( value( row, 'help' ) ) {
				block.append( el( 'small', value( row, 'help' ) ) );
			}
			target.append( block );
		} );
		preview.querySelector( '[data-zw="title"]' ).textContent = setting( 'title' ).value || preview.dataset.title;
		preview.querySelector( '[data-zw="send"]' ).textContent = setting( 'button_label' ).value || preview.dataset.send;
	};

	const renumber = () => [ ...list.children ].forEach( ( row, index ) => {
		row.querySelector( 'input[name$="[position]"]' ).value = index + 1;
	} );
	$( list ).sortable( {
		handle: '[data-handle]',
		axis: 'y',
		update: () => {
			renumber();
			draw();
		},
	} );

	// The server prints one empty row; keep it aside as the template for new fields.
	const blank = list.querySelector( '[data-zw-blank]' );
	const add = document.querySelector( '[data-zw-add]' );
	if ( blank && add ) {
		const template = blank.cloneNode( true );
		let next = list.children.length;
		blank.remove();
		add.hidden = false;
		add.addEventListener( 'click', () => {
			const row = template.cloneNode( true );
			row.querySelectorAll( '[name]' ).forEach( ( field ) => {
				field.name = field.name.replace( /\[fields\]\[\d+\]/, '[fields][' + next + ']' );
			} );
			next++;
			list.append( row );
			renumber();
			draw();
		} );
	}

	document.addEventListener( 'input', draw );
	document.addEventListener( 'change', draw );
	draw();
} );
