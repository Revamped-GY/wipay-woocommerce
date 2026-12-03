/**
 * WiPay in the WooCommerce Checkout block. It shows the same name, logo and
 * lines as Classic Checkout.
 */
( function ( wc, wp ) {
    if ( ! wc || ! wc.wcBlocksRegistry || ! wc.wcSettings || ! wp || ! wp.element || ! wp.htmlEntities ) {
        return;
    }

    var el = wp.element.createElement;
    var decode = wp.htmlEntities.decodeEntities;
    var settings = wc.wcSettings.getSetting( 'rgy_wipay_data', {} );
    var title = decode( settings.title || 'WiPay' );
    var notes = Array.isArray( settings.notes ) ? settings.notes : [];
    var icons = [
        // Secure page, then cards: the same order as the PHP notes.
        [ el( 'rect', { key: 'b', x: 5, y: 11, width: 14, height: 10, rx: 2 } ), el( 'path', { key: 's', d: 'M8 11V7a4 4 0 0 1 8 0v4' } ) ],
        [ el( 'rect', { key: 'c', x: 3, y: 5, width: 18, height: 14, rx: 2 } ), el( 'path', { key: 'l', d: 'M3 10h18M7 15h3' } ) ],
    ];

    function Icon( props ) {
        return el(
            'svg',
            { className: 'rgy-wipay-pay__icon', viewBox: '0 0 24 24', width: 20, height: 20, fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round', 'aria-hidden': 'true', focusable: 'false' },
            icons[ props.index ] || null
        );
    }

    function Label() {
        return el(
            'span',
            { className: 'rgy-wipay-label' },
            el( 'span', null, title ),
            settings.logo_url ? el( 'img', { className: 'rgy-wipay-logo', src: settings.logo_url, alt: 'WiPay', width: 32, height: 35 } ) : null
        );
    }

    function Content() {
        var description = decode( settings.description || '' );
        return el(
            'div',
            { className: 'rgy-wipay-pay' },
            description ? el( 'p', null, description ) : null,
            notes.length ? el(
                'ul',
                { className: 'rgy-wipay-pay__notes' },
                notes.map( function ( text, index ) {
                    return el( 'li', { key: index }, el( Icon, { index: index } ), decode( String( text ) ) );
                } )
            ) : null
        );
    }

    wc.wcBlocksRegistry.registerPaymentMethod( {
        name: 'rgy_wipay',
        label: el( Label ),
        ariaLabel: title,
        content: el( Content ),
        edit: el( Content ),
        canMakePayment: function () {
            return true;
        },
        supports: {
            features: settings.supports || [ 'products' ],
        },
    } );
} )( window.wc, window.wp );
