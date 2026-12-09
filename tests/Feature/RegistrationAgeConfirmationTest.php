<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Signing up with the age checkbox off, which is how a site ships, and
 * with it on, which is what the Legal & Compliance screen turns it into.
 */
class RegistrationAgeConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name'                  => 'Frodo',
            'username'              => 'frodo',
            'email'                 => 'frodo@example.test',
            'password'              => 'one-ring-to-rule',
            'password_confirmation' => 'one-ring-to-rule',
        ], $overrides);
    }

    public function test_signup_succeeds_when_age_confirmation_is_off(): void
    {
        Setting::set('age_confirmation_required', false, 'boolean');

        $this->postJson('/register', $this->payload(['age_confirmed' => false]))
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['username' => 'frodo']);
    }

    public function test_signup_without_a_name_is_allowed(): void
    {
        Setting::set('age_confirmation_required', false, 'boolean');

        $payload = $this->payload();
        unset($payload['name']);

        $this->postJson('/register', $payload)->assertSuccessful();

        $this->assertNull(User::where('username', 'frodo')->value('name'));
    }

    public function test_signup_demands_the_checkbox_when_age_confirmation_is_on(): void
    {
        Setting::set('age_confirmation_required', true, 'boolean');
        Setting::set('age_minimum', 16, 'integer');

        $response = $this->postJson('/register', $this->payload(['age_confirmed' => false]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('age_confirmed');

        $this->assertStringContainsString(
            '16',
            $response->json('errors.age_confirmed.0'),
            'The error should name the minimum age the admin set.'
        );

        $this->assertDatabaseMissing('users', ['username' => 'frodo']);
    }

    public function test_signup_passes_with_the_checkbox_ticked(): void
    {
        Setting::set('age_confirmation_required', true, 'boolean');
        Setting::set('age_minimum', 16, 'integer');

        $this->postJson('/register', $this->payload(['age_confirmed' => true]))
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['username' => 'frodo']);
    }
}
