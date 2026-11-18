<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinanceResetCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        DB::table('wallets')->insert([
            'user_id' => $user->id,
            'wallet_type' => 'customer',
            'balance' => 500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_force_alone_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('finance:reset', ['--force' => true])
            ->expectsOutputToContain('Refusing to run finance:reset in production')
            ->assertFailed();

        $this->assertSame(1, DB::table('wallets')->count());
    }

    public function test_production_requires_an_interactive_confirmation(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('finance:reset', ['--force' => true, '--allow-production' => true, '--no-interaction' => true])
            ->expectsOutputToContain('without an interactive confirmation')
            ->assertFailed();

        $this->assertSame(1, DB::table('wallets')->count());
    }

    public function test_production_aborts_when_database_name_does_not_match(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('finance:reset', ['--allow-production' => true])
            ->expectsQuestion($this->productionPrompt(), 'wrong-database')
            ->expectsOutputToContain('Confirmation did not match')
            ->assertFailed();

        $this->assertSame(1, DB::table('wallets')->count());
    }

    public function test_production_runs_with_flag_and_matching_confirmation(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('finance:reset', ['--allow-production' => true])
            ->expectsQuestion($this->productionPrompt(), DB::connection()->getDatabaseName())
            ->assertSuccessful();

        $this->assertSame(0, DB::table('wallets')->count());
    }

    public function test_non_production_force_still_resets(): void
    {
        $this->artisan('finance:reset', ['--force' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('wallets')->count());
    }

    private function productionPrompt(): string
    {
        $database = DB::connection()->getDatabaseName();

        return "PRODUCTION: this permanently deletes all order/ride/finance data and zeroes every wallet. Type the database name [{$database}] to continue";
    }
}
