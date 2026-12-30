import { expect, test } from '@playwright/test';

import { nextcloud } from '../support/nextcloud';
import { buyTheNextcloudPlan, logInAsAdmin, newEmail, openOrder } from '../support/store';

test.describe( 'Provisioning the admin group of a paid order', () => {
	test.beforeEach( async () => {
		await nextcloud.answerWith( 200 );
		await nextcloud.forget();
	} );

	test( 'creates the admin group on Nextcloud and completes the order', async ( { page } ) => {
		const email = newEmail( 'customer' );
		const orderId = await buyTheNextcloudPlan( page, email );

		expect( await nextcloud.requests() ).toEqual( [
			{
				method: 'POST',
				path: '/ocs/v2.php/apps/admin_group_manager/api/v1/admin-group',
				authorization: nextcloud.authorization(),
				body: {
					groupid: email,
					email,
					displayname: 'Ana Lima',
					quota: '1GB',
					'apps[0]': 'libresign',
					'apps[1]': 'deck',
				},
			},
		] );

		await logInAsAdmin( page );
		await openOrder( page, orderId );

		await expect( page.locator( '#order_status' ) ).toHaveValue( 'wc-completed' );
		await expect( page.locator( '.order_notes' ) ).toContainText( 'Nextcloud sync completed successfully.' );
	} );

	test( 'keeps the order processing when Nextcloud refuses it until the admin retries the sync', async ( { page } ) => {
		await nextcloud.answerWith( 500 );

		const email = newEmail( 'retry' );
		const orderId = await buyTheNextcloudPlan( page, email );

		await logInAsAdmin( page );
		await openOrder( page, orderId );

		await expect( page.locator( '#order_status' ) ).toHaveValue( 'wc-processing' );
		await expect( page.locator( '.order_notes' ) ).toContainText( 'Nextcloud sync failed: HTTP 500' );
		await expect( page.locator( '.order_notes' ) ).toContainText( 'A retry was scheduled automatically.' );

		await nextcloud.answerWith( 200 );
		await nextcloud.forget();

		const orderActions = page.getByRole( 'region', { name: 'Order actions' } );
		await orderActions.getByRole( 'combobox' ).selectOption( { label: 'Retry Nextcloud sync' } );
		await orderActions.getByRole( 'button', { name: 'Update' } ).click();

		await expect( page.locator( '#order_status' ) ).toHaveValue( 'wc-completed' );
		await expect( page.locator( '.order_notes' ) ).toContainText( 'Nextcloud sync completed successfully after manual retry.' );

		const requests = await nextcloud.requests();
		expect( requests ).toHaveLength( 1 );
		expect( requests[ 0 ].body.groupid ).toBe( email );
	} );
} );
