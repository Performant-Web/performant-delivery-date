import { test, expect, type Page, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';

// The classic checkout's main flow (SPEC F3, F4, F5; §12 P2): the date row in the order review
// table shows the delivery date, follows a change to Local pickup, and the order is placed.
const SCREEN = '/wp-admin/admin.php?page=perfdd';

type FormState = { name: string; value: string; checked: boolean | null }[];

/** Our settings form's fields (not the closed dates), so the test can put them back. */
async function readForm( page: Page ): Promise< FormState > {
	await page.goto( SCREEN );
	return page.locator( '#perfdd-ask' ).evaluate( ( select ) => {
		const form = ( select as HTMLSelectElement ).form as HTMLFormElement;
		return Array.from( form.querySelectorAll< HTMLInputElement | HTMLSelectElement >( '[name^="perfdd["]' ) ).map( ( el ) => ( {
			name: el.name,
			value: el.value,
			checked: el instanceof HTMLInputElement && el.type === 'checkbox' ? el.checked : null,
		} ) );
	} );
}

async function writeForm( page: Page, state: FormState ): Promise< void > {
	await page.goto( SCREEN );
	await page.locator( '#perfdd-ask' ).evaluate( ( select, fields ) => {
		const form = ( select as HTMLSelectElement ).form as HTMLFormElement;
		const all = Array.from( form.querySelectorAll< HTMLInputElement | HTMLSelectElement >( '[name^="perfdd["]' ) );
		fields.forEach( ( field ) => {
			const el = all.find( ( e ) => e.name === field.name && ( field.checked === null || e.value === field.value ) );
			if ( ! el ) {
				return;
			}
			if ( field.checked === null ) {
				el.value = field.value;
			} else {
				( el as HTMLInputElement ).checked = field.checked;
			}
		} );
	}, state );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

/** Today's calendar date in UTC, from the server's Date header on the checkout response (never the test runner's clock). */
function serverToday( response: { headers(): Record< string, string > } | null ): string {
	const header = response?.headers()[ 'date' ];
	if ( ! header ) {
		throw new Error( 'The checkout response has no Date header to take today from' );
	}
	return new Date( header ).toISOString().slice( 0, 10 );
}

/** Calendar date arithmetic on a YYYY-MM-DD string, in UTC. */
function addDays( day: string, offsetDays: number ): string {
	return new Date( Date.parse( `${ day }T00:00:00Z` ) + offsetDays * 86_400_000 ).toISOString().slice( 0, 10 );
}

test.describe( 'classic checkout', () => {
	let requestUtils: RequestUtils;
	let pageId = 0;
	let productId = 0;
	let oldCheckout = '';
	let codWasOn = false;
	let oldTimezone = '';
	let comingSoon = 'no';
	const methodIds: number[] = [];
	let saved: FormState = [];

	test.beforeAll( async ( { requestUtils: utils } ) => {
		requestUtils = utils;
		const settings = ( await requestUtils.rest( { path: '/wp/v2/settings' } ) ) as { timezone: string };
		oldTimezone = settings.timezone;
		await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { timezone: 'UTC' } } );
		// A new store is in "coming soon" mode, which hides the shop from guests.
		const options = ( await requestUtils.rest( { path: '/wc-admin/options', params: { options: 'woocommerce_coming_soon' } } ) ) as Record< string, string >;
		comingSoon = options.woocommerce_coming_soon ?? 'no';
		await requestUtils.rest( { method: 'POST', path: '/wc-admin/options', data: { woocommerce_coming_soon: 'no' } } );

		const page = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Classic checkout', status: 'publish', content: '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' },
		} ) ) as { id: number };
		pageId = page.id;
		const setting = ( await requestUtils.rest( { path: '/wc/v3/settings/advanced/woocommerce_checkout_page_id' } ) ) as { value: string };
		oldCheckout = String( setting.value );
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/settings/advanced/woocommerce_checkout_page_id', data: { value: String( pageId ) } } );

		const product = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'Classic checkout thing', type: 'simple', regular_price: '10', status: 'publish' },
		} ) ) as { id: number };
		productId = product.id;

		for ( const method of [ { method_id: 'flat_rate', settings: { cost: '5' } }, { method_id: 'local_pickup', settings: {} } ] ) {
			const added = ( await requestUtils.rest( { method: 'POST', path: '/wc/v3/shipping/zones/0/methods', data: { ...method, enabled: true } } ) ) as { instance_id: number };
			methodIds.push( added.instance_id );
		}

		const cod = ( await requestUtils.rest( { path: '/wc/v3/payment_gateways/cod' } ) ) as { enabled: boolean };
		codWasOn = cod.enabled;
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/payment_gateways/cod', data: { enabled: true } } );
	} );

	test.afterAll( async ( { browser } ) => {
		const admin = await browser.newPage();
		if ( saved.length ) {
			await writeForm( admin, saved );
		}
		await admin.close();
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/payment_gateways/cod', data: { enabled: codWasOn } } );
		for ( const id of methodIds ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/shipping/zones/0/methods/${ id }`, params: { force: true } } );
		}
		await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ productId }`, params: { force: true } } );
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/settings/advanced/woocommerce_checkout_page_id', data: { value: oldCheckout } } );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { timezone: oldTimezone } } );
		await requestUtils.rest( { method: 'POST', path: '/wc-admin/options', data: { woocommerce_coming_soon: comingSoon } } );
	} );

	test( 'a guest sees the delivery date, switches to pickup and places the order', async ( { page, browser } ) => {
		saved = await readForm( page );
		await page.getByLabel( 'Ask for a date' ).selectOption( 'both' );
		for ( const key of [ 'delivery_days', 'pickup_days' ] ) {
			for ( const box of await page.locator( `input[name="perfdd[${ key }][]"]` ).all() ) {
				await box.check();
			}
		}
		await page.locator( '#perfdd-delivery_lead' ).fill( '1' );
		await page.locator( '#perfdd-pickup_lead' ).fill( '0' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		const guest = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shop = await guest.newPage();
		await shop.goto( `/?add-to-cart=${ productId }` );
		// The Date header of this response is the clock the page used; the few seconds until the
		// method change below are accepted and not a source of flakiness.
		const checkout = await shop.goto( `/?page_id=${ pageId }` );
		const today = serverToday( checkout );

		const row = shop.locator( 'tr.perfdd-date' );
		await expect( row.getByText( 'Delivery date' ) ).toBeVisible();
		await expect( shop.locator( '#perfdd_date' ) ).toHaveValue( addDays( today, 1 ) );

		await shop.locator( 'input.shipping_method[value^="local_pickup"]' ).check();
		await expect( row.getByText( 'Pickup date' ) ).toBeVisible();
		await expect( shop.locator( '#perfdd_date' ) ).toHaveValue( today );

		await shop.locator( '#billing_first_name' ).fill( 'Ada' );
		await shop.locator( '#billing_last_name' ).fill( 'Guest' );
		await shop.locator( '#billing_address_1' ).fill( '1 Main Street' );
		await shop.locator( '#billing_city' ).fill( 'San Francisco' );
		await shop.locator( '#billing_postcode' ).fill( '94103' );
		await shop.locator( '#billing_phone' ).fill( '5555550100' );
		await shop.locator( '#billing_email' ).fill( 'guest@example.com' );
		const cod = shop.locator( '#payment_method_cod' );
		// The COD step appears only when the gateway is offered; the annotation says whether it ran.
		if ( await cod.isVisible() ) {
			await cod.check();
			test.info().annotations.push( { type: 'branch', description: 'cod checked' } );
		}
		await shop.locator( '#place_order' ).click();
		await expect( shop ).toHaveURL( /order-received/, { timeout: 30_000 } );
		await expect( shop.getByText( /order has been received/i ) ).toBeVisible();
		await guest.close();
	} );
} );
