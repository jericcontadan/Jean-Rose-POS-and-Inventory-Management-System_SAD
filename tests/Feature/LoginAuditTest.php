<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\UserAccount;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Item 24: failed logins and lockouts are saved in the audit log (username tried, never the password).
// Item 27: a login page left open while another tab logged in or out does not say "session expired".
class LoginAuditTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private function failedRows(UserAccount $user)
    {
        return AuditLog::where('user_id', $user->user_id)->where('action_type', 'LOGIN')
            ->where('details', 'like', 'Failed login%')->orderBy('audit_log_id')->get();
    }

    private function clearTries(string $username): void
    {
        RateLimiter::clear(Str::lower($username).'|127.0.0.1');
    }

    public function test_wrong_password_is_saved_without_the_password(): void
    {
        $owner = $this->makeUser('OWNER');
        $this->clearTries($owner->username);

        $this->post('/login', ['username' => $owner->username, 'password' => 'MySecretTry99']);

        $row = $this->failedRows($owner)->sole();
        $this->assertSame('Failed login (wrong password)', $row->details);
        $this->assertSame('SALES', $row->module);
        $this->assertSame(0, AuditLog::where('details', 'like', '%MySecretTry99%')->count()); // never the password
    }

    public function test_inactive_account_try_is_saved(): void
    {
        $cashier = $this->makeUser('CASHIER');
        $cashier->update(['is_active' => 0]);
        $this->clearTries($cashier->username);

        $this->post('/login', ['username' => $cashier->username, 'password' => 'secret123']);

        $this->assertSame('Failed login (inactive account)', $this->failedRows($cashier)->sole()->details);
    }

    public function test_the_fifth_wrong_try_saves_the_lockout_and_blocked_tries_are_not_saved_again(): void
    {
        $owner = $this->makeUser('OWNER');
        $this->clearTries($owner->username);

        for ($i = 0; $i < 7; $i++) { // 5 wrong tries, then 2 more during the lock
            $this->post('/login', ['username' => $owner->username, 'password' => 'wrong-pass']);
        }

        $rows = $this->failedRows($owner);
        $this->assertCount(5, $rows);
        $this->assertSame('Failed login (wrong password)', $rows[3]->details);
        $this->assertSame('Failed login (wrong password). Locked out for 60 seconds after 5 failed tries', $rows[4]->details);
    }

    public function test_unknown_username_goes_to_the_log_file_only(): void
    {
        $username = 'nobody_'.Str::random(8);
        $this->clearTries($username);
        $before = AuditLog::count();

        Log::shouldReceive('warning')->once()
            ->with('Failed login for an unknown username', ['username' => $username]);

        $this->post('/login', ['username' => $username, 'password' => 'whatever1']);

        $this->assertSame($before, AuditLog::count());
    }

    // ---------- Item 27 ----------

    public function test_old_login_form_asks_for_the_password_again_without_session_expired(): void
    {
        // Turn the CSRF check back on (Laravel skips it in tests), like ErrorPagesTest.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        // The form's token is old (another tab logged out, so the session got a new token).
        $this->post('/login', ['_token' => 'old-token', 'username' => 'cashier1', 'password' => 'secret123'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', 'Please enter your password again.')
            ->assertSessionHas('_old_input.username', 'cashier1')
            ->assertSessionMissing('_old_input.password');

        $this->get(route('login'))
            ->assertSee('Please enter your password again.')
            ->assertDontSee('session expired');
    }

    public function test_login_page_refreshes_its_token_when_the_tab_is_opened_again(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('id="loginForm"', false)
            ->assertSee("addEventListener('visibilitychange', refreshToken)", false);
    }
}
