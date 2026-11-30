<?php

namespace Tests\Feature\Generations;

use App\Billing\Wallet;
use App\Enums\GenerationStatus;
use App\Enums\LedgerEntryType;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class GenerationPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_merge([
            'prompt' => '12345678',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
        ], $overrides);
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get('/generations')->assertRedirect('/login');
        $this->post('/generations', $this->input())->assertRedirect('/login');
    }

    public function test_users_only_see_their_own_generations(): void
    {
        $user = $this->userWithCredits();
        Generation::factory()->for($user)->create(['prompt' => 'Mine']);
        Generation::factory()->create(['prompt' => 'Somebody else']);

        $this->actingAs($user)->get('/generations')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('generations/Index')
            ->has('generations.data', 1)
            ->where('generations.data.0.prompt', 'Mine')
            ->where('generations.data.0.estimated_charge', '0.068750000')
            ->where('generations.data.0.charge', null)
            ->where('wallet.balance', '5.000000000'));
    }

    public function test_the_estimate_shows_the_expected_and_the_maximum_price(): void
    {
        // 2 text + 1,100 output + 1,100 reasoning tokens = 0.05776 USD, plus 25% = 0.0722.
        // At most: 3 text + 1,100 output + 2,000 reasoning = 0.069015 USD, plus 25% = 0.08626875.
        $this->actingAs($this->userWithCredits())
            ->postJson('/generations/estimate', $this->input())
            ->assertOk()
            ->assertExactJson(['expected' => '0.072200000', 'maximum' => '0.086268750']);
    }

    public function test_reference_images_are_part_of_the_price(): void
    {
        $this->actingAs($this->userWithCredits())
            ->postJson('/generations/estimate', $this->input(['reference_images' => ['https://example.com/a.png']]))
            ->assertOk()
            // One reference image adds 765 x 0.00001 USD, plus 25% = 0.0095625.
            ->assertExactJson(['expected' => '0.081762500', 'maximum' => '0.095831250']);
    }

    public function test_submitting_saves_the_generation_with_its_estimate_and_queues_it(): void
    {
        Queue::fake();
        $user = $this->userWithCredits();

        $this->actingAs($user)->post('/generations', $this->input())->assertRedirect('/generations');

        $generation = $user->generations()->sole();

        $this->assertSame(GenerationStatus::Pending, $generation->status);
        $this->assertSame(72_200_000, $generation->estimated_charge);
        $this->assertSame(86_268_750, $generation->maximum_charge);
        // The most it can cost is reserved until it finishes.
        $this->assertSame(86_268_750, app(Wallet::class)->held($user));

        Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job): bool => $job->generationId === $generation->id);
    }

    public function test_a_user_who_cannot_afford_the_maximum_price_is_stopped(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->post('/generations', $this->input())->assertSessionHasErrors('prompt');

        $this->assertSame(0, Generation::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_credits_held_by_running_generations_cannot_be_spent_twice(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        // Enough for one generation, not for two.
        app(Wallet::class)->credit($user, 100_000_000, LedgerEntryType::Purchase);

        $this->actingAs($user)->post('/generations', $this->input())->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/generations', $this->input())->assertSessionHasErrors('prompt');

        $this->assertSame(1, Generation::query()->count());
    }

    public function test_invalid_input_is_rejected_before_anything_is_sent(): void
    {
        Queue::fake();

        $this->actingAs($this->userWithCredits())
            ->post('/generations', $this->input([
                'prompt' => '',
                'size' => '512x512',
                'quality' => 'ultra',
                'reference_images' => ['not-a-url'],
            ]))
            ->assertSessionHasErrors(['prompt', 'size', 'quality', 'reference_images.0']);

        Queue::assertNothingPushed();
    }

    public function test_at_most_four_reference_images_are_allowed(): void
    {
        $this->actingAs($this->userWithCredits())
            ->post('/generations', $this->input(['reference_images' => array_fill(0, 5, 'https://example.com/a.png')]))
            ->assertSessionHasErrors('reference_images');
    }

    public function test_buying_credits_adds_them_to_the_balance(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/credits', ['dollars' => 10])->assertRedirect();

        $this->assertSame(10_000_000_000, app(Wallet::class)->balance($user));
    }

    public function test_only_the_offered_credit_packs_can_be_bought(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/credits', ['dollars' => 1_000_000])->assertSessionHasErrors('dollars');

        $this->assertSame(0, app(Wallet::class)->balance($user));
    }

    public function test_new_accounts_get_a_welcome_credit(): void
    {
        $this->post('/register', [
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $user = User::query()->where('email', 'new@example.com')->sole();

        $this->assertSame(1_000_000_000, app(Wallet::class)->balance($user));
    }
}
