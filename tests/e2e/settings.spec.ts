import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// The settings screen's main flow (SPEC F1, F8).
test( 'save settings and closed dates, then a refused save keeps the earlier values', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=perfdd' );
	await page.getByLabel( 'Ask for a date' ).selectOption( { label: 'For delivery and pickup orders' } );
	await page.locator( '#perfdd-delivery_lead' ).fill( '3' );
	await page.locator( 'input[name="perfdd[delivery_days][]"][value="6"]' ).check();
	await page.locator( 'input[name="perfdd_closed[0][from]"]' ).fill( '2027-12-24' );
	await page.locator( 'input[name="perfdd_closed[0][to]"]' ).fill( '2028-01-02' );
	await page.locator( 'input[name="perfdd_closed[0][yearly]"]' ).check();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

	await page.reload();
	await expect( page.getByLabel( 'Ask for a date' ) ).toHaveValue( 'both' );
	await expect( page.locator( '#perfdd-delivery_lead' ) ).toHaveValue( '3' );
	await expect( page.locator( 'input[name="perfdd[delivery_days][]"][value="6"]' ) ).toBeChecked();
	await expect( page.locator( 'input[name="perfdd_closed[0][from]"]' ) ).toHaveValue( '2027-12-24' );
	await expect( page.locator( 'input[name="perfdd_closed[0][to]"]' ) ).toHaveValue( '2028-01-02' );
	await expect( page.locator( 'input[name="perfdd_closed[0][yearly]"]' ) ).toBeChecked();

	for ( const box of await page.locator( 'input[name="perfdd[delivery_days][]"]' ).all() ) {
		await box.uncheck();
	}
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Pick at least one open weekday.' ) ).toBeVisible();
	await expect( page.locator( 'input[name="perfdd[delivery_days][]"][value="6"]' ) ).toBeChecked();
} );

test( 'time windows: set Required, save two windows, reload and see them', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=perfdd' );
	await page.getByLabel( 'Ask for a date' ).selectOption( { label: 'For delivery orders' } );
	await page.getByLabel( 'Ask for a time window' ).selectOption( { label: 'Required' } );
	await page.getByLabel( 'Delivery time windows' ).fill( '09:00-12:00\n13:00-16:00' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

	await page.reload();
	await expect( page.getByLabel( 'Ask for a time window' ) ).toHaveValue( 'required' );
	await expect( page.getByLabel( 'Delivery time windows' ) ).toHaveValue( '09:00-12:00\n13:00-16:00' );
} );
