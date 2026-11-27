<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google' => ['client_id' => 'test-id', 'client_secret' => 'test-secret', 'redirect' => '/auth/google/callback']]);
    }

    private function fakeGoogle(string $id, string $email, string $name = 'Ada Obi', bool $verified = true): void
    {
        $google = (new SocialiteUser)->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified, 'name' => $name])
            ->map(['id' => $id, 'name' => $name, 'email' => $email, 'nickname' => null, 'avatar' => null]);
        $provider = Mockery::mock(\Laravel\Socialite\Two\GoogleProvider::class);
        $provider->shouldReceive('redirectUrl')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($google);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_button_flag_is_hidden_when_not_configured(): void
    {
        config(['services.google' => ['client_id' => null, 'client_secret' => null]]);
        $this->get(route('login'))->assertInertia(fn (Assert $p) => $p->where('features.googleAuth', false));
        $this->get('/auth/google')->assertNotFound();
        $this->get('/auth/google/callback')->assertNotFound();
    }

    public function test_button_flag_is_shown_when_configured_and_redirects_to_google(): void
    {
        $this->get(route('register'))->assertInertia(fn (Assert $p) => $p->where('features.googleAuth', true));
        $res = $this->get(route('auth.google'));
        $res->assertRedirect();
        $this->assertStringContainsString('accounts.google.com', $res->headers->get('Location'));
        $this->assertStringContainsString(urlencode(url('/auth/google/callback')), $res->headers->get('Location'));
    }

    public function test_callback_creates_a_new_verified_user(): void
    {
        $this->fakeGoogle('g-123', 'Ada.Obi@Gmail.com');
        $this->get(route('auth.google.callback', ['code' => 'x', 'state' => 'y']))->assertRedirect(route('home', absolute: false));

        $user = User::query()->where('email', 'ada.obi@gmail.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('g-123', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->getAuthPassword());
        $this->assertSame('ada_obi', $user->username);
        $this->assertSame('Ada Obi', $user->name);
    }

    public function test_callback_links_an_existing_account_by_email(): void
    {
        $existing = User::factory()->create(['email' => 'chi@example.com', 'username' => 'chi', 'email_verified_at' => null]);
        $this->fakeGoogle('g-999', 'CHI@example.com', 'Chi N');

        $this->get(route('auth.google.callback', ['code' => 'x']))->assertRedirect();

        $this->assertAuthenticatedAs($existing);
        $this->assertSame(1, User::query()->count(), 'no duplicate account');
        $existing->refresh();
        $this->assertSame('g-999', $existing->google_id);
        $this->assertNotNull($existing->email_verified_at);
        $this->assertNotNull($existing->getAuthPassword(), 'existing password is kept');
    }

    public function test_returning_google_user_signs_in_by_google_id(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com']);
        $user->forceFill(['google_id' => 'g-555'])->save();
        $this->fakeGoogle('g-555', 'new-address@example.com');

        $this->get(route('auth.google.callback', ['code' => 'x']))->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::query()->count());
    }

    public function test_unverified_google_email_is_refused(): void
    {
        $this->fakeGoogle('g-1', 'x@example.com', 'X', verified: false);
        $this->get(route('auth.google.callback', ['code' => 'x']))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_suspended_account_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'sus@example.com']);
        $user->forceFill(['suspended_at' => now()])->save();
        $this->fakeGoogle('g-2', 'sus@example.com');
        $this->get(route('auth.google.callback', ['code' => 'x']))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_cancelled_consent_returns_to_login(): void
    {
        $this->get(route('auth.google.callback', ['error' => 'access_denied']))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_google_only_user_can_set_a_password_without_a_current_one(): void
    {
        $this->fakeGoogle('g-7', 'pw@example.com');
        $this->get(route('auth.google.callback', ['code' => 'x']));
        $user = User::query()->firstOrFail();

        $this->from(route('profile.edit'))->put(route('password.update'), ['password' => 'a-Long-pass-123', 'password_confirmation' => 'a-Long-pass-123'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('a-Long-pass-123', $user->fresh()->password));
    }
}
