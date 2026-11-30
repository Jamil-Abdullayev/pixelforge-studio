<?php

namespace Tests\Feature\Admin;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create()->forceFill(['is_admin' => true]);
    }

    private function succeeded(User $user, string $completedAt, int $providerCost): Generation
    {
        return Generation::factory()->queued()->for($user)->create([
            'status' => GenerationStatus::Succeeded,
            'provider_cost' => $providerCost,
            'charge' => intdiv($providerCost * 125, 100),
            'completed_at' => $completedAt,
        ]);
    }

    /**
     * @param  array<string, string>  $costByDay
     */
    private function fakeUsage(array $costByDay): void
    {
        Http::fake(['pixelforge.test/v1/usage*' => Http::response([
            'object' => 'usage',
            'data' => collect($costByDay)->map(fn (string $cost, string $date): array => [
                'date' => $date,
                'generations' => 1,
                'cost_usd' => $cost,
            ])->values()->all(),
        ])]);
    }

    public function test_only_admins_can_open_the_report(): void
    {
        $this->get('/admin/report')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
    }

    public function test_it_shows_spend_cost_and_profit_per_day_and_per_user(): void
    {
        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $this->succeeded($alice, '2026-11-30 09:00:00', 100_000_000);
        $this->succeeded($alice, '2026-11-30 23:59:59', 40_000_000);
        $this->succeeded($bob, '2026-11-30 12:00:00', 60_000_000);
        $this->succeeded($bob, '2026-12-01 00:00:00', 20_000_000);
        // Failed generations are free and must not appear.
        Generation::factory()->for($bob)->create(['status' => GenerationStatus::Failed, 'completed_at' => '2026-11-30 10:00:00']);

        $this->fakeUsage(['2026-11-30' => '0.200000000', '2026-12-01' => '0.020000000']);

        $this->actingAs($this->admin())
            ->get('/admin/report?from=2026-11-30&to=2026-12-01')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/Report')
                ->where('pixelforge_available', true)
                ->where('totals.generations', 4)
                ->where('totals.provider_cost', '0.220000000')
                ->where('totals.charged', '0.275000000')
                ->where('totals.profit', '0.055000000')
                // Newest day first.
                ->where('days.0.date', '2026-12-01')
                ->where('days.0.provider_cost', '0.020000000')
                ->where('days.0.matches_pixelforge', true)
                ->where('days.1.date', '2026-11-30')
                ->where('days.1.generations', 3)
                ->where('days.1.provider_cost', '0.200000000')
                ->where('days.1.reported_provider_cost', '0.200000000')
                ->where('days.1.matches_pixelforge', true)
                ->has('days.1.users', 2)
                ->where('days.1.users.0.name', 'Alice')
                ->where('days.1.users.0.charged', '0.175000000')
                ->where('days.1.users.0.profit', '0.035000000')
                ->where('days.1.users.1.name', 'Bob')
                ->where('days.1.users.1.provider_cost', '0.060000000'));
    }

    public function test_it_flags_a_day_whose_cost_differs_from_what_pixelforge_reports(): void
    {
        $this->succeeded(User::factory()->create(), '2026-11-30 09:00:00', 100_000_000);
        $this->fakeUsage(['2026-11-30' => '0.150000000']);

        $this->actingAs($this->admin())
            ->get('/admin/report?from=2026-11-30&to=2026-11-30')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('days.0.provider_cost', '0.100000000')
                ->where('days.0.reported_provider_cost', '0.150000000')
                ->where('days.0.matches_pixelforge', false));
    }

    public function test_it_still_renders_when_pixelforge_cannot_be_reached(): void
    {
        $this->succeeded(User::factory()->create(), '2026-11-30 09:00:00', 100_000_000);
        Http::fake(['*' => Http::response(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)]);

        $this->actingAs($this->admin())
            ->get('/admin/report?from=2026-11-30&to=2026-11-30')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pixelforge_available', false)
                ->where('days.0.provider_cost', '0.100000000')
                ->where('days.0.matches_pixelforge', null));
    }
}
