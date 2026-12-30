<?php
defined( 'ABSPATH' ) || exit;

class Agm_SubscriptionUpdated extends Agm_ToggleEnabled
{
    /** @codeCoverageIgnore */
    public function __construct()
    {
        add_action('woocommerce_subscription_status_changed', [$this, 'teste']);
    }

    public function teste($subscription_id)
    {
        $subscription = wcs_get_subscription($subscription_id);
        if (!$subscription) {
            return;
        }

        $status = $subscription->get_status();

        if ($this->should_disable($status)) {
            if ($this->has_another_plan_with_access($subscription)) {
                return;
            }
            $this->disable_related_orders($subscription);
            return;
        }

        if ('active' === $status) {
            $this->enable_related_orders($subscription);
        }
    }

    private function should_disable(string $status): bool
    {
        $statuses = array_diff(wcs_get_subscription_ended_statuses(), ['pending-cancel']);
        $statuses[] = 'on-hold';

        return in_array($status, $statuses, true);
    }

    private function has_another_plan_with_access(WC_Subscription $subscription): bool
    {
        $customer_id = $subscription->get_customer_id();
        if (!$customer_id) {
            return false;
        }

        foreach (wcs_get_users_subscriptions($customer_id) as $other) {
            if ($other->get_id() !== $subscription->get_id() && $other->has_status(['active', 'pending-cancel'])) {
                return true;
            }
        }

        return false;
    }

    private function disable_related_orders($subscription): void
    {
        foreach ($subscription->get_related_orders() as $order_id) {
            parent::disable($order_id);
        }
    }

    private function enable_related_orders($subscription): void
    {
        foreach ($subscription->get_related_orders() as $order_id) {
            parent::enable($order_id);
            $order = wc_get_order($order_id);
            if (!$order || !$this->is_synced($order)) {
                continue;
            }
            $order->set_status( 'completed', '', true );
            $order->save();
        }
    }

    private function is_synced(WC_Order $order): bool
    {
        return Agm_StatusProcessing::SYNC_STATUS_SUCCESS === $order->get_meta(Agm_StatusProcessing::SYNC_META_STATUS, true);
    }
}
