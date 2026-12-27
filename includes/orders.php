<?php
/** Order status. A guest must prove ownership with the phone number on the order. */
namespace LetoGuide;

defined('ABSPATH') || exit;

function order_brief($o)
{
    $items = [];
    foreach ($o->get_items() as $item) {
        $items[] = $item->get_name() . ($item->get_quantity() > 1 ? ' ×' . $item->get_quantity() : '');
    }
    $date = $o->get_date_created();
    return ['number' => (string) $o->get_order_number(), 'status' => wc_get_order_status_name($o->get_status()), 'registered' => $date ? human_time_diff($date->getTimestamp()) . ' پیش' : '', 'items' => array_slice($items, 0, 6)];
}

function my_orders()
{
    $uid = get_current_user_id();
    return $uid ? array_map(__NAMESPACE__ . '\order_brief', wc_get_orders(['type' => 'shop_order', 'customer_id' => $uid, 'limit' => 3, 'orderby' => 'date', 'order' => 'DESC'])) : [];
}

/**
 * $phones are the numbers this customer typed in this conversation. They are matched
 * here, on the server, and never handed to the model.
 */
function lookup_order($number, $phones)
{
    $uid = get_current_user_id();
    $number = preg_replace('/\D/', '', norm($number));
    if ($number === '') {
        return $uid ? (my_orders() ? ['orders' => my_orders()] : ['error' => 'no_orders']) : ['error' => 'need_number_and_phone'];
    }
    if (!$uid && !$phones) {
        return ['error' => 'need_phone'];
    }
    if (!allow('order|' . ip_key(), 8, 3600)) {
        return ['error' => 'too_many_tries'];
    }
    $id = (int) apply_filters('woocommerce_shortcode_order_tracking_order_id', $number);
    $o = $id ? wc_get_order($id) : false;
    $mine = false;
    if ($o && $o->get_type() === 'shop_order') {
        $mine = $uid && (int) $o->get_customer_id() === $uid;
        $mine = $mine || array_intersect($phones, phones_in($o->get_billing_phone()));
    }
    // One answer for "missing" and "someone else's", so numbers cannot be probed.
    return $mine ? ['orders' => [order_brief($o)]] : ['error' => 'not_found_or_phone_mismatch'];
}
