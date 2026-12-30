<?php

namespace LibreSign\WooNextcloud\Tests\Integration\Includes;

use LibreSign\WooNextcloud\Tests\Support\NextcloudServer;
use LibreSign\WooNextcloud\Tests\Support\OrderFactory;
use WC_Order;
use WP_UnitTestCase;

final class SubscriptionUpdatedTest extends WP_UnitTestCase {

	private const ENDPOINT = '/ocs/v2.php/apps/admin_group_manager/api/v1/users-of-group/set-enabled';

	private $nextcloud;

	private $orders;

	private $order;

	public function set_up() {
		parent::set_up();

		$this->nextcloud = new NextcloudServer();
		$this->nextcloud->answer_with( NextcloudServer::response( 200 ) );
		$this->orders = new OrderFactory();

		$user        = self::factory()->user->create_and_get( array( 'user_login' => 'ana' ) );
		$this->order = $this->orders->order( array( 'customer_id' => $user->ID ) );
	}

	private function subscription_of_the_order( $status ) {
		$subscription = wcs_create_subscription(
			array(
				'order_id'         => $this->order->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
			)
		);
		$subscription->set_status( $status );
		$subscription->save();

		$this->nextcloud->forget();

		return $subscription;
	}

	private function announce( $subscription ) {
		do_action( 'woocommerce_subscription_status_changed', $subscription->get_id(), 'active', $subscription->get_status(), $subscription );
	}

	/**
	 * @dataProvider provide_statuses_that_end_the_plan
	 */
	public function test_closes_the_account_of_every_order_behind_the_subscription( $status ) {
		$this->announce( $this->subscription_of_the_order( $status ) );

		$this->assertSame( array( self::ENDPOINT ), $this->nextcloud->paths() );
		$this->assertSame(
			array(
				'groupid' => 'ana',
				'enabled' => '0',
			),
			$this->nextcloud->request()->getParsedInput()
		);
	}

	public static function provide_statuses_that_end_the_plan() {
		yield 'the customer cancelled'            => array( 'cancelled' );
		yield 'the subscription expired'          => array( 'expired' );
		yield 'the customer switched plans'       => array( 'switched' );
		yield 'a payment is pending'              => array( 'on-hold' );
	}

	public function test_keeps_the_account_open_until_the_paid_period_of_a_cancelled_plan_ends() {
		$this->announce( $this->subscription_of_the_order( 'pending-cancel' ) );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}

	/**
	 * @dataProvider provide_statuses_that_give_access
	 */
	public function test_keeps_the_account_open_when_an_old_plan_ends_and_another_one_gives_access( $status ) {
		$old_plan = $this->subscription_of_the_order( 'cancelled' );
		$this->another_subscription_of_the_customer( $status );

		$this->announce( $old_plan );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}

	public static function provide_statuses_that_give_access() {
		yield 'the other plan is active'                  => array( 'active' );
		yield 'the other plan is paid until its end date' => array( 'pending-cancel' );
	}

	public function test_closes_the_account_when_the_other_plan_does_not_give_access() {
		$old_plan = $this->subscription_of_the_order( 'cancelled' );
		$this->another_subscription_of_the_customer( 'on-hold' );

		$this->announce( $old_plan );

		$this->assertSame( array( self::ENDPOINT ), $this->nextcloud->paths() );
	}

	public function test_does_not_mistake_the_plan_of_whoever_is_logged_in_for_a_plan_of_the_customer() {
		$old_plan = $this->subscription_of_the_order( 'cancelled' );
		$old_plan->set_customer_id( 0 );
		$old_plan->save();
		$manager = self::factory()->user->create( array( 'user_login' => 'bia' ) );
		$this->another_subscription_of_the_customer( 'active', $manager );
		wp_set_current_user( $manager );

		$this->announce( $old_plan );

		$this->assertSame( array( self::ENDPOINT ), $this->nextcloud->paths() );
	}

	private function another_subscription_of_the_customer( $status, $customer_id = null ) {
		$order        = $this->orders->order( array( 'customer_id' => $customer_id ?? $this->order->get_customer_id() ) );
		$subscription = wcs_create_subscription(
			array(
				'order_id'         => $order->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
			)
		);
		$subscription->set_status( $status );
		$subscription->save();

		$this->nextcloud->forget();
	}

	public function test_reopens_the_account_and_completes_the_orders_when_the_plan_goes_active() {
		$this->order->update_meta_data( '_agm_nextcloud_sync_status', 'success' );
		$this->order->save();

		$this->announce( $this->subscription_of_the_order( 'active' ) );

		$this->assertSame( array( self::ENDPOINT ), $this->nextcloud->paths() );
		$this->assertSame(
			array(
				'groupid' => 'ana',
				'enabled' => '1',
			),
			$this->nextcloud->request()->getParsedInput()
		);
		$this->assertSame( 'completed', wc_get_order( $this->order->get_id() )->get_status() );
	}

	public function test_reactivating_the_plan_does_not_send_the_plan_of_an_older_order() {
		$subscription = $this->subscription_of_the_order( 'active' );
		$subscription->add_product( current( $this->order->get_items() )->get_product() );
		wcs_create_renewal_order( $subscription )->update_status( 'failed' );
		$subscription->update_status( 'on-hold' );
		$this->nextcloud->forget();

		$subscription->update_status( 'active' );

		$this->assertNotContains( '/ocs/v2.php/apps/admin_group_manager/api/v1/admin-group', $this->nextcloud->paths() );
	}

	public function test_keeps_an_order_whose_nextcloud_sync_failed_open_when_the_plan_goes_active() {
		$this->nextcloud->answer_with( NextcloudServer::response( 500 ) );
		$this->order->update_status( 'processing' );
		$this->nextcloud->answer_with( NextcloudServer::response( 200 ) );

		$this->announce( $this->subscription_of_the_order( 'active' ) );

		$this->assertSame( array( self::ENDPOINT ), $this->nextcloud->paths() );
		$this->assertSame( 'processing', wc_get_order( $this->order->get_id() )->get_status() );
	}

	public function test_keeps_an_order_never_provisioned_open_after_a_retry_disabled_it() {
		$this->nextcloud->answer_with( NextcloudServer::response( 500 ) );
		$this->order->update_status( 'processing' );
		$this->nextcloud->answer_with( NextcloudServer::response( 200 ) );
		$this->order = wc_get_order( $this->order->get_id() );
		$this->order->update_status( 'on-hold' );
		do_action( 'agm_retry_nextcloud_sync', $this->order->get_id() );

		$this->announce( $this->subscription_of_the_order( 'active' ) );

		$this->assertSame( 'on-hold', wc_get_order( $this->order->get_id() )->get_status() );
	}

	public function test_ignores_a_subscription_still_waiting_for_the_first_payment() {
		$this->announce( $this->subscription_of_the_order( 'pending' ) );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}

	public function test_ignores_a_subscription_that_no_longer_exists() {
		do_action( 'woocommerce_subscription_status_changed', 987654321, 'active', 'cancelled' );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}
}
