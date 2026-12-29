/**
 * Visitor cart cards. Only this page holds the Store API credentials and cart keys.
 * Neither the model nor a restored transcript can submit a request.
 */
( function () {
	'use strict';

	var __ = wp.i18n.__;
	var lifetime = 5 * 60 * 1000;
	var prefix = 'wp-cortex-pchat-cart';

	function text( value ) {
		var template = document.createElement( 'template' );
		template.innerHTML = value || '';
		return template.content.textContent.trim();
	}

	function money( amount, currency ) {
		var digits = currency.currency_minor_unit;
		return new Intl.NumberFormat( document.documentElement.lang || undefined, {
			style: 'currency', currency: currency.currency_code, minimumFractionDigits: digits, maximumFractionDigits: digits
		} ).format( Number( amount ) / Math.pow( 10, digits ) );
	}

	function validQuantity( quantity, limits ) {
		return Number.isSafeInteger( quantity ) && quantity > 0 && limits && false !== limits.editable &&
			quantity >= limits.minimum && quantity <= limits.maximum && 0 === quantity % limits.multiple_of;
	}

	function choices( item ) {
		return item.variation.concat( item.item_data ).filter( function ( field ) {
			return ! field.hidden;
		} ).map( function ( field ) {
			return text( field.display || field.value );
		} );
	}

	// Only suggest a unique visible choice for the same product. Never send line data to the model.
	function optionMatch( items, option ) {
		if ( ! option || ! items.length || items.some( function ( item ) { return item.id !== items[ 0 ].id; } ) ) {
			return null;
		}
		var target = option.toLowerCase();
		var matches = items.filter( function ( item ) {
			return choices( item ).some( function ( value ) {
				var label = value.toLowerCase();
				// A choice can carry a swatch code, e.g. "Black (F5)".
				var parts = label.match( /^(.+?)\s*\(([\p{L}\p{N}-]+)\)$/u );
				return label === target || ( parts && ( parts[ 1 ] === target || parts[ 2 ] === target ) );
			} );
		} );
		return 1 === matches.length ? matches[ 0 ] : null;
	}

	function lineLabel( item ) {
		return [ text( item.name ) ].concat( choices( item ) ).join( ' · ' ) + ' × ' + item.quantity +
			' — ' + money( Number( item.totals.line_total ) + Number( item.totals.line_total_tax ), item.totals );
	}

	function optionLabels( item ) {
		return item.item_data.map( function ( entry ) {
			var template = document.createElement( 'template' );
			template.innerHTML = entry.value;
			template.content.querySelectorAll( '.tc-price-in-cart, .tc-quantity-in-cart' ).forEach( function ( node ) { node.remove(); } );
			return template.content.textContent.trim();
		} );
	}

	// Parse into inert templates. Never attach fetched controls or share signed URLs.
	async function nativePage( url ) {
		if ( ! url || new URL( url, location.href ).origin !== location.origin ) {
			throw new Error();
		}
		var page = await fetch( url, { credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout( 15000 ) } );
		if ( ! page.ok ) {
			throw new Error();
		}
		var template = document.createElement( 'template' );
		template.innerHTML = await page.text();
		return template.content;
	}

	async function editForm( cartUrl, item ) {
		var page = await nativePage( cartUrl );
		var product = new URL( item.permalink );
		var links = Array.from( page.querySelectorAll( '.woocommerce-cart-form a.tm-cart-edit-options' ) ).map( function ( anchor ) {
			return new URL( anchor.getAttribute( 'href' ), cartUrl );
		} ).filter( function ( link ) {
			var params = link.searchParams;
			if ( ! params.get( '_wpnonce' ) || params.get( 'tm_cart_item_key' ) !== item.key || params.get( 'cart_item_key' ) !== item.key ) {
				return false;
			}
			var clean = new URL( link );
			[ 'tm_cart_item_key', 'cart_item_key', '_wpnonce' ].forEach( function ( key ) { clean.searchParams.delete( key ); } );
			return clean.href === product.href && product.pathname === location.pathname;
		} );
		if ( 1 !== links.length ) {
			throw new Error();
		}
		var root = await nativePage( links[ 0 ] );
		var form = root.querySelector( 'form.cart' );
		if ( ! form || form.action !== product.href || form.method !== 'post' ||
			form.querySelector( '[name="tc_cart_edit_key"]' )?.value !== item.key ||
			Number( form.querySelector( '[name="add-to-cart"]' )?.value ) !== item.id ||
			Number( form.querySelector( '[name="quantity"]' )?.value ) !== item.quantity ) {
			throw new Error();
		}
		var values = Array.from( form.querySelectorAll( 'select[name^="tmcp_"] option:checked, input[name^="tmcp_"]:checked' ) )
			.filter( function ( field ) { return field.value; } ).map( function ( field ) {
				return ( field.tagName === 'OPTION' ? field : field.closest( 'label' ).querySelector( '.tc-label-text' ) ).textContent.trim();
			} );
		if ( ! values.length || JSON.stringify( values ) !== JSON.stringify( optionLabels( item ) ) ) {
			throw new Error();
		}
		return form;
	}

	function snapshot( cart ) {
		return JSON.stringify( [ cart.totals, cart.coupons, cart.needs_shipping, cart.has_calculated_shipping, cart.shipping_rates, cart.items.map( function ( item ) {
			return [ item.key, item.id, item.quantity, item.quantity_limits, lineLabel( item ), item.totals, item.parent_item_key ];
		} ) ] );
	}

	// Require the precise delta, including unchanged quantities on all unrelated lines.
	function verified( before, after, action, key, configured, coupon, shipping ) {
		if ( coupon ) {
			var applied = after.coupons.some( function ( entry ) { return text( entry.code ).toLowerCase() === coupon.toLowerCase(); } );
			return applied === ( action.name === 'apply_coupon' );
		}
		if ( shipping ) {
			return after.shipping_rates.some( function ( group ) {
				return group.package_id === shipping.package_id && group.shipping_rates.some( function ( rate ) {
					return rate.selected && rate.rate_id === shipping.rate_id;
				} );
			} );
		}
		if ( 'clear_cart' === action.name ) {
			return ! after.items.length;
		}
		var expected = new Map( before.items.map( function ( item ) {
			return [ item.key, item.quantity ];
		} ) );
		if ( 'edit_cart_item' === action.name && ! action.split ) {
			expected.delete( key );
		}
		if ( 'add_to_cart' === action.name || 'edit_cart_item' === action.name ) {
			var matches = after.items.filter( function ( item ) {
				if ( ! configured ) {
					return item.id === action.id && ! item.item_data.length && ! item.variation.length;
				}
				if ( item.id !== configured.id || item.quantity !== ( expected.get( item.key ) || 0 ) + configured.quantity ) {
					return false;
				}
				var subtotal = Number( item.totals.line_subtotal ) + ( configured.taxIncluded ? Number( item.totals.line_subtotal_tax ) : 0 );
				if ( configured.prices.currency_code !== item.totals.currency_code || Math.abs( subtotal - item.quantity * configured.unit ) > 1 ) {
					return false;
				}
				var values = optionLabels( item );
				return JSON.stringify( configured.labels.slice().sort() ) === JSON.stringify( values.sort() );
			} );
			if ( 1 !== matches.length ) {
				return false;
			}
			key = matches[ 0 ].key;
			expected.set( key, ( expected.get( key ) || 0 ) + ( configured ? configured.quantity : action.quantity ) );
		} else if ( 'remove_cart_item' === action.name ) {
			expected.delete( key );
		} else {
			expected.set( key, action.quantity );
		}
		return expected.size === after.items.length && after.items.every( function ( item ) {
			return expected.get( item.key ) === item.quantity;
		} );
	}

	// Store API has_options alone misses third-party fields, including ThemeComplete.
	function plainForm( root, id ) {
		var buttons = root.querySelectorAll( 'form.cart [name="add-to-cart"][value="' + id + '"]' );
		if ( 1 !== buttons.length || buttons[ 0 ].disabled ) {
			return false;
		}
		var form = buttons[ 0 ].closest( 'form.cart' );
		return Array.from( form.querySelectorAll( 'input,select,textarea,button' ) ).every( function ( field ) {
			if ( 'hidden' === field.type ) {
				return [ 'tm-epo-counter', 'tcaddtocart', 'cpf_product_price', 'dynamic_product_price', 'override_product_price', 'tc_form_prefix' ].includes( field.name );
			}
			return field === buttons[ 0 ] || ( 'quantity' === field.name && 'number' === field.type ) || 'button' === field.type;
		} );
	}

	function totals( cart, row ) {
		var t = cart.totals;
		var unknown = cart.needs_shipping && ( ! cart.has_calculated_shipping || null === t.total_shipping ||
			! cart.shipping_rates.length || cart.shipping_rates.some( function ( group ) {
				return ! group.shipping_rates.some( function ( rate ) { return rate.selected; } );
			} ) );
		row( __( 'Items before tax', 'wp-cortex' ), money( t.total_items, t ) );
		if ( Number( t.total_discount ) ) {
			row( __( 'Discount', 'wp-cortex' ), money( -t.total_discount, t ) );
		}
		if ( Number( t.total_fees ) ) {
			row( __( 'Fees', 'wp-cortex' ), money( t.total_fees, t ) );
		}
		if ( cart.needs_shipping ) {
			row( __( 'Shipping before tax', 'wp-cortex' ), unknown ? __( 'Not calculated', 'wp-cortex' ) : money( t.total_shipping, t ) );
		}
		row( __( 'Tax', 'wp-cortex' ), money( t.total_tax, t ) );
		row( unknown ? __( 'Estimated total', 'wp-cortex' ) : __( 'Total', 'wp-cortex' ), money( t.total_price, t ) );
	}

	window.wpCortexCart = function ( config, el, scrollBottom ) {
		var nonce = '';
		var refs = [];
		var expires = 0;
		var current = null;
		var writing = false;
		var share = false;
		var attempts = [];

		function invalidate() {
			if ( current ) {
				if ( current.dataset.complete ) {
					current.replaceChildren( current.firstChild );
					current.className = 'wp-cortex-pchat-note';
				} else {
					current.remove();
				}
				current = null;
			}
		}

		function reset() {
			invalidate();
			refs = [];
			nonce = '';
		}

		window.addEventListener( 'pagehide', reset );

		async function request( path, method, data ) {
			var url = new URL( config.api, location.href );
			if ( url.searchParams.has( 'rest_route' ) ) {
				url.searchParams.set( 'rest_route', '/wc/store/v1/' + path );
			} else {
				url.pathname = url.pathname.replace( /\/?$/, '/' ) + path;
			}
			if ( url.origin !== location.origin || ( method && ! nonce ) ) {
				throw new Error();
			}
			var response = await fetch( url, {
				method: method || 'GET', cache: 'no-store', credentials: 'same-origin', redirect: 'error',
				signal: AbortSignal.timeout( 15000 ),
				headers: data instanceof URLSearchParams ? { Nonce: nonce } : method ? { Nonce: nonce, 'Content-Type': 'application/json' } : {},
				body: data instanceof URLSearchParams ? data : data ? JSON.stringify( data ) : undefined
			} );
			if ( ! response.ok ) {
				var error = new Error();
				if ( 'cart/apply-coupon' === path || 'cart/remove-coupon' === path ) {
					error.notice = text( ( await response.json() ).message ).slice( 0, 300 );
				}
				throw error;
			}
			if ( path.startsWith( 'cart' ) ) {
				nonce = response.headers.get( 'Nonce' ) || ( method ? nonce : '' );
			}
			return response.json();
		}

		async function productFor( action ) {
			var product = await request( 'products/' + action.id );
			if ( product.id !== action.id || 'simple' !== product.type || product.has_options || product.is_password_protected ||
				! product.is_purchasable || ! product.is_in_stock || ! validQuantity( action.quantity, product.add_to_cart ) ) {
				return null;
			}
			var url = new URL( product.permalink );
			if ( url.origin !== location.origin || Array.from( url.searchParams.keys() ).some( function ( key ) {
				return ! [ 'p', 'product', 'post_type', 'lang' ].includes( key );
			} ) ) {
				return null;
			}
			if ( ! plainForm( await nativePage( url ), action.id ) ) {
				return null;
			}
			return text( product.name ) + ' × ' + action.quantity + ' — ' + money( product.prices.price * action.quantity, product.prices );
		}

		function remember( cart ) {
			refs = config.summary ? cart.items.slice( 0, 12 ).filter( function ( item ) {
				return Number.isSafeInteger( item.quantity );
			} ).map( function ( item ) {
				return { key: item.key, id: item.id, quantity: item.quantity };
			} ) : [];
			expires = Date.now() + lifetime;
			share = true;
		}

		async function refresh() {
			if ( wp.data && wp.data.select( 'wc/store/cart' ) && wp.data.dispatch( 'wc/store/cart' ).invalidateResolutionForStoreSelector ) {
				wp.data.dispatch( 'wc/store/cart' ).invalidateResolutionForStoreSelector( 'getCartData' );
			}
			if ( window.jQuery ) {
				var body = window.jQuery( document.body );
				if ( document.querySelector( '.woocommerce-cart-form' ) ) {
					body.trigger( 'wc_update_cart' );
				}
				if ( document.querySelector( 'form.checkout' ) ) {
					body.trigger( 'update_checkout' );
				}
				if ( window.wc_cart_fragments_params ) {
					body.trigger( 'wc_fragment_refresh' );
					return;
				}
			}
			if ( document.querySelector( '.techone-mini-cart, .widget_shopping_cart_content' ) ) {
				var result = await fetch( config.fragments, { method: 'POST', mode: 'same-origin', credentials: 'same-origin', redirect: 'error' } );
				var data = await result.json();
				Object.keys( data.fragments ).forEach( function ( selector ) {
					if ( [ 'div.techone-mini-cart', 'div.widget_shopping_cart_content' ].includes( selector ) ) {
						document.querySelectorAll( selector ).forEach( function ( node ) {
							node.outerHTML = data.fragments[ selector ];
						} );
					}
				} );
			}
		}

		async function show( action, list, report ) {
			var labels = {
				edit_cart_item: __( 'Edit cart item', 'wp-cortex' ),
				apply_coupon: __( 'Apply coupon', 'wp-cortex' ),
				remove_coupon: __( 'Remove coupon', 'wp-cortex' ),
				get_shipping_methods: __( 'Shipping methods', 'wp-cortex' ),
				select_shipping_method: __( 'Select shipping method', 'wp-cortex' ),
				checkout_review: __( 'Continue to checkout', 'wp-cortex' ),
				get_product_options: __( 'Product options', 'wp-cortex' ),
				select_product_options: __( 'Select product options', 'wp-cortex' ),
				set_product_quantity: __( 'Set product quantity', 'wp-cortex' ),
				get_product_price: __( 'Product price', 'wp-cortex' ),
				check_availability: __( 'Availability', 'wp-cortex' ),
				add_to_cart: __( 'Add to cart', 'wp-cortex' ),
				update_cart_quantity: __( 'Change cart quantity', 'wp-cortex' ),
				remove_cart_item: __( 'Remove cart item', 'wp-cortex' ),
				clear_cart: __( 'Empty cart', 'wp-cortex' ),
				get_cart: __( 'Your cart', 'wp-cortex' ),
				get_cart_totals: __( 'Cart totals', 'wp-cortex' )
			};
			if ( ! Object.prototype.hasOwnProperty.call( labels, action.name ) || writing ) {
				return;
			}
			invalidate();
			var card = el( 'section', prefix );
			current = card;
			report( 'The cart request has no confirmed result.' );
			card.tabIndex = -1;
			card.setAttribute( 'aria-live', 'polite' );
			var deadline = Date.now() + lifetime;
			var selected = null;
			var product = null;
			var configured = null;
			var cart;
			var editing = action.name === 'edit_cart_item';
			var reduction = false;
			var merge = false;
			var coupon;
			var shipping;
			var shippingLabel;
			list.appendChild( card );

			function row( label, value ) {
				var line = el( 'div', prefix + '-row', label );
				if ( value ) {
					line.appendChild( el( 'strong', '', value ) );
				}
				card.appendChild( line );
			}

			function button( label, onClick ) {
				var control = el( 'button', prefix + '-button', label );
				control.type = 'button';
				control.onclick = onClick;
				card.appendChild( control );
			}

			function status( message ) {
				var focused = card.contains( document.activeElement );
				card.replaceChildren( el( 'strong', '', message ) );
				if ( focused ) {
					card.focus( { preventScroll: true } );
				}
				scrollBottom();
			}

			function cartLink() {
				if ( action.url && new URL( action.url, location.href ).origin === location.origin ) {
					var link = el( 'a', '', __( 'View cart', 'wp-cortex' ) );
					link.href = action.url;
					card.appendChild( link );
				}
			}

			function finish( message, result ) {
				if ( current !== card ) {
					return;
				}
				status( message );
				card.dataset.complete = '1';
				// Only the fixed status is safe to share. Rows can include personalizations.
				report( action.form && ! result ? 'The product page handled the request. No cart change was verified.' : message );
				if ( result ) {
					remember( result );
					if ( 'get_cart_totals' !== action.name ) {
						result.items.forEach( function ( item ) { row( lineLabel( item ) ); } );
					}
					totals( result, row );
				}
				if ( ! action.form || editing || result ) {
					cartLink();
				}
				scrollBottom();
			}

			var changed = __( 'The cart or price changed. Please review your cart and ask again.', 'wp-cortex' );
			var manual = __( 'Please use the store controls for this item or quantity.', 'wp-cortex' );

			async function confirm() {
				if ( writing || current !== card || card.dataset.complete || ! card.isConnected ) {
					return;
				}
				writing = true;
				status( __( 'Checking your cart…', 'wp-cortex' ) );
				var submitted = false;
				try {
					if ( ! active() ) {
						finish( changed );
						return;
					}
					var form = editing && ! action.split && await editForm( action.url, selected );
					var price = product && await productFor( action );
					var fresh = await request( 'cart' );
					if ( configured ) {
						var check = await window.wpCortexProduct( action, request, active, false );
						if ( ! check.available || check.signature !== configured.signature ) {
							finish( changed, fresh );
							return;
						}
					}
					if ( current !== card || ! card.isConnected || deadline <= Date.now() || product !== price || snapshot( cart ) !== snapshot( fresh ) ) {
						finish( changed, fresh );
						return;
					}
					if ( 'checkout_review' === action.name ) {
						var destination = new URL( action.checkout );
						if ( destination.origin !== location.origin || ! fresh.items.length ) {
							throw new Error();
						}
						finish( __( 'Opening checkout.', 'wp-cortex' ) );
						location.assign( destination.href );
						return;
					}
					var key = selected && selected.key;
					var routes = {
						add_to_cart: [ 'cart/add-item', 'POST', configured ? configured.body : { id: action.id, quantity: action.quantity } ],
						update_cart_quantity: [ 'cart/update-item', 'POST', { key: key, quantity: action.quantity } ],
						remove_cart_item: [ 'cart/remove-item', 'POST', { key: key } ],
						apply_coupon: [ 'cart/apply-coupon', 'POST', { code: coupon } ],
						remove_coupon: [ 'cart/remove-coupon', 'POST', { code: coupon } ],
						select_shipping_method: [ 'cart/select-shipping-rate', 'POST', shipping ],
						clear_cart: [ 'cart/items', 'DELETE' ]
					};
					submitted = true;
					refs = [];
					var result;
					var notice;
					if ( form ) {
						var body = new URLSearchParams( configured.body );
						body.delete( 'id' );
						body.set( 'add-to-cart', String( action.id ) );
						body.set( 'tc_cart_edit_key', key );
						// A native edit can redirect, change the key or merge lines. Never resubmit.
						await fetch( form.action, {
							method: 'POST', credentials: 'same-origin', redirect: 'manual', body: body, signal: AbortSignal.timeout( 15000 )
						} ).catch( function () {} );
					} else {
						result = await request.apply( null, routes[ action.split ? 'add_to_cart' : action.name ] ).catch( function ( error ) {
							notice = error.notice;
						} );
					}
					if ( ! result || ! result.items ) {
						result = await request( 'cart' );
					}
					var matched = ! notice && verified( fresh, result, action, key, configured, coupon, shipping );
					if ( current !== card ) {
						return;
					}
					if ( matched && action.split ) {
						var remaining = merge ? 0 : selected.quantity - configured.quantity;
						action = { name: merge ? 'remove_cart_item' : 'update_cart_quantity', quantity: remaining, url: action.url };
						editing = false;
						reduction = true;
						configured = null;
						reduceOriginal( result );
					} else if ( notice ) {
						finish( __( 'The store declined this coupon request.', 'wp-cortex' ), result );
						row( notice );
					} else if ( reduction && ! matched && snapshot( result ) === snapshot( fresh ) ) {
						reduceOriginal( result );
					} else {
						finish( matched ? __( 'Cart updated.', 'wp-cortex' ) : __( 'The requested change could not be verified. Check your cart before trying again.', 'wp-cortex' ), result );
					}
					if ( matched && shipping ) {
						row( __( 'Selected', 'wp-cortex' ), shippingLabel );
					}
					refresh().catch( function () {
						if ( current === card ) {
							row( __( 'Open the cart to see the latest changes.', 'wp-cortex' ) );
						}
					} );
				} catch ( error ) {
					finish( submitted ? __( 'The result is uncertain. Check your cart before trying again.', 'wp-cortex' ) : changed );
				} finally {
					writing = false;
				}
			}

			function couponCard() {
				status( labels[ action.name ] );
				if ( action.name === 'apply_coupon' ) {
					var input = el( 'input', prefix + '-code' );
					input.type = 'text';
					input.maxLength = 100;
					input.autocomplete = 'off';
					input.placeholder = __( 'Coupon code', 'wp-cortex' );
					input.setAttribute( 'aria-label', input.placeholder );
					card.appendChild( input );
					button( labels[ action.name ], function () {
						coupon = input.value.trim();
						if ( ! coupon ) {
							input.focus();
							return;
						}
						if ( cart.coupons.some( function ( entry ) { return text( entry.code ).toLowerCase() === coupon.toLowerCase(); } ) ) {
							finish( __( 'This coupon is already applied.', 'wp-cortex' ), cart );
							return;
						}
						attempts = attempts.filter( function ( time ) { return time > Date.now() - 60000; } );
						if ( attempts.length >= 5 ) {
							finish( __( 'Please wait a minute before trying another code.', 'wp-cortex' ) );
							return;
						}
						attempts.push( Date.now() );
						return confirm();
					} );
				} else if ( ! cart.coupons.length ) {
					finish( __( 'No coupons are applied.', 'wp-cortex' ), cart );
					return;
				} else {
					cart.coupons.forEach( function ( entry ) {
						button( text( entry.code ), function () {
							coupon = entry.code;
							status( labels[ action.name ] );
							row( text( coupon ) );
							totals( cart, row );
							button( __( 'Cancel', 'wp-cortex' ), cancel );
							button( labels[ action.name ], confirm );
							scrollBottom();
						} );
					} );
				}
				button( __( 'Cancel', 'wp-cortex' ), cancel );
				scrollBottom();
			}

			async function deliveryCard() {
				var checkout = action.name === 'checkout_review';
				var choose = action.name === 'select_shipping_method';
				var page = action.url && cart.needs_shipping && await nativePage( action.url ).catch( function () { return null; } );
				if ( ! active() ) {
					return;
				}
				status( labels[ action.name ] );
				if ( checkout ) {
					cart.items.forEach( function ( item ) { row( lineLabel( item ) ); } );
				}
				if ( ! cart.needs_shipping ) {
					row( __( 'No shipping required.', 'wp-cortex' ) );
				} else if ( ! cart.shipping_rates.length || ! cart.has_calculated_shipping ) {
					row( __( 'Complete your address in the store to check shipping.', 'wp-cortex' ) );
				}
				cart.shipping_rates.forEach( function ( group ) {
					var name = text( group.name ) || __( 'Shipping', 'wp-cortex' );
					row( name );
					if ( ! group.shipping_rates.length ) {
						row( __( 'No rates available. Check your address in the store.', 'wp-cortex' ) );
					}
					group.shipping_rates.forEach( function ( rate ) {
						// Match the theme's free pickup label by package and rate, never by position.
						var field = page && Array.from( page.querySelectorAll( 'input.shipping_method' ) ).find( function ( input ) {
							return input.name === 'shipping_method[' + group.package_id + ']' && input.value === rate.rate_id;
						} );
						var label = field && ! Number( rate.price ) && field.parentElement.querySelector( 'label' );
						var amount = Number( rate.price ) + Number( rate.taxes );
						var line = ( label && label.htmlFor === field.id ? label.textContent.trim() : text( rate.name ) ) + ' — ' +
							money( amount, rate ) + ' ' + __( 'including tax', 'wp-cortex' );
						if ( rate.selected ) {
							row( __( 'Selected', 'wp-cortex' ), line );
						} else if ( choose && cart.has_calculated_shipping ) {
							button( line, function () {
								shippingLabel = line;
								shipping = { package_id: group.package_id, rate_id: rate.rate_id };
								status( labels[ action.name ] );
								row( name, line );
								button( __( 'Cancel', 'wp-cortex' ), cancel );
								button( labels[ action.name ], confirm );
								scrollBottom();
							} );
						} else if ( ! checkout ) {
							row( line );
						}
					} );
				} );
				totals( cart, row );
				cartLink();
				if ( checkout || choose ) {
					button( __( 'Cancel', 'wp-cortex' ), cancel );
					if ( checkout ) {
						button( labels[ action.name ], confirm );
					}
				} else {
					card.dataset.complete = '1';
					report( 'The browser displayed the available shipping methods.' );
				}
				scrollBottom();
			}

			function reduceOriginal( result ) {
				cart = result;
				selected = cart.items.find( function ( item ) { return item.key === selected.key; } );
				if ( ! selected || ( ! merge && ! validQuantity( action.quantity, selected.quantity_limits ) ) ) {
					finish( changed, cart );
					return;
				}
				deadline = Date.now() + lifetime;
				var partial = __( 'New items added. The original quantity has not been reduced.', 'wp-cortex' );
				status( partial );
				report( partial );
				cart.items.forEach( function ( item ) { row( lineLabel( item ) ); } );
				totals( cart, row );
				row( lineLabel( selected ), '→ ' + action.quantity );
				button( __( 'Keep both', 'wp-cortex' ), cancel );
				button( merge ? labels.remove_cart_item : __( 'Reduce original quantity', 'wp-cortex' ), confirm );
				scrollBottom();
			}

			function cancel() {
				if ( reduction ) {
					finish( __( 'New items kept. The original quantity was not reduced.', 'wp-cortex' ), cart );
					return;
				}
				finish( __( 'Canceled. Your cart was not changed.', 'wp-cortex' ) );
			}

			function preview( item ) {
				selected = item;
				status( labels[ action.name ] );
				if ( item ) {
					row( lineLabel( item ) );
					if ( 'update_cart_quantity' === action.name ) {
						if ( ! validQuantity( action.quantity, item.quantity_limits ) ) {
							finish( manual );
							return;
						}
						row( __( 'New quantity', 'wp-cortex' ), String( action.quantity ) );
					}
				} else if ( product ) {
					row( product );
					row( config.taxIncluded ? __( 'Shop price including tax, before shipping.', 'wp-cortex' ) : __( 'Shop price before tax and shipping.', 'wp-cortex' ) );
					var existing = cart.items.find( function ( line ) { return action.id === line.id; } );
					if ( existing ) {
						row( __( 'Quantity in cart', 'wp-cortex' ), existing.quantity + ' → ' + ( existing.quantity + action.quantity ) );
					}
				} else {
					cart.items.forEach( function ( line ) { row( lineLabel( line ) ); } );
					totals( cart, row );
				}
				button( __( 'Cancel', 'wp-cortex' ), cancel );
				button( labels[ action.name ], confirm );
				scrollBottom();
			}

			function active() {
				return current === card && card.isConnected && deadline > Date.now();
			}

			async function showProduct() {
				if ( writing || ! active() || card.dataset.complete || action.id !== config.product ) {
					finish( manual );
					return;
				}
				writing = true;
				status( __( 'Checking the product…', 'wp-cortex' ) );
				try {
					var add = editing || action.name === 'add_to_cart';
					if ( add ) {
						if ( editing ) {
							await editForm( action.url, selected );
							action.original = optionLabels( selected );
							action.quantity = action.quantity || selected.quantity;
							if ( action.split && ! validQuantity( selected.quantity - action.quantity, selected.quantity_limits ) ) {
								finish( manual, cart );
								return;
							}
						}
						var latest = await request( 'cart' );
						if ( editing && snapshot( latest ) !== snapshot( cart ) ) {
							finish( changed, latest );
							return;
						}
						cart = latest;
						if ( ! active() || cart.items.some( function ( item ) { return item.parent_item_key || ! [ 'simple', 'variation' ].includes( item.type ); } ) ) {
							throw new Error();
						}
					}
					configured = await window.wpCortexProduct( action, request, active, true );
					var c = configured;
					c.taxIncluded = config.taxIncluded;
					var heading = ! c.complete ? __( 'Select the required options on the page.', 'wp-cortex' ) :
						c.available ? labels[ action.name ] : __( 'Unavailable for this selection or quantity.', 'wp-cortex' );
					if ( add && c.available ) {
						if ( editing && ( ! c.labels.length || JSON.stringify( action.original ) === JSON.stringify( c.labels ) ) ) {
							finish( manual, cart );
							return;
						}
						// A native edit into an existing configuration can lose both lines.
						// Add first and require a second confirmation before touching the source.
						var destinations = editing ? cart.items.filter( function ( item ) {
							return item.id === c.id && item.key !== selected.key &&
								JSON.stringify( optionLabels( item ).sort() ) === JSON.stringify( c.labels.slice().sort() );
						} ) : [];
						var destination = destinations[ 0 ];
						if ( destination ) {
							merge = ! action.split;
							if ( destinations.length > 1 || ( merge && ! action.allow_merge ) || ! validQuantity( destination.quantity + c.quantity, destination.quantity_limits ) ) {
								finish( manual, cart );
								return;
							}
							action.split = true;
						}
						status( heading );
						if ( editing ) {
							row( __( 'Original item', 'wp-cortex' ), lineLabel( selected ) );
							if ( destination ) {
								row( lineLabel( destination ), '→ ' + ( destination.quantity + c.quantity ) );
							}
							if ( merge ) {
								row( __( 'Remove the original item only after a second confirmation.', 'wp-cortex' ) );
							} else if ( action.split ) {
								row( __( 'Keep on original line after a second confirmation', 'wp-cortex' ), String( selected.quantity - c.quantity ) );
							}
						}
					} else {
						finish( heading );
					}
					row( text( c.title ), '× ' + c.quantity );
					c.rows.forEach( function ( pair ) { row( pair[ 0 ], pair[ 1 ] ); } );
					if ( c.complete && c.available ) {
						row( __( 'Available for this quantity', 'wp-cortex' ) );
						if ( c.extra ) {
							row( __( 'Base price', 'wp-cortex' ), money( c.prices.price, c.prices ) );
							row( __( 'Extra per unit', 'wp-cortex' ), money( c.extra, c.prices ) );
						}
						row( __( 'Unit price', 'wp-cortex' ), money( c.unit, c.prices ) );
						row( __( 'Subtotal', 'wp-cortex' ), money( c.unit * c.quantity, c.prices ) );
						row( config.taxIncluded ? __( 'Shop price including tax, before shipping.', 'wp-cortex' ) : __( 'Shop price before tax and shipping.', 'wp-cortex' ) );
						if ( add ) {
							button( __( 'Cancel', 'wp-cortex' ), cancel );
							button( action.split ? __( 'Add new items first', 'wp-cortex' ) : labels[ action.name ], confirm );
						}
					}
					scrollBottom();
				} catch ( error ) {
					finish( __( 'Check your choices and quantity on the product page. Use the store controls if a choice is missing or ambiguous.', 'wp-cortex' ) );
				} finally {
					writing = false;
				}
			}

			if ( action.form && ! editing ) {
				if ( action.form.confirm && ( action.choices || action.quantity ) ) {
					status( __( 'Review product changes', 'wp-cortex' ) );
					row( ( action.choices || [] ).join( ' · ' ), action.quantity ? '× ' + action.quantity : '' );
					button( __( 'Cancel', 'wp-cortex' ), cancel );
					button( __( 'Apply on page', 'wp-cortex' ), showProduct );
				} else {
					await showProduct();
				}
				return;
			}

			status( __( 'Checking your cart…', 'wp-cortex' ) );
			try {
				var hint = Date.now() < expires && refs[ action.line - 1 ];
				cart = await request( 'cart' );
				if ( current !== card ) {
					return;
				}
				if ( 'get_cart' === action.name || 'get_cart_totals' === action.name ) {
					finish( cart.items.length ? labels[ action.name ] : __( 'Your cart is empty.', 'wp-cortex' ), cart );
					return;
				}
				if ( [ 'apply_coupon', 'remove_coupon', 'get_shipping_methods', 'select_shipping_method', 'checkout_review' ].includes( action.name ) ) {
					if ( ! cart.items.length ) {
						finish( __( 'Your cart is empty.', 'wp-cortex' ), cart );
					} else if ( action.name.endsWith( '_coupon' ) ) {
						couponCard();
					} else {
						await deliveryCard();
					}
					return;
				}
				if ( cart.items.some( function ( item ) { return item.parent_item_key || ! [ 'simple', 'variation' ].includes( item.type ); } ) ) {
					finish( manual );
					return;
				}
				if ( editing ) {
					var candidates = cart.items.filter( function ( item ) {
						return action.id === item.id && 'simple' === item.type && item.item_data.length;
					} );
					if ( ! candidates.length || ! action.url ) {
						finish( manual, cart );
						return;
					}
					status( __( 'Choose the original item to configure on this page.', 'wp-cortex' ) );
					row( action.choices.join( ' · ' ), action.quantity ? '× ' + action.quantity : '' );
					var original = optionMatch( candidates, action.option );
					if ( action.line && ! action.option ) {
						original = candidates.find( function ( item ) {
							return hint && hint.key === item.key && hint.id === item.id && hint.quantity === item.quantity;
						} );
						if ( ! original ) {
							finish( changed, cart );
							return;
						}
					}
					( original ? [ original ] : candidates ).forEach( function ( item ) {
						button( lineLabel( item ), function () {
							selected = item;
							return showProduct();
						} );
					} );
					button( __( 'Cancel', 'wp-cortex' ), cancel );
					scrollBottom();
				} else if ( 'add_to_cart' === action.name ) {
					product = await productFor( action );
					if ( current !== card ) {
						return;
					}
					var same = cart.items.filter( function ( item ) { return item.id === action.id; } );
					if ( ! product || same.length > 1 || same.some( function ( item ) {
						return item.item_data.length || ! validQuantity( item.quantity + action.quantity, item.quantity_limits );
					} ) ) {
						finish( manual );
						return;
					}
					preview( null );
				} else if ( ! cart.items.length ) {
					finish( __( 'Your cart is empty.', 'wp-cortex' ), cart );
				} else if ( 'clear_cart' === action.name ) {
					preview( null );
				} else if ( ! action.option && action.line && hint && 1 === cart.items.filter( function ( item ) { return item.id === hint.id; } ).length ) {
					var match = cart.items.find( function ( item ) {
						return hint && item.key === hint.key && item.id === hint.id && item.quantity === hint.quantity;
					} );
					if ( match ) {
						preview( match );
					} else {
						finish( changed, cart );
					}
				} else {
					var choice = optionMatch( cart.items, action.option );
					if ( choice ) {
						preview( choice );
						return;
					}
					status( __( 'Choose an item to review the change.', 'wp-cortex' ) );
					cart.items.forEach( function ( item ) {
						button( lineLabel( item ), function () { preview( item ); } );
					} );
					button( __( 'Cancel', 'wp-cortex' ), cancel );
					scrollBottom();
				}
			} catch ( error ) {
				finish( __( 'Cart unavailable. Please use the store cart.', 'wp-cortex' ) );
			}
		}

		return {
			show: show,
			reset: reset,
			writing: function () { return writing; },
			startTurn: function () {
				invalidate();
				var send = share && Date.now() < expires;
				share = false;
				return send ? refs.map( function ( ref ) {
					return { id: ref.id, quantity: ref.quantity };
				} ) : [];
			}
		};
	};
}() );
