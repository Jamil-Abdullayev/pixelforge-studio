<?php

namespace App\Http\Controllers;

use App\Billing\CostCalculator;
use App\Billing\Estimate;
use App\Billing\Money;
use App\Billing\Wallet;
use App\Enums\GenerationStatus;
use App\Http\Requests\GenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function __construct(
        private readonly PixelforgeClient $pixelforge,
        private readonly CostCalculator $calculator,
        private readonly Wallet $wallet,
    ) {}

    /**
     * The generate form and the user's history on one page, so a new
     * generation appears right under the form that created it.
     */
    public function index(Request $request): Response
    {
        $generations = $request->user()->generations()->latest()->latest('id')->paginate(12);

        return Inertia::render('generations/Index', [
            'generations' => GenerationResource::collection($generations),
            'options' => [
                'sizes' => GenerationRequest::SIZES,
                'qualities' => GenerationRequest::QUALITIES,
            ],
        ]);
    }

    /**
     * The price shown before submitting. Calculated on the server with the
     * same code that later records the charge, so the two cannot drift apart.
     */
    public function estimate(GenerationRequest $request): JsonResponse
    {
        try {
            $estimate = $this->estimateFor($request);
        } catch (PixelforgeException) {
            return response()->json(['message' => 'Prices are unavailable right now. Please try again in a moment.'], 503);
        }

        return response()->json($estimate->toArray());
    }

    public function store(GenerationRequest $request): RedirectResponse
    {
        try {
            $estimate = $this->estimateFor($request);
        } catch (PixelforgeException) {
            throw ValidationException::withMessages([
                'prompt' => 'Pixelforge is not reachable right now, so we could not price this generation. Please try again in a moment.',
            ]);
        }

        $generation = DB::transaction(function () use ($request, $estimate): Generation {
            // Lock the user row so two submissions at the same moment cannot
            // both spend the same credits.
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);

            if ($this->wallet->available($user) < $estimate->maximum) {
                throw ValidationException::withMessages([
                    'prompt' => sprintf(
                        'This generation could cost up to $%s, but you have $%s available. Buy credits or wait for running generations to finish.',
                        Money::format($estimate->maximum),
                        Money::format(max($this->wallet->available($user), 0)),
                    ),
                ]);
            }

            return $user->generations()->create([
                'status' => GenerationStatus::Pending,
                'prompt' => $request->validated('prompt'),
                'size' => $request->validated('size'),
                'quality' => $request->validated('quality'),
                'reference_images' => array_values($request->validated('reference_images', [])),
                'estimated_charge' => $estimate->expected,
                'maximum_charge' => $estimate->maximum,
            ]);
        });

        // Dispatched after the transaction commits, so the job always finds the row.
        SubmitGeneration::dispatch($generation->id);

        return to_route('generations.index');
    }

    private function estimateFor(GenerationRequest $request): Estimate
    {
        return $this->calculator->estimate(
            prompt: $request->validated('prompt'),
            size: $request->validated('size'),
            quality: $request->validated('quality'),
            referenceImages: count($request->validated('reference_images', [])),
            pricing: $this->pixelforge->pricing(),
        );
    }
}
