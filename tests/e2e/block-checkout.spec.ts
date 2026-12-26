import { test, expect, type Page, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';

// The block checkout's main flow (SPEC F3; §12 P1): the date field shows this cart's delivery date,
// follows a change to Local pickup, and the placed order shows the date on its confirmation page.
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

test.describe( 'block checkout', () => {
	let requestUtils: RequestUtils;
	let productId = 0;
	let checkoutId = '';
	let oldContent = '';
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
		const options = ( await requestUtils.rest( { path: '/wc-admin/options', params: { options: 'woocommerce_coming_soon' } } ) ) as Record< string, string >;
		comingSoon = options.woocommerce_coming_soon ?? 'no';
		await requestUtils.rest( { method: 'POST', path: '/wc-admin/options', data: { woocommerce_coming_soon: 'no' } } );

		// The default checkout page, holding the checkout block.
		const setting = ( await requestUtils.rest( { path: '/wc/v3/settings/advanced/woocommerce_checkout_page_id' } ) ) as { value: string };
		checkoutId = String( setting.value );
		const page = ( await requestUtils.rest( { path: `/wp/v2/pages/${ checkoutId }`, params: { context: 'edit' } } ) ) as { content: { raw: string } };
		oldContent = page.content.raw;
		if ( ! oldContent.includes( 'wp:woocommerce/checkout' ) ) {
			await requestUtils.rest( { method: 'POST', path: `/wp/v2/pages/${ checkoutId }`, data: { content: '<!-- wp:woocommerce/checkout /-->' } } );
		}

		const product = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'Block checkout thing', type: 'simple', regular_price: '10', status: 'publish' },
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
		await requestUtils.rest( { method: 'POST', path: `/wp/v2/pages/${ checkoutId }`, data: { content: oldContent } } );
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
		const checkout = await shop.goto( `/?page_id=${ checkoutId }` );
		const today = serverToday( checkout );

		const field = shop.locator( '#order-perfdd-date' );
		await expect( shop.locator( 'label[for="order-perfdd-date"]' ) ).toHaveText( /^Delivery date/ );
		await expect( field ).toHaveValue( addDays( today, 1 ) );
		await expect( field.locator( `option[value="${ today }"]` ) ).toHaveCount( 0 );

		await shop.getByRole( 'radio', { name: /Local pickup/ } ).check();
		await expect( shop.locator( 'label[for="order-perfdd-date"]' ) ).toHaveText( /^Pickup date/ );
		await expect( field ).toHaveValue( today );
		const shown = ( await field.locator( 'option:checked' ).textContent() ) ?? '';
		expect( shown ).not.toBe( '' );

		await shop.getByLabel( 'Email address' ).fill( 'guest@example.com' );
		const address = shop.locator( '#shipping-fields, #billing-fields' ).first();
		await address.getByLabel( 'First name' ).fill( 'Ada' );
		await address.getByLabel( 'Last name' ).fill( 'Guest' );
		await address.getByLabel( 'Address', { exact: true } ).fill( '1 Main Street' );
		await address.getByLabel( 'City' ).fill( 'San Francisco' );
		const state = address.getByLabel( 'State', { exact: true } );
		// The State and COD steps appear only for some countries and gateways; the annotations say which ran.
		if ( await state.isVisible() ) {
			await state.selectOption( 'CA' );
			test.info().annotations.push( { type: 'branch', description: 'state selected' } );
		}
		await address.getByLabel( /ZIP Code|Postcode|Postal code/ ).fill( '94103' );
		const cod = shop.getByRole( 'radio', { name: /Cash on delivery/ } );
		if ( await cod.isVisible() ) {
			await cod.check();
			test.info().annotations.push( { type: 'branch', description: 'cod checked' } );
		}
		await expect( field ).toHaveValue( today );
		await shop.getByRole( 'button', { name: 'Place Order' } ).click();
		await expect( shop ).toHaveURL( /order-received/, { timeout: 30_000 } );
		await expect( shop.getByText( shown.trim() ).first() ).toBeVisible();
		await guest.close();
	} );
} );
