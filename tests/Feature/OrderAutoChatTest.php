<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\Commerce\CheckoutService;
use App\Services\Messaging\OrderChat;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrderAutoChatTest extends TestCase
{
    use RefreshDatabase;

    private array $checkout = ['delivery_method' => 'delivery', 'contact_name' => 'Ada', 'contact_phone' => '08031234567', 'address' => '1 Allen Ave', 'city' => 'Ikeja', 'state' => 'Lagos'];

    private function listing(string $title, int $priceNaira = 3000): Product
    {
        $seller = User::factory()->create();
        $store = new Store(['name' => 'Shop '.$seller->id, 'slug' => 'shop-'.$seller->id, 'city' => 'Aba', 'state' => 'Abia']);
        $store->user_id = $seller->id;
        $store->save();
        $p = new Product([]);
        $p->forceFill([
            'store_id' => $store->id, 'user_id' => $seller->id, 'title' => $title, 'slug' => str()->slug($title).'-'.$store->id,
            'description' => 'Nice', 'price_minor' => $priceNaira * 100, 'quantity' => 9, 'status' => 'published',
            'published_at' => now(), 'checkout_enabled' => true, 'pickup_available' => true, 'delivery_fee_minor' => 50000,
        ])->save();

        return $p;
    }

    public function test_off_platform_order_sends_a_real_message_to_the_vendor_and_redirects_into_the_chat(): void
    {
        $buyer = User::factory()->create();
        $p = $this->listing('Plain cotton tees');
        app(CheckoutService::class)->add($buyer, $p, 2);

        $res = $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout);
        $order = Order::query()->firstOrFail();
        $c = Conversation::query()->firstOrFail();
        $res->assertRedirect(route('messages.show', $c->id));

        $m = Message::query()->sole();
        $this->assertSame($order->chat_message_id, $m->id);
        $this->assertSame($c->id, $order->conversation_id);
        $this->assertSame($buyer->id, $m->sender_id, 'sent on behalf of the buyer');
        $this->assertSame('order', $m->type);
        $this->assertTrue($m->meta['auto']);
        $this->assertSame($order->number, $m->meta['number']);
        $this->assertSame([['title' => 'Plain cotton tees', 'quantity' => 2, 'options' => null, 'line_total' => '₦6,000']], $m->meta['items']);
        $this->assertSame('₦6,500', $m->meta['total']);
        $this->assertSame('delivery', $m->meta['method']);
        $this->assertSame('off_platform', $m->meta['payment']);
        $this->assertStringContainsString($order->number, $m->body);
        $this->assertStringContainsString(route('orders.show', $order), $m->body);
        $this->assertTrue($c->involves($buyer) && $c->involves($p->store->owner ?? User::find($p->user_id)));
        $this->assertSame('order', $c->context_type);

        // Vendor: unread badge (the usual new-message notification) + sees it as a delivered message.
        $seller = User::find($p->user_id);
        $this->assertSame(1, Conversation::unreadCount($seller));
        $this->assertSame(0, Conversation::unreadCount($buyer));
        $this->actingAs($seller)->getJson(route('messages.feed', $c))
            ->assertOk()->assertJsonPath('messages.0.type', 'order')->assertJsonPath('messages.0.mine', false)
            ->assertJsonPath('messages.0.order_url', route('sell.orders.show', $order));
        $this->actingAs($buyer)->getJson(route('messages.feed', $c))
            ->assertJsonPath('messages.0.mine', true)->assertJsonPath('messages.0.order_url', route('orders.show', $order));

        // Order page offers the chat (no draft to send).
        $this->get(route('orders.show', $order))->assertInertia(fn (Assert $a) => $a->where('order.chat_url', route('messages.show', $c->id)));
    }

    public function test_it_is_idempotent(): void
    {
        $buyer = User::factory()->create();
        $p = $this->listing('Tees');
        app(CheckoutService::class)->add($buyer, $p, 1);
        $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout);
        $order = Order::query()->firstOrFail();

        $again = app(OrderChat::class)->post($order);
        app(OrderChat::class)->post($order->fresh());
        $this->assertSame($order->fresh()->chat_message_id, $again->id);
        $this->assertSame(1, Message::query()->count());

        // A refresh of the chat / order page doesn't post anything either.
        $this->get(route('orders.show', $order))->assertOk();
        $this->get(route('messages.show', $order->conversation_id))->assertOk();
        $this->assertSame(1, Message::query()->count());
    }

    public function test_multi_vendor_cart_sends_one_thread_per_vendor(): void
    {
        $buyer = User::factory()->create();
        $a = $this->listing('Tees');
        $b = $this->listing('Sandals');
        app(CheckoutService::class)->add($buyer, $a, 1);
        app(CheckoutService::class)->add($buyer, $b, 3);

        $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout)->assertRedirect(route('orders.index'));

        $this->assertSame(2, Order::query()->count());
        $this->assertSame(2, Conversation::query()->count());
        $this->assertSame(2, Message::query()->where('type', 'order')->count());
        foreach (Order::all() as $order) {
            $msg = Message::query()->find($order->chat_message_id);
            $this->assertSame($order->number, $msg->meta['number']);
            $this->assertCount(1, $msg->meta['items']);
            $this->assertTrue(Conversation::find($order->conversation_id)->involves(User::find($order->seller_id)));
            $this->assertSame(1, Conversation::unreadCount(User::find($order->seller_id)));
        }
    }

    public function test_reuses_an_existing_thread_between_buyer_and_vendor(): void
    {
        $buyer = User::factory()->create();
        $p = $this->listing('Tees');
        $seller = User::find($p->user_id);
        $existing = Conversation::between($buyer, $seller);
        $existing->messages()->create(['sender_id' => $buyer->id, 'type' => 'text', 'body' => 'Is this available?']);
        app(CheckoutService::class)->add($buyer, $p, 1);

        $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout)->assertRedirect(route('messages.show', $existing->id));
        $this->assertSame(1, Conversation::query()->count());
        $this->assertSame($existing->id, Order::query()->first()->conversation_id);
        $this->assertSame(2, $existing->messages()->count());
    }

    public function test_on_platform_order_sends_the_message_once_payment_is_confirmed(): void
    {
        Settings::set(Settings::BUYER_SELLER_PAYMENTS, true);
        $buyer = User::factory()->create();
        $p = $this->listing('Tees');
        app(CheckoutService::class)->add($buyer, $p, 1);

        $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout)->assertRedirectContains('/payments/fake/');
        $this->assertSame(0, Message::query()->count(), 'nothing is sent for an unpaid order');

        $tx = PaymentTransaction::query()->where('purpose', 'order')->firstOrFail();
        $this->post(route('payments.fake.complete', $tx->reference), ['outcome' => 'paid']);
        $this->get(route('payments.return', ['paymentReference' => $tx->reference]));
        $this->get(route('payments.return', ['paymentReference' => $tx->reference])); // replay

        $order = Order::query()->firstOrFail();
        $this->assertSame('paid', $order->status);
        $m = Message::query()->sole();
        $this->assertSame('paid', $m->meta['payment']);
        $this->assertSame($buyer->id, $m->sender_id);
        $this->assertSame(1, Conversation::unreadCount(User::find($p->user_id)));
        $this->get(route('orders.show', $order))->assertInertia(fn (Assert $a) => $a->where('order.chat_url', route('messages.show', $order->conversation_id)));
    }

    public function test_failed_on_platform_payment_sends_nothing(): void
    {
        Settings::set(Settings::BUYER_SELLER_PAYMENTS, true);
        $buyer = User::factory()->create();
        app(CheckoutService::class)->add($buyer, $this->listing('Tees'), 1);
        $this->actingAs($buyer)->post(route('checkout.place'), $this->checkout);
        $tx = PaymentTransaction::query()->where('purpose', 'order')->firstOrFail();
        $this->post(route('payments.fake.complete', $tx->reference), ['outcome' => 'failed']);
        $this->get(route('payments.return', ['paymentReference' => $tx->reference]));
        $this->assertSame(0, Message::query()->count());
    }
}
