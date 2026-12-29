/**
 * Current product form. All controls, native values and calculated prices stay on the page.
 */
( function () {
	'use strict';

	function visible( node ) {
		return node && node.getClientRects().length && getComputedStyle( node ).visibility !== 'hidden';
	}

	function normalize( value ) {
		return value.trim().toLowerCase().normalize( 'NFD' ).replace( /\p{M}/gu, '' ).replace( /\s+/g, ' ' );
	}

	function matches( label, choice ) {
		var value = normalize( label );
		var target = normalize( choice );
		var parts = value.match( /^(.+?)\s*\(([\p{L}\p{N}-]+)\)$/u ) || value.match( /^(.+)\s+([a-z]+\d+)$/ );
		return value === target || ( parts && ( parts[ 1 ] === target || parts[ 2 ] === target || parts[ 1 ] + ' ' + parts[ 2 ] === target ) );
	}

	function selectChoices( select ) {
		return Array.from( select.options ).filter( function ( option ) {
			return option.value && ! option.matches( ':disabled' ) && ! option.hidden;
		} ).map( function ( option ) {
			return { node: option, label: option.label.trim(), selected: option.selected };
		} );
	}

	function groups( form ) {
		var result = [];
		form.querySelectorAll( '.variations select[name^="attribute_"], .cpf-element.tc-container-enabled' ).forEach( function ( group ) {
			if ( ! visible( group ) ) {
				return;
			}
			var attribute = group.tagName === 'SELECT';
			var select = attribute ? group : group.querySelector( 'select.tmcp-select.tcenabled' );
			var nodes = Array.from( group.querySelectorAll( 'input.tmcp-field.tcenabled' ) ).filter( function ( field ) {
				return ! field.disabled && visible( field.closest( '.tmcp-field-wrap' ) );
			} );
			var heading = attribute ? group.closest( 'tr' )?.querySelector( 'label' ) : group.querySelector( '.tc-epo-label' );
			var options = select ? selectChoices( select ) : nodes.map( function ( field ) {
				var label = field.closest( 'label' )?.querySelector( '.tc-label-text' );
				return { node: field, label: label?.textContent.trim(), selected: field.checked };
			} );
			if ( ! options.length || select?.disabled || options.some( function ( o ) {
				return ! o.label || o.node.dataset.url || ( ! attribute && ! [ undefined, '', '[""]', '[]' ].includes( o.node.dataset.rulestype ) );
			} ) ) {
				throw new Error();
			}
			var first = select || nodes[ 0 ];
			var required = attribute || first.required || group.classList.contains( 'tc-is-required' );
			var exact = Number( first.dataset.exactlimit ) || 0;
			result.push( {
				label: ( heading?.textContent || first.name ).replace( /\*/g, '' ).trim(),
				select: select, attribute: attribute, options: options, multiple: first.type === 'checkbox',
				min: exact || Number( first.dataset.minimumlimit ) || ( required ? 1 : 0 ),
				max: exact || Number( first.dataset.limit ) || ( first.type === 'checkbox' ? options.length : 1 )
			} );
		} );
		return result;
	}

	function selected( group ) {
		return group.options.filter( function ( option ) { return option.selected; } );
	}

	function change( input, value ) {
		input.value = value;
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	// Resolve the next label again after each change, as the available groups can change.
	function resolve( all, label ) {
		var found = [];
		all.forEach( function ( group ) {
			group.options.forEach( function ( option ) {
				if ( matches( option.label, label ) ) {
					found.push( { group: group, option: option } );
				}
			} );
		} );
		if ( ! found.length && normalize( label ).length >= 3 ) {
			all.filter( function ( group ) { return group.select; } ).forEach( function ( group ) {
				group.options.forEach( function ( option ) {
					if ( normalize( option.label ).split( ' ' ).includes( normalize( label ) ) ) {
						found.push( { group: group, option: option } );
					}
				} );
			} );
		}
		return found.length === 1 ? found[ 0 ] : null;
	}

	// A material and a dependent swatch code can arrive as a single label.
	// Prefer an actual combined label. Require both parts to resolve before accepting it.
	function splitChoices( all, labels ) {
		return labels.flatMap( function ( label ) {
			var parts = label.trim().match( /^(.+?)\s+([a-z]+\d+)$/i );
			if ( parts && ! resolve( all, label ) && resolve( all, parts[ 1 ] )?.group.select ) {
				return [ parts[ 1 ], parts[ 2 ] ];
			}
			return [ label ];
		} );
	}

	function applyChecks( group, labels ) {
		var wanted = group.options.filter( function ( option ) {
			return labels.some( function ( label ) { return matches( option.label, label ); } );
		} );
		if ( wanted.length < group.min || wanted.length > group.max ) {
			throw new Error();
		}
		// Release old choices before filling a group with a maximum.
		selected( group ).filter( function ( o ) { return ! wanted.includes( o ); } ).forEach( function ( o ) { o.node.click(); } );
		wanted.filter( function ( o ) { return ! o.node.checked; } ).forEach( function ( o ) { o.node.click(); } );
	}

	function wait( ms ) {
		return new Promise( function ( done ) { setTimeout( done, ms ); } );
	}

	// Wait for WooCommerce to finish matching attributes and ThemeComplete to settle its totals.
	async function settle( form, active ) {
		var previous;
		var stable = 0;
		for ( var i = 0; i < 40; i++ ) {
			await wait( 100 );
			if ( ! active() || ! form.isConnected ) {
				throw new Error();
			}
			var variation = form.querySelector( '.variation_id' );
			var pending = variation && ! Number( variation.value ) && Array.from( form.querySelectorAll( '.variations select' ) ).every( function ( s ) { return s.value; } );
			var value = JSON.stringify( [ variation?.value, form.querySelector( 'dd.tm-final-totals' )?.textContent, groups( form ).map( function ( g ) { return g.label; } ) ] );
			stable = value === previous ? stable + 1 : 0;
			if ( stable >= 3 && ! pending && ! form.querySelector( '.blockUI' ) ) {
				return;
			}
			previous = value;
		}
		throw new Error();
	}

	async function apply( form, qty, action, active ) {
		var requested = splitChoices( groups( form ), action.choices || [] );
		var controls = Array.from( form.querySelectorAll( 'select, input[type=radio], input[type=checkbox], input.qty' ) );
		var before = controls.map( function ( input ) { return { input: input, value: input.value, checked: input.checked }; } );
		var interrupted = false;
		function interrupt( event ) {
			if ( event.isTrusted ) {
				interrupted = true;
			}
		}
		form.addEventListener( 'click', interrupt, true );
		form.addEventListener( 'keydown', interrupt, true );
		try {
			for ( var label of ( action.original || [] ).concat( requested ) ) {
				var match = resolve( groups( form ), label );
				if ( ! match || interrupted ) {
					throw new Error();
				}
				var group = match.group;
				if ( group.multiple && action.original ) {
					// Partial edits of checkbox sets could silently drop existing selections.
					throw new Error();
				}
				if ( group.multiple ) {
					applyChecks( group, requested );
				} else if ( ! match.option.selected ) {
					if ( group.select ) {
						change( group.select, match.option.node.value );
					} else {
						match.option.node.click();
					}
				}
				await settle( form, active );
			}
			if ( action.quantity !== undefined && Number( qty.value ) !== action.quantity ) {
				if ( interrupted || ! action.form.quantity || qty.disabled || qty.readOnly || ! Number.isSafeInteger( action.quantity ) ) {
					throw new Error();
				}
				change( qty, String( action.quantity ) );
				await settle( form, active );
			}
			var finalGroups = groups( form );
			if ( interrupted || ! qty.validity.valid || ( action.quantity && Number( qty.value ) !== action.quantity ) || requested.some( function ( choice ) {
				return ! resolve( finalGroups, choice )?.option.selected;
			} ) ) {
				throw new Error();
			}
			return requested;
		} catch ( error ) {
			if ( ! interrupted && active() ) {
				before.forEach( function ( old ) {
					var field = old.input;
					if ( field.type === 'radio' || field.type === 'checkbox' ) {
						if ( field.checked !== old.checked ) {
							field.checked = old.checked;
							field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
						}
					} else if ( field.value !== old.value ) {
						change( field, old.value );
					}
				} );
			}
			throw error;
		} finally {
			form.removeEventListener( 'click', interrupt, true );
			form.removeEventListener( 'keydown', interrupt, true );
		}
	}

	// The form-encoded Store API path is required for ThemeComplete to validate its own fields.
	function extraBody( form, all, id, quantity ) {
		var body = new URLSearchParams( { id: id, quantity: quantity } );
		form.querySelectorAll( 'input[type=hidden]' ).forEach( function ( field ) {
			if ( [ 'tm-epo-counter', 'tcaddtocart', 'tc_form_prefix' ].includes( field.name ) ) {
				body.set( field.name, field.value );
			}
		} );
		all.forEach( function ( group ) {
			selected( group ).forEach( function ( choice ) {
				var name = ( group.select || choice.node ).name;
				if ( ! /^tmcp_(select|radio|checkbox)_\d+(?:_\d+)?(?:\[\])?$/.test( name ) ) {
					throw new Error();
				}
				body.append( name, choice.node.value );
			} );
		} );
		return body;
	}

	function currentForm( action ) {
		var forms = Array.from( document.querySelectorAll( 'form.cart' ) ).filter( function ( form ) {
			return visible( form ) && form.closest( '.product' )?.id === 'product-' + action.id &&
				Number( form.querySelector( '[name="add-to-cart"]' )?.value ) === action.id;
		} );
		if ( forms.length !== 1 || /[?&](tc_cart_edit_key|tm_cart_item_key|cart_item_key)=/i.test( location.search ) ) {
			throw new Error();
		}
		var form = forms[ 0 ];
		var variable = form.matches( '.variations_form' );
		var extras = !! form.querySelector( '.tmcp-field' );
		var qty = form.querySelector( 'input.qty[name=quantity]' );
		if ( ! qty || ! visible( qty ) || ( variable && ( extras || ! action.form.variations ) ) || ( extras && ! action.form.extras ) ) {
			throw new Error();
		}
		for ( var field of form.elements ) {
			if ( field === qty || field.matches( 'button.single_add_to_cart_button, button[type=button]' ) ||
				( variable && field.matches( '.variations select[name^=attribute_], input[type=hidden][name=variation_id], input[type=hidden][name=product_id], input[type=hidden][name=add-to-cart]' ) ) ||
				( extras && field.matches( 'select.tmcp-select, input.tmcp-radio[type=radio], input.tmcp-checkbox[type=checkbox]' ) ) ||
				( field.type === 'hidden' && [ 'tm-epo-counter', 'tcaddtocart', 'cpf_product_price', 'dynamic_product_price', 'override_product_price', 'tc_form_prefix' ].includes( field.name ) ) ) {
				continue;
			}
			throw new Error();
		}
		return { form: form, qty: qty, extras: extras, variable: variable };
	}

	window.wpCortexProduct = async function ( action, request, active, update ) {
		var page = currentForm( action );
		var form = page.form;
		var requested = [];
		if ( update && ( action.choices || action.quantity ) ) {
			requested = await apply( form, page.qty, action, active );
		}
		var variation = page.variable ? Number( form.querySelector( '.variation_id' )?.value ) : 0;
		var id = variation || action.id;
		if ( ! Number.isSafeInteger( id ) || id < 1 ) {
			throw new Error();
		}
		var info = await request( 'products/' + id );
		if ( ! active() || currentForm( action ).form !== form || info.id !== id || info.is_password_protected ||
			( variation && ( info.type !== 'variation' || info.parent !== action.id ) ) ||
			( ! variation && info.type !== ( page.variable ? 'variable' : 'simple' ) ) ||
			( ! page.variable && ! page.extras && info.has_options ) ) {
			throw new Error();
		}
		var all = groups( form );
		var quantity = Number( page.qty.value );
		var complete = all.every( function ( group ) {
			var count = selected( group ).length;
			return count >= group.min && count <= group.max;
		} );
		if ( update && ( ( action.quantity && action.quantity !== quantity ) || requested.some( function ( choice ) {
			return ! resolve( all, choice )?.option.selected;
		} ) ) ) {
			throw new Error();
		}
		if ( ( page.variable || page.extras ) && ! all.length ) {
			throw new Error();
		}
		if ( page.variable && ( ! variation || Number( form.querySelector( '.variation_id' ).value ) !== variation ) ) {
			complete = false;
		}
		var button = form.querySelector( '.single_add_to_cart_button' );
		var available = complete && info.is_purchasable && info.is_in_stock && page.qty.validity.valid &&
			Number.isSafeInteger( quantity ) && quantity >= info.add_to_cart.minimum && quantity <= info.add_to_cart.maximum && 0 === quantity % info.add_to_cart.multiple_of &&
			visible( button ) && ! button.matches( ':disabled, .disabled' );
		var prices = info.prices;
		var base = Number( prices.price );
		if ( ! Number.isSafeInteger( base ) || base < 0 ) {
			throw new Error();
		}
		var unit = base;
		var extra = 0;
		var labels = [];
		var rows = [];
		all.forEach( function ( group ) {
			var values = selected( group ).map( function ( option ) { return option.label; } );
			labels = labels.concat( values );
			if ( ! action.group || normalize( group.label ).includes( normalize( action.group ) ) ) {
				rows.push( [ group.label + ( group.min ? ' *' : '' ), values.join( ', ' ) || '—' ] );
				if ( action.name === 'get_product_options' ) {
					rows.push( [ group.options.map( function ( option ) { return option.label; } ).join( ' · ' ) ] );
				}
			}
		} );
		if ( page.extras && complete ) {
			var totals = window.jQuery?.( form.querySelector( '.tm-epo-totals' ) ).data( 'tc_totals_ob' );
			var scale = Math.pow( 10, prices.currency_minor_unit );
			if ( ! totals || Number( totals.qty ) !== quantity || ! visible( form.querySelector( 'dd.tm-final-totals' ) ) ||
				Math.round( totals.product_price * scale ) !== base || totals.cart_fee_options_total_price ) {
				throw new Error();
			}
			unit = Math.round( totals.product_unit_price * scale );
			extra = Math.round( totals.options_price_per_unit * scale );
			if ( ! Number.isSafeInteger( unit ) || ! Number.isFinite( totals.product_total_price ) || unit !== base + extra || Math.abs( totals.product_total_price * scale - unit * quantity ) > 1 ) {
				throw new Error();
			}
		}
		var body = page.extras ? extraBody( form, all, id, quantity ) : { id: id, quantity: quantity };
		if ( variation ) {
			body.variation = all.map( function ( group ) {
				return { attribute: group.select.name.slice( 10 ), value: group.select.value };
			} );
		}
		return {
			title: info.name, id: id, quantity: quantity, prices: prices, unit: unit, extra: extra, complete: complete,
			available: !! available, rows: rows, labels: page.extras ? labels : [], body: body,
			signature: JSON.stringify( [ id, quantity, labels, prices.currency_code, unit, available, page.extras ? body.toString() : body ] )
		};
	};
}() );
