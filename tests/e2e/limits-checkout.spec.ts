import { test, expect, type Browser, type BrowserContext, type Page, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { BLOCK_CHECKOUT, CLASSIC_CHECKOUT, useCheckoutPage, type CheckoutPage } from './utils/checkout-page';
import { wpCli } from './utils/debug-log';

// Order limits on the shopper's main flow (SPEC F11, §8c): a full date or window is not offered, a forged
// one is refused, the last place is taken once, and a cancelled order gives its place back.
const SCREEN = '/wp-admin/admin.php?page=perfdd';
const DATE_FULL = 'That date is full. Please choose another.';
const TIME_FULL = 'That time is full. Please choose another.';
const EMAIL_TAG = 'perfdd-limits';

type FormState = { name: string; value: string; checked: boolean | null }[];
type StoreResponse = { status: number; body: Record< string, unknown > };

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

/** Delivery every day from tomorrow, with this date limit ('' for none) and these windows ('' for none). */
async function useLimits( page: Page, limit: string, windows: string ): Promise< void > {
	await page.goto( SCREEN );
	await page.getByLabel( 'Ask for a date' ).selectOption( 'delivery' );
	await page.getByLabel( 'Ask for a time window' ).selectOption( windows ? 'optional' : 'off' );
	for ( const box of await page.locator( 'input[name="perfdd[delivery_days][]"]' ).all() ) {
		await box.check();
	}
	await page.locator( '#perfdd-delivery_lead' ).fill( '1' );
	await page.locator( '#perfdd-delivery_limit' ).fill( limit );
	await page.locator( '#perfdd-delivery_slots' ).fill( windows );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

async function guestContext( browser: Browser ): Promise< BrowserContext > {
	return browser.newContext( { storageState: { cookies: [], origins: [] } } );
}

const ADDRESS = {
	first_name: 'Ada',
	last_name: 'Guest',
	address_1: '1 Main Street',
	city: 'San Francisco',
	state: 'CA',
	postcode: '94103',
	country: 'US',
};

/** A guest's Store API cart, through the context's own cookies (its own session and cart). */
class StoreCart {
	private nonce = '';

	constructor( private readonly context: BrowserContext ) {}

	private async call( method: 'GET' | 'POST', route: string, data?: unknown ): Promise< StoreResponse > {
		const response = await this.context.request.fetch( `/?rest_route=/wc/store/v1/${ route }`, {
			method,
			headers: this.nonce ? { Nonce: this.nonce } : {},
			data: data as Record< string, unknown > | undefined,
		} );
		this.nonce = response.headers().nonce ?? this.nonce;
		return { status: response.status(), body: ( await response.json() ) as Record< string, unknown > };
	}

	/** Put the product in the cart and set a shipping address, so flat rate is the chosen method. */
	async fill( productId: number ): Promise< void > {
		await this.call( 'GET', 'cart' );
		expect( ( await this.call( 'POST', 'cart/add-item', { id: productId, quantity: 1 } ) ).status ).toBe( 201 );
		expect( ( await this.call( 'POST', 'cart/update-customer', { shipping_address: ADDRESS, billing_address: ADDRESS } ) ).status ).toBe( 200 );
	}

	/** The dates the cart offers now (extensions.perfdd.dates). */
	async dates(): Promise< string[] > {
		const cart = await this.call( 'GET', 'cart' );
		const perfdd = ( cart.body.extensions as Record< string, { dates: { value: string }[] } > ).perfdd;
		return perfdd.dates.map( ( d ) => d.value );
	}

	async checkout( email: string, fields: Record< string, string > ): Promise< StoreResponse > {
		return this.call( 'POST', 'checkout', {
			billing_address: { ...ADDRESS, email },
			shipping_address: ADDRESS,
			payment_method: 'cod',
			additional_fields: fields,
		} );
	}
}

test.describe( 'order limits at checkout', () => {
	test.describe.configure( { mode: 'serial' } );

	let requestUtils: RequestUtils;
	let classic: CheckoutPage | undefined;
	let block: CheckoutPage | undefined;
	let productId = 0;
	let codWasOn = false;
	let oldTimezone = '';
	let comingSoon = 'no';
	const methodIds: number[] = [];
	let saved: FormState = [];
	let firstOrder = 0;
	let firstDate = '';

	/** Our orders with this email, drafts left out: what a shopper would call an order. */
	async function ordersFor( email: string ): Promise< { id: number; status: string }[] > {
		const found = ( await requestUtils.rest( { path: '/wc/v3/orders', params: { search: email, per_page: 100 } } ) ) as { id: number; status: string }[];
		return found.filter( ( o ) => o.status !== 'checkout-draft' );
	}

	test.beforeAll( async ( { requestUtils: utils } ) => {
		requestUtils = utils;
		const settings = ( await requestUtils.rest( { path: '/wp/v2/settings' } ) ) as { timezone: string };
		oldTimezone = settings.timezone;
		await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { timezone: 'UTC' } } );
		// A new store is in "coming soon" mode, which hides the shop from guests.
		const options = ( await requestUtils.rest( { path: '/wc-admin/options', params: { options: 'woocommerce_coming_soon' } } ) ) as Record< string, string >;
		comingSoon = options.woocommerce_coming_soon ?? 'no';
		await requestUtils.rest( { method: 'POST', path: '/wc-admin/options', data: { woocommerce_coming_soon: 'no' } } );

		// Both pages are made here; each flow points WooCommerce at the one it needs. restore() runs in reverse.
		classic = await useCheckoutPage( requestUtils, CLASSIC_CHECKOUT );
		block = await useCheckoutPage( requestUtils, BLOCK_CHECKOUT );

		const product = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'Limits thing', type: 'simple', regular_price: '10', status: 'publish' },
		} ) ) as { id: number };
		productId = product.id;

		const added = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/shipping/zones/0/methods',
			data: { method_id: 'flat_rate', settings: { cost: '5' }, enabled: true },
		} ) ) as { instance_id: number };
		methodIds.push( added.instance_id );

		const cod = ( await requestUtils.rest( { path: '/wc/v3/payment_gateways/cod' } ) ) as { enabled: boolean };
		codWasOn = cod.enabled;
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/payment_gateways/cod', data: { enabled: true } } );
	} );

	test.afterAll( async ( { browser } ) => {
		// The orders first, while the limits are still set: deleting them gives their places back.
		for ( const status of [ 'any', 'checkout-draft' ] ) {
			const orders = ( await requestUtils.rest( { path: '/wc/v3/orders', params: { search: EMAIL_TAG, status, per_page: 100 } } ) ) as { id: number }[];
			for ( const order of orders ) {
				await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ order.id }`, params: { force: true } } );
			}
		}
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
		await block?.restore();
		await classic?.restore();
		await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { timezone: oldTimezone } } );
		await requestUtils.rest( { method: 'POST', path: '/wc-admin/options', data: { woocommerce_coming_soon: comingSoon } } );
	} );

	test( 'classic: a full date is no longer offered, and a forged one is refused', async ( { page, browser } ) => {
		saved = await readForm( page );
		await useLimits( page, '1', '' );
		wpCli( `option update woocommerce_checkout_page_id ${ classic!.id }` );

		const fillBilling = async ( shop: Page, email: string ): Promise< void > => {
			await shop.locator( '#billing_first_name' ).fill( 'Ada' );
			await shop.locator( '#billing_last_name' ).fill( 'Guest' );
			await shop.locator( '#billing_address_1' ).fill( '1 Main Street' );
			await shop.locator( '#billing_city' ).fill( 'San Francisco' );
			await shop.locator( '#billing_postcode' ).fill( '94103' );
			await shop.locator( '#billing_phone' ).fill( '5555550100' );
			await shop.locator( '#billing_email' ).fill( email );
			await expect( shop.locator( '#payment_method_cod' ) ).toBeChecked();
			await expect( shop.locator( '.blockUI' ) ).toHaveCount( 0 );
		};

		// The first guest orders on the first offered date.
		const first = await guestContext( browser );
		const shop = await first.newPage();
		await shop.goto( `/?add-to-cart=${ productId }` );
		await shop.goto( `/?page_id=${ classic!.id }` );
		await fillBilling( shop, `${ EMAIL_TAG }-1@example.com` );
		firstDate = await shop.locator( '#perfdd_date option' ).evaluateAll( ( opts ) => ( opts as HTMLOptionElement[] ).map( ( o ) => o.value ).find( ( v ) => v !== '' ) ?? '' );
		expect( firstDate ).toMatch( /^\d{4}-\d{2}-\d{2}$/ );
		await shop.locator( '#perfdd_date' ).selectOption( firstDate );
		await expect( shop.locator( '.blockUI' ) ).toHaveCount( 0 );
		await shop.locator( '#place_order' ).click();
		await expect( shop ).toHaveURL( /order-received/, { timeout: 30_000 } );
		const placed = /order-received\/(\d+)|order-received=(\d+)/.exec( shop.url() );
		firstOrder = Number( placed![ 1 ] ?? placed![ 2 ] );
		await first.close();

		// The second guest's checkout no longer lists that date.
		const second = await guestContext( browser );
		const other = await second.newPage();
		await other.goto( `/?add-to-cart=${ productId }` );
		await other.goto( `/?page_id=${ classic!.id }` );
		await expect( other.locator( '#perfdd_date' ) ).toBeVisible();
		await expect( other.locator( `#perfdd_date option[value="${ firstDate }"]` ) ).toHaveCount( 0 );

		// Posting it anyway, through the form itself, is refused and makes no order.
		const email = `${ EMAIL_TAG }-2@example.com`;
		await fillBilling( other, email );
		await other.locator( '#perfdd_date' ).evaluate( ( select, value ) => {
			const option = document.createElement( 'option' );
			option.value = value;
			( select as HTMLSelectElement ).appendChild( option );
			( select as HTMLSelectElement ).value = value;
		}, firstDate );
		await other.locator( '#place_order' ).click();
		await expect( other.getByText( DATE_FULL ) ).toBeVisible();
		await expect( other ).not.toHaveURL( /order-received/ );
		expect( await ordersFor( email ) ).toHaveLength( 0 );
		await second.close();
	} );

	test( 'block: a full window is no longer offered on its date, and a forged one is refused', async ( { page, browser } ) => {
		await useLimits( page, '', '09:00-12:00 1\n14:00-16:00' );
		wpCli( `option update woocommerce_checkout_page_id ${ block!.id }` );

		// One order takes the 09:00-12:00 window's only place on an offered date. Not the classic flow's date:
		// that one must hold only its own order, for the cancel flow.
		const first = await guestContext( browser );
		const cart = new StoreCart( first );
		await cart.fill( productId );
		const date = ( await cart.dates() ).find( ( d ) => d !== firstDate ) ?? '';
		expect( date ).toMatch( /^\d{4}-\d{2}-\d{2}$/ );
		const taken = await cart.checkout( `${ EMAIL_TAG }-3@example.com`, { 'perfdd/date': date, 'perfdd/slot': '09:00-12:00' } );
		expect( taken.status, JSON.stringify( taken.body ) ).toBe( 200 );
		await first.close();

		// The block checkout offers the other window on that date, not the full one.
		const second = await guestContext( browser );
		const shop = await second.newPage();
		await shop.goto( `/?add-to-cart=${ productId }` );
		await shop.goto( `/?page_id=${ block!.id }` );
		const dateField = shop.locator( '#order-perfdd-date' );
		const slot = shop.locator( '#order-perfdd-slot' );
		await expect( dateField ).toBeVisible();
		await dateField.selectOption( date );
		await expect( slot ).toBeVisible();
		await expect( slot.locator( 'option[value="14:00-16:00"]' ) ).toHaveCount( 1 );
		await expect( slot.locator( 'option[value="09:00-12:00"]' ) ).toHaveCount( 0 );
		await second.close();

		// The full window, posted anyway, is refused and makes no order.
		const third = await guestContext( browser );
		const forged = new StoreCart( third );
		await forged.fill( productId );
		const email = `${ EMAIL_TAG }-4@example.com`;
		const refused = await forged.checkout( email, { 'perfdd/date': date, 'perfdd/slot': '09:00-12:00' } );
		expect( refused.status ).toBe( 400 );
		expect( JSON.stringify( refused.body ) ).toContain( TIME_FULL );
		expect( await ordersFor( email ) ).toHaveLength( 0 );
		await third.close();
	} );

	test( 'the last place on a date, asked for twice at once, is taken once', async ( { page, browser } ) => {
		await useLimits( page, '1', '' );

		const contexts = [ await guestContext( browser ), await guestContext( browser ) ];
		const carts = contexts.map( ( context ) => new StoreCart( context ) );
		for ( const cart of carts ) {
			await cart.fill( productId );
		}
		const [ date ] = await carts[ 0 ].dates();
		expect( date ).toMatch( /^\d{4}-\d{2}-\d{2}$/ );
		expect( date ).not.toBe( firstDate ); // Full since the classic flow.

		const results = await Promise.all( carts.map( ( cart, i ) => cart.checkout( `${ EMAIL_TAG }-race-${ i }@example.com`, { 'perfdd/date': date } ) ) );
		const placed = results.filter( ( r ) => r.status === 200 && Number( r.body.order_id ) > 0 );
		const refused = results.filter( ( r ) => r.status === 400 );
		expect( placed, JSON.stringify( results.map( ( r ) => r.body ) ) ).toHaveLength( 1 );
		expect( refused ).toHaveLength( 1 );
		expect( JSON.stringify( refused[ 0 ].body ) ).toContain( DATE_FULL );
		for ( const context of contexts ) {
			await context.close();
		}
	} );

	test( 'cancelling an order offers its date again', async ( { browser } ) => {
		const context = await guestContext( browser );
		const cart = new StoreCart( context );
		await cart.fill( productId );
		expect( await cart.dates() ).not.toContain( firstDate );

		await requestUtils.rest( { method: 'PUT', path: `/wc/v3/orders/${ firstOrder }`, data: { status: 'cancelled' } } );
		expect( await cart.dates() ).toContain( firstDate );
		await context.close();
	} );
} );
