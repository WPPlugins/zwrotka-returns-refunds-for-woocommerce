/* Return form: fields of the chosen request type, and one step at a time. Without JS everything shows at once. */
( function () {
	document.querySelectorAll( 'form[data-zwrotka-form]' ).forEach( function ( form ) {
		var updateTypes = function () {
			var checked = form.querySelector( 'input[name="type"]:checked' );
			form.querySelectorAll( '[data-type]' ).forEach( function ( group ) {
				group.hidden = !! checked && group.dataset.type !== checked.value;
			} );
		};
		form.querySelectorAll( 'input[name="type"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', updateTypes );
		} );
		updateTypes();

		// The account number matters only for a bank transfer.
		var bank = form.querySelector( '[data-when="bank_transfer"]' );
		if ( bank ) {
			var updateBank = function () {
				bank.hidden = ! form.querySelector( 'input[name="refund_method"][value="bank_transfer"]:checked' );
				// A hidden field must neither block the form nor be sent.
				bank.querySelector( 'input' ).disabled = bank.hidden;
			};
			form.querySelectorAll( 'input[name="refund_method"]' ).forEach( function ( radio ) {
				radio.addEventListener( 'change', updateBank );
			} );
			updateBank();
		}

		// Minus and plus buttons over the quantity list.
		form.querySelectorAll( 'select[data-stepper]' ).forEach( function ( select ) {
			var box = document.createElement( 'span' );
			var output = document.createElement( 'output' );
			var tick = select.closest( 'li' ).querySelector( 'input[type="checkbox"]' );
			var buttons = [ [ '\u2212', select.dataset.less, -1 ], [ '+', select.dataset.more, 1 ] ].map( function ( spec ) {
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.textContent = spec[ 0 ];
				button.setAttribute( 'aria-label', spec[ 1 ] );
				button.addEventListener( 'click', function () {
					select.selectedIndex += spec[ 2 ];
					tick.checked = true;
					refresh();
					tick.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				} );
				return button;
			} );
			var refresh = function () {
				output.textContent = select.value;
				buttons[ 0 ].disabled = 0 === select.selectedIndex;
				buttons[ 1 ].disabled = select.options.length - 1 === select.selectedIndex;
			};
			box.className = 'wa-zwrotka-form__stepper';
			box.append( buttons[ 0 ], output, buttons[ 1 ] );
			select.hidden = true;
			select.after( box );
			refresh();
		} );

		var all = form.querySelector( '[data-all]' );
		if ( all ) {
			var ticks = Array.prototype.slice.call( form.querySelectorAll( 'input[name^="items["]:not(:disabled)' ) );
			var label = all.textContent;
			var every = function () {
				return ticks.every( function ( tick ) {
					return tick.checked;
				} );
			};
			var rename = function () {
				all.textContent = every() ? all.dataset.none : label;
			};
			all.hidden = ticks.length < 2;
			all.addEventListener( 'click', function () {
				var on = ! every();
				ticks.forEach( function ( tick ) {
					tick.checked = on;
				} );
				rename();
			} );
			ticks.forEach( function ( tick ) {
				tick.addEventListener( 'change', rename );
			} );
			rename();
		}

		if ( ! form.hasAttribute( 'data-multistep' ) ) {
			return;
		}
		var steps = Array.prototype.slice.call( form.querySelectorAll( '[data-step]' ) );
		var dots = form.parentNode.querySelectorAll( '[data-progress] li' );
		var back = form.querySelector( '[data-back]' );
		var next = form.querySelector( '[data-next]' );
		var send = form.querySelector( '[data-send]' );
		var current = 0;

		var show = function ( index, move ) {
			current = index;
			steps.forEach( function ( step, i ) {
				step.hidden = i !== index;
			} );
			dots.forEach( function ( dot, i ) {
				dot.toggleAttribute( 'data-done', i < index );
				if ( i === index ) {
					dot.setAttribute( 'aria-current', 'step' );
				} else {
					dot.removeAttribute( 'aria-current' );
				}
			} );
			back.hidden = 0 === index;
			next.hidden = index === steps.length - 1;
			send.hidden = index !== steps.length - 1;
			if ( move ) {
				steps[ index ].querySelector( 'h3' ).focus( { preventScroll: true } );
				form.parentNode.scrollIntoView( { block: 'start' } );
			}
		};
		var forward = function () {
			var invalid = Array.prototype.find.call( steps[ current ].querySelectorAll( 'input, select, textarea' ), function ( field ) {
				return ! field.closest( '[hidden]' ) && ! field.checkValidity();
			} );
			if ( invalid ) {
				invalid.reportValidity();
				return;
			}
			show( current + 1, true );
		};
		next.addEventListener( 'click', forward );
		back.addEventListener( 'click', function () {
			show( current - 1, true );
		} );
		// Enter in an earlier step moves on instead of sending half a form.
		form.addEventListener( 'submit', function ( event ) {
			if ( current < steps.length - 1 ) {
				event.preventDefault();
				forward();
			}
		} );

		var wrong = steps.findIndex( function ( step ) {
			return step.querySelector( '[aria-invalid="true"]' );
		} );
		show( Math.max( 0, wrong ), false );
	} );

	// Account number: spaces while typing or pasting, and the IBAN checksum.
	var bare = function ( value ) {
		return value.toUpperCase().replace( /[^A-Z0-9]/g, '' ).slice( 0, 34 );
	};
	var grouped = function ( value ) {
		var head = /^\d\d/.test( value ) ? value.slice( 0, 2 ) : '';
		return [ head ].concat( value.slice( head.length ).match( /.{1,4}/g ) || [] ).join( ' ' ).trim();
	};
	var correct = function ( value ) {
		var iban = /^\d{26}$/.test( value ) ? 'PL' + value : value;
		if ( ! /^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test( iban ) ) {
			return false;
		}
		var rest = 0;
		( iban.slice( 4 ) + iban.slice( 0, 4 ) ).split( '' ).forEach( function ( char ) {
			rest = Number( '' + rest + parseInt( char, 36 ) ) % 97;
		} );
		return 1 === rest;
	};
	document.querySelectorAll( 'input[data-iban]' ).forEach( function ( input ) {
		var message = input.parentNode.querySelector( '[role="alert"]' );
		var check = function () {
			var value = bare( input.value );
			input.setCustomValidity( value && ! correct( value ) ? input.dataset.invalid : '' );
		};
		var tell = function () {
			message.textContent = input.validationMessage;
			message.hidden = ! input.validationMessage;
			input.toggleAttribute( 'aria-invalid', !! input.validationMessage );
		};
		var format = function () {
			// Keep the cursor behind the same character after the spaces move.
			var before = bare( input.value.slice( 0, input.selectionStart ) ).length;
			input.value = grouped( bare( input.value ) );
			var at = 0;
			for ( var seen = 0; at < input.value.length && seen < before; at++ ) {
				if ( ' ' !== input.value[ at ] ) {
					seen++;
				}
			}
			if ( document.activeElement === input ) {
				input.setSelectionRange( at, at );
			}
		};
		input.addEventListener( 'input', function () {
			format();
			check();
			if ( ! message.hidden ) {
				tell();
			}
		} );
		input.addEventListener( 'blur', tell );
		format();
		check();
	} );

	// A spinner on the pressed button while the page is sending, and no double send.
	document.querySelectorAll( '.wa-zwrotka-form form' ).forEach( function ( form ) {
		var busy = null;
		form.addEventListener( 'submit', function ( event ) {
			if ( busy ) {
				event.preventDefault();
				return;
			}
			if ( event.defaultPrevented ) {
				return;
			}
			busy = event.submitter || form.querySelector( '[type="submit"]' );
			busy.classList.add( 'is-busy' );
			busy.setAttribute( 'aria-busy', 'true' );
		} );
		// Coming back with the browser button restores the page as it was.
		window.addEventListener( 'pageshow', function () {
			if ( busy ) {
				busy.classList.remove( 'is-busy' );
				busy.removeAttribute( 'aria-busy' );
				busy = null;
			}
		} );
	} );
}() );
