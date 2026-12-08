<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{Role, string}>
     */
    public static function roleLandingPages(): array
    {
        return [
            'super admin' => [Role::SuperAdministrator, '/platform/dashboard'],
            'administrator' => [Role::Administrator, '/admin/dashboard'],
            'student' => [Role::Student, '/student/dashboard'],
        ];
    }

    #[DataProvider('roleLandingPages')]
    public function test_dashboard_redirects_to_the_landing_page_for_the_role(Role $role, string $landingPath): void
    {
        $user = User::factory()->create(['role' => $role]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertRedirect($landingPath);
    }

    #[DataProvider('roleLandingPages')]
    public function test_logging_in_lands_each_role_on_its_own_dashboard(Role $role, string $landingPath): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['role' => $role, 'password' => 'Valid-Lab-Pass-42!']);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'Valid-Lab-Pass-42!'])
            ->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertRedirect($landingPath);
        $this->get($landingPath)->assertOk();
    }
}
