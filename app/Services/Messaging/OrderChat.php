<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Support\Present;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When an order is placed, open (or reuse) the buyer ↔ vendor thread and SEND an
 * automatic order message into it — no draft, nothing for the buyer to press.
 *
 * The message is sent on behalf of the buyer (sender_id = buyer, meta.auto = true,
 * type = "order"), so it lands in the vendor's inbox as an unread message and
 * drives the usual new-message badge / pulse. One message per order (= per
 * vendor for multi-store carts); `orders.chat_message_id` makes it idempotent.
 */
class OrderChat
{
    public function post(Order $order): ?Message
    {
        if (! config('neaby.messaging.enabled', true)) {
            return null;
        }
        try {
            return DB::transaction(function () use ($order) {
                $order = Order::query()->lockForUpdate()->find($order->id);
                if (! $order) {
                    return null;
                }
                if ($order->chat_message_id && ($existing = Message::query()->find($order->chat_message_id))) {
                    return $existing; // already sent: retries / refreshes never duplicate
                }
                $order->loadMissing(['items', 'store', 'buyer', 'seller']);
                if (! $order->buyer || ! $order->seller || $order->buyer_id === $order->seller_id) {
                    return null;
                }

                $c = Conversation::between($order->buyer, $order->seller);
                $c->forceFill(['context_type' => 'order', 'context_id' => $order->id])->save();

                $items = $order->items->map(fn ($i) => [
                    'title' => $i->title, 'quantity' => (int) $i->quantity,
                    'options' => $i->options ?: null, 'line_total' => Present::money($i->line_total_minor),
                ])->values()->all();
                $offPlatform = $order->payment_status === 'off_platform';
                $method = $order->delivery_method === 'pickup' ? 'Pickup' : 'Delivery';
                $where = $order->delivery_method === 'pickup' ? '' : ' to '.implode(', ', array_filter([$order->city, $order->state]));
                $total = Present::money($order->total_minor);

                $lines = collect($items)->map(fn ($i) => "• {$i['quantity']} × {$i['title']}".($i['options'] ? ' ('.collect($i['options'])->map(fn ($v, $k) => "$k: $v")->implode(', ').')' : ''))->implode("\n");
                $body = "🧾 New order #{$order->number}\n{$lines}\nTotal: {$total}\n{$method}{$where}\n"
                    .($offPlatform ? 'Payment: to be arranged directly with the seller.' : 'Payment: paid on neaby.')
                    ."\n".route('orders.show', $order);

                $m = $c->messages()->create([
                    'sender_id' => $order->buyer_id,
                    'type' => 'order',
                    'body' => $body,
                    'meta' => [
                        'auto' => true,
                        'order_id' => $order->id,
                        'number' => $order->number,
                        'items' => $items,
                        'subtotal' => Present::money($order->subtotal_minor),
                        'delivery' => Present::money($order->delivery_minor),
                        'total' => $total,
                        'method' => $order->delivery_method,
                        'city' => $order->city,
                        'state' => $order->state,
                        'payment' => $offPlatform ? 'off_platform' : 'paid',
                        'store' => $order->store?->name,
                    ],
                ]);
                // Delivered + unread for the vendor; already "read" by the buyer who sent it.
                $c->forceFill(['last_message_at' => $m->created_at, $c->readColumn($order->buyer) => $m->created_at])->save();
                $order->forceFill(['conversation_id' => $c->id, 'chat_message_id' => $m->id])->save();

                return $m;
            });
        } catch (Throwable $e) {
            // Never block checkout on chat; the order page still offers "Chat with seller".
            Log::warning('Order auto-chat failed', ['order' => $order->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
