<?php

namespace Tests\Feature;

use App\Enums\DemonstrationType;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The official SQLiGuard logo (P6-1): the supplied file is used unchanged,
 * the compact mark is a pixel-exact crop of it, and pages use the shared
 * brand components.
 */
class BrandingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string LOGO = 'images/branding/sqliguard-logo.png';

    private const string MARK = 'images/branding/sqliguard-mark.png';

    private const string ALT = 'SQLiGuard — Web Input Security Demonstrator';

    /**
     * SHA-256 of the official logo exactly as supplied.
     */
    private const string LOGO_SHA256 = 'b149762322a6b47f48e9c55b14ea04dc1cc0fdb27efe1952ee41d3b00081a409';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_the_official_logo_file_is_unchanged_and_square(): void
    {
        $path = public_path(self::LOGO);

        $this->assertFileExists($path);
        $this->assertSame(self::LOGO_SHA256, hash_file('sha256', $path), 'The official logo must not be modified.');
        $size = getimagesize($path);
        $this->assertSame([300, 300, 'image/png'], [$size[0], $size[1], $size['mime']]);
    }

    public function test_the_compact_mark_is_a_pixel_exact_crop_of_the_official_logo(): void
    {
        if (! function_exists('imagecreatefrompng')) {
            $this->markTestSkipped('The GD extension is not available.');
        }

        $logo = imagecreatefrompng(public_path(self::LOGO));
        $mark = imagecreatefrompng(public_path(self::MARK));

        $this->assertSame([168, 168], [imagesx($mark), imagesy($mark)]);

        $differences = 0;
        for ($y = 0; $y < 168; $y++) {
            for ($x = 0; $x < 168; $x++) {
                $differences += imagecolorat($logo, $x + 66, $y + 31) === imagecolorat($mark, $x, $y) ? 0 : 1;
            }
        }

        $this->assertSame(0, $differences, 'The mark must be copied from the logo without any change.');
    }

    public function test_the_home_page_shows_the_full_logo_and_the_product_introduction(): void
    {
        $response = $this->get(route('home'))->assertOk();

        $response->assertSee('<img src="'.asset(self::LOGO).'" width="300" height="300"', false)
            ->assertSee('alt="'.self::ALT.'"', false)
            ->assertSee('See how SQL injection works, and how <span>parameterized queries</span> stop it.', false)
            ->assertSee('href="'.route('login').'" class="btn btn-primary btn-lg">Log in</a>', false)
            ->assertSeeInOrder(['Vulnerable Mode', 'Intentionally unsafe', 'Secure Mode', 'Parameterized'])
            ->assertSeeInOrder(['Tautology-Based Login', 'UNION-Based Product Search', 'Comment-Based Document Retrieval']);

        foreach (DemonstrationType::cases() as $type) {
            $response->assertSee($type->demonstration()->title());
        }
    }

    public function test_layouts_use_the_mark_for_the_favicon_navigation_and_footer(): void
    {
        $content = $this->get(route('home'))->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="icon" type="image/png" href="'.asset(self::MARK).'">', $content);
        // In the navigation and footer the mark sits next to the name, so it is decorative.
        $this->assertSame(2, preg_match_all('~src="'.preg_quote(asset(self::MARK), '~').'" width="168" height="168" class="sg-brand-mark"\s+alt=""~', $content));
        $this->assertStringContainsString('<strong>'.config('app.name').'</strong>', $content);
    }

    public function test_error_pages_carry_the_brand_without_the_authenticated_layout(): void
    {
        $this->get('/no-such-page-p6-1')
            ->assertNotFound()
            ->assertSee('<link rel="icon" type="image/png" href="'.asset(self::MARK).'">', false)
            ->assertSee('alt="'.self::ALT.'"', false)
            ->assertDontSee('Administration');
    }

    public function test_the_administrator_dashboard_groups_the_existing_administrator_features(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $response = $this->get(route('admin.dashboard'))->assertOk();

        $response->assertSee('alt="'.self::ALT.'"', false)
            ->assertSeeInOrder(['Teaching lab', 'Demonstrations', 'Lab Controls', 'Administration', 'Accounts', 'All Comparison History', 'My Comparison History'], false);

        foreach (['demonstrations.index', 'admin.lab-controls.show', 'admin.users.index', 'admin.history.index', 'history.index'] as $route) {
            $response->assertSee('href="'.route($route).'"', false);
        }
    }

    public function test_the_student_dashboard_offers_only_student_features(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get(route('student.dashboard'))->assertOk();

        $response->assertSee('href="'.route('demonstrations.index').'" class="btn btn-primary', false)
            ->assertSee('href="'.route('history.index').'" class="btn btn-outline-primary', false)
            ->assertDontSee('Your personal test history will be added in a later phase.');

        foreach (['admin.lab-controls.show', 'admin.users.index', 'admin.history.index'] as $route) {
            $response->assertDontSee('href="'.route($route).'"', false);
        }
    }
}
