<?php

namespace LibreSign\WooNextcloud\Tests\Integration\Includes;

use Agm_ToggleEnabled;
use LibreSign\WooNextcloud\Tests\Support\NextcloudServer;
use LibreSign\WooNextcloud\Tests\Support\OrderFactory;
use WP_UnitTestCase;

final class ToggleEnabledTest extends WP_UnitTestCase {

	private const ENDPOINT = '/ocs/v2.php/apps/admin_group_manager/api/v1/users-of-group/set-enabled';

	private $nextcloud;

	private $orders;

	private $customer_id;

	public function set_up() {
		parent::set_up();

		$this->nextcloud = new NextcloudServer();
		$this->nextcloud->answer_with( NextcloudServer::response( 200 ) );
		$this->orders      = new OrderFactory();
		$this->customer_id = self::factory()->user->create( array( 'user_login' => 'ana' ) );
	}

	public function test_disables_the_nextcloud_account() {
		$order = $this->order_of_the_customer();

		( new Agm_ToggleEnabled() )->disable( $order->get_id() );

		$request = $this->nextcloud->request();

		$this->assertSame( self::ENDPOINT, $request->getRequestUri() );
		$this->assertSame(
			array(
				'groupid' => 'ana',
				'enabled' => '0',
			),
			$request->getParsedInput()
		);
		$this->assertSame( $this->nextcloud->expected_authorization(), $request->getHeaders()['Authorization'] );
	}

	public function test_leaves_nextcloud_alone_when_the_order_no_longer_exists() {
		( new Agm_ToggleEnabled() )->disable( 987654321 );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}

	public function test_leaves_nextcloud_alone_for_a_guest_order() {
		$order = $this->orders->order(
			array(
				'customer_id' => 0,
				'billing'     => array( 'email' => 'guest@example.org' ),
			)
		);

		( new Agm_ToggleEnabled() )->disable( $order->get_id() );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}

	private function order_of_the_customer() {
		return $this->orders->order( array( 'customer_id' => $this->customer_id ) );
	}

	private function plan_of_the_customer( $status ) {
		$order        = $this->order_of_the_customer();
		$subscription = wcs_create_subscription(
			array(
				'order_id'         => $order->get_id(),
				'billing_period'   => 'month',
				'billing_interval' => 1,
			)
		);
		$subscription->add_product( current( $order->get_items() )->get_product() );
		$subscription->set_status( $status );
		$subscription->save();

		return $subscription;
	}

	/**
	 * @dataProvider provide_unpaid_orders_of_a_customer_with_access
	 */
	public function test_keeps_the_account_open_when_the_customer_has_a_plan_that_gives_access( $order_status, $plan_status ) {
		$this->plan_of_the_customer( $plan_status );
		$order = $this->order_of_the_customer();
		$this->nextcloud->forget();

		$order->update_status( $order_status );

		$this->assertSame( array(), $this->nextcloud->paths() );
	}

	public static function provide_unpaid_orders_of_a_customer_with_access() {
		yield 'failed order, active plan'                      => array( 'failed', 'active' );
		yield 'failed order, plan paid until its end date'     => array( 'failed', 'pending-cancel' );
		yield 'cancelled order, active plan'                   => array( 'cancelled', 'active' );
		yield 'cancelled order, plan paid until its end date'  => array( 'cancelled', 'pending-cancel' );
	}

	/**
	 * @dataProvider provide_retries
	 */
	public function test_a_retry_of_an_unpaid_order_keeps_the_account_open_when_the_customer_has_a_plan( $hook, $by_id ) {
		$this->plan_of_the_customer( 'active' );
		$order = $this->order_of_the_customer();
		$order->update_status( 'failed' );
		$this->nextcloud->forget();

		do_action( $hook, $by_id ? $order->get_id() : $order );

		$this->assertSame( array(), $this->nextcloud->paths() );
		$this->assertContains(
			'Nextcloud account kept enabled because the customer has a plan that gives access.',
			wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' )
		);
	}

	public static function provide_retries() {
		yield 'the scheduled retry'        => array( 'agm_retry_nextcloud_sync', true );
		yield 'the retry asked by an admin' => array( 'woocommerce_order_action_agm_retry_nextcloud_sync', false );
	}

	/**
	 * @dataProvider provide_unpaid_statuses
	 */
	public function test_closes_the_account_when_the_plan_of_the_customer_does_not_give_access( $order_status ) {
		$this->plan_of_the_customer( 'on-hold' );
		$order = $this->order_of_the_customer();
		$this->nextcloud->forget();

		$order->update_status( $order_status );

		$this->assertSame( array( self::ENDPOINT ), $this->nextcloud->paths() );
	}

	/**
	 * @dataProvider provide_unpaid_statuses
	 */
	public function test_closes_the_account_when_the_order_that_started_the_only_plan_is_not_paid( $order_status ) {
		$plan = $this->plan_of_the_customer( 'active' );
		$this->nextcloud->forget();

		$plan->get_parent()->update_status( $order_status );

		$this->assertFalse( wcs_get_subscription( $plan->get_id() )->has_status( 'active' ) );
		$this->assertContains( self::ENDPOINT, $this->nextcloud->paths() );
		$this->assertSame( '0', $this->nextcloud->request()->getParsedInput()['enabled'] );
	}

	public static function provide_unpaid_statuses() {
		yield 'the payment failed'      => array( 'failed' );
		yield 'the order was cancelled' => array( 'cancelled' );
	}

	public function test_closes_the_account_when_the_renewal_of_the_only_plan_is_not_paid() {
		$plan    = $this->plan_of_the_customer( 'active' );
		$renewal = wcs_create_renewal_order( $plan );
		$this->nextcloud->forget();

		$renewal->update_status( 'failed' );

		$this->assertTrue( wcs_get_subscription( $plan->get_id() )->has_status( 'on-hold' ) );
		$this->assertContains( self::ENDPOINT, $this->nextcloud->paths() );
		$this->assertSame( '0', $this->nextcloud->request()->getParsedInput()['enabled'] );
	}
}
