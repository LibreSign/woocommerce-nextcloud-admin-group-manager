<?php

namespace LibreSign\WooNextcloud\Tests\Integration\Includes;

use LibreSign\WooNextcloud\Tests\Support\OrderFactory;
use WC_Cart_Session;
use WP_UnitTestCase;

final class AddToCartValidationTest extends WP_UnitTestCase {

	private $products;

	public function set_up() {
		parent::set_up();

		wc_load_cart();
		WC()->cart->empty_cart();

		$this->products = new OrderFactory();
	}

	private function validate( $product_id, $quantity = 1, $passed = true ) {
		return apply_filters( 'woocommerce_add_to_cart_validation', $passed, $product_id, $quantity );
	}

	public function test_keeps_only_the_product_being_added() {
		WC()->cart->add_to_cart( $this->products->product()->get_id() );

		$this->assertTrue( $this->validate( $this->products->product()->get_id() ) );
		$this->assertSame( 0, WC()->cart->get_cart_contents_count() );
	}

	public function test_leaves_an_empty_cart_alone() {
		$this->assertTrue( $this->validate( $this->products->product()->get_id() ) );
		$this->assertSame( 0, WC()->cart->get_cart_contents_count() );
	}

	public function test_keeps_a_refusal_another_validation_already_decided() {
		$this->assertFalse( $this->validate( $this->products->product()->get_id(), 1, false ) );
	}

	/**
	 * @dataProvider provide_meaningless_requests
	 */
	public function test_refuses_a_request_that_names_no_product( $product_id, $quantity ) {
		WC()->cart->add_to_cart( $this->products->product()->get_id() );

		$this->assertFalse( $this->validate( $product_id, $quantity ) );
		$this->assertSame( 1, WC()->cart->get_cart_contents_count() );
	}

	public function test_reads_a_negative_quantity_as_a_positive_one() {
		WC()->cart->add_to_cart( $this->products->product()->get_id() );

		$this->assertTrue( $this->validate( $this->products->product()->get_id(), -1 ) );
		$this->assertSame( 0, WC()->cart->get_cart_contents_count() );
	}

	private function cart_with( $product_id ) {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product_id );

		return WC()->cart->get_cart_for_session();
	}

	private function log_in_with( $saved_cart, $current_cart ) {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		WC()->cart->empty_cart();
		WC()->session->set( 'cart', $current_cart );
		update_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), array( 'cart' => $saved_cart ) );
		update_user_meta( $user_id, '_woocommerce_load_saved_cart_after_login', 1 );

		( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();

		return $user_id;
	}

	private function products_in( $cart ) {
		return array_values( wp_list_pluck( $cart, 'product_id' ) );
	}

	public function test_the_login_keeps_only_the_plan_just_chosen() {
		$old_plan    = $this->products->product()->get_id();
		$chosen_plan = $this->products->product()->get_id();

		$user_id = $this->log_in_with( $this->cart_with( $old_plan ), $this->cart_with( $chosen_plan ) );

		$saved_cart = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		$this->assertSame( array( $chosen_plan ), $this->products_in( WC()->cart->get_cart() ) );
		$this->assertSame( array( $chosen_plan ), $this->products_in( WC()->session->get( 'cart' ) ) );
		$this->assertSame( array( $chosen_plan ), $this->products_in( $saved_cart['cart'] ) );
	}

	public function test_the_login_restores_the_saved_plan_when_none_was_just_chosen() {
		$old_plan = $this->products->product()->get_id();

		$this->log_in_with( $this->cart_with( $old_plan ), null );

		$this->assertSame( array( $old_plan ), $this->products_in( WC()->cart->get_cart() ) );
	}

	public function test_the_login_restores_the_saved_plan_when_the_one_just_chosen_is_gone() {
		$old_plan    = $this->products->product()->get_id();
		$chosen_plan = $this->products->product();
		$saved_cart  = $this->cart_with( $old_plan );
		$chosen_cart = $this->cart_with( $chosen_plan->get_id() );
		$chosen_plan->delete( true );

		$this->log_in_with( $saved_cart, $chosen_cart );

		$this->assertSame( array( $old_plan ), $this->products_in( WC()->cart->get_cart() ) );
	}

	public static function provide_meaningless_requests() {
		yield 'no product'  => array( 0, 1 );
		yield 'no quantity' => array( 1, 0 );
	}
}
