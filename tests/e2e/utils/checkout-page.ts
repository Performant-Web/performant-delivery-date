import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './debug-log';

// A checkout page of the spec's own. The org suite deletes every page when it finishes (deleteAllPages),
// and WooCommerce's default checkout page goes with it, so a spec that runs after it cannot rely on that
// page. The option is set through WP-CLI: the REST settings route refuses an id that is not a page, which
// is what the option holds once the default page is gone.

export const CLASSIC_CHECKOUT = '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->';

const leaf = ( name: string ): string => `<!-- wp:woocommerce/${ name } --><div class="wp-block-woocommerce-${ name }"></div><!-- /wp:woocommerce/${ name } -->`;
const wrap = ( name: string, classes: string, inner: string[] ): string =>
	`<!-- wp:woocommerce/${ name } --><div class="wp-block-woocommerce-${ name }${ classes }">${ inner.join( '' ) }</div><!-- /wp:woocommerce/${ name } -->`;

/** WooCommerce's default block checkout, written out: the checkout block renders nothing without its inner blocks. */
export const BLOCK_CHECKOUT = wrap( 'checkout', ' alignwide wc-block-checkout is-loading', [
	wrap(
		'checkout-fields-block',
		'',
		[
			'checkout-express-payment-block',
			'checkout-contact-information-block',
			'checkout-shipping-method-block',
			'checkout-pickup-options-block',
			'checkout-shipping-address-block',
			'checkout-billing-address-block',
			'checkout-shipping-methods-block',
			'checkout-payment-block',
			'checkout-additional-information-block',
			'checkout-order-note-block',
			'checkout-actions-block',
		].map( leaf )
	),
	wrap(
		'checkout-totals-block',
		'',
		[ wrap( 'checkout-order-summary-block', '', [ 'cart-items', 'coupon-form', 'subtotal', 'fee', 'discount', 'shipping', 'taxes' ].map( ( part ) => leaf( `checkout-order-summary-${ part }-block` ) ) ) ]
	),
] );

export type CheckoutPage = { id: number; restore: () => Promise< void > };

/** Publish a page with this content and make it WooCommerce's checkout page; `restore` puts things back. */
export async function useCheckoutPage( requestUtils: RequestUtils, content: string ): Promise< CheckoutPage > {
	const page = await requestUtils.createPage( { title: 'Checkout under test', status: 'publish', content } );
	const previous = wpCli( 'option get woocommerce_checkout_page_id' ).trim();
	wpCli( `option update woocommerce_checkout_page_id ${ page.id }` );
	return {
		id: page.id,
		restore: async () => {
			wpCli( previous ? `option update woocommerce_checkout_page_id ${ previous }` : 'option delete woocommerce_checkout_page_id' );
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ page.id }`, params: { force: true } } );
		},
	};
}
