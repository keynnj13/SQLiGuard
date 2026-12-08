<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shared layout (P6-0): skip link, main landmark, Administration menu,
 * current-page indicators and the shared page header.
 */
class LayoutNavigationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SKIP_LINK = '<a class="visually-hidden-focusable sg-skip-link" href="#main-content">Skip to main content</a>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return [
            'guest' => ['guest'],
            'student' => ['student'],
            'administrator' => ['administrator'],
        ];
    }

    private function signIn(string $role): void
    {
        if ($role === 'student') {
            $this->actingAs(User::factory()->create());
        } elseif ($role === 'administrator') {
            $this->actingAs(User::factory()->administrator()->create());
        }
    }

    #[DataProvider('roles')]
    public function test_the_skip_link_comes_first_and_targets_the_main_landmark(string $role): void
    {
        $this->signIn($role);

        $this->get($role === 'guest' ? route('home') : route('demonstrations.index'))
            ->assertSuccessful()
            ->assertSeeInOrder([self::SKIP_LINK, '<header>', '<nav class="navbar', '<main id="main-content"'], false)
            ->assertSee('aria-label="Main"', false);
    }

    public function test_guests_see_no_administration_menu(): void
    {
        $content = $this->get(route('login'))
            ->assertOk()
            ->assertSee('>Home</a>', false)
            ->assertDontSee('Administration')
            ->assertDontSee(route('admin.lab-controls.show'))
            ->getContent();

        $this->assertMatchesRegularExpression('~aria-current="page"\s+href="'.preg_quote(route('login'), '~').'">Log in</a>~', $content);
    }

    public function test_students_see_their_links_but_no_administration_destinations(): void
    {
        $this->signIn('student');

        $response = $this->get(route('history.index'))->assertOk();

        $response->assertSee('>Dashboard</a>', false)
            ->assertSee('>Demonstrations</a>', false)
            ->assertSee('>History</a>', false)
            ->assertDontSee('Administration')
            ->assertDontSee('>All History</a>', false)
            ->assertDontSee('>Lab Controls</a>', false)
            ->assertDontSee('>Accounts</a>', false);

        foreach (['admin.history.index', 'admin.lab-controls.show', 'admin.users.index'] as $route) {
            $response->assertDontSee('href="'.route($route).'"', false);
        }
    }

    public function test_administrators_reach_the_administration_destinations_from_one_menu(): void
    {
        $this->signIn('administrator');

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('id="administrationMenu"', false)
            ->assertSee('data-bs-toggle="dropdown" aria-expanded="false"', false)
            ->assertSee('aria-labelledby="administrationMenu"', false)
            ->assertSeeInOrder(['Administration', '>All History</a>', '>Lab Controls</a>', '>Accounts</a>'], false)
            ->assertDontSee('(current section)');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function administrationPages(): array
    {
        return [
            'all history' => ['admin.history.index', 'All History'],
            'lab controls' => ['admin.lab-controls.show', 'Lab Controls'],
            'accounts' => ['admin.users.index', 'Accounts'],
        ];
    }

    /**
     * Each Administration page, opened by each role that may open it.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function administrationPagesByRole(): array
    {
        $pages = [];

        foreach (['administrator', 'super admin'] as $role) {
            foreach (self::administrationPages() as $name => [$route, $label]) {
                $pages["{$role}: {$name}"] = [$role, $route, $label];
            }
        }

        return $pages;
    }

    #[DataProvider('administrationPagesByRole')]
    public function test_the_current_administration_page_is_marked(string $role, string $route, string $label): void
    {
        $this->actingAs($role === 'super admin' ? User::factory()->superAdministrator()->create() : User::factory()->administrator()->create());

        $content = $this->get(route($route))->assertOk()->getContent();

        $this->assertStringContainsString('<span class="visually-hidden">(current section)</span>', $content);
        $this->assertSame(1, substr_count($content, 'aria-current="page"'), 'Exactly one link is the current page.');
        $this->assertMatchesRegularExpression(
            '~<a class="dropdown-item\s+active\s*"\s+aria-current="page"\s+href="'.preg_quote(route($route), '~').'">'.$label.'</a>~',
            $content,
        );
    }

    public function test_a_top_level_page_is_marked_without_marking_administration(): void
    {
        $this->signIn('administrator');

        $content = $this->get(route('history.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~aria-current="page"\s+href="'.preg_quote(route('history.index'), '~').'">History</a>~', $content);
        $this->assertStringNotContainsString('(current section)', $content);
        $this->assertSame(1, substr_count($content, 'aria-current="page"'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pagesWithHeaders(): array
    {
        return [
            'administrator dashboard' => ['admin.dashboard', 'Administrator dashboard'],
            'lab controls' => ['admin.lab-controls.show', 'Lab Controls'],
            'accounts' => ['admin.users.index', 'Accounts'],
            'create account' => ['admin.users.create', 'Create account'],
            'all history' => ['admin.history.index', 'All Comparison History'],
            'my history' => ['history.index', 'My Comparison History'],
            'demonstrations' => ['demonstrations.index', 'SQL injection demonstrations'],
        ];
    }

    #[DataProvider('pagesWithHeaders')]
    public function test_each_page_has_one_h1_in_the_shared_page_header(string $route, string $title): void
    {
        $this->signIn('administrator');

        $content = $this->get(route($route))->assertOk()->getContent();

        $this->assertSame(1, substr_count($content, '<h1'), 'A page has exactly one h1.');
        $this->assertMatchesRegularExpression('~<div class="sg-page-header">\s*<div class="sg-page-header__text">\s*<h1 class="h3 mb-[01]">'.preg_quote($title, '~').'</h1>~', $content);
    }

    public function test_the_student_dashboard_header_escapes_the_name_in_its_description(): void
    {
        $this->actingAs(User::factory()->create(['name' => '<b>Fictional Student</b>']));

        $this->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('<h1 class="h3 mb-1">Student/Tester dashboard</h1>', false)
            ->assertSee('<p class="sg-page-header__description">Welcome, &lt;b&gt;Fictional Student&lt;/b&gt;.</p>', false)
            ->assertDontSee('<b>Fictional Student</b>', false);
    }

    public function test_account_statuses_use_the_shared_status_badge(): void
    {
        $this->signIn('administrator');
        User::factory()->inactive()->create();

        $this->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('<span class="badge text-bg-success">Active</span>', false)
            ->assertSee('<span class="badge text-bg-danger">Inactive</span>', false);
    }
}
