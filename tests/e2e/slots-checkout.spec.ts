import { test, expect, type Page, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';

// The time window row in the classic checkout (SPEC F10; §12 P2): the shopper picks a date and a
// window and places the order; a forged window is refused.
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

test.describe( 'classic checkout time windows', () => {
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

		test( 'a guest picks a window and orders; a forged window is refused', async ( { page, browser } ) => {
		saved = await readForm( page );
		await page.getByLabel( 'Ask for a date' ).selectOption( 'delivery' );
		await page.getByLabel( 'Ask for a time window' ).selectOption( 'optional' );
		for ( const box of await page.locator( 'input[name="perfdd[delivery_days][]"]' ).all() ) {
			await box.check();
		}
		await page.locator( '#perfdd-delivery_lead' ).fill( '1' );
		await page.locator( '#perfdd-delivery_slots' ).fill( '09:00-12:00' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		const guest = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shop = await guest.newPage();
		await shop.goto( `/?add-to-cart=${ productId }` );
		await shop.goto( `/?page_id=${ pageId }` );

		await expect( shop.locator( 'tr.perfdd-slot' ).getByText( 'Delivery time' ) ).toBeVisible();
		await shop.locator( '#perfdd_slot' ).selectOption( '09:00-12:00' );
		await shop.locator( '#billing_first_name' ).fill( 'Ada' );
		await shop.locator( '#billing_last_name' ).fill( 'Guest' );
		await shop.locator( '#billing_address_1' ).fill( '1 Main Street' );
		await shop.locator( '#billing_city' ).fill( 'San Francisco' );
		await shop.locator( '#billing_postcode' ).fill( '94103' );
		await shop.locator( '#billing_phone' ).fill( '5555550100' );
		await shop.locator( '#billing_email' ).fill( 'guest@example.com' );
		const cod = shop.locator( '#payment_method_cod' );
		if ( await cod.isVisible() ) {
			await cod.check();
			test.info().annotations.push( { type: 'branch', description: 'cod checked' } );
		}

		// Forge a window that is not in the list, through the form itself.
		await shop.locator( '#perfdd_slot' ).evaluate( ( select ) => {
			const option = document.createElement( 'option' );
			option.value = '01:00-02:00';
			( select as HTMLSelectElement ).appendChild( option );
			( select as HTMLSelectElement ).value = '01:00-02:00';
		} );
		await shop.locator( '#place_order' ).click();
		await expect( shop.getByText( 'That time is no longer available. Please choose another time.' ) ).toBeVisible();
		await expect( shop ).not.toHaveURL( /order-received/ );

		await shop.locator( '#perfdd_slot' ).selectOption( '09:00-12:00' );
		await shop.locator( '#place_order' ).click();
		await expect( shop ).toHaveURL( /order-received/, { timeout: 30_000 } );
		await guest.close();
	} );
} );
