<?php

namespace App\Services\Commerce;

use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\QrCode;
use App\Models\ProductEvent;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\NeabyNotice;
use App\Services\Messaging\OrderChat;
use App\Services\Payments\PaymentManager;
use App\Services\Payments\PaymentService;
use App\Services\Wallet\WalletService;
use App\Support\Notify;
use App\Support\Present;
use App\Support\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Ordinary checkout (blueprint 12/17): cart → one order per store → stock held
 * for N minutes → pay once → verified server-side → stock consumed.
 * Failure / expiry releases holds. Late success with no stock left auto-refunds.
 *
 * Paying: in-app wallet (full debit when it covers the total), pay on the go
 * (Monnify hosted checkout), or split — the wallet part is HELD, captured only
 * when the gateway remainder is verified paid and released if it fails.
 *
 * Off-platform mode (admin setting "Process buyer–seller payments on platform"
 * OFF — the launch default): orders are placed with NO charge, wallet, hold or
 * escrow. Stock is taken when the order is placed (put back if it's cancelled)
 * and the buyer pays the seller directly, arranged in chat / WhatsApp.
 */
class CheckoutService
{
    public function __construct(private readonly Inventory $inventory, private readonly PaymentService $payments, private readonly WalletService $wallet) {}

    public function cartFor(User $user): Cart
    {
        return Cart::query()->firstOrCreate(['user_id' => $user->id]);
    }

    /** @return Collection<int, \App\Models\CartItem> */
    public function lines(User $user): Collection
    {
        return $this->cartFor($user)->items()
            ->with(['product' => fn ($q) => $q->with(['cover', 'store']), 'qrCode'])
            ->orderBy('id')->get()
            ->filter(fn ($i) => $i->product !== null)->values();
    }

    /** Most a buyer may hold of a product: remaining stock (optionally capped by config). */
    public static function maxQty(Product $product): int
    {
        $cap = (int) config('neaby.checkout.max_qty_per_item', 0);

        return max(0, $cap > 0 ? min($cap, $product->available()) : $product->available());
    }

    /**
     * @param  array<string,string>|null  $options  e.g. ['Size' => 'M'] — validated against the product's options
     * @param  bool  $replace  set the quantity instead of adding to it (QR scans)
     */
    public function add(User $user, Product $product, int $qty, ?array $options = null, ?QrCode $qr = null, bool $replace = false): void
    {
        $product->loadMissing('store');
        if (! $product->isPublic() || ! $product->checkout_enabled) {
            throw ValidationException::withMessages(['product' => 'This item can’t be bought on neaby right now.']);
        }
        if ($product->user_id === $user->id) {
            throw ValidationException::withMessages(['product' => 'You can’t buy your own listing.']);
        }
        $options = $this->cleanOptions($product, $options);
        $cart = $this->cartFor($user);
        $item = $cart->items()->firstOrNew(['product_id' => $product->id]);
        $max = self::maxQty($product);
        if ($max < 1) {
            throw ValidationException::withMessages(['product' => 'This item is out of stock.']);
        }
        $base = ($item->exists && ! $replace) ? $item->quantity : 0;
        $item->quantity = max(1, min($max, $base + $qty));
        if ($options !== null) {
            $item->options = $options ?: null;
        }
        if ($qr && $qr->isRedeemable() && $qr->product_id === $product->id) {
            $item->qr_code_id = $qr->id;
        }
        $item->save();
    }

    /** Keep only option names/values the product actually offers; all named options are required. */
    public function cleanOptions(Product $product, ?array $chosen): ?array
    {
        $defs = collect($product->options ?? [])->filter(fn ($o) => ! empty($o['name']) && ! empty($o['values']));
        if ($defs->isEmpty()) {
            return null;
        }
        $chosen = $chosen ?? [];
        $out = [];
        foreach ($defs as $def) {
            $v = $chosen[$def['name']] ?? null;
            if ($v === null || ! in_array($v, $def['values'], true)) {
                throw ValidationException::withMessages(['options' => "Pick a {$def['name']}."]);
            }
            $out[$def['name']] = $v;
        }

        return $out;
    }

    /**
     * @param  array  $data  delivery/contact fields + optional `use_wallet`
     * @return array{orders: Collection<int, Order>, checkout_url: string, wallet_minor: int, paid: bool}
     */
    public function placeOrders(User $user, array $data): array
    {
        $this->inventory->releaseExpired(200);
        $lines = $this->lines($user);
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['cart' => 'Your cart is empty.']);
        }
        $method = $data['delivery_method'];
        $direct = ! Settings::buyerSellerPaymentsOnPlatform();
        $checkoutRef = PaymentService::newReference('order');
        $minutes = config('neaby.checkout.reservation_minutes', 30);

        $orders = DB::transaction(function () use ($user, $lines, $data, $method, $checkoutRef, $minutes, $direct) {
            $orders = collect();
            foreach ($lines->groupBy(fn ($l) => $l->product->store_id) as $storeLines) {
                $store = $storeLines->first()->product->store;
                foreach ($storeLines as $l) {
                    if (! $l->product->canCheckout() || $l->product->user_id === $user->id) {
                        throw ValidationException::withMessages(['cart' => "“{$l->product->title}” is no longer available. Remove it to continue."]);
                    }
                    if ($method === 'pickup' && ! $l->product->pickup_available) {
                        throw ValidationException::withMessages(['delivery_method' => "“{$l->product->title}” isn’t available for pickup."]);
                    }
                }
                $subtotal = $storeLines->sum(fn ($l) => $l->unitPriceMinor() * $l->quantity);
                $delivery = $method === 'delivery' ? (int) $storeLines->max(fn ($l) => $l->product->delivery_fee_minor) : 0;

                $order = Order::create([
                    'number' => $this->orderNumber(),
                    'checkout_reference' => $checkoutRef,
                    'buyer_id' => $user->id,
                    'store_id' => $store->id,
                    'seller_id' => $store->user_id,
                    'status' => $direct ? 'placed' : 'pending_payment',
                    'payment_status' => $direct ? 'off_platform' : 'pending',
                    'subtotal_minor' => $subtotal,
                    'delivery_minor' => $delivery,
                    'total_minor' => $subtotal + $delivery,
                    'currency' => 'NGN',
                    'delivery_method' => $method,
                    'contact_name' => $data['contact_name'],
                    'contact_phone' => $data['contact_phone'],
                    'address' => $method === 'delivery' ? ($data['address'] ?? null) : null,
                    'city' => $data['city'] ?? null,
                    'state' => $data['state'] ?? null,
                    'note' => $data['note'] ?? null,
                ]);

                foreach ($storeLines as $l) {
                    $order->items()->create([
                        'product_id' => $l->product->id,
                        'title' => $l->product->title,
                        'image_path' => $l->product->cover?->path,
                        'unit_price_minor' => $l->unitPriceMinor(),
                        'quantity' => $l->quantity,
                        'line_total_minor' => $l->unitPriceMinor() * $l->quantity,
                        'options' => $l->options,
                        'qr_code_id' => $l->unitPriceMinor() < $l->product->price_minor ? $l->qr_code_id : null,
                        'discount_minor' => ($l->product->price_minor - $l->unitPriceMinor()) * $l->quantity,
                    ]);
                    // Off-platform: no payment to wait for, so take the stock now (put back on cancel).
                    $ok = $direct
                        ? $this->inventory->takeDirect($l->product->id, $l->quantity)
                        : (bool) $this->inventory->reserve($l->product, $l->quantity, $order, now()->addMinutes($minutes));
                    if (! $ok) {
                        // Rolls back every hold + order created in this transaction.
                        throw ValidationException::withMessages(['cart' => "Only {$l->product->fresh()->available()} of “{$l->product->title}” left. Update your cart."]);
                    }
                }
                $orders->push($order);
            }

            return $orders;
        });

        if ($direct) {
            return $this->placedDirect($user, $orders);
        }

        $total = (int) $orders->sum('total_minor');
        $description = 'neaby order '.$orders->pluck('number')->implode(', ');
        $walletPart = ! empty($data['use_wallet']) && config('neaby.wallet.enabled', true)
            ? min($this->wallet->for($user)->available(), $total) : 0;

        try {
            $this->allocateWallet($orders, $walletPart);

            // 1) Wallet covers everything: debit now, no gateway.
            if ($walletPart > 0 && $walletPart === $total) {
                return $this->payFromWallet($user, $orders, $checkoutRef, $total, $description);
            }

            // 2) Split: hold the wallet part, pay the rest on the go. 3) Pay on the go: no hold.
            $hold = $walletPart > 0 ? $this->wallet->hold($user, $walletPart, $checkoutRef) : null;
            try {
                $result = $this->payments->start($user, 'order', $total - $walletPart, $description, [
                    'checkout_reference' => $checkoutRef,
                    'order_ids' => $orders->pluck('id')->all(),
                    'wallet_minor' => $walletPart,
                    'order_total_minor' => $total,
                ], $checkoutRef);
            } catch (Throwable $e) {
                if ($hold) {
                    $this->wallet->release($hold);
                }
                throw $e;
            }
            $hold?->forceFill(['payment_transaction_id' => $result['transaction']->id])->save();
        } catch (Throwable $e) {
            // Nothing was charged: free the stock and close the orders so the cart can be retried.
            foreach ($orders as $order) {
                $this->releaseHolds($order);
                $order->forceFill(['status' => 'payment_failed', 'payment_status' => 'failed'])->save();
            }
            throw $e;
        }

        Order::query()->whereIn('id', $orders->pluck('id'))->update(['payment_transaction_id' => $result['transaction']->id]);

        return ['orders' => $orders, 'checkout_url' => $result['checkout_url'], 'wallet_minor' => $walletPart, 'paid' => false];
    }

    /**
     * Off-platform order placed: nothing is charged on neaby. Tell both sides the buyer
     * pays the seller directly, record the purchase, clear the cart.
     */
    private function placedDirect(User $user, Collection $orders): array
    {
        foreach ($orders as $order) {
            $order->loadMissing(['items', 'store', 'seller']);
            $order->items->pluck('qr_code_id')->filter()->unique()->each(fn ($id) => QrCode::query()->whereKey($id)->increment('uses'));
            foreach ($order->items as $item) {
                ProductEvent::create(['type' => 'purchase', 'product_id' => $item->product_id, 'store_id' => $order->store_id, 'user_id' => $order->buyer_id, 'meta' => ['qty' => $item->quantity, 'payment' => 'off_platform']]);
            }
            app(OrderChat::class)->post($order);
            AuditLog::create(['actor_id' => $user->id, 'action' => 'order.placed_off_platform', 'subject_type' => Order::class, 'subject_id' => $order->id,
                'meta' => ['total_minor' => (int) $order->total_minor]]);
            Notify::send($order->seller, new NeabyNotice(
                "New order {$order->number}",
                Present::money($order->total_minor).' · '.$order->items->sum('quantity').' item(s). The buyer pays you directly — agree payment in chat, then mark it processing.',
                route('sell.orders.show', $order), 'order'));
            Notify::send($order->buyer, new NeabyNotice(
                "Order {$order->number} placed",
                'Pay '.$order->store?->name.' directly — message the seller to agree how and when. neaby doesn’t take payment for this order.',
                route('orders.show', $order), 'order'));
        }

        if ($cart = Cart::query()->where('user_id', $user->id)->first()) {
            $cart->items()->whereIn('product_id', $orders->flatMap(fn ($o) => $o->items->pluck('product_id'))->filter())->delete();
        }

        // One vendor → straight into the chat with them (the order message is already there).
        $first = $orders->first()->fresh();
        $url = $orders->count() === 1
            ? ($first->conversation_id ? route('messages.show', $first->conversation_id) : route('orders.show', $first))
            : route('orders.index');

        return ['orders' => $orders, 'checkout_url' => $url, 'wallet_minor' => 0, 'paid' => false, 'direct' => true];
    }

    /** Spread the wallet amount over the per-store orders (in order) so refunds know what to put back. */
    private function allocateWallet(Collection $orders, int $walletPart): void
    {
        $left = $walletPart;
        foreach ($orders as $order) {
            $share = min($left, (int) $order->total_minor);
            $left -= $share;
            if ($share !== (int) $order->wallet_minor) {
                $order->forceFill(['wallet_minor' => $share])->save();
            }
        }
    }

    private function payFromWallet(User $user, Collection $orders, string $checkoutRef, int $total, string $description): array
    {
        DB::transaction(function () use ($user, $orders, $checkoutRef, $total, $description) {
            $tx = PaymentTransaction::create([
                'user_id' => $user->id,
                'provider' => 'wallet',
                'reference' => $checkoutRef,
                'purpose' => 'order',
                'amount_minor' => $total,
                'currency' => config('neaby.currency', 'NGN'),
                'status' => 'paid',
                'paid_at' => now(),
                'payload' => ['meta' => ['checkout_reference' => $checkoutRef, 'order_ids' => $orders->pluck('id')->all(), 'wallet_minor' => $total], 'description' => $description],
            ]);
            $this->wallet->debit($user, $total, 'order:'.$checkoutRef, 'order', $tx->id, $description);
            Order::query()->whereIn('id', $orders->pluck('id'))->update(['payment_transaction_id' => $tx->id]);
            $this->onPaid($tx);
            AuditLog::create(['actor_id' => $user->id, 'action' => 'payment.paid', 'subject_type' => PaymentTransaction::class, 'subject_id' => $tx->id,
                'meta' => ['reference' => $checkoutRef, 'purpose' => 'order', 'amount_minor' => $total, 'provider' => 'wallet']]);
        });

        $url = $orders->count() === 1 ? route('orders.show', $orders->first()) : route('orders.index');

        return ['orders' => $orders, 'checkout_url' => $url, 'wallet_minor' => $total, 'paid' => true];
    }

    /** Payment verified (inside PaymentService's lock). */
    public function onPaid(PaymentTransaction $tx): void
    {
        // Split checkout: the gateway part is verified, so the held wallet part becomes a real debit.
        if ($tx->provider !== 'wallet' && ($hold = $this->wallet->holdFor($tx))) {
            $this->wallet->capture($hold, $tx->payload['description'] ?? null);
        }
        $orders = Order::query()->where('payment_transaction_id', $tx->id)->lockForUpdate()->get();
        foreach ($orders as $order) {
            if ($order->payment_status === 'paid') {
                continue;
            }
            $ok = true;
            $taken = []; // product_id => qty actually decremented
            $holds = InventoryReservation::query()->where('holder_type', $order->getMorphClass())->where('holder_id', $order->id)->get();
            foreach ($order->items as $item) {
                $hold = $holds->firstWhere('product_id', $item->product_id);
                if ($hold && $this->inventory->consume($hold)) {
                    $taken[$item->product_id] = ($taken[$item->product_id] ?? 0) + $item->quantity;

                    continue;
                }
                // Hold expired before payment landed — try to take stock directly.
                if ($item->product_id && $this->inventory->takeDirect($item->product_id, $item->quantity)) {
                    $taken[$item->product_id] = ($taken[$item->product_id] ?? 0) + $item->quantity;
                } else {
                    $ok = false;
                }
            }

            if (! $ok) {
                // Never sell stock we don't have: refund in full, put back what we took.
                $order->forceFill(['status' => 'cancelled', 'payment_status' => 'paid', 'paid_at' => now(), 'cancelled_at' => now(),
                    'cancel_reason' => 'Out of stock by the time payment completed — automatically refunded.'])->save();
                $this->releaseHolds($order);
                $this->refund($order, null, $order->cancel_reason, restock: $taken);
                Notify::send($order->buyer, new NeabyNotice("Order {$order->number} refunded", $order->cancel_reason, route('orders.show', $order), 'order'));

                continue;
            }

            $order->forceFill(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()])->save();
            // Count QR discount redemptions once the order is actually paid.
            $order->items->pluck('qr_code_id')->filter()->unique()->each(fn ($id) => QrCode::query()->whereKey($id)->increment('uses'));
            foreach ($order->items as $item) {
                ProductEvent::create(['type' => 'purchase', 'product_id' => $item->product_id, 'store_id' => $order->store_id, 'user_id' => $order->buyer_id, 'meta' => ['qty' => $item->quantity]]);
            }
            Notify::send($order->seller, new NeabyNotice(
                "New order {$order->number}",
                Present::money($order->total_minor).' paid · '.$order->items->sum('quantity').' item(s). '.($order->delivery_method === 'pickup' ? 'Buyer will pick up.' : 'Deliver to '.$order->city.'.'),
                route('sell.orders.show', $order), 'order'));
            app(OrderChat::class)->post($order);
            Notify::send($order->buyer, new NeabyNotice(
                "Order {$order->number} confirmed",
                'Payment received. '.$order->store?->name.' will update you as your order moves.',
                route('orders.show', $order), 'order'));
        }

        // Clear purchased lines from the buyer's cart.
        $buyer = $orders->first()?->buyer_id;
        if ($buyer && ($cart = Cart::query()->where('user_id', $buyer)->first())) {
            $productIds = $orders->flatMap(fn ($o) => $o->items->pluck('product_id'))->filter();
            $cart->items()->whereIn('product_id', $productIds)->delete();
        }
    }

    public function onFailed(PaymentTransaction $tx): void
    {
        if ($hold = $this->wallet->holdFor($tx)) {
            $this->wallet->release($hold); // wallet part is spendable again
        }
        $orders = Order::query()->where('payment_transaction_id', $tx->id)->where('status', 'pending_payment')->lockForUpdate()->get();
        foreach ($orders as $order) {
            $this->releaseHolds($order);
            $order->forceFill(['status' => 'payment_failed', 'payment_status' => 'failed'])->save();
        }
    }

    public function releaseHolds(Order $order): void
    {
        InventoryReservation::query()->where('holder_type', $order->getMorphClass())->where('holder_id', $order->id)
            ->where('status', 'active')->get()->each(fn ($r) => $this->inventory->release($r));
    }

    /**
     * Cancel by buyer (before processing) or seller (before dispatch).
     * Unpaid → holds released. Paid → full refund + restock.
     */
    public function cancel(Order $order, User $actor, string $reason): void
    {
        DB::transaction(function () use ($order, $actor, $reason) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $isBuyer = $actor->id === $order->buyer_id;
            $allowed = $isBuyer ? ['pending_payment', 'paid', 'placed'] : ['pending_payment', 'paid', 'placed', 'processing'];
            if (! in_array($order->status, $allowed, true) && ! $actor->isAdmin()) {
                throw ValidationException::withMessages(['status' => 'This order can no longer be cancelled.']);
            }

            if ($order->payment_status === 'off_platform') {
                // Paid (if at all) outside neaby: nothing to refund here, just return the stock.
                foreach ($order->items as $i) {
                    if ($i->product_id) {
                        $this->inventory->restock($i->product_id, $i->quantity);
                    }
                }
                $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            } elseif ($order->payment_status === 'paid') {
                $restock = $order->items->filter(fn ($i) => $i->product_id)->mapWithKeys(fn ($i) => [$i->product_id => $i->quantity])->all();
                $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
                $this->refund($order, $actor, $reason, $restock);
            } else {
                $this->releaseHolds($order);
                $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            }

            AuditLog::create(['actor_id' => $actor->id, 'action' => 'order.cancelled', 'subject_type' => Order::class, 'subject_id' => $order->id, 'reason' => $reason]);
            $other = $isBuyer ? $order->seller : $order->buyer;
            Notify::send($other, new NeabyNotice("Order {$order->number} cancelled", $reason,
                $isBuyer ? route('sell.orders.show', $order) : route('orders.show', $order), 'order'));
        });
    }

    /**
     * Record a full refund. Fake provider: processed instantly. Monnify: stays
     * "pending" until an admin confirms it was paid out in the Monnify dashboard.
     *
     * @param  array<int,int>  $restock  product_id => qty to put back
     */
    public function refund(Order $order, ?User $actor, ?string $reason, array $restock = []): Refund
    {
        foreach ($restock as $productId => $qty) {
            $this->inventory->restock($productId, $qty);
        }
        // Whatever was paid from the wallet goes straight back to the wallet; only the
        // gateway part (if any) follows the provider refund flow.
        $walletPart = min((int) $order->wallet_minor, (int) $order->total_minor);
        $gatewayPart = (int) $order->total_minor - $walletPart;
        if ($walletPart > 0 && $order->buyer) {
            $this->wallet->credit($order->buyer, $walletPart, 'refund:'.$order->number, 'refund', $order->payment_transaction_id, "Refund · order {$order->number}");
        }
        $provider = $order->transaction?->provider;
        $instant = $gatewayPart === 0
            || app(PaymentManager::class)->provider($provider === 'wallet' ? null : $provider)->name() === 'fake';
        $refund = Refund::create([
            'order_id' => $order->id,
            'requested_by' => $actor?->id,
            'amount_minor' => $gatewayPart > 0 ? $gatewayPart : $walletPart,
            'currency' => $order->currency,
            'reason' => implode(' · ', array_filter([
                $reason,
                $walletPart > 0 ? ($gatewayPart > 0 ? Present::money($walletPart).' returned to wallet' : 'Refunded to wallet') : null,
            ])) ?: null,
            'status' => $instant ? 'processed' : 'pending',
            'processed_at' => $instant ? now() : null,
        ]);
        $order->forceFill(['payment_status' => 'refunded', 'status' => $order->status === 'cancelled' ? 'cancelled' : 'refunded'])->save();

        return $refund;
    }

    public function advance(Order $order, User $seller, string $status, ?string $note = null): void
    {
        if ($order->seller_id !== $seller->id || ! $order->canTransitionTo($status)) {
            throw ValidationException::withMessages(['status' => 'That status change isn’t allowed.']);
        }
        if ($status === 'cancelled') {
            $this->cancel($order, $seller, $note ?: 'Cancelled by the seller.');

            return;
        }
        $stamp = ['shipped' => 'shipped_at', 'ready_for_pickup' => 'shipped_at', 'delivered' => 'delivered_at', 'completed' => 'completed_at'][$status] ?? null;
        $order->forceFill(array_filter(['status' => $status, $stamp => $stamp ? now() : null, 'tracking_note' => $note ?: $order->tracking_note]))->save();
        $label = Str::of($status)->replace('_', ' ')->title();
        Notify::send($order->buyer, new NeabyNotice("Order {$order->number}: {$label}", $note ?: "{$order->store?->name} updated your order.", route('orders.show', $order), 'order', mail: in_array($status, ['shipped', 'ready_for_pickup', 'delivered'], true)));
    }

    /** Buyer confirms receipt. */
    public function confirmReceived(Order $order, User $buyer): void
    {
        if ($order->buyer_id !== $buyer->id || ! in_array($order->status, ['shipped', 'ready_for_pickup', 'delivered'], true)) {
            throw ValidationException::withMessages(['status' => 'This order can’t be marked received yet.']);
        }
        $order->forceFill(['status' => 'completed', 'delivered_at' => $order->delivered_at ?? now(), 'completed_at' => now()])->save();
    }

    private function orderNumber(): string
    {
        do {
            $n = 'NB'.now()->format('ymd').strtoupper(Str::random(5));
        } while (Order::query()->where('number', $n)->exists());

        return $n;
    }
}
