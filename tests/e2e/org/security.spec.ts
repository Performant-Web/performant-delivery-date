import { test, expect, type APIRequestContext, type Browser, type BrowserContext } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action, a save hook) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfdd_save_settings' ];
// The order screen's save (src/Order/Editor.php), run on the order edit form's POST.
// One entry per callback of ours on that hook: `<hook>: <Class::method | function | closure>`.
const ORDER_SAVE: string[] = [ 'woocommerce_process_shop_order_meta: Performant\\DeliveryDate\\Order\\Editor::save' ];

const NONCE_ACTION = 'perfdd_edit_date';
const FIELDS = { date: 'perfdd_date_edit', slot: 'perfdd_slot_edit', nonce: 'perfdd_edit_nonce' };
const PASSWORD = 'perfdd-e2e-Passw0rd!';
const SHOPPER = { date: '2027-03-05', slot: '09:00-12:00' };
const CHANGED = { date: '2027-03-08', slot: '13:00-16:00' };

type Probe = { ajax: string[]; admin_post: string[]; order_save: string[]; rest: string[]; nonce: string };

/** A nonce the probe makes for the caller, for an action; '' for a caller the probe does not answer (logged out). */
async function probeNonce( request: APIRequestContext, action: string ): Promise< string > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
	try {
		return ( ( JSON.parse( await response.text() ) as Probe ).nonce ) ?? '';
	} catch {
		return '';
	}
}

/** A browser context logged in as a user, for requests made as that user. */
async function contextFor( browser: Browser, login: string ): Promise< BrowserContext > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	await submitLoginForm( page, login, PASSWORD );
	await page.close();
	return context;
}

/** The order's saved date and window, read with WP-CLI. */
function savedMeta( orderId: number ): { date: string; slot: string } {
	return {
		date: wpCli( `eval 'echo wc_get_order( ${ orderId } )->get_meta( "_perfdd_date" );'` ),
		slot: wpCli( `eval 'echo wc_get_order( ${ orderId } )->get_meta( "_perfdd_slot" );'` ),
	};
}

/** The order edit form's path (HPOS or posts storage, whichever the site uses). */
function editPath( orderId: number ): string {
	const url = new URL( wpCli( `eval 'echo wc_get_order( ${ orderId } )->get_edit_order_url();'` ).trim(), 'http://localhost' );
	return url.pathname + url.search;
}

/**
 * Post the order edit form as `request`'s user. WooCommerce checks its own nonce first (`update-order_<id>`,
 * `_wpnonce`), so the user's own one is sent: a refusal then comes from our save, not from WooCommerce.
 * `perfdd` is our nonce, or undefined for none.
 */
async function postOrderForm( request: APIRequestContext, orderId: number, perfdd?: string ): Promise< void > {
	const fields: Record< string, string > = {
		action: 'edit_order',
		_wpnonce: await probeNonce( request, `update-order_${ orderId }` ),
		// WooCommerce's own save throws without these two; the form always sends them, and they stay as they were.
		order_status: 'wc-pending',
		_payment_method: '',
		[ FIELDS.date ]: CHANGED.date,
		[ FIELDS.slot ]: CHANGED.slot,
	};
	if ( undefined !== perfdd ) {
		fields[ FIELDS.nonce ] = perfdd;
	}
	await request.post( editPath( orderId ), { form: fields } );
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
		expect( found.order_save, 'order-save hooks of ours (add them to this spec)' ).toEqual( ORDER_SAVE );
	} );

	test( 'the order-screen save refuses anyone who may not edit, or sends no valid nonce, and a shop manager changes the date', async ( { page, browser, requestUtils } ) => {
		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				status: 'pending',
				meta_data: [
					{ key: '_perfdd_date', value: SHOPPER.date },
					{ key: '_perfdd_slot', value: SHOPPER.slot },
					{ key: '_perfdd_choice', value: 'delivery' },
				],
			},
		} ) ) as { id: number };
		const users: { id: number }[] = [];
		try {
			const adminNonce = await probeNonce( page.request, NONCE_ACTION );

			const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			await postOrderForm( anonymous.request, order.id, adminNonce );
			await anonymous.close();
			expect( savedMeta( order.id ), 'anonymous save refused' ).toEqual( SHOPPER );

			const suffix = Date.now();
			const subscriberLogin = `perfdd-sub-${ suffix }`;
			users.push( ( await requestUtils.createUser( { username: subscriberLogin, password: PASSWORD, email: `sub-${ suffix }@example.test`, roles: [ 'subscriber' ] } ) ) as { id: number } );
			const subscriberContext = await contextFor( browser, subscriberLogin );
			await postOrderForm( subscriberContext.request, order.id, await probeNonce( subscriberContext.request, NONCE_ACTION ) );
			await subscriberContext.close();
			expect( savedMeta( order.id ), 'subscriber with their own nonce refused' ).toEqual( SHOPPER );

			await postOrderForm( page.request, order.id );
			expect( savedMeta( order.id ), 'administrator with no nonce refused' ).toEqual( SHOPPER );

			await postOrderForm( page.request, order.id, 'not-a-valid-nonce' );
			expect( savedMeta( order.id ), 'administrator with a wrong nonce refused' ).toEqual( SHOPPER );

			const managerLogin = `perfdd-mgr-${ suffix }`;
			users.push( ( await requestUtils.createUser( { username: managerLogin, password: PASSWORD, email: `mgr-${ suffix }@example.test`, roles: [ 'shop_manager' ] } ) ) as { id: number } );
			const managerContext = await contextFor( browser, managerLogin );
			await postOrderForm( managerContext.request, order.id, await probeNonce( managerContext.request, NONCE_ACTION ) );
			await managerContext.close();
			expect( savedMeta( order.id ), 'shop manager with a valid nonce changes the date (positive control)' ).toEqual( CHANGED );
		} finally {
			for ( const user of users ) {
				await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
			}
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ order.id }`, params: { force: true } } );
		}
	} );
} );
