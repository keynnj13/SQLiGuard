<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The shared, user-safe HTTP error pages (P6-0). Test-only routes trigger
 * the statuses that no application route produces on demand; the routes are
 * registered in this test only.
 */
class ErrorPagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SECRET = 'P6-0-SECRET-DETAIL-4417';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Route::middleware('web')->group(function (): void {
            Route::get('/_p6-0-test/abort/{status}', fn (int $status) => abort($status, self::SECRET));
            Route::get('/_p6-0-test/exception', fn () => throw new RuntimeException(self::SECRET));
            Route::get('/_p6-0-test/query-exception', fn () => throw new QueryException(
                'pgsql',
                'select secret_column from secret_table where email = ?',
                ['fictional@example.test'],
                new PDOException('SQLSTATE[08006] host=db.internal.test password=hunter2-'.self::SECRET),
            ));
        });
    }

    private function assertSafeErrorPage(TestResponse $response, string $code, string $title): void
    {
        $content = $response->getContent();

        $response->assertSee('<title>'.$title.' · '.config('app.name').'</title>', false)
            ->assertSee('<p class="sg-error__code">Error '.$code.'</p>', false)
            ->assertSee('<h1 class="h3 mb-3">'.$title.'</h1>', false)
            ->assertSeeInOrder(['Skip to main content', '<main id="main-content"'], false)
            ->assertDontSee(self::SECRET)
            ->assertDontSee('Stack trace')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('vendor/laravel', false);

        $this->assertSame(1, substr_count($content, '<h1'), 'An error page has exactly one h1.');
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function statuses(): array
    {
        return [
            '403' => [403, 'Access denied', 'Your account does not have permission to view this page.'],
            '404' => [404, 'Page not found', 'The page you requested does not exist or is not available to your account.'],
            '419' => [419, 'Page expired', 'The form was open for too long or your session ended, so it was not submitted.'],
            '429' => [429, 'Too many requests', 'You sent too many requests in a short time. Wait a minute, then try again.'],
            '500' => [500, 'Server error', 'Something went wrong on the server, so your request could not be completed.'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_each_error_page_shows_fixed_text_and_never_the_abort_message(int $status, string $title, string $message): void
    {
        $response = $this->get('/_p6-0-test/abort/'.$status);

        $response->assertStatus($status)->assertSee($message);
        $this->assertSafeErrorPage($response, (string) $status, $title);
    }

    public function test_an_unknown_url_shows_the_not_found_page_with_a_way_home(): void
    {
        $response = $this->get('/no-such-page-p6-0');

        $response->assertNotFound()
            ->assertSee('href="'.route('home').'" class="btn btn-primary">Go to the home page</a>', false);
        $this->assertSafeErrorPage($response, '404', 'Page not found');
    }

    public function test_the_forbidden_page_offers_the_dashboard_to_a_signed_in_user(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get(route('admin.lab-controls.show'));

        $response->assertForbidden()
            ->assertSee('href="'.route('dashboard').'" class="btn btn-primary">Go to your dashboard</a>', false)
            ->assertDontSee('Administration');
        $this->assertSafeErrorPage($response, '403', 'Access denied');
    }

    public function test_the_forbidden_page_offers_login_to_a_guest(): void
    {
        $this->view('errors.403')
            ->assertSee('href="'.route('login').'" class="btn btn-primary">Log in</a>', false)
            ->assertDontSee('Go to your dashboard');
    }

    public function test_an_expired_form_shows_the_page_expired_page(): void
    {
        // CSRF is only enforced outside the test environment.
        $this->app->detectEnvironment(fn (): string => 'local');

        $response = $this->withSession(['_token' => 'p6-0-token'])
            ->post(route('login.store'), ['email' => 'fictional@example.test', 'password' => 'not-a-password', '_token' => 'stale-token']);

        $response->assertStatus(419);
        $this->assertSafeErrorPage($response, '419', 'Page expired');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serverErrors(): array
    {
        return [
            'runtime exception' => ['/_p6-0-test/exception'],
            'query exception' => ['/_p6-0-test/query-exception'],
        ];
    }

    #[DataProvider('serverErrors')]
    public function test_server_errors_never_reveal_exception_sql_or_connection_details(string $url): void
    {
        config(['app.debug' => false]);

        $response = $this->get($url);

        $response->assertInternalServerError()
            ->assertDontSee('RuntimeException')
            ->assertDontSee('QueryException')
            ->assertDontSee('secret_table')
            ->assertDontSee('fictional@example.test')
            ->assertDontSee('db.internal.test')
            ->assertDontSee('hunter2');
        $this->assertSafeErrorPage($response, '500', 'Server error');
    }

    public function test_the_server_error_page_does_not_read_the_database_or_show_the_lab_banner(): void
    {
        config(['app.debug' => false]);
        $this->app->detectEnvironment(fn (): string => 'local');
        $settingReads = 0;
        DB::listen(function (QueryExecuted $query) use (&$settingReads): void {
            if (str_contains($query->sql, 'lab_control_settings')) {
                $settingReads++;
            }
        });

        $this->get('/_p6-0-test/exception')
            ->assertInternalServerError()
            ->assertDontSee('Lab environment warning');

        $this->assertSame(0, $settingReads);
    }

    public function test_other_error_pages_keep_the_lab_warning_as_a_note_in_the_local_environment(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->get('/no-such-page-p6-0')
            ->assertNotFound()
            ->assertSee('role="note" aria-label="Lab environment warning"', false)
            ->assertDontSee('role="alert"', false);
    }
}
