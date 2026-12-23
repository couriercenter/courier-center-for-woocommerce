/* Checkout: «Παραλαβή από κατάστημα Courier Center» — μόνο Ελλάδα, μέθοδος του plugin, χωρίς BOX NOW. */
( function ( $ ) {
    'use strict';

    if ( typeof ccStation === 'undefined' ) return;

    var isBlock  = ccStation.isBlockCheckout === '1';
    var handled  = ccStation.handledIds || [];
    var pickup   = ccStation.localPickup || [];
    var row      = null;  // block checkout: κρατάμε το στοιχείο, το React μπορεί να το βγάλει από τη σελίδα
    var selected = false; // το κλασικό checkout ξαναζωγραφίζει τον πίνακα: εδώ μένει η επιλογή του πελάτη

    function cartStore() {
        return ( typeof wp !== 'undefined' && wp.data && wp.data.select ) ? wp.data.select( 'wc/store/cart' ) : null;
    }

    function selectedRates() {
        var ids = [];
        if ( isBlock ) {
            var store = cartStore();
            ( ( store && store.getShippingRates && store.getShippingRates() ) || [] ).forEach( function ( pkg ) {
                ( pkg.shipping_rates || [] ).forEach( function ( rate ) {
                    if ( rate.selected ) ids.push( String( rate.rate_id ) );
                } );
            } );
            return ids;
        }
        $( 'input[name^="shipping_method"]' ).each( function () {
            if ( this.type === 'radio' && ! this.checked ) return;
            ids.push( String( this.value ) );
        } );
        return ids;
    }

    function country() {
        var value = '';
        if ( isBlock ) {
            var store    = cartStore();
            var customer = ( store && store.getCustomerData ) ? store.getCustomerData() : null;
            if ( customer ) {
                value = ( customer.shippingAddress && customer.shippingAddress.country )
                    || ( customer.billingAddress && customer.billingAddress.country ) || '';
            }
        } else {
            value = ( $( '#ship-to-different-address-checkbox' ).is( ':checked' ) && $( '#shipping_country' ).val() )
                || $( '#billing_country' ).val() || '';
        }
        return String( value || 'GR' ).toUpperCase();
    }

    function available() {
        var rates = selectedRates();
        if ( ! rates.length || country() !== 'GR' || $( '#cc-boxnow-toggle' ).is( ':checked' ) ) return false;
        return rates.every( function ( rate ) {
            var parts = rate.split( ':' );
            if ( pickup.indexOf( parts[0] ) !== -1 ) return false;
            return ! handled.length || handled.indexOf( parts[ parts.length - 1 ] ) !== -1;
        } );
    }

    function setSelected( value ) {
        if ( value === selected ) return;
        selected = value;
        if ( isBlock ) {
            $.post( ccStation.ajaxUrl, { action: 'cc_station_save_session', nonce: ccStation.nonce, selected: value ? '1' : '' } );
        }
    }

    function refresh() {
        var $row = row ? $( row ) : $( '#cc-station-row' );
        if ( ! $row.length ) return;
        var ok = available();
        if ( ! ok ) setSelected( false );
        $row.toggleClass( 'cc-boxnow-shipping-hidden', ! ok );
        $row.find( '#cc-station-toggle' ).prop( { checked: selected, disabled: ! ok } );
    }

    // Block checkout: πάνω από το BOX NOW αν υπάρχει (αυτό κάθεται ακριβώς πριν την πληρωμή), αλλιώς πριν την πληρωμή
    function inject() {
        row = row || document.getElementById( 'cc-station-row' );
        var payment = document.querySelector( '.wp-block-woocommerce-checkout-payment-block' );
        if ( ! row || ! payment ) return;
        var boxnow = document.getElementById( 'cc-boxnow-block-wrapper' );
        var before = ( boxnow && boxnow.nextElementSibling === payment ) ? boxnow : payment;
        if ( ! document.body.contains( row ) || row.nextElementSibling !== before ) {
            before.insertAdjacentElement( 'beforebegin', row );
            row.style.display = '';
        }
        refresh();
    }

    $( function () {
        $( document ).on( 'change', '#cc-station-toggle', function () { setSelected( this.checked ); } );
        $( document ).on( 'change', '#cc-boxnow-toggle', refresh );

        if ( isBlock ) {
            if ( typeof wp !== 'undefined' && wp.data && wp.data.subscribe ) wp.data.subscribe( refresh );
            var timer = setInterval( inject, 600 );
            setTimeout( function () { clearInterval( timer ); }, 30000 );
        } else {
            $( document.body ).on( 'updated_checkout', refresh );
            $( document ).on( 'change', 'input[name^="shipping_method"], #billing_country, #shipping_country, #ship-to-different-address-checkbox', refresh );
            refresh();
        }
    } );

} )( jQuery );
