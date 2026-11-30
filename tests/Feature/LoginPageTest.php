<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The redesigned login page (P6-1). Authentication itself is covered by
 * Http/Controllers/Auth/LoginControllerTest; this checks the page only and
 * never uses a real account.
 */
class LoginPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_the_branding_panel_shows_the_framed_logo_and_the_approved_copy(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<span class="sg-brand-frame">', false)
            ->assertSee('alt="SQLiGuard — Web Input Security Demonstrator"', false)
            ->assertSeeInOrder([
                'Know how SQL injection works. Understand how to prevent it.',
                'Explore the difference between vulnerable SQL queries and secure parameterized queries through controlled,',
                'Compare vulnerable and parameterized queries.',
                'Explore SQL injection in a controlled laboratory.',
                'Understand how secure query construction protects data.',
            ]);
    }

    public function test_the_form_keeps_the_existing_authentication_contract(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<h1 id="login-heading" class="mb-2">Welcome back</h1>', false)
            ->assertSee('action="'.route('login.store').'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('<label for="email" class="form-label">Email address</label>', false)
            ->assertSee('type="email" id="email" name="email"', false)
            ->assertSee('autocomplete="username"', false)
            ->assertSee('<label for="password" class="form-label">Password</label>', false)
            ->assertSee('type="password" id="password" name="password"', false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('<button type="submit" class="btn btn-primary btn-lg w-100">Log in</button>', false)
            ->assertSee('There is no self-registration.')
            // No invented registration, recovery or remember-me features.
            ->assertDontSee('Register')
            ->assertDontSee('Forgot')
            ->assertDontSee('name="remember"', false);
    }

    public function test_the_password_toggle_is_an_accessible_progressive_enhancement(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<button type="button" class="sg-password-toggle" data-password-toggle="password"', false)
            ->assertSee('aria-controls="password" aria-pressed="false" hidden>Show<span class="visually-hidden"> password</span></button>', false);
    }

    public function test_validation_errors_are_associated_with_their_fields(): void
    {
        $this->followingRedirects()
            ->from(route('login'))
            ->post(route('login.store'), ['email' => '', 'password' => ''])
            ->assertOk()
            ->assertSee('aria-describedby="email-error" aria-invalid="true"', false)
            ->assertSee('<div id="email-error" class="invalid-feedback">', false)
            ->assertSee('aria-describedby="password-error" aria-invalid="true"', false)
            ->assertSee('<div id="password-error" class="invalid-feedback">', false);
    }

    public function test_a_failed_login_keeps_the_generic_message_on_the_email_field(): void
    {
        $this->followingRedirects()
            ->from(route('login'))
            ->post(route('login.store'), ['email' => 'nobody@example.test', 'password' => 'not-a-real-password'])
            ->assertOk()
            ->assertSee('<div id="email-error" class="invalid-feedback">These credentials do not match our records.</div>', false)
            ->assertSee('value="nobody@example.test"', false)
            ->assertDontSee('not-a-real-password');
    }
}
