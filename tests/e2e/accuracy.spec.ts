import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// Release gate (P5, P6): each claim on our screens is compared with the value read from its source of
// truth in the same run. The state is built and read by tests/e2e/fixtures/accuracy-state.php, which
// works from the orders and options themselves and calls none of our plugin's classes.
const FIXTURE = 'wp-content/plugins/performant-delivery-date-for-woocommerce/tests/e2e/fixtures/accuracy-state.php';

type Truth = {
	missing: { id: number; url: string }[];
	closed: number;
	flagged: number;
	shown: Record< string, { id: number; url: string; label: string; text: string; pickup: boolean } >;
	wordpress: string;
	woocommerce: string;
};

function fixture( mode: string ): string {
	// WP-CLI with 512 MB, as bin/check runs it: WooCommerce loaded runs out of the 128 MB default.
	return testsCli( `php -dmemory_limit=512M "$(command -v wp)" eval-file ${ FIXTURE } ${ mode }` );
}

function truth(): Truth {
	return JSON.parse( fixture( 'read' ) ) as Truth;
}

/** The number in a header line such as "3 orders have a date that is no longer open.", or null when there is no such line. */
async function countIn( page: import( '@playwright/test' ).Page, pattern: RegExp ): Promise< number | null > {
	const line = page.locator( '[data-perfdd-notice]' ).filter( { hasText: pattern } );
	if ( 0 === ( await line.count() ) ) {
		return null;
	}
	const text = ( await line.first().innerText() ).match( pattern );
	return Number( text?.[ 1 ] );
}

test.describe( 'screens match their source of truth', () => {
	test.beforeAll( () => {
		fixture( 'setup' );
	} );

	test.afterAll( () => {
		fixture( 'cleanup' );
	} );

	test( 'the status header: missing dates, closed dates, flagged orders', async ( { page } ) => {
		for ( const closing of [ false, true ] ) {
			if ( closing ) {
				fixture( 'close' );
			}
			const source = truth();
			await page.goto( '/wp-admin/admin.php?page=perfdd' );

			expect( await countIn( page, /^(\d+) orders? in the last 30 days (?:was|were) placed without a date/ ) ).toBe( source.missing.length );
			const links = page.locator( '#perfdd-missing + table a' );
			const hrefs = await links.evaluateAll( ( as ) => as.map( ( a ) => ( a as HTMLAnchorElement ).href ) );
			for ( const order of source.missing ) {
				expect( hrefs ).toContain( order.url );
			}

			// The line appears only when no date in the next 12 months is closed.
			const closedLine = page.locator( '[data-perfdd-notice]', { hasText: 'No closed dates in the next 12 months' } );
			expect( await closedLine.count() ).toBe( 0 === source.closed ? 1 : 0 );

			expect( await countIn( page, /^(\d+) orders? (?:has|have) a date that is no longer open/ ) ).toBe( source.flagged > 0 ? source.flagged : null );
		}
		expect( truth().closed ).toBeGreaterThan( 0 );
	} );

	test( 'the order screen and the orders list show the saved date and window', async ( { page } ) => {
		const source = truth();
		for ( const order of Object.values( source.shown ) ) {
			await page.goto( order.url );
			await expect( page.locator( '.perfdd-date' ) ).toHaveText( `${ order.label } ${ order.text }` );
		}
		await page.goto( '/wp-admin/admin.php?page=wc-orders' );
		for ( const order of Object.values( source.shown ) ) {
			const cell = page.locator( `#order-${ order.id } td.column-perfdd_date, #post-${ order.id } td.column-perfdd_date` );
			// The list shows the date without the weekday the order screen has.
			await expect( cell ).toContainText( order.text.replace( /^[^,]+, /, '' ) );
			if ( order.pickup ) {
				await expect( cell ).toContainText( 'Pickup' );
			}
		}
	} );

	test( 'Copy diagnostics names the WordPress and WooCommerce versions', async ( { page } ) => {
		const source = truth();
		await page.goto( '/wp-admin/admin.php?page=perfdd' );
		const block = await page.locator( '#perfdd-diagnostics' ).inputValue();
		expect( block.match( /^WordPress: (.*)$/m )?.[ 1 ] ).toBe( source.wordpress );
		expect( block.match( /^WooCommerce: (.*)$/m )?.[ 1 ] ).toBe( source.woocommerce );
	} );
} );
