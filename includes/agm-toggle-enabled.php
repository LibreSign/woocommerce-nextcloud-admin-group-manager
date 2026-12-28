<?php
defined( 'ABSPATH' ) || exit;

class Agm_ToggleEnabled
{
    public function disable($order_id)
    {
        $this->enable($order_id, 0);
    }

    public function disable_without_a_plan($order_id)
    {
        $order = wc_get_order($order_id);
        if ($order && $this->has_plan_with_access($order->get_customer_id())) {
            return;
        }

        $this->disable($order_id);
    }

    public function has_plan_with_access(int $customer_id, int $ignored_subscription_id = 0): bool
    {
        if (!$customer_id || !function_exists('wcs_get_users_subscriptions')) {
            return false;
        }

        foreach (wcs_get_users_subscriptions($customer_id) as $subscription) {
            if ($subscription->get_id() !== $ignored_subscription_id && $subscription->has_status(['active', 'pending-cancel'])) {
                return true;
            }
        }

        return false;
    }

    protected function enable(int $order_id, int $enabled = 1)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $user = $order->get_user();
        if (!$user) {
            return;
        }
        agm_nextcloud_request(
            'POST',
            '/ocs/v2.php/apps/admin_group_manager/api/v1/users-of-group/set-enabled',
            [
                'body' => [
                    'groupid' => $user->user_login,
                    'enabled' => $enabled,
                ],
            ]
        );
    }
}
