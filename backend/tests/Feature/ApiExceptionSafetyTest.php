<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\API\BaseController;
use App\Models\Order;
use App\Models\SosIncident;
use App\Models\User;
use App\Services\AiRecommendationService;
use App\Services\OrderService;
use App\Support\SafeExceptionMessage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class ApiExceptionSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const SQL_LEAK = 'SQLSTATE[42S02]: Base table or view not found: secret_table';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('api')->prefix('api/__exception-test')->group(function () {
            Route::get('/server-error/{kind}', [ExceptionSafetyProbeController::class, 'serverErrorFor']);
            Route::get('/client-error/{kind}', [ExceptionSafetyProbeController::class, 'clientErrorFor']);
            Route::get('/uncaught', fn () => throw new RuntimeException(self::SQL_LEAK));
            Route::get('/missing-model/{sosIncident}', fn (SosIncident $sosIncident) => $sosIncident);
        });
    }

    public function test_real_controller_catch_all_hides_database_errors_and_reports_them(): void
    {
        Exceptions::fake();

        $this->mock(AiRecommendationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getReplenishmentSuggestions')->andThrow(self::queryException());
        });

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);

        $response = $this->getJson('/api/v1/ai/grocery/predictions');

        $response->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Something went wrong. Please try again later.');
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('secret_table', $response->getContent());

        Exceptions::assertReported(QueryException::class);
    }

    public function test_server_error_helper_hides_vendor_and_engine_exceptions(): void
    {
        foreach (['query', 'vendor-runtime', 'type-error'] as $kind) {
            $response = $this->getJson("/api/__exception-test/server-error/{$kind}");

            $response->assertStatus(500)->assertJsonPath('message', 'Something went wrong. Please try again later.');
            $this->assertStringNotContainsString('secret_table', $response->getContent(), $kind);
            $this->assertStringNotContainsString('/var/www', $response->getContent(), $kind);
        }
    }

    public function test_intentional_domain_exception_messages_are_kept(): void
    {
        $this->getJson('/api/__exception-test/server-error/domain')
            ->assertStatus(500)
            ->assertJsonPath('message', 'Only 2 left in stock.');

        $this->getJson('/api/__exception-test/client-error/domain')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only 2 left in stock.');
    }

    public function test_validation_exception_messages_are_user_facing_and_not_reported(): void
    {
        Exceptions::fake();

        $this->assertTrue(SafeExceptionMessage::isUserFacing(self::validationException()));
        $this->assertSame('The selected delivery address is invalid.', SafeExceptionMessage::for(self::validationException()));

        $this->getJson('/api/__exception-test/client-error/validation')
            ->assertStatus(422)
            ->assertJsonPath('message', 'The selected delivery address is invalid.');

        Exceptions::assertNotReported(ValidationException::class);
    }

    public function test_reorder_returns_validation_errors_instead_of_a_generic_failure(): void
    {
        Exceptions::fake();

        $customer = User::factory()->create(['user_type' => 'customer']);
        $order = Order::create([
            'order_number' => 'ORD_REORDER1',
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
        ]);

        $this->mock(OrderService::class, function (MockInterface $mock) {
            $mock->shouldReceive('rebuildCartFromOrder')->andThrow(self::validationException());
        });

        Sanctum::actingAs($customer, ['*']);

        $this->postJson("/api/v1/orders/{$order->id}/reorder")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Validation failed')
            ->assertJsonPath('errors.address_id.0', 'The selected delivery address is invalid.');

        Exceptions::assertNothingReported();
    }

    public function test_client_error_helper_keeps_status_but_hides_unsafe_messages(): void
    {
        Exceptions::fake();

        $response = $this->getJson('/api/__exception-test/client-error/query');

        $response->assertStatus(422)->assertJsonPath('message', 'Something went wrong. Please try again later.');
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        Exceptions::assertReported(QueryException::class);
    }

    public function test_uncaught_exception_returns_generic_envelope_without_trace_when_debug_is_off(): void
    {
        $response = $this->getJson('/api/__exception-test/uncaught');

        $response->assertStatus(500)
            ->assertExactJson([
                'success' => false,
                'message' => 'Something went wrong. Please try again later.',
                'errors' => null,
            ]);
    }

    public function test_production_never_leaks_traces_even_with_debug_accidentally_on(): void
    {
        config(['app.debug' => true]);
        $this->app['env'] = 'production';

        $response = $this->getJson('/api/__exception-test/uncaught');

        $response->assertStatus(500)->assertJsonMissingPath('trace')->assertJsonMissingPath('file');
        $this->assertStringNotContainsString('secret_table', $response->getContent());
    }

    public function test_debug_mode_outside_production_still_shows_details_for_developers(): void
    {
        config(['app.debug' => true]);

        $this->getJson('/api/__exception-test/uncaught')
            ->assertStatus(500)
            ->assertJsonPath('message', self::SQL_LEAK);
    }

    public function test_route_model_binding_404_does_not_leak_model_class_names(): void
    {
        $response = $this->getJson('/api/__exception-test/missing-model/999999');

        $response->assertStatus(404)->assertJsonPath('message', 'The requested resource was not found.');
        $this->assertStringNotContainsString('App\\\\Models', $response->getContent());
    }

    public static function validationException(): ValidationException
    {
        return ValidationException::withMessages(['address_id' => ['The selected delivery address is invalid.']]);
    }

    public static function queryException(): QueryException
    {
        return new QueryException('sqlite', 'select * from secret_table', [], new \PDOException(self::SQL_LEAK));
    }
}

/**
 * Minimal controller exercising the BaseController exception helpers.
 */
class ExceptionSafetyProbeController extends BaseController
{
    public function serverErrorFor(string $kind)
    {
        try {
            $this->throwFor($kind);
        } catch (\Throwable $e) {
            return $this->serverError($e);
        }
    }

    public function clientErrorFor(string $kind)
    {
        try {
            $this->throwFor($kind);
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }

    private function throwFor(string $kind): never
    {
        match ($kind) {
            'query' => throw ApiExceptionSafetyTest::queryException(),
            // Constructed outside app/ (like an SDK would), so it is not trusted.
            'vendor-runtime' => throw new RuntimeException('cURL error 6: could not resolve /var/www/secret_table'),
            'type-error' => throw new \TypeError('Argument #1 must be of type int, string given in /var/www/secret_table'),
            'domain' => throw new InsufficientStockException('Only 2 left in stock.'),
            'validation' => throw ApiExceptionSafetyTest::validationException(),
        };
    }
}
