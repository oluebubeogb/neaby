<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use App\Support\ReturnTo;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * "Continue with Google" for sign-in and sign-up.
 *  - Known Google account → sign in.
 *  - Existing neaby account with the same (Google-verified) email → link it and sign in.
 *  - Otherwise → create a verified account with a generated @username.
 */
class GoogleController extends Controller
{
    public static function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function redirect(Request $request): SymfonyRedirect|RedirectResponse
    {
        abort_unless(self::enabled(), 404);
        ReturnTo::remember($request);

        return Socialite::driver('google')->redirectUrl($this->callbackUrl())->scopes(['openid', 'email', 'profile'])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(self::enabled(), 404);
        if ($request->filled('error')) {
            return redirect()->route('login')->with('error', 'Google sign-in was cancelled.');
        }

        try {
            $google = Socialite::driver('google')->redirectUrl($this->callbackUrl())->user();
        } catch (Throwable $e) {
            Log::warning('Google sign-in failed', ['error' => $e->getMessage()]);

            return redirect()->route('login')->with('error', 'We couldn’t sign you in with Google. Please try again.');
        }

        $email = Str::lower(trim((string) $google->getEmail()));
        $verified = (bool) (($google->user['email_verified'] ?? $google->user['verified_email'] ?? false));
        if ($email === '' || ! $verified) {
            return redirect()->route('login')->with('error', 'Your Google account needs a verified email address to use neaby.');
        }

        $googleId = (string) $google->getId();
        $user = User::query()->where('google_id', $googleId)->first()
            ?? User::query()->whereRaw('lower(email) = ?', [$email])->first();
        $created = false;

        if ($user && $user->isSuspended()) {
            return redirect()->route('login')->with('error', 'This account is suspended.');
        }

        if ($user) {
            // Link by email: Google has verified the address, so it's safe to attach.
            $changes = [];
            if (! $user->google_id) {
                $changes['google_id'] = $googleId;
            }
            if (! $user->email_verified_at) {
                $changes['email_verified_at'] = now();
            }
            if ($changes) {
                $user->forceFill($changes)->save();
                if (isset($changes['google_id'])) {
                    AuditLog::create(['actor_id' => $user->id, 'action' => 'auth.google_linked', 'subject_type' => User::class, 'subject_id' => $user->id]);
                }
            }
        } else {
            $user = new User([
                'name' => Str::limit(trim((string) ($google->getName() ?: Str::before($email, '@'))), 255, ''),
                'username' => self::uniqueUsername($google->getNickname() ?: Str::before($email, '@'), $google->getName()),
                'email' => $email,
                'password' => null,
            ]);
            $user->forceFill(['google_id' => $googleId, 'email_verified_at' => now()])->save();
            $created = true;
            event(new Registered($user)); // already verified → no verification email is sent
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->to(ReturnTo::afterAuth($request))
            ->with('success', $created ? 'Welcome to neaby! Your account is ready.' : 'Signed in with Google.');
    }

    /** neaby handle from the Google email / name: lowercase a-z0-9_, 3–24 chars, not reserved, unique. */
    public static function uniqueUsername(?string ...$candidates): string
    {
        $base = '';
        foreach ($candidates as $c) {
            $base = substr(trim((string) preg_replace('/_+/', '_', preg_replace('/[^a-z0-9_]/', '', str_replace(['.', '-', ' '], '_', Str::lower(Str::ascii((string) $c))))), '_'), 0, 18);
            if (strlen($base) >= 3) {
                break;
            }
        }
        if (strlen($base) < 3) {
            $base = 'shopper';
        }
        $name = $base;
        $i = 0;
        while (in_array($name, Store::RESERVED_SLUGS, true) || User::query()->where('username', $name)->exists()) {
            $name = substr($base, 0, 18).'_'.(++$i < 50 ? $i : Str::lower(Str::random(4)));
        }

        return $name;
    }

    private function callbackUrl(): string
    {
        $uri = (string) config('services.google.redirect');

        return Str::startsWith($uri, ['http://', 'https://']) ? $uri : url($uri ?: '/auth/google/callback');
    }
}
