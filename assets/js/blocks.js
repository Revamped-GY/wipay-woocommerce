/**
 * WiPay in the WooCommerce Checkout block.
 */
( function ( wc, wp ) {
    if ( ! wc || ! wc.wcBlocksRegistry || ! wc.wcSettings || ! wp || ! wp.element || ! wp.htmlEntities ) {
        return;
    }

    var el = wp.element.createElement;
    var decode = wp.htmlEntities.decodeEntities;
    var settings = wc.wcSettings.getSetting( 'rgy_wipay_data', {} );
    var title = decode( settings.title || 'WiPay' );

    function Label() {
        return el(
            'span',
            { style: { display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: '4px 12px', width: '100%' } },
            el( 'span', null, title ),
            settings.logo_url ? el( 'img', { src: settings.logo_url, alt: 'WiPay', style: { height: '24px', width: 'auto' } } ) : null
        );
    }

    function Content() {
        return el( 'div', null, decode( settings.description || '' ) );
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
