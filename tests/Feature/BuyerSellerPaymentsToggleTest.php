<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\CheckoutService;
use App\Services\Payments\PaymentService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BuyerSellerPaymentsToggleTest extends TestCase
{
    use RefreshDatabase;

    private array $checkout = ['delivery_method' => 'pickup', 'contact_name' => 'Ada', 'contact_phone' => '08031234567'];

    private function listing(int $priceNaira = 3000, int $qty = 5): Product
    {
        $seller = User::factory()->create();
        $store = new Store(['name' => 'Shop '.$seller->id, 'slug' => 'shop-'.$seller->id, 'city' => 'Aba', 'state' => 'Abia']);
        $store->user_id = $seller->id;
        $store->save();
        $p = new Product([]);
        $p->forceFill([
            'store_id' => $store->id, 'user_id' => $seller->id, 'title' => 'Sneakers', 'slug' => 'sneakers-'.$store->id,
            'description' => 'Nice sneakers', 'price_minor' => $priceNaira * 100, 'quantity' => $qty, 'status' => 'published',
            'published_at' => now(), 'checkout_enabled' => true, 'pickup_available' => true,
        ])->save();

        return $p;
    }

    public function test_setting_defaults_to_off(): void
    {
        $this->assertFalse(Settings::buyerSellerPaymentsOnPlatform());
        $this->assertSame(0, Setting::query()->count());
    }

    public function test_off_places_order_without_any_platform_payment(): void
    {
        $buyer = User::factory()->create();
        $product = $this->listing(3000, 5);
        app(CheckoutService::class)->add($buyer, $product, 2);

        $this->actingAs($buyer)->get(route('checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->component('Checkout')->where('payOnPlatform', false)->where('wallet', null));

        $res = $this->post(route('checkout.place'), $this->checkout + ['use_wallet' => 1]);
        $order = Order::query()->firstOrFail();
        // Single vendor → straight into the chat that already holds the auto order message.
        $res->assertRedirect(route('messages.show', $order->conversation_id));

        $this->assertSame('placed', $order->status);
        $this->assertSame('off_platform', $order->payment_status);
        $this->assertNull($order->payment_transaction_id);
        $this->assertSame(0, (int) $order->wallet_minor);
        $this->assertSame(0, PaymentTransaction::query()->count(), 'no charge, escrow or gateway session');
        $this->assertSame(3, $product->fresh()->quantity, 'stock taken when the order is placed');
        $this->assertSame(0, CartItem::query()->count());

        // Buyer sees "pay the seller directly" with a way to message them.
        $this->get(route('orders.show', $order))->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Show')
            ->where('order.off_platform', true)
            ->where('order.store.id', $product->store_id)
            ->where('payUrl', null)
            ->where('canCancel', true));

        // Seller confirms once paid directly → normal fulfilment from there.
        $seller = $product->owner ?? User::find($product->user_id);
        $this->actingAs($seller)->post(route('sell.orders.status', $order), ['status' => 'processing'])->assertRedirect();
        $this->assertSame('processing', $order->fresh()->status);
    }

    public function test_off_cancel_returns_stock_and_issues_no_refund(): void
    {
        $buyer = User::factory()->create();
        $product = $this->listing(3000, 5);
        app(CheckoutService::class)->add($buyer, $product, 2);
        $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout);
        $order = Order::query()->firstOrFail();

        $this->post(route('orders.cancel', $order), ['reason' => 'Changed my mind'])->assertRedirect();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->quantity);
        $this->assertSame(0, $order->refunds()->count());
    }

    public function test_off_blocks_item_payments_but_not_platform_payments(): void
    {
        $user = User::factory()->create();
        $payments = app(PaymentService::class);

        try {
            $payments->start($user, 'order', 100000, 'item');
            $this->fail('item payment should be blocked while the toggle is off');
        } catch (ValidationException) {
            $this->assertSame(0, PaymentTransaction::query()->where('purpose', 'order')->count());
        }

        // Promotions, memberships (seller / reseller plans) and wallet top-ups still run on neaby.
        foreach (['sponsored', 'membership', 'wallet_topup'] as $purpose) {
            $r = $payments->start($user, $purpose, 50000, $purpose);
            $this->assertSame($purpose, $r['transaction']->purpose);
            $this->assertNotEmpty($r['checkout_url']);
        }
    }

    public function test_on_keeps_the_existing_payment_flow(): void
    {
        Settings::set(Settings::BUYER_SELLER_PAYMENTS, true);
        $buyer = User::factory()->create();
        $product = $this->listing(3000, 5);
        app(CheckoutService::class)->add($buyer, $product, 1);

        $this->actingAs($buyer)->get(route('checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->component('Checkout')->where('payOnPlatform', true));

        $this->post(route('checkout.place'), $this->checkout)->assertRedirectContains('/payments/fake/');
        $order = Order::query()->firstOrFail();
        $this->assertSame('pending_payment', $order->status);
        $tx = PaymentTransaction::query()->where('purpose', 'order')->firstOrFail();
        $this->assertSame(300000, $tx->amount_minor);

        $this->post(route('payments.fake.complete', $tx->reference), ['outcome' => 'paid']);
        $this->get(route('payments.return', ['paymentReference' => $tx->reference]));
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(4, $product->fresh()->quantity);
    }

    public function test_admin_can_toggle_and_it_persists(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->get(route('admin.payments.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Payments')->where('buyerSellerOnPlatform', false));

        $this->post(route('admin.payments.update'), ['buyer_seller_on_platform' => 1])->assertRedirect();
        $this->assertTrue(Settings::buyerSellerPaymentsOnPlatform());
        Settings::flush(); // re-read from the database
        $this->assertTrue(Settings::buyerSellerPaymentsOnPlatform());
        $this->assertTrue((bool) Setting::query()->find(Settings::BUYER_SELLER_PAYMENTS)->value);

        $this->post(route('admin.payments.update'), ['buyer_seller_on_platform' => 0])->assertRedirect();
        $this->assertFalse(Settings::buyerSellerPaymentsOnPlatform());
    }

    public function test_non_admins_cannot_change_the_toggle(): void
    {
        $this->actingAs(User::factory()->create())->post(route('admin.payments.update'), ['buyer_seller_on_platform' => 1])->assertForbidden();
        $this->assertFalse(Settings::buyerSellerPaymentsOnPlatform());
    }
}
