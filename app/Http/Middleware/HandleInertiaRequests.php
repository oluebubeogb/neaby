<?php

namespace App\Http\Middleware;

use App\Models\Category;
use App\Support\Present;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => Present::user($request->user()),
            ],
            'counts' => fn () => $request->user() ? [
                'cart' => (int) \App\Models\CartItem::query()->whereHas('cart', fn ($q) => $q->where('user_id', $request->user()->id))->sum('quantity'),
                // product_id → quantity in cart, so product cards / immersive / product page can show "in cart ×n".
                'cart_items' => (object) \App\Models\CartItem::query()->whereHas('cart', fn ($q) => $q->where('user_id', $request->user()->id))
                    ->selectRaw('product_id, SUM(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id')->map(fn ($q) => (int) $q)->all(),
                'unread' => $request->user()->unreadNotifications()->count(),
                'messages' => config('neaby.messaging.enabled', true) ? \App\Models\Conversation::unreadCount($request->user()) : 0,
            ] : ['cart' => 0, 'cart_items' => (object) [], 'unread' => 0, 'messages' => 0],
            // Messaging / calls: ICE servers only for signed-in users (TURN creds never go to guests).
            'rtc' => fn () => $request->user() && config('neaby.messaging.enabled', true) ? [
                'messaging' => true,
                'calls' => (bool) config('neaby.rtc.calls_enabled', true),
                'ice' => \App\Http\Controllers\Messaging\CallsController::iceServers(),
                'pulse_seconds' => (int) config('neaby.messaging.poll_pulse_seconds', 20),
                'ring_seconds' => (int) config('neaby.rtc.ring_seconds', 40),
            ] : ['messaging' => (bool) config('neaby.messaging.enabled', true), 'calls' => false],
            'entitlements' => fn () => $request->user() ? app(\App\Services\Membership\Entitlements::class)->keys($request->user()) : [],
            'features' => [
                'checkout' => (bool) config('neaby.checkout.enabled'),
                // Admin toggle (default OFF): item purchases are paid to the seller directly, outside neaby.
                'googleAuth' => \App\Http\Controllers\Auth\GoogleController::enabled(),
                'payOnPlatform' => fn () => \App\Support\Settings::buyerSellerPaymentsOnPlatform(),
                'sponsored' => (bool) config('neaby.sponsored.enabled'),
                'wallet' => (bool) config('neaby.wallet.enabled', true),
                'sandbox' => fn () => app(\App\Services\Payments\PaymentManager::class)->provider()->name() === 'fake',
                // AI shopping flags: plain config checks — nothing here touches Replicate or RunPod.
                'photoSearch' => filled(config('neaby.clip.token')),
                'shopperAi' => fn () => app(\App\Services\Ai\ShopperAi::class)->enabled(),
                'voice' => true, // browser speech; works with offline intent rules when the model is off
                'gifts' => true,
            ],
            'categories' => fn () => Category::menu(),
            // Shopper location (nearby-first). Only the area name goes to the client.
            'near' => fn () => ($n = \App\Services\Geo\Near::current()) ? ['city' => $n->city, 'state' => $n->state, 'precise' => $n->hasCoords(), 'trip' => $n->trip] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'status' => fn () => $request->session()->get('status'),
            ],
            'app' => [
                'name' => config('neaby.brand', 'neaby'),
                'ai' => fn () => app(\App\Contracts\ListingAi::class)->enabled(),
            ],
        ];
    }
}
